<?php
/**
 * Exécution locale des commandes G2RD côté WordPress.
 *
 * Utilisé par deux entry points :
 *   - Rest\CommandController : POST direct /wp-json/g2rd/v1/command (manager pousse)
 *   - Cron\HeartbeatJob : drain de la queue manager via GET /api/agent/sites/{id}/commands
 *
 * Sépare la logique d'exécution du transport REST pour pouvoir la tester et
 * la réutiliser. Liste des commandes : cf SiteCommandKind côté manager
 * (clear_cache, check_updates, update_core, delete_spam_comments,
 * delete_post_revisions, empty_trashed_posts, delete_expired_transients,
 * optimize_database).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Commands;

use Automatic_Upgrader_Skin;
use Core_Upgrader;
use G2RD\Connector\Backup\Commands\BackupCommands;
use G2RD\Connector\Backup\Commands\BackupRefused;
use G2RD\Connector\Backup\Gate\UpdateGate;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\SiteRestoreCommands;
use G2RD\Connector\Install\InstallFromUrlCommand;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\PhpErrors\CaptureCommand;
use G2RD\Connector\ReleaseNotes\ReleaseNotesCommand;
use G2RD\Connector\ReleaseNotes\ReleaseNotesRefused;
use G2RD\Connector\Rest\DbHealth;
use G2RD\Connector\Rollback\Core\CoreRollbackCommand;
use G2RD\Connector\Rollback\Core\ProtectedCoreUpdate;
use G2RD\Connector\Rollback\ProtectedUpdate;
use G2RD\Connector\Rollback\RestoreCommands;
use G2RD\Connector\Rollback\Services;
use G2RD\Connector\Support\SqlLike;
use G2RD\Connector\Updates\PremiumUpdatesBridge;
use Language_Pack_Upgrader;
use Plugin_Upgrader;
use Theme_Upgrader;
use WP_Upgrader;

final class CommandExecutor {

	public const ALLOWED = [
		'clear_cache',
		'check_updates',
		'update_core',
		'delete_spam_comments',
		'delete_post_revisions',
		'empty_trashed_posts',
		'delete_expired_transients',
		'optimize_database',
		'update_plugin',
		'update_theme',
		'update_translations',
		'rollback_plugin',
		'delete_restore_point',
		'set_signature_policy',
		'set_php_errors_capture',
		'backup_set_key',
		'backup_start',
		'backup_step',
		'backup_abort',
		'get_release_notes',
		'rollback_core',
		'install_plugin_url',
		'install_theme_url',
		'restore_start',
		'restore_step',
		'restore_abort',
	];

	/**
	 * Commandes qui exigent une signature valide QUELLE QUE SOIT la politique de
	 * signature du site, par la route REST (cf Rest\Auth) comme par la file tirée
	 * par le cron (cf Cron\HeartbeatJob et Security\QueueSignature). Les commandes
	 * historiques n'y figurent pas : en politique `report`, elles restent acceptées
	 * sans signature. `set_php_errors_capture` (1.16) : activer le relevé des erreurs
	 * PHP fait envoyer des données du site. Les quatre commandes `backup_*` (sauvegardes
	 * chiffrées, Backup\Commands\BackupCommands) reçoivent une clé, copient et envoient le
	 * site. `get_release_notes` (1.18.0, ReleaseNotes\ReleaseNotesCommand) fait appeler par le
	 * site le serveur d'un éditeur ou wordpress.org. `rollback_core` (1.18.0,
	 * Rollback\Core\CoreRollbackCommand) réinstalle une version du cœur de WordPress.
	 * `install_plugin_url` et `install_theme_url` (Install\InstallFromUrlCommand) font télécharger
	 * et installer du code par le site. Les trois commandes `restore_*` (restauration en deux temps,
	 * Backup\Restore\SiteRestoreCommands) téléchargent et préparent une copie du site.
	 *
	 * @var list<string>
	 */
	public const SIGNED_ONLY = [
		'rollback_plugin',
		'delete_restore_point',
		'set_signature_policy',
		'set_php_errors_capture',
		'backup_set_key',
		'backup_start',
		'backup_step',
		'backup_abort',
		'get_release_notes',
		'rollback_core',
		'install_plugin_url',
		'install_theme_url',
		'restore_start',
		'restore_step',
		'restore_abort',
	];

	/**
	 * Ajouté à l'erreur d'une mise à jour interrompue par une exception pendant que
	 * WordPress remplaçait les fichiers, quand l'extension, désactivée par le cœur, n'est
	 * pas réactivée (cf. perform_plugin_upgrade()). Sans caractère que esc_html() change.
	 */
	private const LEFT_INACTIVE_MID_UPDATE = '; the plugin was left inactive: the update stopped while WordPress was replacing it, and its files may be incomplete; check its files and the PHP error log, then update it again, roll it back or reinstall it';

	/**
	 * Ajouté à l'erreur d'une mise à jour interrompue par une exception APRÈS la copie des
	 * fichiers (crochets de `upgrader_process_complete` : traductions, extensions), quand
	 * l'extension a été réactivée (cf. perform_plugin_upgrade()). Sans caractère que
	 * esc_html() change.
	 */
	private const INSTALLED_THEN_FAILED_REACTIVATED = '; WordPress had already installed the new version when this error occurred (its files are complete), so the plugin was reactivated; check the PHP error log for the code that raised it';

	/** Même cas, extension non réactivée (inactive avant, ou reprise qui a pris la main). */
	private const INSTALLED_THEN_FAILED = '; WordPress had already installed the new version when this error occurred (its files are complete); check the PHP error log for the code that raised it';

	/** Issue d'un essai d'activation (cf. attempt_activation()) : active en sortie. */
	public const ACTIVATION_ACTIVE = 'reactivated';

	/** Laissée inactive : son chargement a levé une erreur (fichiers incomplets, classe manquante…). */
	public const ACTIVATION_LOAD_ERROR = 'left_inactive_load_error';

	/** Laissée inactive sans essai : son fichier principal est déjà inclus par ce processus. */
	public const ACTIVATION_ALREADY_LOADED = 'left_inactive_already_loaded';

	/** Laissée inactive : WordPress l'a refusée avant tout chargement (fichier introuvable, en-tête illisible). */
	public const ACTIVATION_INVALID = 'left_inactive_invalid';

	/**
	 * Extensions dont try_activate() a inclus le fichier principal dans ce processus sans
	 * pouvoir les activer : un nouvel essai n'inclurait plus rien (cf. try_activate()).
	 *
	 * @var array<string, bool>
	 */
	private static array $sandbox_failed = [];

	/**
	 * Exécute une commande. Retourne :
	 *   - [ 'status' => 'done', 'result' => array<string, mixed> ]
	 *   - [ 'status' => 'failed', 'error' => string ] (+ `error_code` et `retry_after` pour un refus
	 *     à code stable : porte des mises à jour, sauvegarde ; contrat backup-refusal-v1.json ;
	 *     `error_code` seul pour les notes de version, contrat release-notes-command-v1.json)
	 *   - null si la commande est inconnue.
	 *
	 * Le `$payload` est optionnel pour les commandes legacy (clear_cache,
	 * update_core, etc.) ; il est requis pour update_plugin (clé `file`) et
	 * update_theme (clé `stylesheet`).
	 *
	 * Les commandes qui changent le code ou le schéma passent par la porte des mises à jour
	 * (Backup\Gate\UpdateGate) : transparente tant que les sauvegardes sont éteintes.
	 *
	 * @param array<string, mixed>|null $payload
	 * @return array{status:string,result?:array<string,mixed>,error?:string,error_code?:string,retry_after?:int,stray_output?:string}|null
	 */
	public static function run( string $command, ?array $payload = null ): ?array {
		if ( ! in_array( $command, self::ALLOWED, true ) ) {
			return null;
		}
		if ( UpdateGate::applies_to( $command ) ) {
			return UpdateGate::around( $command, static fn (): array => self::execute( $command, $payload ) );
		}

		return self::execute( $command, $payload );
	}

	/**
	 * Corps historique de run(), inchangé (tampon de sortie, match, nettoyage) ; seul le refus à code
	 * stable d'une commande de sauvegarde est ajouté.
	 *
	 * @param array<string, mixed>|null $payload
	 * @return array{status:string,result?:array<string,mixed>,error?:string,error_code?:string,retry_after?:int,stray_output?:string}
	 */
	private static function execute( string $command, ?array $payload ): array {
		// Une commande ne doit RIEN écrire dans le corps de la réponse : le manager y
		// attend du JSON et rien d'autre. Cf. l'incident du 2026-08-06 où update_core,
		// faute de skin silencieux, y déversait son HTML de progression — les 15 MAJ du
		// cœur, pourtant appliquées, étaient rapportées en échec. La cause est corrigée
		// (Automatic_Upgrader_Skin) ; ce tampon capture ce qu'un plugin tiers ou une
		// notice PHP écrirait encore, et le remonte au manager au lieu de corrompre le
		// JSON. Limite connue : show_message() appelle wp_ob_end_flush_all(), qu'aucun
		// ob_start() ne retient — d'où le skin comme correction de fond.
		$outer_level = ob_get_level();
		ob_start();
		$stray = '';

		try {
			$result = match ( $command ) {
				'clear_cache'               => self::clear_cache(),
				'check_updates'             => self::check_updates(),
				'update_core'               => self::update_core( (array) ( $payload ?? [] ) ),
				'delete_spam_comments'      => self::delete_spam_comments(),
				'delete_post_revisions'     => self::delete_post_revisions(),
				'empty_trashed_posts'       => self::empty_trashed_posts(),
				'delete_expired_transients' => self::delete_expired_transients(),
				'optimize_database'         => self::optimize_database(),
				'update_plugin'             => self::update_plugin( (array) ( $payload ?? [] ) ),
				'update_theme'              => self::update_theme( (array) ( $payload ?? [] ) ),
				'update_translations'       => self::update_translations(),
				'rollback_plugin'           => ( new RestoreCommands( Services::make() ) )->rollback_plugin( (array) ( $payload ?? [] ) ),
				'delete_restore_point'      => ( new RestoreCommands( Services::make() ) )->delete_restore_point( (array) ( $payload ?? [] ) ),
				'set_signature_policy'      => ( new RestoreCommands( Services::make() ) )->set_signature_policy( (array) ( $payload ?? [] ) ),
				'set_php_errors_capture'    => ( new CaptureCommand() )->run( (array) ( $payload ?? [] ) ),
				'backup_set_key', 'backup_start', 'backup_step', 'backup_abort' => BackupCommands::run( $command, (array) ( $payload ?? [] ) ),
				'get_release_notes'         => ( new ReleaseNotesCommand() )->run( (array) ( $payload ?? [] ) ),
				'rollback_core'             => ( new CoreRollbackCommand( Services::make()->health ) )->run( (array) ( $payload ?? [] ) ),
				'install_plugin_url', 'install_theme_url' => InstallFromUrlCommand::for_site()->run( $command, (array) ( $payload ?? [] ) ),
				'restore_start', 'restore_step', 'restore_abort' => SiteRestoreCommands::run( $command, (array) ( $payload ?? [] ), self::restore_site() ),
			};
			$outcome = [
				'status' => 'done',
				'result' => $result,
			];
		} catch ( BackupRefused $e ) {
			$outcome = $e->outcome();
		} catch ( RestoreRefused $e ) {
			$outcome = $e->outcome();
		} catch ( ReleaseNotesRefused $e ) {
			$outcome = $e->outcome();
		} catch ( InstallRefused $e ) {
			$outcome = $e->outcome();
		} catch ( \Throwable $e ) {
			$outcome = [
				'status' => 'failed',
				// Texte d'une exception tierce filtré (PhpErrors\Redactor, 500 caractères au plus) ;
				// celui que le connecteur a déjà filtré et expliqué (FilteredError) tel quel.
				'error'  => FilteredError::message_of( $e ),
			];
		} finally {
			// Refermer TOUS les niveaux ouverts pendant la commande, le nôtre compris, et
			// aucun autre. Une exception peut en laisser plusieurs : levée dans
			// `upgrader_process_complete`, elle saute `$this->skin->footer()`, et le tampon
			// ouvert par Automatic_Upgrader_Skin::header() reste ouvert au-dessus du nôtre.
			// N'en refermer qu'un laissait le nôtre ouvert : vidé en fin de requête, son
			// contenu précédait le JSON de la réponse.
			//
			// Jamais en dessous de `$outer_level` : ces niveaux-là existaient avant la
			// commande (un tiers). Une commande qui aurait fermé les tampons en cours de
			// route (wp_ob_end_flush_all) ne doit pas nous faire voler l'un d'eux.
			//
			// Du plus profond au moins profond, chaque contenu placé DEVANT le précédent :
			// un niveau encore ouvert a reçu toute l'écriture faite après son ouverture, son
			// parent ne contient que ce qui précède. `$stray` suit donc l'ordre d'écriture.
			while ( ob_get_level() > $outer_level ) {
				$level_output = (string) ob_get_contents();
				if ( ! ob_end_clean() ) {
					// Tampon non supprimable (ouvert sans PHP_OUTPUT_HANDLER_REMOVABLE) : le
					// niveau ne baisserait jamais, la boucle tournerait sans fin.
					break;
				}
				$stray = $level_output . $stray;
			}
		}

		// Un nettoyage change les compteurs de santé de la base que l'inventaire garde
		// 24 h (cf. Rest\DbHealth) : la plateforme attend la valeur réelle de la
		// synchronisation suivante. Oublié même si la commande a échoué en route (une
		// partie a pu être supprimée).
		if ( in_array( $command, DbHealth::CLEANUP_COMMANDS, true ) ) {
			DbHealth::forget();
		}

		if ( '' !== trim( $stray ) ) {
			// Écrit par du code tiers ou une notice PHP : filtré, aplati et borné (500 caractères)
			// comme tout texte tiers ; il sert au diagnostic, pas à transporter une page entière.
			$outcome['stray_output'] = FilteredError::text( $stray );
		}

		return $outcome;
	}

	/**
	 * Site léger passé à SiteRestoreCommands : le module ne lit ni $wpdb ni les constantes du cœur.
	 *
	 * @return array{prefix: string, multisite: bool, siteurl: string, home: string, wp_version: string, connector_dir: string}
	 */
	private static function restore_site(): array {
		global $wpdb, $wp_version;

		return [
			'prefix'        => (string) $wpdb->base_prefix,
			'multisite'     => is_multisite(),
			'siteurl'       => (string) get_option( 'siteurl' ),
			'home'          => (string) get_option( 'home' ),
			'wp_version'    => (string) $wp_version,
			'connector_dir' => self::connector_relative_dir(),
		];
	}

	/**
	 * Dossier de l'extension relatif à ABSPATH ; '' s'il est hors d'ABSPATH ou si un lien est sur son chemin
	 * (la restauration, qui ne sait pas l'exclure de ce qu'elle remplace, est alors refusée au départ).
	 */
	private static function connector_relative_dir(): string {
		$abspath = rtrim( wp_normalize_path( ABSPATH ), '/' ) . '/';
		$dir     = rtrim( wp_normalize_path( G2RD_CONNECTOR_DIR ), '/' ) . '/';
		if ( ! str_starts_with( $dir, $abspath ) ) {
			return '';
		}
		$relative = trim( substr( $dir, strlen( $abspath ) ), '/' );
		$real_dir = realpath( $abspath . $relative );
		$real_abs = realpath( $abspath );
		if ( '' === $relative || false === $real_dir || false === $real_abs || wp_normalize_path( $real_dir ) !== rtrim( wp_normalize_path( $real_abs ), '/' ) . '/' . $relative ) {
			return '';
		}

		return $relative;
	}

	/**
	 * Met à jour un plugin spécifique vers la dernière version disponible.
	 *
	 * Whitelist défensive via get_plugins() pour interdire toute injection de
	 * chemin arbitraire (ex: ../../wp-config.php). Seuls les plugins déjà
	 * installés peuvent être ciblés. L'install d'un plugin nouveau passe par
	 * un autre flow (hors-scope V1).
	 *
	 * @param array<string, mixed> $payload Doit contenir la clé `file` (ex: "akismet/akismet.php").
	 * @return array<string, mixed>
	 */
	private static function update_plugin( array $payload ): array {
		$file = isset( $payload['file'] ) && is_string( $payload['file'] ) ? $payload['file'] : '';
		if ( '' === $file ) {
			throw new \RuntimeException( 'payload.file required' );
		}

		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins = get_plugins();
		if ( ! isset( $plugins[ $file ] ) ) {
			throw new \RuntimeException( esc_html( 'plugin not installed: ' . $file ) );
		}

		// Mise à jour PROTÉGÉE (point de restauration + contrôle de santé + rollback
		// automatique), uniquement si la plateforme le demande (`snapshot: true`), si
		// le site le permet, et jamais pour le connecteur lui-même : son rollback
		// remplacerait le code en cours d'exécution. Sans le drapeau, le chemin
		// historique ci-dessous est strictement inchangé.
		if ( ! empty( $payload['snapshot'] ) && Services::supported() && plugin_basename( G2RD_CONNECTOR_FILE ) !== $file ) {
			return ( new ProtectedUpdate( Services::make() ) )->run(
				$file,
				$payload,
				// Liste relue au moment de la mise à jour : la reprise d'une mise à jour
				// morte (ProtectedUpdate::run()) a pu restaurer cette extension entre-temps,
				// et la version « avant » doit être celle restaurée. Sans reprise, get_plugins()
				// rend la liste déjà en cache, identique à `$plugins`.
				static fn ( callable $may_reactivate ): array => self::perform_plugin_upgrade( $file, get_plugins(), $may_reactivate )
			);
		}

		return self::perform_plugin_upgrade( $file, $plugins );
	}

	/**
	 * La mise à jour elle-même : Plugin_Upgrader + réactivation. Chemin historique,
	 * partagé par la mise à jour simple et la mise à jour protégée.
	 *
	 * @param array<string, array<string, mixed>> $plugins        Sortie de get_plugins(), déjà contrôlée.
	 * @param (callable(): bool)|null             $may_reactivate Mise à jour protégée seulement (cf.
	 *                                                            ProtectedUpdate::run()) : faux dès qu'une
	 *                                                            reprise d'un autre processus a pris sa
	 *                                                            transaction (en cours ou finie), qui
	 *                                                            décide seule de l'extension, ou que ce
	 *                                                            processus a commencé un rollback. Null :
	 *                                                            chemin historique.
	 * @return array<string, mixed> Forme historique ; mise à jour protégée seulement, plus
	 *                              `upgrade_error` quand WordPress a levé une exception après la
	 *                              copie des fichiers (cf. plus bas).
	 */
	private static function perform_plugin_upgrade( string $file, array $plugins, ?callable $may_reactivate = null ): array {
		$version_before = isset( $plugins[ $file ]['Version'] ) ? (string) $plugins[ $file ]['Version'] : '';

		// État d'activation AVANT l'upgrade : Plugin_Upgrader::upgrade() désactive
		// silencieusement un plugin actif (hook deactivate_plugin_before_upgrade du
		// coeur) et ne le RÉACTIVE PAS dans ce contexte REST/cron. On mémorise donc
		// l'état pour le rétablir après l'upgrade — un plugin actif doit le rester.
		$was_active         = is_plugin_active( $file );
		$was_network_active = is_multisite() && is_plugin_active_for_network( $file );

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		// Filet de sécurité de la réactivation. Si la requête meurt (erreur fatale ou
		// dépassement de max_execution_time) APRÈS que upgrade() a rendu la main mais
		// avant la réactivation nominale plus bas — ou si l'upgrade renvoie une WP_Error
		// qui jette avant cette réactivation —, le plugin désactivé par le cœur
		// resterait éteint. register_shutdown_function s'exécute AUSSI sur arrêt fatal /
		// timeout. force_reactivate() est idempotent : si la réactivation nominale a déjà
		// réussi, ce filet ne fait rien. On ne l'arme que si le plugin était actif (on ne
		// réactive jamais un plugin que l'admin avait volontairement laissé éteint).
		//
		// Seulement si upgrade() a rendu la main (décision du 2026-10-10), ou si la copie
		// des fichiers était déjà terminée (`$files_installed`, cf. plus bas). Une requête
		// morte EN PLEINE COPIE laisse des fichiers peut-être à moitié remplacés :
		// activate_plugin() ne rechargerait pas le fichier principal, déjà inclus au
		// démarrage de la requête, puis l'option serait forcée, et toutes les pages du
		// site tomberaient en « erreur critique ». L'extension reste alors désactivée.
		// Cela vaut aussi pour le connecteur lui-même, qui passe toujours par ce chemin :
		// désactivé, il ne se rétablit pas seul et la plateforme le verra injoignable,
		// ce que le propriétaire préfère à un site en erreur critique.
		//
		// Une fois la copie terminée, en revanche, rien n'est douteux : upgrade() déclenche
		// encore `upgrader_process_complete` avant de rendre la main (téléchargement des
		// traductions, crochets d'extensions, dont celui du connecteur, qui exécute
		// l'ancien code en mémoire alors que les nouveaux fichiers sont sur le disque). Une
		// erreur fatale ou un délai dépassé à cet endroit ne doit pas laisser désactivée
		// une extension aux fichiers complets, le connecteur en particulier.
		//
		// Mise à jour protégée : le filet demande aussi le droit de réactiver. Une
		// reprise d'un autre processus qui a pris la transaction (étape de plus de 10
		// minutes) a désactivé l'extension et extrait l'archive : en cours, l'option
		// serait forcée en même temps qu'elle l'écrit ; finie, c'est elle qui a décidé,
		// et une extension qu'elle a laissée inactive (restauration manquée) ne doit pas
		// être forcée active ici (décision du 2026-10-10).
		$upgrade_returned = false;
		$files_installed  = false;
		if ( $was_active ) {
			register_shutdown_function(
				static function () use ( $file, $was_network_active, $may_reactivate, &$upgrade_returned, &$files_installed ): void {
					/**
					 * Passés à vrai plus bas, par référence : quand upgrade() rend la main, et
					 * quand la copie des fichiers de l'extension est terminée.
					 *
					 * @var bool $upgrade_returned
					 * @var bool $files_installed
					 */
					if ( ( $upgrade_returned || $files_installed ) && ( null === $may_reactivate || $may_reactivate() ) ) {
						self::force_reactivate( $file, $was_network_active );
					}
				}
			);
		}

		// Marqueur « fichiers installés » : WP_Upgrader::install_package() applique
		// `upgrader_post_install` une fois la copie terminée, avant
		// `upgrader_process_complete`. En dernier (PHP_INT_MAX), pour lire la réponse
		// définitive : une WP_Error d'un autre filtre (copie déclarée en échec) ne compte
		// pas, ni une installation d'une autre extension (mise à jour imbriquée).
		$mark_installed = static function ( $response, $hook_extra = [] ) use ( $file, &$files_installed ) {
			if ( ! is_wp_error( $response ) && is_array( $hook_extra ) && ( $hook_extra['plugin'] ?? null ) === $file ) {
				$files_installed = true;
			}
			return $response;
		};

		// Force le refresh du transient update_plugins avant l'upgrade pour
		// garantir que Plugin_Upgrader voit la dernière release dispo.
		//
		// Passe par la passerelle : elle rejoue aussi, via le filtre de lecture,
		// les entrées des updaters tiers absents de ce contexte. Sans elle,
		// Plugin_Upgrader::upgrade() ne trouve pas d'entrée pour un plugin comme
		// SEOPress PRO — donc pas d'URL de `package` — et l'upgrade « réussit »
		// sans rien changer.
		PremiumUpdatesBridge::refresh_update_transients();

		// Automatic_Upgrader_Skin = skin sans output, adapté à un contexte REST/cron.
		$upgrader = new Plugin_Upgrader( new Automatic_Upgrader_Skin() );
		// Exception levée après la copie, dans une mise à jour protégée (cf. plus bas).
		$upgrade_error = null;
		add_filter( 'upgrader_post_install', $mark_installed, PHP_INT_MAX, 2 );
		try {
			$result = $upgrader->upgrade( $file );
		} catch ( \Throwable $e ) {
			if ( $files_installed && null !== $may_reactivate ) {
				// Mise à jour PROTÉGÉE, exception levée APRÈS la copie (`upgrader_process_complete`) :
				// fichiers complets, la nouvelle version est en place. Elle n'arrête pas la mise
				// à jour : relever ici ferait sauter le contrôle de santé et le rollback
				// automatique (ProtectedUpdate::run() s'arrête sur une exception), alors que la
				// nouvelle version, réactivée sans essai de chargement, peut faire tomber toutes
				// les pages en « erreur critique ». La suite est celle d'une copie réussie :
				// réactivation nominale (sous réserve du droit de réactiver), relecture de la
				// version, puis contrôle de santé dans run(). L'erreur est rendue dans le
				// résultat (`upgrade_error`), filtrée dès ici.
				$upgrade_error = FilteredError::message_of( $e );
				$result        = true;
			} elseif ( $files_installed ) {
				// Mise à jour simple (connecteur compris), même cas : fichiers complets, comme
				// si upgrade() avait rendu la main. L'extension est réactivée tout de suite
				// (le filet le refera si la suite meurt), et l'erreur dit que la nouvelle
				// version était déjà installée.
				$reactivated = false;
				try {
					$reactivated = $was_active
						&& ( null === $may_reactivate || $may_reactivate() )
						&& self::force_reactivate( $file, $was_network_active );
				} catch ( \Throwable $reactivation_error ) {
					// Précaution : l'erreur d'origine doit remonter, pas celle-ci ; le filet
					// de shutdown réessaiera.
					unset( $reactivation_error );
				}
				throw new FilteredError( esc_html( FilteredError::message_of( $e ) . ( $reactivated ? self::INSTALLED_THEN_FAILED_REACTIVATED : self::INSTALLED_THEN_FAILED ) ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message échappé ; `$e` est l'exception chaînée, pas une sortie.
			} else {
				// upgrade() n'a pas rendu la main, la copie n'était pas terminée : du code
				// branché sur la mise à jour a levé, peut-être en pleine copie. Comme pour une
				// requête morte, le filet ne réactive pas une extension que le cœur a déjà
				// désactivée : elle reste désactivée, et l'erreur remontée à la plateforme le dit.
				if ( $was_active && ! is_plugin_active( $file ) ) {
					throw new FilteredError( esc_html( FilteredError::message_of( $e ) . self::LEFT_INACTIVE_MID_UPDATE ), 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- message échappé ; `$e` est l'exception chaînée, pas une sortie.
				}
				throw $e;
			}
		} finally {
			remove_filter( 'upgrader_post_install', $mark_installed, PHP_INT_MAX );
		}
		$upgrade_returned = true;

		if ( is_wp_error( $result ) ) {
			// Le filet shutdown armé plus haut réactivera le plugin (le coeur l'a
			// peut-être déjà désactivé via deactivate_plugin_before_upgrade avant
			// d'échouer) — on peut donc jeter sans laisser le site éteint. Texte filtré avant
			// d'être échappé : échappé, ses « ' » et « " » ne seraient plus lus par le filtre.
			throw new FilteredError( esc_html( FilteredError::of_wp_error( $result ) ) );
		}

		// Réactivation nominale (synchrone) : si le plugin était actif, on le
		// rétablit immédiatement. force_reactivate gère le mode silencieux et un
		// repli défensif ; le filet shutdown reste armé en cas d'échec du code aval.
		// Jamais après qu'une reprise d'un autre processus a pris la transaction (cf. le
		// filet plus haut) : la mise à jour protégée s'arrête ensuite sans rendre ce
		// résultat.
		$reactivated = $was_active;
		if ( $was_active ) {
			$reactivated = ( null === $may_reactivate || $may_reactivate() )
				&& self::force_reactivate( $file, $was_network_active );
		}

		// Re-lire la version installée après upgrade. `false` : on ne veut que le
		// cache d'objets. Sans lui, la suppression du transient emporterait aussi
		// les entrées des updaters tiers que ce contexte ne sait pas reconstruire
		// (une MAJ premium en attente sur un AUTRE plugin disparaîtrait). L'entrée
		// périmée du plugin qu'on vient de mettre à jour, elle, est écartée par
		// PremiumUpdatesBridge, qui compare la version installée à celle annoncée.
		wp_clean_plugins_cache( false );
		$plugins_after = get_plugins();
		$version_after = isset( $plugins_after[ $file ]['Version'] ) ? (string) $plugins_after[ $file ]['Version'] : $version_before;

		// `updated` = la version a RÉELLEMENT changé. Certains upgrades « réussissent »
		// côté WP sans que la version bouge : licence premium absente ou expirée, ou
		// entrée de MAJ introuvable dans le transient (cas des updaters tiers absents
		// du contexte REST — c'est le rôle de PremiumUpdatesBridge de le corriger).
		// On ne les compte pas comme mis à jour : ça éviterait un faux succès côté manager.
		$changed = ( true === $result ) && ( '' !== $version_after ) && ( $version_after !== $version_before );

		$outcome = [
			'updated'        => $changed,
			'file'           => $file,
			'version_before' => $version_before,
			'version_after'  => $version_after,
			'was_active'     => $was_active,
			'reactivated'    => $reactivated,
			'reason'         => $changed ? null : ( true === $result ? 'version_unchanged' : 'upgrade_failed' ),
		];
		if ( null !== $upgrade_error ) {
			// Le message, filtré (PhpErrors\Redactor, 500 caractères au plus) puis échappé :
			// ProtectedUpdate::run() le complète et le rend dans tous ses résultats (`updated`,
			// `auto_rolled_back`…), ou dans son erreur si une reprise l'a prise en route.
			$outcome['upgrade_error'] = esc_html( $upgrade_error );
		}
		return $outcome;
	}

	/**
	 * Réactive un plugin de façon idempotente et défensive — garantit l'état
	 * « actif » quoi qu'il arrive après un upgrade (cf. update_plugin()).
	 *
	 * Publique + statique pour être passable à register_shutdown_function() : ce
	 * filet doit fonctionner même appelé en fin de cycle PHP (arrêt fatal /
	 * timeout), quand le contexte admin a pu être partiellement déchargé — d'où le
	 * require_once défensif de plugin.php.
	 *
	 * Stratégie en deux temps :
	 *   1. Voie standard : activate_plugin() en mode silencieux ($silent = true),
	 *      symétrique de la désactivation silencieuse du coeur — ne relance pas les
	 *      hooks d'activation, le plugin ayant déjà été activé auparavant.
	 *   2. Dernier recours : si activate_plugin() échoue (ex. validation transitoire
	 *      juste après le remplacement des fichiers du plugin lors d'un self-update),
	 *      on écrit DIRECTEMENT l'option active_plugins / active_sitewide_plugins,
	 *      sans charger l'extension.
	 *
	 * WordPress ne désactive JAMAIS de lui-même une extension cassée ainsi forcée. Son
	 * mode de récupération (≥ 5.2) la met seulement en pause pour l'administrateur qui
	 * ouvre le lien reçu par e-mail ; les visiteurs, eux, voient « erreur critique » sur
	 * toutes les pages tant que personne n'intervient. À réserver à des fichiers complets
	 * (mise à jour terminée, restauration réussie) ; pour des fichiers douteux (restauration
	 * qui a échoué, reprise abandonnée), cf. try_activate().
	 *
	 * @return bool true si le plugin est actif en sortie.
	 */
	public static function force_reactivate( string $file, bool $network_wide ): bool {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( is_plugin_active( $file ) ) {
			return true;
		}

		// 1) Voie standard : activate_plugin silencieux. Un retour non-WP_Error
		// signifie que le plugin a bien été (re)basculé actif dans l'option.
		try {
			$activated = activate_plugin( $file, '', $network_wide, true );
			if ( ! is_wp_error( $activated ) ) {
				return true;
			}
		} catch ( \Throwable $e ) {
			// activate_plugin() inclut le fichier principal de l'extension et laisse
			// courir du code tiers, le tout AVANT d'écrire `active_plugins`. Une erreur
			// fatale à cet endroit laissait donc l'extension ÉTEINTE, sans recours :
			// le catch ci-dessous n'existait pas et l'exception remontait jusqu'à la
			// réponse de la commande.
			//
			// Constaté le 2026-09-23 sur g2rd.fr : Imagify correctement restauré en
			// 2.3.2, puis désactivé, avec « Call to a member function dirlist() on
			// null » renvoyé à la plateforme. Sur un site client, perdre une extension
			// est pire que le problème qu'on venait réparer.
			//
			// On bascule sur la voie 2, qui n'exécute AUCUN code tiers : elle écrit
			// l'option directement. Le chemin de chargement normal de WordPress ne
			// repasse pas par ces hooks d'activation. Cette voie suppose des fichiers
			// complets (restauration RÉUSSIE) : une version réellement cassée, forcée
			// ainsi, mettrait le site en « erreur critique » pour tous les visiteurs.
			unset( $e );
		}

		// 2) Dernier recours : forcer l'option, en court-circuitant les validations
		// d'activate_plugin() qui peuvent échouer transitoirement post-swap. On lit
		// l'état directement dans l'option qu'on vient d'écrire (et non via un nouvel
		// is_plugin_active(), volontairement, pour rester self-contained).
		if ( is_multisite() && $network_wide ) {
			$active = (array) get_site_option( 'active_sitewide_plugins', [] );
			if ( ! isset( $active[ $file ] ) ) {
				$active[ $file ] = time();
				update_site_option( 'active_sitewide_plugins', $active );
			}
			return isset( $active[ $file ] );
		}

		$active = (array) get_option( 'active_plugins', [] );
		if ( ! in_array( $file, $active, true ) ) {
			$active[] = $file;
			sort( $active );
			update_option( 'active_plugins', $active );
		}
		return in_array( $file, $active, true );
	}

	/**
	 * Réactive un plugin par la seule voie standard : activate_plugin() en mode
	 * silencieux, qui charge d'abord son fichier principal (plugin_sandbox_scrape())
	 * et n'écrit `active_plugins` que s'il s'est chargé. Jamais d'écriture forcée de
	 * l'option, contrairement à force_reactivate().
	 *
	 * Pour des fichiers douteux (restauration qui a échoué, abandon d'une reprise, cf.
	 * ProtectedUpdate::restore() et recover()) : une extension dont le fichier principal
	 * lève une erreur (classe ou fichier inclus manquant, dossier à moitié extrait) ou
	 * est introuvable reste inactive. Forcée, elle ferait tomber toutes les pages du site
	 * en « erreur critique ».
	 *
	 * Le bac à sable inclut le fichier principal par `include_once` : dans un processus
	 * qui l'a déjà inclus, rien n'est rechargé, et l'extension serait activée sans que ses
	 * fichiers sur le disque aient été essayés. Refus, donc, quand le fichier principal
	 * est déjà inclus (cf. main_file_loaded()) : requête où l'extension était active au
	 * démarrage (rollback automatique de la mise à jour, son filet de shutdown, rollback
	 * manuel ; décision du 2026-10-10 : l'extension y reste désactivée), ou essai
	 * précédent qui a levé (ou dont le processus est mort pendant l'inclusion, filet de
	 * shutdown).
	 *
	 * @return bool Vrai si le plugin est actif en sortie.
	 */
	public static function try_activate( string $file, bool $network_wide ): bool {
		return self::ACTIVATION_ACTIVE === self::attempt_activation( $file, $network_wide );
	}

	/**
	 * try_activate(), qui dit en plus pourquoi l'extension reste inactive : la plateforme
	 * reçoit la cause exacte (cf. ProtectedUpdate::recover(), champ `reactivation`).
	 *
	 * @return string ACTIVATION_ACTIVE (active en sortie, déjà active comprise),
	 *                ACTIVATION_ALREADY_LOADED (pas essayée : fichier principal inclus au
	 *                démarrage de la requête), ACTIVATION_LOAD_ERROR (son chargement a levé
	 *                une erreur, à cet essai ou à un essai précédent de ce processus) ou
	 *                ACTIVATION_INVALID (refusée par WordPress avant tout chargement :
	 *                fichier introuvable, en-tête illisible…).
	 *
	 * @param bool $silent Vrai (défaut) : sans crochets d'activation, pour une extension déjà
	 *                     activée auparavant. Faux pour une première activation (installation par
	 *                     URL, Install\PackageInstaller) : ses crochets créent tables et options.
	 */
	public static function attempt_activation( string $file, bool $network_wide, bool $silent = true ): string {
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( is_plugin_active( $file ) ) {
			return self::ACTIVATION_ACTIVE;
		}

		// Fichier principal déjà inclus : activate_plugin() ne le rechargerait pas, et
		// activerait l'extension sans l'avoir chargée.
		if ( isset( self::$sandbox_failed[ $file ] ) ) {
			// Par un essai précédent de ce processus, qui a levé (ou dont le processus est
			// mort pendant l'inclusion, filet de shutdown) : son chargement a échoué.
			return self::ACTIVATION_LOAD_ERROR;
		}
		if ( self::main_file_loaded( $file ) ) {
			// Au démarrage de la requête (extension active) : rien ne peut vérifier ici
			// qu'elle se charge.
			return self::ACTIVATION_ALREADY_LOADED;
		}
		// Posé avant l'inclusion : un essai qui meurt en route (erreur fatale que rien ne
		// rattrape) le laisse posé pour le filet de shutdown de ce processus.
		self::$sandbox_failed[ $file ] = true;

		$level = ob_get_level();
		try {
			$activated = activate_plugin( $file, '', $network_wide, $silent );
		} catch ( \Throwable $e ) {
			// activate_plugin() ouvre un tampon de sortie avant d'inclure le fichier
			// principal, et ne le referme pas quand l'inclusion lève une erreur : ce que
			// l'extension a écrit ne doit pas finir dans la réponse.
			while ( ob_get_level() > $level ) {
				if ( ! ob_end_clean() ) {
					break;
				}
			}
			unset( $e );
			return self::ACTIVATION_LOAD_ERROR;
		}
		// Rendu sans erreur levée : chargée, ou refusée AVANT l'inclusion (WP_Error de
		// validation : fichier introuvable, en-tête absent…). Un nouvel essai serait un
		// vrai chargement.
		unset( self::$sandbox_failed[ $file ] );
		if ( ! is_wp_error( $activated ) ) {
			return self::ACTIVATION_ACTIVE;
		}
		// `unexpected_output` : seule erreur qu'activate_plugin() rend APRÈS avoir écrit
		// `active_plugins` (l'extension s'est chargée, mais a écrit quelque chose).
		return 'unexpected_output' === $activated->get_error_code() ? self::ACTIVATION_ACTIVE : self::ACTIVATION_INVALID;
	}

	/**
	 * Le fichier principal de l'extension est-il déjà inclus dans ce processus ? C'est
	 * le cas dans toute requête où elle était active au démarrage : WordPress l'inclut
	 * (wp-settings.php) au chemin qu'utilise activate_plugin(), et un `include_once` ne
	 * le relirait plus (cf. try_activate()).
	 *
	 * Comparaison sur le chemin tel qu'écrit et sur le chemin résolu (lien symbolique) :
	 * get_included_files() rend les chemins résolus, comme `include_once` les compare.
	 * Séparateurs normalisés (Windows).
	 */
	public static function main_file_loaded( string $file ): bool {
		$path       = WP_PLUGIN_DIR . '/' . $file;
		$candidates = [ str_replace( '\\', '/', $path ) ];
		$real       = realpath( $path );
		if ( false !== $real ) {
			$candidates[] = str_replace( '\\', '/', $real );
		}
		foreach ( get_included_files() as $included ) {
			if ( in_array( str_replace( '\\', '/', $included ), $candidates, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Met à jour un thème spécifique vers la dernière version disponible.
	 *
	 * Whitelist défensive via wp_get_themes(). Idem update_plugin pour le reste
	 * du fonctionnement.
	 *
	 * @param array<string, mixed> $payload Doit contenir la clé `stylesheet` (ex: "twentytwentyfour").
	 * @return array<string, mixed>
	 */
	private static function update_theme( array $payload ): array {
		$stylesheet = isset( $payload['stylesheet'] ) && is_string( $payload['stylesheet'] ) ? $payload['stylesheet'] : '';
		if ( '' === $stylesheet ) {
			throw new \RuntimeException( 'payload.stylesheet required' );
		}

		$themes = wp_get_themes();
		if ( ! isset( $themes[ $stylesheet ] ) ) {
			throw new \RuntimeException( esc_html( 'theme not installed: ' . $stylesheet ) );
		}

		$version_before = (string) $themes[ $stylesheet ]->get( 'Version' );

		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';

		// Force refresh transient update_themes pour ré-évaluer les GitHub
		// Updaters tiers, + rejeu des updaters absents de ce contexte
		// (cf. PremiumUpdatesBridge et update_plugin() ci-dessus).
		PremiumUpdatesBridge::refresh_update_transients();

		$upgrader = new Theme_Upgrader( new Automatic_Upgrader_Skin() );
		$result   = $upgrader->upgrade( $stylesheet );

		if ( is_wp_error( $result ) ) {
			// Filtré avant d'être échappé, comme dans update_plugin().
			throw new FilteredError( esc_html( FilteredError::of_wp_error( $result ) ) );
		}

		// Re-lire la version installée après upgrade. `false` pour la même raison
		// que dans update_plugin() : ne pas emporter les entrées tierces au passage.
		wp_clean_themes_cache( false );
		$themes_after  = wp_get_themes();
		$version_after = isset( $themes_after[ $stylesheet ] ) ? (string) $themes_after[ $stylesheet ]->get( 'Version' ) : $version_before;

		// `updated` = version réellement changée (cf. update_plugin : thème premium sans
		// licence « réussit » sans changer de version → faux succès à éviter).
		$changed = ( true === $result ) && ( '' !== $version_after ) && ( $version_after !== $version_before );

		return [
			'updated'        => $changed,
			'stylesheet'     => $stylesheet,
			'version_before' => $version_before,
			'version_after'  => $version_after,
			'reason'         => $changed ? null : ( true === $result ? 'version_unchanged' : 'upgrade_failed' ),
		];
	}

	/**
	 * Met à jour les packs de traduction (cœur, plugins, thèmes) vers les
	 * dernières versions disponibles sur translate.wordpress.org.
	 *
	 * Rafraîchit d'abord les transients de MAJ (qui portent aussi les packs de
	 * langue disponibles), puis lance Language_Pack_Upgrader::bulk_upgrade() sur
	 * l'ensemble détecté par wp_get_translation_updates(). Mode silencieux
	 * (Automatic_Upgrader_Skin), adapté au contexte REST/cron.
	 *
	 * @return array<string, mixed>
	 */
	private static function update_translations(): array {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		// Rafraîchit les transients : wp_get_translation_updates() lit les packs
		// de langue annoncés par update_core / update_plugins / update_themes.
		wp_version_check();
		wp_update_plugins();
		wp_update_themes();

		$updates = wp_get_translation_updates();
		if ( empty( $updates ) ) {
			return [
				'updated'       => false,
				'total'         => 0,
				'updated_count' => 0,
				'failed_count'  => 0,
				'reason'        => 'no_updates_available',
			];
		}

		$total    = count( $updates );
		$upgrader = new Language_Pack_Upgrader( new Automatic_Upgrader_Skin() );
		$results  = $upgrader->bulk_upgrade( $updates );

		if ( is_wp_error( $results ) ) {
			// Filtré avant d'être échappé, comme dans update_plugin().
			throw new FilteredError( esc_html( FilteredError::of_wp_error( $results ) ) );
		}

		// false global = échec d'init du système de fichiers (droits/credentials).
		if ( false === $results ) {
			return [
				'updated'       => false,
				'total'         => $total,
				'updated_count' => 0,
				'failed_count'  => $total,
			];
		}

		// Sinon : un résultat par pack (chemin de destination si succès,
		// false/WP_Error sinon).
		$updated_count = 0;
		$failed_count  = 0;
		foreach ( (array) $results as $result ) {
			if ( $result && ! is_wp_error( $result ) ) {
				++$updated_count;
			} else {
				++$failed_count;
			}
		}

		return [
			'updated'       => $updated_count > 0,
			'total'         => $total,
			'updated_count' => $updated_count,
			'failed_count'  => $failed_count,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function clear_cache(): array {
		wp_cache_flush();
		delete_site_transient( 'update_core' );
		// Purge + REPEUPLEMENT des transients plugins/thèmes. Une purge sèche
		// aveuglerait la détection des MAJ tierces jusqu'au prochain passage en
		// administration. Le cache de capture de PremiumUpdatesBridge n'est
		// volontairement PAS vidé ici : ce n'est pas un cache de contenu, et le
		// perdre reviendrait à jeter la seule source de ces entrées.
		PremiumUpdatesBridge::refresh_update_transients();
		return [ 'cleared' => [ 'object_cache', 'update_transients' ] ];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function check_updates(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';
		wp_version_check();
		PremiumUpdatesBridge::refresh_update_transients();
		return [ 'refreshed' => true ];
	}

	/**
	 * Met à jour le cœur WordPress + renvoie les versions avant/après (consommées
	 * par le manager pour tracer la MAJ : « WordPress 6.4 → 6.5 »).
	 *
	 * Mise à jour PROTÉGÉE (contrôle de santé, retour automatique à la version d'avant
	 * retéléchargée sur wordpress.org, cf. Rollback\Core\ProtectedCoreUpdate) seulement si la
	 * plateforme le demande (`snapshot: true`) et si le site le permet. Sans le drapeau, le
	 * chemin historique est strictement inchangé.
	 *
	 * @param array<string, mixed> $payload
	 * @return array<string, mixed>
	 */
	private static function update_core( array $payload ): array {
		if ( ! empty( $payload['snapshot'] ) && Services::supported() ) {
			return ( new ProtectedCoreUpdate( Services::make()->health ) )->run( $payload, static fn ( bool $is_protected ): array => self::perform_core_upgrade( $is_protected ) );
		}
		return self::perform_core_upgrade( false )[0];
	}

	/**
	 * La mise à jour elle-même (chemin historique), partagée par la mise à jour simple et la
	 * mise à jour protégée : forme historique, et l'erreur de WordPress à part (la mise à jour
	 * protégée lit son code ; ce qui part au manager ne change pas).
	 *
	 * @param bool $is_protected Mise à jour protégée : une exception levée une fois la copie faite
	 *                           n'arrête pas la mise à jour (cf. plus bas), comme pour les extensions
	 *                           (perform_plugin_upgrade()). Faux : chemin historique inchangé.
	 * @return array{0: array<string, mixed>, 1: \WP_Error|null} Mise à jour protégée seulement,
	 *                                                           plus `upgrade_error` dans ce cas.
	 */
	private static function perform_core_upgrade( bool $is_protected ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		$version_before = (string) get_bloginfo( 'version' );

		$updates = get_core_updates();
		if ( ! is_array( $updates ) || empty( $updates ) ) {
			return [
				[
					'updated'        => false,
					'reason'         => 'no_updates_available',
					'version_before' => $version_before,
					'version_after'  => $version_before,
				],
				null,
			];
		}

		// Version cible = celle de la MAJ appliquée (évite de relire $wp_version, qui
		// reste l'ancienne valeur en mémoire tant que la requête n'est pas rechargée).
		$target = isset( $updates[0]->version ) && is_string( $updates[0]->version )
			? $updates[0]->version
			: $version_before;

		// Automatic_Upgrader_Skin, comme pour les plugins/thèmes/traductions : le skin
		// par défaut de WP_Upgrader ÉCRIT sa progression (show_message() = echo + flush),
		// ce qui corrompt la réponse REST attendue par le manager.
		$upgrader = new Core_Upgrader( new Automatic_Upgrader_Skin() );

		// Marqueur « fichiers copiés » : update_core() émet `_core_updated_successfully` une fois les
		// fichiers copiés et la mise à niveau de la base lancée (wp-admin/includes/update-core.php,
		// WordPress 7.1.5 l. 1919), avant `upgrader_process_complete` (class-core-upgrader.php
		// l. 222). En premier (PHP_INT_MIN) : un autre crochet de cette action peut lever.
		$copied      = false;
		$mark_copied = static function () use ( &$copied ): void {
			$copied = true;
		};
		$upgrade_error = null;
		add_action( '_core_updated_successfully', $mark_copied, PHP_INT_MIN );
		try {
			$result = $upgrader->upgrade( $updates[0] );
		} catch ( \Throwable $e ) {
			/** @var bool $copied Passé à vrai par référence, dans $mark_copied. */
			if ( ! $is_protected || ! $copied ) {
				throw $e;
			}
			// Mise à jour PROTÉGÉE, exception levée APRÈS la copie (crochet d'une extension sur
			// `upgrader_process_complete`) : la nouvelle version est en place. Relever ferait sauter le
			// contrôle de santé et le retour automatique (ProtectedCoreUpdate), et dirait au manager
			// « échouée » une mise à jour faite. Le verrou `core_updater`, que WordPress rend après ce
			// crochet (l. 266), est rendu ici : sinon la réinstallation serait refusée `locked`
			// pendant 15 minutes. Il appartient à cet upgrade(), qui vient de le prendre.
			WP_Upgrader::release_lock( 'core_updater' );
			$upgrade_error = FilteredError::message_of( $e );
			$result        = $target;
		} finally {
			remove_action( '_core_updated_successfully', $mark_copied, PHP_INT_MIN );
		}
		$updated = ! is_wp_error( $result );

		$outcome = [
			'updated'        => $updated,
			'version_before' => $version_before,
			'version_after'  => $updated ? $target : $version_before,
			// Texte de la WP_Error filtré : une extension branchée sur la mise à jour peut l'écrire.
			'detail'         => is_wp_error( $result ) ? FilteredError::of_wp_error( $result ) : (string) $result,
		];
		if ( null !== $upgrade_error ) {
			// Lu par le manager comme pour une extension (avertissement du site, connecteur 1.13). Texte
			// d'une extension tierce : filtré comme celui des autres exceptions que rend CommandExecutor
			// (filet de run(), erreurs et `upgrade_error` des extensions) : chemins du serveur, e-mails,
			// IP, jetons, requêtes SQL retirés ; 500 caractères au plus.
			$outcome['upgrade_error'] = esc_html( $upgrade_error . self::INSTALLED_THEN_FAILED );
		}
		return [ $outcome, is_wp_error( $result ) ? $result : null ];
	}

	/**
	 * Supprime tous les commentaires marqués spam.
	 *
	 * Récupère les IDs via WP_Comment_Query (status='spam'), boucle avec
	 * wp_delete_comment(force_delete=true) pour passer la corbeille et
	 * supprimer en dur. Plus rapide qu'un SQL direct car ça déclenche les
	 * hooks WP (Akismet stats, etc.) et garantit l'intégrité des relations
	 * (commentmeta, etc.).
	 *
	 * @return array<string, mixed>
	 */
	private static function delete_spam_comments(): array {
		$comment_ids = get_comments(
			[
				'status' => 'spam',
				'fields' => 'ids',
				'number' => 0,
			]
		);

		$deleted = 0;
		foreach ( (array) $comment_ids as $comment_id ) {
			if ( wp_delete_comment( (int) $comment_id, true ) ) {
				++$deleted;
			}
		}

		return [
			'deleted_count' => $deleted,
			'total_spam'    => count( (array) $comment_ids ),
		];
	}

	/**
	 * Supprime toutes les revisions de posts (DB cleanup).
	 *
	 * Récupère via WP_Query post_type='revision', boucle avec
	 * wp_delete_post_revision() qui supprime en dur (pas de corbeille pour
	 * les revisions). Ne touche PAS aux brouillons / pages / posts publiés.
	 *
	 * @return array<string, mixed>
	 */
	private static function delete_post_revisions(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lecture des revisions pour une commande de maintenance, sans cache pertinent.
		$revision_ids = $wpdb->get_col(
			"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision'"
		);

		$deleted = 0;
		foreach ( (array) $revision_ids as $revision_id ) {
			if ( wp_delete_post_revision( (int) $revision_id ) ) {
				++$deleted;
			}
		}

		return [
			'deleted_count'   => $deleted,
			'total_revisions' => count( (array) $revision_ids ),
		];
	}

	/**
	 * Optimise la base de données :
	 *   - OPTIMIZE TABLE UNIQUEMENT sur les tables du préfixe WP à overhead réel
	 *     (Data_free > 0). Optimiser une table déjà compacte ne libère rien et
	 *     rallonge inutilement l'opération — sur un gros site, cela faisait
	 *     dépasser l'idle timeout du manager (faux échec). On cible donc la
	 *     fragmentation récupérable, cohérent avec db_health (SnapshotController).
	 *   - Suppression des transients expirés (options _transient_timeout_*
	 *     dans le passé + leurs _transient_* associés)
	 *
	 * @return array<string, mixed>
	 */
	private static function optimize_database(): array {
		global $wpdb;

		// SHOW TABLE STATUS donne le nom ET l'overhead (Data_free) par table, en une
		// requête — même source que db_health (SUM Data_free) pour rester cohérent
		// avec le « N Mo à récupérer » affiché côté manager.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- SHOW TABLE STATUS de maintenance (lecture seule), prefixe sur.
		$status = (array) $wpdb->get_results( "SHOW TABLE STATUS LIKE '{$wpdb->prefix}%'", ARRAY_A );

		$overhead_before = 0;
		$tables_to_optimize = [];
		foreach ( $status as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['Name'] ) ) {
				continue;
			}
			$data_free        = isset( $row['Data_free'] ) ? (int) $row['Data_free'] : 0;
			$overhead_before += $data_free;
			if ( $data_free > 0 ) {
				$tables_to_optimize[] = (string) $row['Name'];
			}
		}

		$optimized = 0;
		foreach ( $tables_to_optimize as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- OPTIMIZE TABLE de maintenance, nom de table echappe via esc_sql.
			$result = $wpdb->query( 'OPTIMIZE TABLE `' . esc_sql( $table ) . '`' );
			if ( false !== $result ) {
				++$optimized;
			}
			// Signe de vie d'une exécution en arrière-plan (CommandRuns\RunHeartbeat) ; sans écouteur, sans effet.
			do_action( 'g2rd_connector_command_progress', 'optimize_table' );
		}

		// Purge des transients expirés (factorisée — cf purge_expired_transients()).
		$transients_deleted = self::purge_expired_transients();

		// Overhead résiduel après optimisation (re-lecture du statut).
		$overhead_after = 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- SHOW TABLE STATUS de maintenance (lecture seule), prefixe sur.
		$status_after = (array) $wpdb->get_results( "SHOW TABLE STATUS LIKE '{$wpdb->prefix}%'", ARRAY_A );
		foreach ( $status_after as $row ) {
			if ( is_array( $row ) && isset( $row['Data_free'] ) ) {
				$overhead_after += (int) $row['Data_free'];
			}
		}

		return [
			'tables_optimized'   => $optimized,
			'tables_total'       => count( $status ),
			'overhead_before_mb' => round( $overhead_before / 1048576, 2 ),
			'overhead_after_mb'  => round( $overhead_after / 1048576, 2 ),
			'transients_deleted' => $transients_deleted,
		];
	}

	/**
	 * Vide la corbeille : suppression définitive des posts en post_status='trash'.
	 *
	 * force_delete=true sur wp_delete_post() pour bypasser la corbeille (les posts
	 * y sont déjà) et supprimer en dur, avec nettoyage des relations (meta,
	 * commentaires, révisions) géré par le cœur.
	 *
	 * @return array<string, mixed>
	 */
	private static function empty_trashed_posts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL -- lecture des posts en corbeille pour une commande de maintenance, sans cache pertinent.
		$trashed_ids = $wpdb->get_col(
			"SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash'"
		);

		$deleted = 0;
		foreach ( (array) $trashed_ids as $post_id ) {
			if ( wp_delete_post( (int) $post_id, true ) ) {
				++$deleted;
			}
		}

		return [
			'deleted_count' => $deleted,
			'total_trashed' => count( (array) $trashed_ids ),
		];
	}

	/**
	 * Supprime les transients expirés (sans OPTIMIZE, contrairement à
	 * optimize_database() qui l'englobe).
	 *
	 * @return array<string, mixed>
	 */
	private static function delete_expired_transients(): array {
		return [
			'deleted_count' => self::purge_expired_transients(),
		];
	}

	/**
	 * Supprime les transients expirés : options _transient_timeout_* dont la date
	 * est passée, + leur _transient_* associé. Factorisée pour être réutilisée par
	 * optimize_database() et la commande delete_expired_transients.
	 *
	 * @return int Nombre de transients supprimés.
	 */
	private static function purge_expired_transients(): int {
		global $wpdb;

		$now = time();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- nettoyage des transients expires (requete preparee), sans cache pertinent.
		$expired_timeouts = (array) $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options}
				 WHERE option_name LIKE %s ESCAPE '!' AND option_value < %d",
				SqlLike::escape( '_transient_timeout_' ) . '%',
				$now
			)
		);

		$deleted = 0;
		foreach ( $expired_timeouts as $timeout_option ) {
			$transient_key = preg_replace( '/^_transient_timeout_/', '', (string) $timeout_option );
			if ( '' === $transient_key ) {
				continue;
			}
			if ( delete_transient( $transient_key ) ) {
				++$deleted;
			}
			// Suppression défensive du timeout au cas où delete_transient
			// n'a pas trouvé la value associée (orphelin).
			delete_option( '_transient_timeout_' . $transient_key );
		}

		return $deleted;
	}
}
