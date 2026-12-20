<?php
/**
 * Boot du plugin G2RD Connector.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector;

use G2RD\Connector\Admin\Page;
use G2RD\Connector\Backup\Gate\UpdateWatcher;
use G2RD\Connector\CommandRuns\AfterResponseRunner;
use G2RD\Connector\CommandRuns\RunStore;
use G2RD\Connector\Cron\HeartbeatJob;
use G2RD\Connector\Cron\Phase;
use G2RD\Connector\Cron\RestorePointPurgeJob;
use G2RD\Connector\Cron\UpdatesDiscoveryJob;
use G2RD\Connector\DirectLogin\Endpoint;
use G2RD\Connector\DirectLogin\UsedTickets;
use G2RD\Connector\Environment\SizeReport;
use G2RD\Connector\Events\Listener;
use G2RD\Connector\Outbound\ManagerIpv4Guard;
use G2RD\Connector\PhpErrors\Buffer;
use G2RD\Connector\PhpErrors\LogTail;
use G2RD\Connector\Rest\AdminController;
use G2RD\Connector\Rest\Auth;
use G2RD\Connector\Rest\CommandController;
use G2RD\Connector\Rest\CommandRunsController;
use G2RD\Connector\Rest\HealthController;
use G2RD\Connector\Rest\SnapshotController;
use G2RD\Connector\Rest\SnapshotResponseProof;
use G2RD\Connector\Rollback\AutoUpdateGuard;
use G2RD\Connector\Rollback\HealthEndpoint;
use G2RD\Connector\Updater\GitHubUpdater;
use G2RD\Connector\Updates\PremiumUpdatesBridge;
use G2RD\Connector\Updates\WporgAnswers;

final class Plugin {

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {}

	public function boot(): void {
		// Health endpoint (public) — toujours actif pour permettre le ping initial.
		add_action( 'rest_api_init', [ new HealthController(), 'register' ] );

		// Endpoints d'admin LOCALE (save / enroll / unenroll), gardés par capability
		// `manage_options` + nonce REST. Enregistrés AVANT le gate d'enrôlement :
		// l'app React doit pouvoir enrôler un site pas encore enrôlé. Aucune requête
		// sortante n'est émise sans clic explicite de l'admin.
		add_action( 'rest_api_init', [ new AdminController(), 'register' ] );

		// Empêche tout cache de page (LiteSpeed / LSCWP) de mettre en cache nos
		// réponses REST. Cf. prevent_rest_cache() : sinon le manager reçoit un
		// inventaire FIGÉ → « mises à jour fantômes » survivant aux resyncs.
		add_filter( 'rest_pre_dispatch', [ $this, 'prevent_rest_cache' ], 10, 3 );

		// GitHub Updater — toujours actif (avant le gate enrollment) pour que les
		// sites avec plugin installé reçoivent les MAJ via Plugins → Mises à jour.
		// C'est de la lecture sortante vers api.github.com uniquement, pas vers
		// le manager : conforme wp.org Guideline 7 (pas de phoning home avant opt-in
		// au service externe — GitHub étant un service public open source neutre).
		( new GitHubUpdater() )->register();

		// Admin (page d'options, tab dans Options G2RD ou menu top-level).
		if ( is_admin() ) {
			( new Page() )->register();
		}

		// Migration de sécurité : ré-chiffre un site_token encore stocké en clair
		// (installations antérieures au chiffrement au repos). No-op une fois fait.
		Settings::maybe_migrate_token();

		// Réglages autochargés (une requête SQL de moins par page vue) : migration
		// des installations existantes, une seule fois. No-op ensuite.
		Settings::maybe_autoload();

		// Forcer l'IPv4 vers le manager (opt-in). AVANT la barrière d'enrôlement :
		// l'enrôlement lui-même est un appel sortant vers le manager, et c'est
		// précisément lui qui échouait en IPv6 le 2026-09-25 (403 du CDN de
		// l'hébergeur). Ne touche qu'aux requêtes dont l'hôte est celui du manager.
		if ( Settings::get( 'force_ipv4_to_manager' ) ) {
			( new ManagerIpv4Guard() )->register();
		}

		// Erreurs PHP relevées (1.16) : groupes de plus de 7 jours purgés sur la tâche
		// biquotidienne. AVANT le gate d'enrôlement : après une déconnexion du manager, la tâche
		// reste planifiée mais rien de ce qui suit le gate ne passe, et le tampon resterait en base
		// au-delà des 7 jours annoncés par le readme. Ne fait rien sans tampon : aucune écriture
		// sur un site jamais enrôlé (cf. PhpErrors\Buffer::purge()).
		add_action( RestorePointPurgeJob::HOOK, [ Buffer::class, 'purge_now' ] );

		// Sauvegardes (phase 4) : second filet de la porte des mises à jour, pour toute mise à jour
		// (plateforme, administration, mises à jour automatiques). Sauvegardes éteintes : une lecture
		// d'état au début, une à la fin, rien d'autre. AVANT le gate d'enrôlement et hors du bloc des
		// commandes à distance : une copie laissée en cours par une déconnexion du manager ou par la
		// coupure des commandes est interrompue par une mise à jour faite dans l'administration, et
		// jamais reprise ensuite sur un mélange d'avant et d'après. Aucune écriture sur un site jamais
		// enrôlé (sauvegardes éteintes, aucun état : cf. Backup\Gate\UpdateWatcher).
		add_filter( 'upgrader_pre_download', [ UpdateWatcher::class, 'on_upgrade_start' ], 1, 1 );
		add_action( 'upgrader_process_complete', [ UpdateWatcher::class, 'on_upgrade_complete' ], 10, 2 );

		// ── Gate "site enrôlé" : RIEN n'est exposé / envoyé tant que l'utilisateur
		// n'a pas explicitement enrôlé le site via la page admin. Conforme
		// Plugin Directory Guideline 7 (no phoning home without explicit consent).
		if ( ! Settings::is_enrolled() ) {
			return;
		}

		// Capture des MAJ annoncées par des updaters tiers. Certains ne
		// s'enregistrent pas dans le contexte REST (mesuré : SEOPRESS_Updater est
		// actif en wp-admin et en WP-CLI, absent en REST) — leurs entrées sont
		// donc mémorisées depuis l'administration, puis rejouées par le snapshot
		// et par les commandes de mise à jour. Cf. PremiumUpdatesBridge.
		//
		// Enregistré APRÈS le gate d'enrôlement (aucune écriture avant opt-in
		// explicite, guideline 7) et sous is_admin() : c'est le seul contexte où
		// il y a quelque chose à capturer.
		if ( is_admin() ) {
			( new PremiumUpdatesBridge() )->register();
		}

		// Heure de la dernière réponse REÇUE de wordpress.org à chaque vérification des
		// mises à jour (cœur, extensions, thèmes), dans tous les contextes (WP-Cron,
		// administration, REST) : `last_checked` des transients est écrit avant l'appel,
		// même s'il échoue. L'inventaire ne tient un transient pour frais qu'avec une
		// réponse récente (cf. Updates\WporgAnswers). Après le gate d'enrôlement : aucune
		// écriture avant opt-in.
		WporgAnswers::register();

		// Découverte des MAJ en contexte WP-Cron, où les updaters tiers acceptent
		// de s'enregistrer (SEOPress teste explicitement DOING_CRON). C'est ce qui
		// affranchit le manager de toute visite humaine du wp-admin — la raison
		// d'être d'une console de parc.
		//
		// Enregistré SANS condition de réglage, contrairement au heartbeat : savoir
		// ce qui est à jour ne doit pas dépendre d'une option d'émission vers le
		// manager. La planification est réparée à chaque boot, sinon les sites déjà
		// installés — précisément ceux qui ont besoin du correctif — ne rejoueraient
		// jamais le hook d'activation. Après le gate d'enrôlement (guideline 7).
		( new UpdatesDiscoveryJob() )->register();
		UpdatesDiscoveryJob::schedule();

		// Remonte au manager le résultat de la vérification de signature sur TOUTES
		// les routes authentifiées (inventaire compris), via un en-tête de réponse :
		// le corps des réponses existantes n'est pas modifié.
		add_filter( 'rest_post_dispatch', [ $this, 'expose_signature_check' ], 10, 3 );

		// Rollback des plugins : deux hooks légers, le reste du module n'est chargé
		// qu'à la demande d'une commande ou du cron.
		//   - la cible de la sonde d'administration du contrôle de santé (admin-ajax,
		//     répond seulement à un jeton à usage unique) ;
		//   - la garde qui empêche WordPress de réinstaller seul une version retirée.
		( new HealthEndpoint() )->register();
		( new AutoUpdateGuard() )->register();
		// Purge locale des points de restauration, deux fois par jour : fonctionne hors
		// connexion à la plateforme. Planification réparée à chaque démarrage, comme la
		// découverte des MAJ, et ancienne planification horaire migrée (une fois).
		// register() branche aussi le contrôle de reprise ponctuel d'une mise à jour
		// protégée (hook à lui, programmé par ProtectedUpdate : reprise seule).
		( new RestorePointPurgeJob() )->register();
		RestorePointPurgeJob::schedule();

		// Découverte et purge partaient à la même minute sur tous les sites mis à jour
		// ensemble (cf. Cron\Phase) : les tâches déjà planifiées sont re-phasées au
		// hasard, une seule fois. Ensuite : lecture d'une option autochargée.
		Phase::maybe_rephase( [ UpdatesDiscoveryJob::HOOK, RestorePointPurgeJob::HOOK ] );

		// Connexion directe depuis G2RD WP Manager (1.13) : point d'entrée admin-ajax
		// `g2rd_login` (avec et sans session, comme la sonde de santé), et purge des
		// tickets consommés sur le cron local de la purge (la validation d'un ticket
		// n'en dépend pas : expiration contrôlée avant l'usage unique).
		( new Endpoint() )->register();
		add_action( RestorePointPurgeJob::HOOK, [ UsedTickets::class, 'purge_now' ] );
		// Comptes rendus des commandes exécutées en arrière-plan (1.15) : gardés 7 jours,
		// 200 au plus, purgés sur la même tâche biquotidienne. Branchement à part plutôt
		// qu'une étape de RestorePointPurgeJob::purge(), qui ne fait rien pendant une mise
		// à jour protégée vivante. Branché même si les commandes à distance sont coupées :
		// ce qui a été reçu avant part quand même.
		add_action( RestorePointPurgeJob::HOOK, [ RunStore::class, 'purge_now' ] );
		// Volumes (wp-content, médias, base) mesurés sur la même tâche biquotidienne, au
		// plus une fois par 20 h, sous verrou et bornés ; le snapshot ne lit que ce cache
		// (cf. Environment\SizeReport). Aucune nouvelle tâche planifiée.
		add_action( RestorePointPurgeJob::HOOK, [ SizeReport::class, 'refresh_now' ] );
		// Erreurs PHP relevées (1.16) : fin du journal PHP lue, seulement si le relevé ET la
		// lecture du journal sont activés (désactivés par défaut), sur la même tâche
		// biquotidienne, après le gate d'enrôlement (elle écrit dans le tampon). La purge, elle,
		// est branchée avant le gate. Aucune nouvelle tâche planifiée.
		add_action( RestorePointPurgeJob::HOOK, [ LogTail::class, 'run_now' ] );

		// Endpoints REST sécurisés Bearer SiteToken (consommés par le manager).
		add_action( 'rest_api_init', [ new SnapshotController(), 'register' ] );
		// Réponse de /snapshot signée quand le manager le demande (preuve d'adresse, 1.19).
		// Hors du bloc des commandes à distance : /snapshot est toujours servie. Après le
		// coureur des commandes (1000), pour la même raison : les filtres qui posent des
		// en-têtes passent avant. Ailleurs, rend `$served` sans rien lire.
		add_filter( 'rest_pre_serve_request', [ new SnapshotResponseProof(), 'maybe_serve' ], 1001, 4 );
		if ( Settings::get( 'remote_commands_enabled' ) ) {
			add_action( 'rest_api_init', [ new CommandController(), 'register' ] );

			// Commandes longues exécutées en arrière-plan (1.15) : `POST /command-runs` et
			// `GET /command-runs/<numéro>`, signées, dans les mêmes conditions que `/command`
			// et sous l'anti-cache de `g2rd/v1` (prevent_rest_cache()). Enregistrées même sans
			// fonction de fin de réponse (lecture des exécutions passées après un changement
			// de serveur) : seule la capacité `async_commands` de l'inventaire en dépend
			// (CommandRuns\Capability). Rien n'est appelé ici. Les deux filtres sont branchés
			// sur toutes les requêtes REST du site : hors de ces routes, ils rendent leur
			// valeur sans rien lire, et ne lèvent jamais.
			$runner = AfterResponseRunner::instance();
			add_action( 'rest_api_init', [ new CommandRunsController( \Closure::fromCallable( [ $runner, 'queue' ] ) ), 'register' ] );
			// Corps de plus de 16 Ko refusé avant que WordPress ne décode le JSON (priorité 5,
			// avant l'anti-cache, qui vaut aussi pour ce refus).
			add_filter( 'rest_pre_dispatch', [ CommandRunsController::class, 'guard_body_size' ], 5, 3 );
			// Réponse « reçue » servie et terminée, puis commande exécutée. Priorité tardive :
			// les filtres qui posent des en-têtes, dont rest_send_cors_headers() de WordPress
			// (priorité 10, branché à rest_api_init), passent avant que la réponse parte ;
			// sinon leurs en-têtes seraient perdus (« headers already sent » au journal PHP).
			add_filter( 'rest_pre_serve_request', [ $runner, 'maybe_serve' ], 1000, 4 );
		}

		// La tâche horaire porte deux travaux, chacun décidé par son réglage dans run() :
		// le signe de vie (heartbeat_enabled) et le relevé de la file des commandes
		// (remote_commands_enabled). Elle est donc branchée dès que l'un des deux est actif.
		if ( Settings::get( 'heartbeat_enabled' ) || Settings::get( 'remote_commands_enabled' ) ) {
			( new HeartbeatJob() )->register();
			// Réparé à chaque démarrage, comme la découverte et la purge (E13) : une
			// désactivation puis réactivation le retirait pour toujours.
			HeartbeatJob::ensure_scheduled();
		}

		// Outbound : events temps réel (opt-in via Settings).
		if ( Settings::get( 'events_enabled' ) ) {
			( new Listener() )->register();
		}
	}

	/**
	 * Désactive la mise en cache des réponses REST du connecteur par LiteSpeed
	 * (LSCWP) et les caches de page serveur.
	 *
	 * Les endpoints `g2rd/v1` sont authentifiés par Bearer SiteToken : aux yeux
	 * d'un cache de page, ils ressemblent à des GET anonymes cacheables. LiteSpeed
	 * sert alors une réponse FIGÉE au manager (inventaire périmé → « mises à jour
	 * fantômes » qui survivent aux resyncs, car le PHP du connecteur — y compris
	 * tout son cache-busting interne — ne s'exécute même pas sur un cache HIT).
	 * On signale donc « ne pas cacher » via l'action officielle LSCWP et l'en-tête
	 * lu par LiteSpeed Web Server, dès qu'une route du namespace est servie.
	 *
	 * Espace reconnu sans tenir compte de la casse, comme WordPress reconnaît les
	 * routes (WP_REST_Server::match_request_to_handler()) : `/G2RD/v1/…` est servie
	 * par les mêmes routes, elle n'est pas davantage mise en cache.
	 *
	 * @param mixed            $result  Court-circuit éventuel du dispatch (inchangé).
	 * @param \WP_REST_Server  $server  Serveur REST (non utilisé).
	 * @param \WP_REST_Request $request Requête REST courante.
	 * @return mixed
	 */
	public function prevent_rest_cache( $result, \WP_REST_Server $server, \WP_REST_Request $request ) {
		unset( $server );
		if ( 0 === stripos( (string) $request->get_route(), '/' . G2RD_CONNECTOR_REST_NS ) ) {
			// API officielle LiteSpeed Cache : opt-out de cette réponse.
			do_action( 'litespeed_control_set_nocache', 'g2rd-connector dynamic REST response' );
			// Défense en profondeur : en-têtes lus au niveau LiteSpeed Web Server.
			if ( ! headers_sent() ) {
				header( 'X-LiteSpeed-Cache-Control: no-cache' );
				header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
			}
		}
		return $result;
	}

	/**
	 * Ajoute l'en-tête `X-G2RD-Signature-Check` (`ok`, `absent` ou
	 * `failed; code=…`) aux réponses des routes `g2rd/v1` authentifiées.
	 *
	 * En politique `report`, une signature invalide n'empêche pas la requête :
	 * sans ce retour, le manager ne saurait jamais qu'un site échoue à vérifier,
	 * et ne pourrait donc jamais passer sereinement en politique `required`.
	 *
	 * @param mixed            $response Réponse REST (inchangée si non-WP_HTTP_Response).
	 * @param \WP_REST_Server  $server   Serveur REST (non utilisé).
	 * @param \WP_REST_Request $request  Requête REST courante.
	 * @return mixed
	 */
	public function expose_signature_check( $response, \WP_REST_Server $server, \WP_REST_Request $request ) {
		unset( $server );
		if ( ! $response instanceof \WP_HTTP_Response ) {
			return $response;
		}
		if ( 0 !== strpos( (string) $request->get_route(), '/' . G2RD_CONNECTOR_REST_NS ) ) {
			return $response;
		}

		// Routes publiques ou d'admin locale du même namespace : pas de Bearer, donc
		// rien à remonter (et surtout pas le résultat d'un dispatch précédent).
		$check = Auth::last_signature_check();
		if ( null === $check || '' === (string) $request->get_header( 'authorization' ) ) {
			return $response;
		}

		$value = $check['status'];
		if ( isset( $check['code'] ) ) {
			$value .= '; code=' . $check['code'];
		}
		$response->header( 'X-G2RD-Signature-Check', $value );

		return $response;
	}

	public static function activate(): void {
		Settings::ensure_defaults();
		// Le cron est planifié seulement à l'enrollment, pas à l'activation —
		// conforme guideline "no phoning home without consent". Une ancienne
		// planification horaire de la purge locale, si elle existe encore, est
		// seulement migrée (rien n'est créé ici).
		RestorePointPurgeJob::migrate_legacy_schedule();
		flush_rewrite_rules();
	}

	public static function deactivate(): void {
		HeartbeatJob::unschedule();
		UpdatesDiscoveryJob::unschedule();
		RestorePointPurgeJob::unschedule();
		flush_rewrite_rules();
	}
}
