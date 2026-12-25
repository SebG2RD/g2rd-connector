<?php
/**
 * GET /wp-json/g2rd/v1/snapshot — inventaire complet du site WP.
 *
 * Consommé par le SyncService du manager. Remplace le mock côté Symfony.
 * Renvoie : WP core (version + update?), liste plugins (installed/latest/active),
 * liste thèmes, version PHP, info serveur.
 *
 * Léger depuis la 1.14 (serveur mutualisé partagé par tout le parc) : invalidation
 * ciblée des caches relus au lieu de wp_cache_flush(), appels à wordpress.org
 * seulement pour un transient de mise à jour absent, ou sans réponse de wordpress.org
 * depuis plus de 3 h, ou ne couvrant pas ce qui est installé, santé
 * de la base calculée au plus une fois par jour, OPcache invalidé pour le seul
 * connecteur, et seulement si ses fichiers ont changé sur un serveur qui ne les revoit pas, ou si la
 * version du disque diffère de celle du code chargé. Les données renvoyées restent celles que WordPress tient pour vraies.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Rest;

use G2RD\Connector\Backup\BackupSwitch;
use G2RD\Connector\Backup\Restore\RestoreSwitch;
use G2RD\Connector\Backup\Snapshot\BackupBlock;
use G2RD\Connector\Backup\Snapshot\RestoreBlock;
use G2RD\Connector\CommandRuns\Capability;
use G2RD\Connector\Cron\UpdatesDiscoveryJob;
use G2RD\Connector\DirectLogin\SnapshotFields;
use G2RD\Connector\Environment\SnapshotBlock;
use G2RD\Connector\Install\InstallFromUrlCommand;
use G2RD\Connector\PhpErrors\LoggingProbe;
use G2RD\Connector\PhpErrors\SnapshotBlock as PhpErrorsBlock;
use G2RD\Connector\ReleaseNotes\ReleaseNotesCommand;
use G2RD\Connector\Rollback\Core\CoreRollbackCommand;
use G2RD\Connector\Rollback\PendingOutcomes;
use G2RD\Connector\Rollback\RestorePointInventory;
use G2RD\Connector\Rollback\Services;
use G2RD\Connector\Rollback\UpdateTransactionSnapshot;
use G2RD\Connector\Settings;
use G2RD\Connector\Updates\PremiumUpdatesBridge;
use G2RD\Connector\Updates\UpdateSource;
use WP_REST_Response;
use WP_REST_Server;

final class SnapshotController {

	/**
	 * Empreintes des fichiers du connecteur à la dernière invalidation d'OPcache, une par
	 * serveur PHP (`identité => empreinte`, la plus ancienne en tête). Option de RÉSEAU
	 * (get_site_option) : les fichiers et l'OPcache sont communs à tous les blogs d'un
	 * multisite, une invalidation par blog serait inutile ; sur un site simple, c'est une
	 * option non autochargée (lue seulement sur un serveur à `opcache.validate_timestamps=0`,
	 * jamais à chaque page). Retirée à la désinstallation.
	 */
	public const OPCACHE_OPTION = 'g2rd_connector_opcache_files';

	/** Nombre maximal de serveurs dont l'empreinte est gardée ; au-delà, la plus ancienne part. */
	public const OPCACHE_MAX_SERVERS = 8;

	public function register(): void {
		register_rest_route(
			G2RD_CONNECTOR_REST_NS,
			'/snapshot',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'handle' ],
				'permission_callback' => [ Auth::class, 'require_site_token' ],
			]
		);
	}

	public function handle(): WP_REST_Response {
		// Jamais d'inventaire figé par un cache (CDN de l'hébergeur compris) : la plateforme y lit
		// les versions et la mise à jour protégée ouverte pour trancher un constat. En plus du
		// filtre anti-cache de l'espace g2rd/v1 (Plugin::prevent_rest_cache()).
		nocache_headers();

		Settings::update( [ 'last_heartbeat_at' => gmdate( 'c' ) ] );

		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/translation-install.php';

		$now = time();

		// OPcache : jamais d'invalidation si le serveur revoit lui-même les fichiers modifiés ;
		// sinon seulement si les fichiers du connecteur ont changé (cf. sync_opcache()).
		// Une optimisation ne doit jamais casser l'inventaire : l'erreur n'interrompt rien (la
		// synchronisation suivante réessaie) ; l'action la signale à qui veut la journaliser.
		try {
			self::sync_opcache();
		} catch ( \Throwable $e ) {
			do_action( 'g2rd_connector_opcache_sync_failed', $e );
		}

		// Ce que l'inventaire relit, et seulement cela (plus de wp_cache_flush()).
		self::forget_stale_caches();

		// Transients de mise à jour : rafraîchis seulement s'ils sont périmés.
		self::refresh_update_checks( $now );

		// Les updaters tiers ne s'enregistrent pas ici : seul le contexte WP-Cron
		// sait les faire parler. Si sa dernière capture est périmée (plus de 13 h :
		// la découverte biquotidienne est en retard), on le réveille — WP-Cron ne
		// partant que sur une requête HTTP, un site client sans trafic resterait
		// muet. Non bloquant : la réponse ci-dessous n'attend pas.
		$discovery_stale = UpdatesDiscoveryJob::request_if_stale();

		$data = [
			'site'              => $this->site_info(),
			'wp_core'           => $this->wp_core(),
			'plugins'           => $this->plugins(),
			'themes'            => $this->themes(),
			'translations'      => $this->translations(),
			'server'            => $this->server_info(),
			// Calculé au plus une fois par jour ; `collected_at` dit de quand.
			'db_health'         => DbHealth::get( $now ),
			'updates_discovery' => $this->updates_discovery( $discovery_stale ),
			// Rollback des plugins : ce que le site sait faire, les points qu'il
			// détient, et ce qui s'est passé hors d'une réponse à la plateforme.
			'capabilities'      => $this->capabilities(),
			// Preuve d'adresse (1.19) : réponses à signer dont les en-têtes étaient déjà partis.
			'response_proof'    => SnapshotResponseProof::block(),
			'restore_points'    => RestorePointInventory::describe(),
			'pending_outcomes'  => PendingOutcomes::all(),
			// Sauvegardes chiffrées (phase 4) : interrupteur, clés publiques, état, dernière issue ;
			// jamais de clé secrète. Placé juste avant `environment`, que suivent les blocs de la 1.16.
			'backup'            => BackupBlock::build( $now ),
			// Restauration (plan M4) : bloc de premier niveau, jamais dans `backup` (lu strictement).
			'restore'           => RestoreBlock::build(),
			// Ce que le serveur du site permet (extensions natives, limites, disque) et les volumes
			// mesurés au plus une fois par jour en tâche de fond : jamais calculés ici.
			'environment'       => SnapshotBlock::build( $now ),
		];

		// Erreurs PHP relevées sur ce site (1.16) : lues dans le tampon, jamais calculées ici ;
		// bloc absent si la lecture du tampon lève (valeur abîmée : lue comme vide). Puis les
		// réglages de journalisation de PHP et de WordPress, sans aucun chemin.
		$logging    = new LoggingProbe();
		$php_errors = PhpErrorsBlock::build( $now, $logging );
		if ( null !== $php_errors ) {
			$data['php_errors'] = $php_errors;
		}
		$data['php_logging'] = $logging->describe();

		// Mise à jour protégée ouverte sur ce site (1.19.0, cf. Rollback\UpdateTransactionSnapshot),
		// ou null. Dernière clé : la plateforme s'en sert pour ne pas trancher trop tôt un constat.
		$data['update_txn'] = UpdateTransactionSnapshot::describe( $now );

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Invalide l'OPcache des fichiers du connecteur, seulement quand c'est utile.
	 *
	 * Avec `opcache.validate_timestamps` actif (le cas des serveurs mutualisés usuels),
	 * OPcache revoit lui-même les fichiers modifiés, au rythme de `revalidate_freq` : aucune
	 * invalidation. Invalider à chaque inventaire n'apportait rien et laissait à chaque fois
	 * de la mémoire « gaspillée » (rendue seulement au redémarrage d'OPcache, qui recompile le
	 * code de tous les sites du serveur) et une recompilation à la requête suivante.
	 *
	 * Avec `validate_timestamps=0`, OPcache ne revoit jamais rien : un connecteur mis à jour
	 * hors de WordPress (WP-CLI, panneau de l'hébergeur, FTP) continuerait d'annoncer
	 * l'ancienne version. On compare alors l'empreinte des fichiers (chemin relatif, mtime,
	 * taille) à celle gardée à la dernière invalidation : inchangée, rien ; changée (ou si la
	 * version du disque diffère de celle du code chargé), tous les
	 * fichiers sont invalidés ensemble (n'en invalider qu'un mêlerait du code neuf et ancien),
	 * puis la nouvelle empreinte est gardée (une seule écriture, seulement en cas de
	 * changement), mais seulement si TOUTES les invalidations ont réussi. Si OPcache en refuse
	 * une (API restreinte, OPcache inactif), rien n'est gardé : le prochain inventaire réessaie.
	 *
	 * Les paramètres sont injectables pour les tests ; par défaut, la configuration réelle.
	 *
	 * @param bool|null                     $validate_timestamps Valeur de `opcache.validate_timestamps`.
	 * @param (\Closure(string): bool)|null $invalidate          Invalidation d'un fichier ; opcache_invalidate() sinon.
	 * @param list<string>|null             $files               Fichiers du connecteur ; opcache_files() sinon.
	 * @param bool|null                     $api_allowed         L'API d'OPcache est-elle permise à ce script ; opcache_api_allowed() sinon.
	 * @param string|null                   $server              Identité du serveur PHP ; opcache_server_id() sinon.
	 * @param string|null                   $disk_version        Version dans l'en-tête du fichier principal sur le disque ; opcache_disk_version() sinon.
	 */
	public static function sync_opcache( ?bool $validate_timestamps = null, ?\Closure $invalidate = null, ?array $files = null, ?bool $api_allowed = null, ?string $server = null, ?string $disk_version = null ): void {
		if ( null === $invalidate ) {
			if ( ! function_exists( 'opcache_invalidate' ) ) {
				return;
			}
			$invalidate = static fn ( string $file ): bool => (bool) opcache_invalidate( $file, true );
		}

		$validate_timestamps ??= filter_var( ini_get( 'opcache.validate_timestamps' ), FILTER_VALIDATE_BOOLEAN );
		if ( $validate_timestamps ) {
			return;
		}

		// `opcache.restrict_api` : hors du chemin permis, opcache_invalidate() émet un
		// avertissement et n'invalide rien. On ne l'appelle pas, et aucune empreinte n'est gardée.
		$api_allowed ??= self::opcache_api_allowed();
		if ( ! $api_allowed ) {
			return;
		}

		// L'OPcache est propre à chaque serveur PHP, la base peut être commune à plusieurs :
		// une empreinte par serveur, sinon le premier enregistrerait la sienne et les autres
		// ne verraient plus jamais de changement.
		$server ??= self::opcache_server_id();
		$stored   = get_site_option( self::OPCACHE_OPTION, [] );
		$stored   = is_array( $stored ) ? $stored : []; // Valeur absente, abîmée ou d'un ancien format : lue comme vide.

		$files       = $files ?? self::opcache_files();
		$fingerprint = self::opcache_fingerprint( $files );

		// Filet : l'empreinte peut dire « déjà invalidé » alors que l'OPcache sert un autre code
		// (fichiers ET base restaurés avec leurs dates : l'empreinte d'avant revient). La version
		// du code en mémoire (la constante) doit être celle du disque ; sinon on invalide, quoi
		// que dise l'empreinte. Disque illisible : rien n'est forcé.
		$disk_version ??= self::opcache_disk_version();
		$stale_code     = '' !== $disk_version && defined( 'G2RD_CONNECTOR_VERSION' ) && G2RD_CONNECTOR_VERSION !== $disk_version;

		if ( ! $stale_code && ( $stored[ $server ] ?? null ) === $fingerprint ) {
			return;
		}

		// Tous les fichiers sont tentés (même après un échec), mais l'empreinte n'est gardée
		// que si TOUTES les invalidations ont réussi : sinon le prochain inventaire réessaie.
		$all_invalidated = true;
		foreach ( $files as $file ) {
			$all_invalidated = $invalidate( $file ) && $all_invalidated;
		}
		if ( $all_invalidated ) {
			// Ce serveur repasse en dernier (le plus récent) ; au-delà de la borne, le plus ancien part.
			unset( $stored[ $server ] );
			$stored[ $server ] = $fingerprint;
			$stored            = array_slice( $stored, -self::OPCACHE_MAX_SERVERS, null, true );
			update_site_option( self::OPCACHE_OPTION, $stored );
		}
	}

	/**
	 * Identité stable et non sensible du serveur PHP qui détient l'OPcache : un hachage court
	 * du nom de la machine, du SAPI et de la version de PHP (FPM et CLI, lsphp 8.1 et 8.2 sur
	 * une même machine n'ont pas le même OPcache). Le nom lui-même n'est jamais gardé. Préfixée d'une lettre : une clé toute en chiffres deviendrait un entier.
	 *
	 * @param string|null $host Nom de la machine ; opcache_host() sinon.
	 * @param string|null $sapi SAPI ; PHP_SAPI sinon.
	 * @param string|null $php_version Version de PHP ; PHP_VERSION sinon.
	 */
	public static function opcache_server_id( ?string $host = null, ?string $sapi = null, ?string $php_version = null ): string {
		return 's' . substr( sha1( ( $host ?? self::opcache_host() ) . '|' . ( $sapi ?? PHP_SAPI ) . '|' . ( $php_version ?? PHP_VERSION ) ), 0, 12 );
	}

	/**
	 * Version du connecteur inscrite dans l'en-tête de son fichier principal, sur le disque
	 * (chaîne vide si illisible). get_file_data() (wp-includes/functions.php) est toujours
	 * chargée, y compris en REST ; à défaut, lecture équivalente bornée aux 8 premiers Ko.
	 *
	 * @param string|null $file Fichier principal ; G2RD_CONNECTOR_FILE sinon.
	 */
	public static function opcache_disk_version( ?string $file = null ): string {
		$file ??= defined( 'G2RD_CONNECTOR_FILE' ) ? (string) G2RD_CONNECTOR_FILE : '';
		if ( '' === $file || ! is_file( $file ) ) {
			return '';
		}

		if ( function_exists( 'get_file_data' ) ) {
			return trim( (string) ( get_file_data( $file, [ 'Version' => 'Version' ] )['Version'] ?? '' ) );
		}

		$head = file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fichier local du plugin.
		return is_string( $head ) && 1 === preg_match( '/^[ \t\/*#@]*Version:(.*)$/mi', $head, $m ) ? trim( $m[1] ) : '';
	}

	/**
	 * Nom de la machine, sans jamais supposer que php_uname() existe : elle est souvent dans
	 * `disable_functions` sur un hébergement mutualisé (l'appeler serait une erreur fatale, donc
	 * un 500 à chaque inventaire). Repli sur gethostname(), puis chaîne vide : l'identité reste
	 * valable, moins précise.
	 *
	 * @param bool|null $has_uname       php_uname() est-elle disponible ; testé sinon.
	 * @param bool|null $has_gethostname gethostname() est-elle disponible ; testé sinon.
	 */
	public static function opcache_host( ?bool $has_uname = null, ?bool $has_gethostname = null ): string {
		if ( $has_uname ?? function_exists( 'php_uname' ) ) {
			return php_uname( 'n' );
		}
		if ( $has_gethostname ?? function_exists( 'gethostname' ) ) {
			return (string) gethostname();
		}
		return '';
	}

	/**
	 * Le script en cours a-t-il le droit d'appeler l'API d'OPcache ?
	 *
	 * Avec `opcache.restrict_api` (un chemin), PHP n'accepte opcache_invalidate() que depuis
	 * un script dont le chemin commence par cette valeur (comparaison d'octets, sur le script
	 * principal de la requête, SCRIPT_FILENAME) ; sinon il émet un avertissement. Directive vide : permis.
	 * Script inconnu alors qu'une restriction existe : refusé, comme PHP.
	 *
	 * @param string|null $restrict_api Valeur de la directive ; lue dans la configuration sinon.
	 * @param string|null $script       Script principal de la requête ; lu dans $_SERVER sinon.
	 */
	public static function opcache_api_allowed( ?string $restrict_api = null, ?string $script = null ): bool {
		$restrict_api ??= (string) ini_get( 'opcache.restrict_api' );
		if ( '' === $restrict_api ) {
			return true;
		}

		if ( null === $script ) {
			// WordPress ajoute des barres obliques à $_SERVER (wp_magic_quotes) : un chemin avec « \ » ou
			// « ' » ne correspondrait plus à la directive. Valeur comparée à une configuration, jamais affichée.
			// PATH_TRANSLATED n'est qu'un repli : sous FPM et CGI, c'est la traduction de PATH_INFO, pas le script.
			// En CLI, PHP compare le chemin réel, qui peut diverger : sans effet ici, l'inventaire passe par HTTP.
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- comparaison seule.
			$script = (string) wp_unslash( $_SERVER['SCRIPT_FILENAME'] ?? $_SERVER['PATH_TRANSLATED'] ?? '' );
		}

		return '' !== $script && str_starts_with( $script, $restrict_api );
	}

	/**
	 * Empreinte des fichiers : chemin relatif au dossier du connecteur, date de modification
	 * et taille de chacun, triés par chemin (l'ordre du disque n'est pas stable).
	 *
	 * @param list<string> $files
	 */
	private static function opcache_fingerprint( array $files ): string {
		clearstatcache( true );

		$root  = defined( 'G2RD_CONNECTOR_DIR' ) ? str_replace( '\\', '/', (string) G2RD_CONNECTOR_DIR ) : '';
		$lines = [];
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', $file );
			if ( '' !== $root && str_starts_with( $path, $root ) ) {
				$path = substr( $path, strlen( $root ) );
			}
			$mtime   = @filemtime( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fichier disparu : empreinte à 0, pas d'avertissement.
			$size    = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- idem.
			$lines[] = $path . '|' . (int) $mtime . '|' . (int) $size;
		}
		sort( $lines, SORT_STRING );

		return sha1( implode( "\n", $lines ) );
	}

	/**
	 * Fichiers du connecteur dont l'OPcache est invalidé quand ils ont changé (cf.
	 * sync_opcache()) : ceux du connecteur, et eux seuls.
	 *
	 * Les versions des extensions et des thèmes n'en dépendent pas : elles sont lues
	 * par get_file_data() (file_get_contents() des 8 premiers Ko, wp-includes/functions.php),
	 * que l'OPcache ne sert jamais — il ne met en cache que le code compilé des
	 * fichiers inclus. Un `style.css` n'est d'ailleurs jamais compilé. Invalider les
	 * fichiers principaux de toutes les extensions et le functions.php de tous les
	 * thèmes (comme jusqu'à la 1.13) n'apportait rien à l'exactitude, et forçait leur
	 * recompilation à la requête suivante. Une mise à jour faite par WordPress invalide
	 * d'ailleurs elle-même chaque fichier copié (copy_dir() et move_dir(),
	 * wp-admin/includes/file.php).
	 *
	 * Reste le connecteur : sa version (`connector_version`) est une constante du
	 * fichier principal, donc du code compilé. Mis à jour hors de WordPress (WP-CLI,
	 * panneau de l'hébergeur, FTP) sur un serveur à `opcache.validate_timestamps=0`, il
	 * continuerait d'annoncer l'ancienne version. Tous ses fichiers ensemble : n'en
	 * invalider qu'un mêlerait du code neuf et ancien.
	 *
	 * Publique pour les tests.
	 *
	 * @return list<string>
	 */
	public static function opcache_files(): array {
		$files = [];
		if ( defined( 'G2RD_CONNECTOR_FILE' ) ) {
			$files[] = (string) G2RD_CONNECTOR_FILE;
		}
		if ( defined( 'G2RD_CONNECTOR_DIR' ) && is_dir( G2RD_CONNECTOR_DIR . 'includes' ) ) {
			$sources = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( G2RD_CONNECTOR_DIR . 'includes', \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $sources as $entry ) {
				if ( $entry instanceof \SplFileInfo && 'php' === $entry->getExtension() ) {
					$files[] = $entry->getPathname();
				}
			}
		}
		return $files;
	}

	/**
	 * Invalidation CIBLÉE de ce que l'inventaire relit, à la place de wp_cache_flush(),
	 * qui vidait TOUT le cache objet du site (chaque page suivante reconstruisait tout,
	 * sur un serveur partagé). Clés lues dans le cœur (WordPress 6.9.4) :
	 *
	 *  - `plugins` / `plugins` : cache de get_plugins() (wp_cache_get( 'plugins',
	 *    'plugins' ), wp-admin/includes/plugin.php), le seul que vide
	 *    wp_clean_plugins_cache( false ). Appelé directement : le cœur ne charge pas ce
	 *    fichier à ce stade d'une requête REST, et wp_clean_plugins_cache(), protégée
	 *    par function_exists(), n'était appelée que si une autre extension l'avait déjà
	 *    chargé. Groupe non persistant pour WordPress (wp_start_object_cache(),
	 *    wp-includes/load.php), mais pas pour tous les caches objet externes.
	 *  - cache des thèmes : wp_clean_themes_cache( false ) (wp-includes/theme.php,
	 *    toujours chargé) relance search_theme_directories( true ) et vide le cache de
	 *    chaque WP_Theme (groupe `themes`). `false` IMPÉRATIF : sans argument, elle
	 *    détruit `update_themes`, avant que le pont ait pu en mémoriser les entrées
	 *    tierces (et le jugerait absent, donc à rafraîchir).
	 *  - `alloptions` / `options` : options autochargées, dont `active_plugins`
	 *    (is_active des extensions) et `stylesheet` (thème actif, get_stylesheet()).
	 *    get_option() les lit dans ce tableau (wp_load_alloptions(), wp-includes/option.php),
	 *    rechargé en une requête à la lecture suivante. Seule entrée persistante du lot :
	 *    c'est elle qui peut diverger de la base (écritures concurrentes).
	 *
	 * Rien d'autre n'est relu depuis un cache : les versions installées viennent du
	 * disque (PremiumUpdatesBridge::installed_*_version()), les options du connecteur
	 * sont écrites par lui-même (update_option() tient le cache à jour), et les
	 * transients de mise à jour font référence là où ils sont rangés (base, ou cache
	 * objet persistant, groupe `site-transient`) : refresh_update_checks() les
	 * renouvelle s'ils sont périmés.
	 */
	private static function forget_stale_caches(): void {
		wp_cache_delete( 'plugins', 'plugins' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( function_exists( 'wp_clean_themes_cache' ) ) {
			wp_clean_themes_cache( false );
		}
	}

	/**
	 * Transients de mise à jour : rafraîchis seulement s'ils ne sont pas frais — absents,
	 * vérifiés ou répondus par wordpress.org il y a plus de 3 h
	 * (PremiumUpdatesBridge::UPDATE_CHECK_MAX_AGE), ou ne couvrant pas ce qui est
	 * installé. Sinon leurs données sont vraies et suffisent : ni appel à wordpress.org,
	 * ni destruction.
	 *
	 * Le rafraîchissement forcé reste celui que la plateforme demande déjà : la commande
	 * check_updates (« Vérifier les MAJ »), toujours forcée, suivie d'une
	 * synchronisation qui lit alors des transients frais. Pas de paramètre de plus pour
	 * l'inventaire.
	 */
	private static function refresh_update_checks( int $now ): void {
		$core = get_site_transient( 'update_core' );
		if ( function_exists( 'wp_version_check' ) && ! self::core_check_is_current( $core, $now ) ) {
			// Le cœur vient toujours de wordpress.org. Pas de destruction préalable :
			// forcée, la vérification passe outre la fenêtre d'une minute de
			// wp_version_check(), et un échec réseau laisse la dernière réponse connue au
			// lieu d'un transient vide (« aucune mise à jour », faux).
			wp_version_check( [], true );
		}
		// Extensions et thèmes : chacun rafraîchi s'il est périmé, puis rejeu des
		// entrées des updaters tiers absents de ce contexte (cf. PremiumUpdatesBridge).
		PremiumUpdatesBridge::refresh_stale_update_transients( $now );
	}

	/**
	 * Vérification du cœur fraîche, faite pour la version installée et porteuse d'une
	 * réponse de wordpress.org (wp-includes/update.php) :
	 *  - vérifiée (`last_checked`) ET répondue par wordpress.org il y a moins de 3 h
	 *    (PremiumUpdatesBridge::answered_recently(), cf. Updates\WporgAnswers) :
	 *    wp_version_check() écrit `last_checked = time()` dans le transient existant
	 *    AVANT l'appel réseau, et s'arrête sur un échec en gardant les anciennes offres ;
	 *  - après une mise à jour du cœur, wp_version_check() tient lui-même le transient
	 *    pour invalide (`version_checked` différent de la version courante) ;
	 *  - wordpress.org rend toujours au moins une offre (« latest » quand le site est à
	 *    jour) : une liste vide est une vérification restée sans réponse.
	 *
	 * @param mixed $core Transient `update_core`.
	 */
	private static function core_check_is_current( $core, int $now ): bool {
		if ( ! PremiumUpdatesBridge::checked_recently( $core, $now ) || ! is_object( $core )
			|| ! PremiumUpdatesBridge::answered_recently( 'core', $now ) ) {
			return false;
		}
		/** @var \stdClass $core */
		return isset( $core->version_checked, $core->updates )
			&& (string) get_bloginfo( 'version' ) === (string) $core->version_checked
			&& is_array( $core->updates )
			&& [] !== $core->updates;
	}

	/**
	 * Capacités du connecteur, pour que la plateforme n'ait pas à comparer des
	 * numéros de version. `restore_points` n'est annoncée que si le module peut
	 * réellement fonctionner ici (système de fichiers direct + bibliothèque zip).
	 * `direct_login` (1.13) : le site accepte les tickets de connexion directe ; la
	 * case du réglage est remontée à part (`site.direct_login_enabled`), pour que le
	 * manager distingue « connecteur trop ancien » de « désactivée sur ce site ».
	 * `async_commands` (1.15) : les commandes longues peuvent être exécutées en
	 * arrière-plan (routes `command-runs` enregistrées, fonction de fin de réponse
	 * présente, pas de constante d'arrêt, cf. CommandRuns\Capability) ; sinon, la
	 * plateforme garde le mode actuel (`/command`) pour ce site.
	 * `php_errors` (1.16) : le site sait relever ses erreurs PHP (bloc `php_errors`), même
	 * collecte coupée ; le manager lit la capacité, jamais un numéro de version.
	 * `core_rollback` (1.18.0) : `update_core` accepte `snapshot: true` (mise à jour protégée du
	 * cœur) et la commande `rollback_core` existe ; même condition que `restore_points`.
	 * `release_notes` (1.18.0) : le site sait lire les notes de version d'une mise à jour (commande
	 * signée get_release_notes, par `/command`) ; annoncée toujours : « Commandes à distance »
	 * coupé se voit à la route absente (404 `rest_no_route`).
	 * `encrypted_backup` (phase 4 des sauvegardes) : annoncée seulement case des sauvegardes cochée,
	 * sans constante d'arrêt, commandes à distance permises et AES-256-GCM disponible
	 * (cf. Backup\BackupSwitch) ; case décochée, la liste reste celle d'avant.
	 *
	 * Publique pour les tests.
	 *
	 * @param (\Closure(string): bool)|null $has_finisher Détection d'une fonction de fin
	 *        de réponse par son nom (tests) ; function_exists() par défaut.
	 * @return list<string>
	 */
	public function capabilities( ?\Closure $has_finisher = null ): array {
		$capabilities = [ 'signed_commands', SnapshotFields::CAPABILITY, PhpErrorsBlock::CAPABILITY, ReleaseNotesCommand::CAPABILITY ];
		if ( Services::supported() ) {
			$capabilities[] = 'restore_points';
			// 1.18.0 : mise à jour protégée et retour arrière de WordPress (même condition).
			$capabilities[] = CoreRollbackCommand::CAPABILITY;
		}
		if ( Capability::available( $has_finisher ) ) {
			$capabilities[] = Capability::NAME;
		}
		if ( BackupSwitch::capability_available() ) {
			$capabilities[] = BackupSwitch::CAPABILITY;
		}
		if ( RestoreSwitch::capability_available() ) {
			$capabilities[] = RestoreSwitch::CAPABILITY;
		}
		if ( InstallFromUrlCommand::available() ) {
			$capabilities[] = InstallFromUrlCommand::CAPABILITY;
		}
		// 1.19 : réponse de /snapshot signée sur demande (preuve d'adresse), toujours.
		$capabilities[] = SnapshotResponseProof::CAPABILITY;
		// 1.19.0 : l'inventaire décrit la mise à jour protégée ouverte (`update_txn`, null sans
		// transaction). Toujours annoncée, en dernier : un site sans copies de sécurité n'en a jamais.
		$capabilities[] = UpdateTransactionSnapshot::CAPABILITY;
		return $capabilities;
	}

	/**
	 * Fraîcheur de la découverte des MAJ tierces.
	 *
	 * Sans ce bloc, un site dont le cron est coupé continuerait d'annoncer « tout
	 * est à jour » : le manager doit pouvoir distinguer « rien à mettre à jour »
	 * de « je n'ai pas pu regarder ».
	 *
	 * @param bool $stale Résultat déjà calculé, pour ne pas relire le cache.
	 * @return array{captured_at: string|null, stale: bool, cron_disabled: bool, next_run: string|null}
	 */
	private function updates_discovery( bool $stale ): array {
		$last = PremiumUpdatesBridge::last_capture();

		return [
			'captured_at'   => null !== $last ? $last['captured_at'] : null,
			'stale'         => $stale,
			'cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'next_run'      => UpdatesDiscoveryJob::next_run(),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function site_info(): array {
		return array_merge(
			[
				'name'              => (string) get_bloginfo( 'name' ),
				'url'               => (string) home_url( '/' ),
				'admin_email'       => (string) get_bloginfo( 'admin_email' ),
				'language'          => (string) get_bloginfo( 'language' ),
				'timezone'          => (string) wp_timezone_string(),
				'multisite'         => is_multisite(),
				// Vrai favicon WP (Site Icon réglé dans l'admin), '' si non défini.
				// Le manager l'affiche dans ses pages de gestion (repli sur l'icône).
				'site_icon_url'     => (string) get_site_icon_url( 192 ),
				'connector_version' => G2RD_CONNECTOR_VERSION,
			],
			// Connexion directe (1.13) : page de connexion effective, case du réglage,
			// administrateurs du site (cf. DirectLogin\SnapshotFields).
			SnapshotFields::site_fields()
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function wp_core(): array {
		require_once ABSPATH . 'wp-admin/includes/update.php';

		$current    = get_bloginfo( 'version' );
		$updates    = function_exists( 'get_core_updates' ) ? get_core_updates() : [];
		$latest     = $current;
		$has_update = false;

		if ( is_array( $updates ) && isset( $updates[0]->current ) ) {
			$candidate          = (string) $updates[0]->current;
			$transient_says_yes = isset( $updates[0]->response ) && 'upgrade' === $updates[0]->response;
			// Sanity check : on ne signale une MAJ que si elle est strictement
			// superieure a la version installee. Defend contre les transients
			// obsoletes apres une MAJ manuelle (cf docs/plugin-wordpress.md).
			if ( $transient_says_yes && version_compare( $candidate, $current, '>' ) ) {
				$latest     = $candidate;
				$has_update = true;
			} else {
				$latest = $current;
			}
		}

		return [
			'version_installed' => $current,
			'version_latest'    => $latest,
			'has_update'        => $has_update,
		];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function plugins(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';

		// Purge le cache realpath/stat de ce worker FPM AVANT toute lecture.
		// Quand un plugin est mis a jour, son dossier est remplace (nouvel
		// inode). Un worker lsphp longue-duree garde l'ancien inode en cache
		// realpath -> get_plugin_data()/fopen relit le vieux header `Version:`
		// (faux "MAJ dispo" qui survit au resync). clearstatcache( true )
		// vide AUSSI le cache realpath (la forme sans argument ne le fait pas).
		clearstatcache( true );

		$all              = get_plugins();
		$active           = (array) get_option( 'active_plugins', [] );
		$updates          = get_site_transient( 'update_plugins' );
		$updates_response = is_object( $updates ) && isset( $updates->response ) ? (array) $updates->response : [];

		$out = [];
		foreach ( $all as $file => $data ) {
			// Version installee lue FRAICHEMENT sur le fichier (cf fresh_plugin_version) :
			// get_plugins() ci-dessus peut renvoyer un header `Version:` perime servi par
			// un object cache persistant (LiteSpeed / Redis sur Hostinger) qui survit a
			// wp_cache_flush() / wp_clean_plugins_cache() dans le contexte REST. D'ou des
			// MAJ deja faites qui restent proposees (ex: manager 2.5.0 alors que wp-admin
			// affiche 2.6.0). get_plugin_data() relit le fichier directement (get_file_data,
			// sans cache d'objet) -> version reelle, comme wp-admin.
			$installed  = $this->fresh_plugin_version( $file, (string) ( $data['Version'] ?? '' ) );
			$latest     = $installed;
			$has_update = false;
			if ( isset( $updates_response[ $file ]->new_version ) ) {
				$candidate = (string) $updates_response[ $file ]->new_version;
				// Sanity check version_compare : protege contre les transients
				// update_plugins obsoletes apres une MAJ manuelle.
				if ( '' !== $installed && version_compare( $candidate, $installed, '>' ) ) {
					$latest     = $candidate;
					$has_update = true;
				}
			}
			$slug = isset( $updates_response[ $file ]->slug )
				? (string) $updates_response[ $file ]->slug
				: ( strpos( $file, '/' ) !== false ? dirname( $file ) : null );

			$out[] = [
				'file'              => $file,
				'slug'              => $slug,
				'name'              => (string) ( $data['Name'] ?? $file ),
				'version_installed' => $installed,
				'version_latest'    => $latest,
				'is_active'         => in_array( $file, $active, true ),
				'has_update'        => $has_update,
				'plugin_uri'        => (string) ( $data['PluginURI'] ?? '' ),
				'author'            => (string) ( $data['Author'] ?? '' ),
				// Provenance des mises à jour (1.18.0, cf. Updates\UpdateSource) : `wporg`, `vendor` ou null.
				'update_source'     => UpdateSource::of( $updates, (string) $file ),
			];
		}

		return $out;
	}

	/**
	 * Version installee d'un plugin lue FRAICHEMENT depuis son fichier (header
	 * `Version:`), sans passer par le cache d'objet 'plugins' de get_plugins().
	 *
	 * Sur les hebergeurs a object cache persistant, ce cache peut survivre a
	 * wp_cache_flush() / wp_clean_plugins_cache() entre deux requetes REST et
	 * renvoyer le header d'AVANT une MAJ -> le manager continue de proposer une
	 * MAJ deja faite. get_plugin_data() s'appuie sur get_file_data() (lecture
	 * directe du fichier, sans cache), exactement comme la page wp-admin Extensions.
	 *
	 * Fallback sur la valeur (potentiellement perimee) de get_plugins() si le
	 * fichier est introuvable / illisible.
	 */
	private function fresh_plugin_version( string $file, string $fallback ): string {
		// Implementation dans PremiumUpdatesBridge : la passerelle a besoin de la
		// meme lecture pour son garde version_compare, on evite d'en avoir deux copies.
		return PremiumUpdatesBridge::installed_plugin_version( $file, $fallback );
	}

	/**
	 * Pendant theme de fresh_plugin_version() : version lue directement depuis le
	 * `style.css` du theme (get_file_data, sans cache), pour contourner le cache
	 * d'objet de WP_Theme qui peut rester perime apres une MAJ de theme.
	 */
	private function fresh_theme_version( \WP_Theme $theme, string $fallback ): string {
		// Cf. fresh_plugin_version() : implementation unique dans PremiumUpdatesBridge.
		return PremiumUpdatesBridge::installed_theme_version( $theme->get_stylesheet(), $fallback );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function themes(): array {
		// Cf. plugins() : purge realpath/stat cache avant lecture des versions.
		clearstatcache( true );

		$all     = wp_get_themes();
		$current = wp_get_theme();
		$updates = get_site_transient( 'update_themes' );
		$resp    = is_object( $updates ) && isset( $updates->response ) ? (array) $updates->response : [];
		$wporg   = self::wporg_themes( $updates );

		$out = [];
		foreach ( $all as $stylesheet => $theme ) {
			// Version installee lue FRAICHEMENT depuis style.css (cf fresh_theme_version),
			// pour contourner le cache d'objet de WP_Theme, comme pour les plugins.
			$installed  = $this->fresh_theme_version( $theme, (string) $theme->get( 'Version' ) );
			$latest     = $installed;
			$has_update = false;
			if ( isset( $resp[ $stylesheet ]['new_version'] ) ) {
				$candidate = (string) $resp[ $stylesheet ]['new_version'];
				// Sanity check : on ne marque la MAJ comme dispo que si elle
				// est strictement plus recente que l'installee. Protege contre
				// les transients update_themes stale apres MAJ via updater custom.
				if ( '' !== $installed && version_compare( $candidate, $installed, '>' ) ) {
					$latest     = $candidate;
					$has_update = true;
				}
			}

			$row = [
				'stylesheet'        => (string) $stylesheet,
				'name'              => (string) $theme->get( 'Name' ),
				'version_installed' => $installed,
				'version_latest'    => $latest,
				'is_active'         => $stylesheet === $current->get_stylesheet(),
				'has_update'        => $has_update,
				'theme_uri'         => (string) $theme->get( 'ThemeURI' ),
				'author'            => (string) $theme->get( 'Author' ),
			];
			// Origine réelle (cf. wporg_themes()) ; omise sans réponse de wordpress.org.
			if ( null !== $wporg ) {
				$row['wporg'] = isset( $wporg[ (string) $stylesheet ] );
			}
			// Provenance des mises à jour (1.18.0, cf. Updates\UpdateSource) : `wporg`, `vendor` ou null,
			// présente même sans réponse de wordpress.org (elle dit alors ce que les entrées savent).
			// Elle peut contredire `wporg` (réponse d'éditeur dans `response`, homonyme de wordpress.org
			// dans `no_update`) : le manager préfère `update_source`.
			$row['update_source'] = UpdateSource::of( $updates, (string) $stylesheet );
			$out[]                = $row;
		}

		return $out;
	}

	/**
	 * Thèmes que wordpress.org connaît, d'après sa dernière réponse rangée dans le
	 * transient `update_themes`, sans aucun appel réseau. wp_update_themes()
	 * (wp-includes/update.php) y range, par feuille de style, les thèmes qu'il a sur
	 * son répertoire : dans `response` ceux qui ont une mise à jour, dans `no_update`
	 * les autres ; un thème qu'il ne connaît pas (thème enfant, premium, sur mesure)
	 * n'est dans aucun des deux.
	 *
	 * Un updater tiers peut ajouter sa propre entrée dans `response` (filtre
	 * `pre_set_site_transient_update_themes`, en-tête `Update URI`, rejeu de la
	 * capture) : seule une entrée dont la fiche et le paquet sont sur wordpress.org
	 * (ou un sous-domaine, downloads.wordpress.org) compte (cf. UpdateSource::is_wporg_entry(),
	 * règle commune avec `update_source` depuis la 1.18.0).
	 *
	 * @param mixed $updates Transient `update_themes`.
	 * @return array<string, true>|null Feuilles de style connues de wordpress.org ;
	 *                                  null si le transient n'a pas de réponse de
	 *                                  wordpress.org (`no_update` absent : réseau
	 *                                  coupé, jamais vérifié). Le champ est alors
	 *                                  omis, et la plateforme garde son ancien calcul.
	 */
	private static function wporg_themes( $updates ): ?array {
		if ( ! is_object( $updates ) ) {
			return null;
		}
		/** @var \stdClass $updates */
		if ( ! isset( $updates->no_update ) || ! is_array( $updates->no_update ) ) {
			return null;
		}

		$known    = [];
		$response = isset( $updates->response ) && is_array( $updates->response ) ? $updates->response : [];
		foreach ( [ $response, $updates->no_update ] as $entries ) {
			foreach ( $entries as $stylesheet => $entry ) {
				if ( UpdateSource::is_wporg_entry( $entry ) ) {
					$known[ (string) $stylesheet ] = true;
				}
			}
		}
		return $known;
	}

	/**
	 * Inventaire des traductions installées + MAJ disponibles.
	 *
	 * Lecture du transient `update_core` qui contient les translation updates
	 * détectés par wp_version_check([], true). Pour chaque entrée, on retourne
	 * le locale, le type (core/plugin/theme), l'identifiant (slug) et la version.
	 *
	 * @return array<string, mixed>
	 */
	private function translations(): array {
		$available_updates = function_exists( 'wp_get_translation_updates' ) ? wp_get_translation_updates() : [];

		$updates = [];
		foreach ( (array) $available_updates as $update ) {
			if ( ! is_object( $update ) ) {
				continue;
			}
			$updates[] = [
				'type'     => (string) ( $update->type ?? '' ),       // core | plugin | theme
				'slug'     => (string) ( $update->slug ?? '' ),       // ex: g2rd-theme, akismet, default (core)
				'language' => (string) ( $update->language ?? '' ),    // ex: fr_FR
				'version'  => (string) ( $update->version ?? '' ),     // version cible
				'updated'  => (string) ( $update->updated ?? '' ),     // ISO8601
			];
		}

		$installed_languages = function_exists( 'get_available_languages' ) ? get_available_languages() : [];

		return [
			'installed_languages' => array_values( (array) $installed_languages ),
			'site_language'       => (string) get_locale(),
			'updates_available'   => $updates,
			'updates_count'       => count( $updates ),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function server_info(): array {
		global $wp_version;

		// SERVER_SOFTWARE est une entree superglobale : deslash + assainissement.
		$server_software = isset( $_SERVER['SERVER_SOFTWARE'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['SERVER_SOFTWARE'] ) )
			: '';

		return [
			'php_version'     => PHP_VERSION,
			'wp_version'      => (string) $wp_version,
			'server_software' => $server_software,
			'mysql_version'   => $this->mysql_version(),
			'memory_limit'    => (string) ini_get( 'memory_limit' ),
			'max_execution'   => (int) ini_get( 'max_execution_time' ),
			'upload_max_size' => (string) ini_get( 'upload_max_filesize' ),
		];
	}

	private function mysql_version(): string {
		global $wpdb;
		if ( ! $wpdb ) {
			return '';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- lecture triviale de la version MySQL pour le snapshot, sans cache pertinent.
		$version = $wpdb->get_var( 'SELECT VERSION()' );
		return is_string( $version ) ? $version : '';
	}
}
