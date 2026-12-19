<?php
/**
 * Répondre, puis exécuter (§ 3.1 de la spécification, recommandation A).
 *
 * La route d'acceptation (CommandRunsController::accept()) enregistre la commande, puis
 * la confie à queue(). La réponse 202 part, la réponse est terminée
 * (litespeed_finish_request(), à défaut fastcgi_finish_request()), puis la commande
 * s'exécute dans le MÊME processus, par CommandExecutor::run() tel quel : même contexte
 * qu'aujourd'hui (REST), mêmes filets. Le CDN de l'hébergeur, qui renvoie une requête
 * restée 60 s sans réponse, n'a plus rien à renvoyer.
 *
 * Où : dans le déroulé normal de la requête, par le filtre `rest_pre_serve_request`
 * (maybe_serve()), JAMAIS dans une fonction d'arrêt. Une erreur fatale levée dans une
 * fonction d'arrêt empêche les suivantes de passer : la reprise d'une mise à jour
 * protégée (ProtectedUpdate::recover_on_shutdown()) et la réactivation de l'extension
 * (CommandExecutor::perform_plugin_upgrade()). Dans le déroulé normal, une erreur fatale
 * les laisse passer, comme aujourd'hui. Le filtre passe après l'envoi du statut et des
 * en-têtes ; il est branché en dernier, pour que les filtres qui posent des en-têtes
 * (rest_send_cors_headers()) passent avant que la réponse parte.
 *
 * Séquence, pour la requête qui a programmé une exécution :
 *   0. la réponse à servir est-elle la réponse « reçue » de CETTE exécution ? Sinon, rien
 *      ne démarre (cf. plus bas) ;
 *   1. ignore_user_abort( true ) : sous LiteSpeed sans `noabort`, la fermeture du client
 *      couperait sinon le processus ;
 *   2. écriture du JSON de la réponse, comme WP_REST_Server::serve_request() ;
 *   3. fin de la réponse : tampons de sortie vidés, puis fonction de fin ;
 *   4. démarrage (RunLifecycle::start()) : perdu (exécution ramassée entre-temps, base
 *      qui refuse ou qui lève), rien ne s'exécute ;
 *   5. dernier filet armé (arm_last_net()), signe de vie attaché (RunHeartbeat ; s'il ne
 *      s'attache pas, la commande s'exécute quand même), commande exécutée, résultat écrit
 *      (RunLifecycle::finish()), de la forme de la réponse de `/command` ;
 *   6. signe de vie détaché, passage de la porte des mises à jour fermé
 *      (UpdateGate::leave(), ouvert par l'acceptation), puis créneau rendu
 *      (ExecutionSlot::release()), chacun rattrapé à part ; dernier filet désarmé (fin
 *      normale).
 *
 * Dernier filet (§ 3.5, mort du processus, cas 1) : si PHP s'arrête pendant la commande
 * (erreur fatale, délai PHP dépassé, exit d'une extension), rien ne passe plus dans le
 * filtre. Les filets existants passent d'abord, dans leur ordre d'enregistrement : la
 * reprise de la transaction (ProtectedUpdate::recover_on_shutdown(), armée au début de
 * ProtectedUpdate::run()), qui restaure l'extension et consigne son résultat dans
 * PendingOutcomes, puis la réactivation (armée pendant CommandExecutor::
 * perform_plugin_upgrade()), qui consulte la décision de la reprise. Le dernier filet passe
 * après eux : armé juste avant la commande, il confie à PHP une fonction d'arrêt qui, à
 * l'arrêt seulement, enregistre mark_interrupted_on_shutdown(), que PHP ajoute alors en fin
 * de liste. Il déclare l'exécution interrompue, avec la cause, et y recopie le résultat de
 * reprise de son extension : la plateforme l'apprend à l'interrogation suivante. Une erreur
 * fatale levée dans un filet précédent l'empêche de passer (comme toutes les fonctions
 * d'arrêt suivantes) : le ramassage déclare alors l'exécution interrompue 600 s après son
 * dernier signe de vie (RunReaper). Le travail lui-même ne passe jamais par une fonction
 * d'arrêt.
 *
 * La cause est relevée (error_get_last()) dans la fonction d'arrêt armée juste avant la
 * commande, AVANT la reprise et la réactivation, pas dans le dernier filet : leurs erreurs sans
 * gravité, même masquées par @ (WP_Filesystem pendant la restauration, fichier de l'extension
 * inclus par activate_plugin()), remplacent l'erreur fatale dans error_get_last(). Passent
 * encore avant ce relevé les fonctions d'arrêt enregistrées au chargement de WordPress
 * (wp-settings.php) : son gestionnaire d'erreurs fatales, puis l'action `shutdown` des
 * extensions ; et, depuis la 1.16, le premier passage du relevé des erreurs PHP
 * (PhpErrors\FatalCatcher::on_shutdown(), armé à l'inclusion du connecteur), qui lit seulement
 * error_get_last(), sans le modifier ni rien lever : ce relevé reste juste. Une erreur sans
 * gravité levée par WordPress ou par une extension cacherait l'erreur fatale : la cause dit
 * alors seulement qu'aucune erreur fatale n'a été relevée (REASON_SCRIPT_EXIT), sans
 * affirmer qu'il n'y en a pas eu, et le journal d'erreurs PHP du site garde l'erreur fatale.
 *
 * Seule la réponse « reçue » de cette exécution la démarre : une WP_HTTP_Response de
 * statut 202 dont `command_id` est son numéro (étape 0). Une autre extension peut l'avoir
 * remplacée après la route (filtres `rest_request_after_callbacks`, `rest_post_dispatch` :
 * pare-feu, extension de sécurité qui rend 401, 403…) : la plateforme reçoit alors un
 * refus, conclut que rien n'a été lancé, et relance ou repasse par `/command`. Exécuter
 * quand même donnerait une double exécution, ou un statut faux. Rien ne démarre donc :
 * une ligne au journal PHP du site, le créneau est rendu (étape 6 seule), et WordPress
 * sert la réponse telle quelle. L'exécution reste « acceptée » ; le ramassage la déclare
 * abandonnée 120 s après son acceptation, et « rien n'a été modifié » est vrai.
 *
 * Réponse déjà servie par un filtre précédent (`$served` vrai) : le connecteur n'écrit rien
 * de plus et ne peut pas lire ce que ce filtre a écrit. La vérification porte donc sur la
 * réponse qu'il a reçue : si c'est celle de cette exécution, elle s'exécute. Le statut 202
 * est déjà posé par WordPress avant le filtre, et les filtres connus qui servent eux-mêmes
 * (oEmbed en XML de WordPress) écrivent cette réponse sous une autre forme.
 *
 * Ce que le connecteur écrit : le JSON de get_data(), sans passer par le filtre
 * `rest_pre_echo_response`, ni par `_pretty`, ni par response_to_data() (liens `_links`,
 * `_embed`). La réponse 202 n'a pas de liens, et la plateforme n'envoie jamais ces
 * paramètres.
 *
 * Base qui lève au lieu de refuser (mysqli remis en mode exception par une extension,
 * dépôt de base tiers comme HyperDB ou LudicrousDB) : rien ne remonte hors du filtre. Un
 * créneau qu'elle n'a pas laissé rendre est repris 600 s après son dernier signe de vie.
 *
 * Pertes écrites au journal PHP du site (une ligne : quoi, cause probable, action, sans
 * donnée sensible), pour comprendre plus tard une exécution « abandonnée » ou
 * « interrompue » : réponse qui n'est pas celle de l'exécution (étape 0), démarrage perdu
 * (étape 4), signe de vie non attaché, résultat non enregistré (étape 5), et seconde
 * programmation dans la même requête (queue()).
 *
 * Pas de set_time_limit() : la commande garde les mêmes conditions qu'aujourd'hui.
 *
 * Fonction de fin absente, inopérante ou qui lève : une ligne au journal PHP du site,
 * et l'exécution continue. La justesse ne dépend pas de la rapidité : si la réponse ne
 * part qu'à la fin, un renvoi du CDN trouve le numéro et reçoit « déjà reçue ».
 *
 * Réponse de cette exécution que le connecteur n'écrit pas lui-même : `_jsonp` dans
 * l'adresse (WordPress l'écrit alors en appel de fonction), `_envelope` par prudence
 * seulement (voir ci-dessous), JSON impossible à encoder, ou erreur pendant l'écriture.
 * WordPress l'écrit après le filtre, et rien ne passe après lui hors des fonctions
 * d'arrêt : la commande s'exécute donc dans le filtre, par le même chemin (étapes 4 à 6),
 * sans terminer la réponse (elle serait perdue), qui ne part qu'à la fin. Plus lent,
 * toujours juste, comme ci-dessus. Cas sans usage réel : la plateforme n'envoie jamais ces
 * paramètres.
 *
 * `_envelope` : WordPress applique l'enveloppe AVANT le filtre. La réponse reçue est déjà
 * enveloppée (statut 200, numéro dans `body`) : ce n'est pas la réponse « reçue » de cette
 * exécution, et rien ne s'exécute (étape 0). Choix voulu : la plateforme ne l'envoie
 * jamais, et une exécution abandonnée sans rien modifier vaut mieux qu'un numéro lu dans
 * une forme qu'un filtre (`rest_envelope_response`) a pu changer. L'exclusion par
 * paramètre ne sert que si une version de WordPress l'appliquait après le filtre.
 *
 * Sur toutes les autres requêtes REST du site, éditeur de blocs compris, le filtre rend
 * sa valeur sans rien lire. Il ne lève jamais.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\CommandRuns;

use G2RD\Connector\Backup\Commands\BackupRefused;
use G2RD\Connector\Backup\Gate\UpdateGate;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Commands\FilteredError;
use G2RD\Connector\PhpErrors\Normalizer;
use G2RD\Connector\PhpErrors\Redactor;
use G2RD\Connector\Rollback\PendingOutcomes;
use WP_REST_Request;

final class AfterResponseRunner {

	/** Fonctions de fin de réponse, dans l'ordre de préférence. */
	private const FINISHERS = [ 'litespeed_finish_request', 'fastcgi_finish_request' ];

	/**
	 * Paramètres d'adresse pour lesquels le connecteur laisse WordPress écrire la réponse :
	 * `_jsonp` (appel de fonction) ; `_envelope` par prudence seulement, WordPress
	 * l'appliquant avant le filtre (cf. l'en-tête de la classe).
	 */
	private const WRAPPING_PARAMS = [ '_envelope', '_jsonp' ];

	/**
	 * Cause d'une interruption déclarée par le dernier filet (`interruption.reason`) : erreur
	 * fatale de PHP pendant la commande (délai ou mémoire dépassés compris).
	 */
	public const REASON_FATAL_ERROR = 'fatal_error';

	/**
	 * Cause d'une interruption déclarée par le dernier filet : script terminé pendant la
	 * commande sans erreur fatale relevée à l'arrêt, le plus souvent par exit ou die (wp_die()
	 * d'une extension). Distincte de REASON_FATAL_ERROR : error_get_last() rend alors une
	 * erreur sans gravité, ou rien, qui n'est pas la cause de l'arrêt. Elle ne dit pas qu'il
	 * n'y a pas eu d'erreur fatale : une erreur sans gravité levée avant le relevé, par une
	 * fonction d'arrêt de WordPress ou d'une extension, peut l'avoir cachée (cf. l'en-tête de
	 * la classe).
	 */
	public const REASON_SCRIPT_EXIT = 'script_exit';

	/**
	 * Erreurs qui arrêtent le script : celles que WordPress traite comme fatales
	 * (wp_should_handle_error()), plus E_CORE_ERROR.
	 */
	private const FATAL_ERROR_TYPES = [ E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ];

	/**
	 * Messages fixes de PHP pour la mémoire épuisée (Zend/zend_alloc.c) : que des nombres, rien à
	 * filtrer. Reconnus, ils évitent le filtre dans le dernier filet, au moment où la mémoire
	 * manque. Ancré au début et à la fin : tout autre texte passe par le filtre.
	 */
	private const MEMORY_EXHAUSTED = '/\A(?:Allowed memory size of \d{1,20} bytes exhausted|Out of memory \(allocated \d{1,20}\))(?: at \S{1,300}?:\d{1,10})? \(tried to allocate \d{1,20} bytes\)\z/';

	/** Instance partagée par la route d'acceptation et le filtre. */
	private static ?self $instance = null;

	/**
	 * Termine la réponse : vrai si elle est partie.
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $terminator;

	/**
	 * Exécute la commande : son issue ({status, result?, error?, stray_output?}), ou null
	 * si la commande est inconnue.
	 *
	 * @var \Closure(string, array<mixed>|null): (array<string, mixed>|null)
	 */
	private \Closure $executor;

	/**
	 * Heure courante (secondes Unix).
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Écrit le JSON de la réponse.
	 *
	 * @var \Closure(string): void
	 */
	private \Closure $output;

	/**
	 * Attente de la sonde `async_probe` (secondes) : rend les secondes non attendues.
	 *
	 * @var \Closure(int): int
	 */
	private \Closure $sleep;

	/**
	 * Exécution programmée pour la requête en cours ; null : aucune.
	 *
	 * @var array{command_id: string, command: string, payload: array<mixed>|null}|null
	 */
	private ?array $pending = null;

	/**
	 * Dernier filet armé : l'exécution en cours, son extension (résultat de reprise à
	 * rattacher), son démarrage et, à l'arrêt, l'erreur relevée par la fonction d'arrêt armée
	 * avec lui (`last_error`, absente avant l'arrêt ; PhpErrors\FatalCatcher passe avant elle
	 * sans toucher à error_get_last()). Null : aucune exécution en
	 * cours, ou fin normale.
	 *
	 * @var array{command_id: string, plugin_file: string|null, started_at: int, last_error?: array{type: int, message: string, file: string, line: int}|null}|null
	 */
	private ?array $last_net = null;

	/**
	 * @param (\Closure(): bool)|null $terminator Termine la réponse ; par défaut, vide les
	 *        tampons de sortie (flush_output_buffers()) puis appelle
	 *        litespeed_finish_request(), à défaut fastcgi_finish_request() (faux si aucune
	 *        n'existe).
	 * @param (\Closure(string, array<mixed>|null): (array<string, mixed>|null))|null $executor
	 *        Exécute la commande ; par défaut, CommandExecutor::run(), et AsyncProbe::run()
	 *        pour la sonde `async_probe`.
	 * @param (\Closure(): int)|null    $clock  Heure courante ; time() par défaut.
	 * @param (\Closure(string): void)|null $output Écrit le JSON ; par défaut, sur la sortie.
	 * @param (\Closure(int): int)|null $sleep  Attente de la sonde, par l'exécuteur par
	 *        défaut ; sleep() par défaut.
	 */
	public function __construct( ?\Closure $terminator = null, ?\Closure $executor = null, ?\Closure $clock = null, ?\Closure $output = null, ?\Closure $sleep = null ) {
		$this->terminator = $terminator ?? static fn (): bool => self::finish_request();
		$this->executor   = $executor ?? fn ( string $command, ?array $payload ): ?array => $this->run_command( $command, $payload );
		$this->clock      = $clock ?? static fn (): int => time();
		$this->output     = $output ?? static function ( string $json ): void {
			echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- corps JSON de la réponse REST, écrit comme WP_REST_Server::serve_request().
		};
		$this->sleep      = $sleep ?? static fn ( int $seconds ): int => sleep( $seconds );
	}

	/** Instance partagée, aux dépendances par défaut, pour le branchement au démarrage. */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Le serveur sait-il terminer une réponse avant la fin du script ? Sinon, la réponse ne
	 * part qu'à la fin de la commande, et la capacité `async_commands` n'est pas annoncée.
	 *
	 * @param (\Closure(string): bool)|null $exists Détection d'une fonction ;
	 *        function_exists() par défaut.
	 */
	public static function finisher_available( ?\Closure $exists = null ): bool {
		$exists = $exists ?? static fn ( string $name ): bool => function_exists( $name );
		foreach ( self::FINISHERS as $name ) {
			if ( $exists( $name ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Programme l'exécution acceptée pour après la réponse de cette requête. Une seule
	 * par requête : le créneau d'exécution, pris à l'acceptation et non réentrant, refuse
	 * toute autre acceptation tant qu'elle le tient.
	 *
	 * Un second appel avant la réponse (appelant fautif) ne remplace pas la première
	 * exécution, qui garde son créneau et s'exécute : il est écarté, avec une ligne au
	 * journal PHP du site. L'exécution écartée n'a rien modifié ; restée « acceptée », elle
	 * est déclarée abandonnée par le ramassage 120 s après son acceptation.
	 *
	 * @param string            $command_id Numéro de l'exécution, enregistrée et acceptée.
	 * @param string            $command    Commande admise en arrière-plan.
	 * @param array<mixed>|null $payload    Charge de la commande, null si absente.
	 */
	public function queue( string $command_id, string $command, ?array $payload ): void {
		if ( null !== $this->pending ) {
			self::log(
				sprintf(
					'l’opération %1$s (commande %2$s) n’a pas été programmée : l’opération %3$s l’est déjà pour cette requête, qui n’en exécute qu’une. L’opération %3$s s’exécute ; %1$s n’a rien modifié et sera déclarée abandonnée 2 minutes après son acceptation. Cause probable : erreur du connecteur (deux acceptations dans la même requête). Action : relancer l’opération %1$s depuis la plateforme si besoin, et le signaler à l’équipe G2RD.',
					$command_id,
					$command,
					$this->pending['command_id']
				)
			);

			return;
		}

		$this->pending = [
			'command_id' => $command_id,
			'command'    => $command,
			'payload'    => $payload,
		];
	}

	/**
	 * Filtre `rest_pre_serve_request`, branché en dernier : sert la réponse, la termine,
	 * puis exécute la commande programmée (cf. l'en-tête de la classe).
	 *
	 * @param mixed $served  Vrai si un filtre précédent a déjà servi la réponse.
	 * @param mixed $result  Réponse à servir (WP_HTTP_Response).
	 * @param mixed $request Requête REST courante.
	 * @param mixed $server  Serveur REST (non utilisé).
	 * @return mixed `$served` tel quel sans exécution programmée, ou si la réponse n'est pas
	 *               la réponse « reçue » de cette exécution ; vrai si le connecteur a écrit
	 *               la réponse ; sinon `$served`, et WordPress l'écrit.
	 */
	public function maybe_serve( mixed $served, mixed $result = null, mixed $request = null, mixed $server = null ): mixed {
		unset( $server );
		$run = $this->pending;
		if ( null === $run ) {
			return $served;
		}
		// Oubliée avant tout : une seule exécution par requête, même si la suite échoue.
		$this->pending = null;

		// Réponse remplacée par une autre extension (ou enveloppée) : la plateforme ne reçoit
		// pas « reçue », rien ne doit démarrer.
		if ( ! self::is_own_acceptance( $result, $run['command_id'] ) ) {
			self::decline( $run, $result );

			return $served;
		}

		$served = $this->serve( $served, $result, $request, $run );
		$this->execute( $run );

		return $served;
	}

	/**
	 * Arme le dernier filet de l'exécution `$command_id`, juste avant la commande (cf.
	 * l'en-tête de la classe). La fonction d'arrêt enregistrée ici passe, à l'arrêt, AVANT
	 * les filets armés pendant la commande (reprise, puis réactivation) : elle relève la cause
	 * (error_get_last()) avant que leurs erreurs sans gravité la remplacent, puis enregistre
	 * mark_interrupted_on_shutdown(), que PHP ajoute alors en fin de liste, après eux. Désarmé
	 * par la fin normale de l'exécution.
	 *
	 * @param string      $command_id  Numéro de l'exécution démarrée.
	 * @param string|null $plugin_file Extension dont la commande remplace les fichiers, dont
	 *                                 le résultat de reprise est à rattacher ; null pour une
	 *                                 commande qui ne touche à aucune extension.
	 * @param int         $started_at  Démarrage de l'exécution (secondes Unix) : seul un
	 *                                 résultat de reprise consigné depuis est rattaché.
	 */
	public function arm_last_net( string $command_id, ?string $plugin_file, int $started_at ): void {
		$this->last_net = [
			'command_id'  => $command_id,
			'plugin_file' => $plugin_file,
			'started_at'  => $started_at,
		];

		register_shutdown_function(
			function (): void {
				if ( null === $this->last_net ) {
					return;
				}
				// Relevée ici, avant la reprise et la réactivation : leurs erreurs sans
				// gravité, même masquées par @, remplaceraient l'erreur fatale.
				$this->last_net['last_error'] = error_get_last();
				register_shutdown_function( [ $this, 'mark_interrupted_on_shutdown' ] );
			}
		);
	}

	/**
	 * Dernier filet, à l'arrêt de PHP, après les filets existants. Ne fait rien si
	 * l'exécution a fini normalement (filet désarmé) : aucune lecture, aucune écriture.
	 * Sinon, déclare l'exécution interrompue (RunLifecycle::interrupt(), seulement si elle
	 * est encore en cours), avec la cause relevée par error_get_last() dans la fonction d'arrêt
	 * armée par arm_last_net(), avant la reprise et la réactivation (PhpErrors\FatalCatcher,
	 * armé plus tôt, passe avant elle et ne modifie pas error_get_last() ; à défaut, appelée
	 * hors de cette chaîne : relevée ici), et le résultat de reprise de son extension
	 * consigné depuis son démarrage, s'il existe ; puis détache le signe de vie et rend le
	 * créneau. Ne lève jamais.
	 *
	 * Écriture impossible (base qui refuse ou qui lève) : l'exécution reste en cours, et le
	 * ramassage la déclare interrompue 600 s après son dernier signe de vie. L'erreur fatale
	 * elle-même est au journal PHP du site.
	 */
	public function mark_interrupted_on_shutdown(): void {
		$net = $this->last_net;
		if ( null === $net ) {
			return;
		}
		// Une seule fois, même armé plusieurs fois.
		$this->last_net = null;

		try {
			$last               = array_key_exists( 'last_error', $net ) ? $net['last_error'] : error_get_last();
			[ $reason, $error ] = self::interruption_cause( $last );
			RunLifecycle::interrupt( $net['command_id'], $reason, $error, self::recovery_since( $net['plugin_file'], $net['started_at'] ), ( $this->clock )() );
		} catch ( \Throwable $e ) {
			// Base qui lève, fonction de WordPress filtrée par une extension qui lève : rien
			// ne doit remonter dans l'arrêt de PHP.
			unset( $e );
		}

		self::clean_up( $net['command_id'] );
	}

	/**
	 * La réponse à servir est-elle la réponse « reçue » de cette exécution : une
	 * WP_HTTP_Response de statut 202 dont `command_id` est `$command_id` ? Faux pour toute
	 * autre réponse (remplacée par une autre extension, enveloppée par `_envelope`), et pour
	 * une réponse qui ne se laisse pas lire. Ne lève jamais.
	 */
	private static function is_own_acceptance( mixed $result, string $command_id ): bool {
		if ( ! $result instanceof \WP_HTTP_Response ) {
			return false;
		}
		try {
			$data = $result->get_data();

			return 202 === $result->get_status() && is_array( $data ) && ( $data['command_id'] ?? null ) === $command_id;
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * La réponse n'est pas celle de cette exécution : rien ne démarre. Une ligne au journal
	 * PHP du site, puis signe de vie détaché et créneau rendu (clean_up()). L'exécution reste
	 * « acceptée » : le ramassage la déclare abandonnée 120 s après son acceptation, ce qui
	 * est vrai, rien n'ayant été modifié. Ne lève jamais.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 */
	private static function decline( array $run, mixed $result ): void {
		self::log(
			sprintf(
				'l’opération %1$s (commande %2$s) n’a pas été exécutée : la réponse envoyée à la plateforme n’est pas l’accusé de réception de cette opération (%3$s), et rien n’a été modifié. Elle sera déclarée abandonnée 2 minutes après son acceptation. Cause probable : une autre extension du site (pare-feu, sécurité, cache) a remplacé la réponse de l’API REST du connecteur, ou l’adresse demandait une réponse enveloppée (_envelope). Action : exclure les routes g2rd/v1 des règles de cette extension, puis relancer l’opération depuis la plateforme si besoin ; si le message se répète sans extension de ce type, le signaler à l’équipe G2RD.',
				$run['command_id'],
				$run['command'],
				self::describe( $result, $run['command_id'] )
			)
		);
		self::clean_up( $run['command_id'] );
	}

	/**
	 * Réponse servie, décrite pour le journal, sans son contenu : son statut, ou son type.
	 */
	private static function describe( mixed $result, string $command_id ): string {
		if ( ! $result instanceof \WP_HTTP_Response ) {
			return 'réponse d’un autre type : ' . get_debug_type( $result );
		}
		try {
			$status = $result->get_status();
			if ( 202 !== $status ) {
				return 'réponse de statut ' . $status;
			}
			$data = $result->get_data();

			return is_array( $data ) && isset( $data['command_id'] ) && $data['command_id'] !== $command_id
				? 'réponse 202 d’une autre opération'
				: 'réponse 202 sans le numéro de l’opération';
		} catch ( \Throwable ) {
			return 'réponse illisible';
		}
	}

	/**
	 * Écrit la réponse si personne ne l'a servie, puis la termine si elle est servie.
	 * Ne lève jamais.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 * @return mixed Vrai si le connecteur a écrit la réponse ; sinon `$served` tel quel :
	 *               WordPress l'écrit s'il est faux.
	 */
	private function serve( mixed $served, mixed $result, mixed $request, array $run ): mixed {
		try {
			ignore_user_abort( true );
			if ( ! $served && $this->write( $result, $request ) ) {
				$served = true;
			}
			if ( $served ) {
				$this->finish_response( $run );
			}
		} catch ( \Throwable ) {
			// Erreur avant ou pendant l'écriture : `$served` dit encore à WordPress s'il
			// doit l'écrire lui-même.
			return $served;
		}

		return $served;
	}

	/**
	 * Écrit le JSON de la réponse, comme WP_REST_Server::serve_request() (statut et
	 * en-têtes déjà posés). Faux si le connecteur ne l'écrit pas : WordPress l'écrira.
	 */
	private function write( mixed $result, mixed $request ): bool {
		if ( ! $result instanceof \WP_HTTP_Response || self::wordpress_wraps( $request ) ) {
			return false;
		}
		$json = wp_json_encode( $result->get_data() );
		if ( ! is_string( $json ) ) {
			return false;
		}
		( $this->output )( $json );

		return true;
	}

	/**
	 * `_jsonp` dans l'adresse : WordPress écrit la réponse en appel de fonction. `_envelope` :
	 * par prudence seulement, WordPress l'applique avant le filtre (cf. l'en-tête de la
	 * classe). Lus dans $_GET par WP_REST_Server::serve_request(), copiés dans les
	 * paramètres d'adresse de la requête. Relu aussi par Rest\SnapshotResponseProof.
	 */
	public static function wordpress_wraps( mixed $request ): bool {
		if ( ! $request instanceof WP_REST_Request ) {
			return false;
		}
		$query = $request->get_query_params();

		return [] !== array_intersect( self::WRAPPING_PARAMS, array_keys( $query ) );
	}

	/**
	 * Termine la réponse. Échec (fonction absente, inopérante ou qui lève) : une ligne au
	 * journal PHP du site, et l'exécution continue.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 */
	private function finish_response( array $run ): void {
		try {
			$finished = ( $this->terminator )();
		} catch ( \Throwable ) {
			$finished = false;
		}
		if ( $finished ) {
			return;
		}

		self::log(
			sprintf(
				'la réponse « reçue » de l’opération %1$s (commande %2$s) n’a pas pu être terminée avant son exécution : litespeed_finish_request() et fastcgi_finish_request() sont absentes, sans effet ou en erreur. L’opération s’exécute quand même, une seule fois ; la plateforme peut ne recevoir la réponse qu’à sa fin. Cause probable : serveur sans LiteSpeed ni PHP-FPM, ou réglage du serveur qui retient la réponse. Action : aucune pour cette opération ; si le message se répète, le signaler à l’équipe G2RD.',
				$run['command_id'],
				$run['command']
			)
		);
	}

	/**
	 * Démarre, exécute et conclut l'exécution, puis détache le signe de vie et rend le
	 * créneau, quoi qu'il arrive dans le déroulé normal ; le dernier filet est armé entre le
	 * démarrage et la commande, puis désarmé. Ne lève jamais.
	 *
	 * Erreur fatale ou exit pendant ce temps : le `finally` ne passe pas (PHP ne l'exécute ni
	 * sur une erreur fatale, ni sur exit), le filet reste armé, et c'est lui qui conclut à
	 * l'arrêt.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 */
	private function execute( array $run ): void {
		try {
			$started_at = $this->begin( $run );
			if ( null !== $started_at ) {
				$this->arm_last_net( $run['command_id'], self::plugin_file_of( $run['command'], $run['payload'] ), $started_at );
				$this->perform( $run );
			}
		} catch ( \Throwable $e ) {
			// Dernier rempart : chaque étape rattrape déjà ses erreurs, seule une fonction
			// de WordPress filtrée par une extension qui lève (traduction…) arrive ici.
			// Résultat perdu : le ramassage déclarera l'exécution interrompue 600 s après
			// son dernier signe de vie, et la plateforme vérifiera l'état réel du site.
			unset( $e );
		} finally {
			self::clean_up( $run['command_id'] );
			// Fin normale : le dernier filet n'a plus rien à faire, même si le résultat n'a
			// pas pu être écrit (aucune erreur fatale à déclarer : le ramassage la clôt).
			$this->last_net = null;
		}
	}

	/**
	 * Démarre l'exécution (accepted → running). Null si ce processus ne l'a pas démarrée :
	 * rien ne doit alors s'exécuter, et une ligne au journal PHP du site dit pourquoi.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 * @return int|null Heure du démarrage (secondes Unix), écrite dans l'exécution.
	 */
	private function begin( array $run ): ?int {
		try {
			$now = ( $this->clock )();
			if ( RunLifecycle::start( $run['command_id'], $now ) ) {
				return $now;
			}
		} catch ( \Throwable $e ) {
			// Base qui lève, horloge en panne : rien ne dit que le démarrage est écrit.
			// Rien ne s'exécute : une exécution close par le ramassage (la plateforme
			// vérifie l'état réel du site) vaut mieux qu'une commande lancée sans
			// démarrage enregistré.
			unset( $e );
		}
		self::log( self::not_started_message( $run['command_id'], $run['command'] ) );

		return null;
	}

	/**
	 * Exécute la commande démarrée, puis écrit son résultat. Résultat non enregistré (base
	 * qui refuse ou qui lève) : une ligne au journal PHP du site.
	 *
	 * @param array{command_id: string, command: string, payload: array<mixed>|null} $run
	 */
	private function perform( array $run ): void {
		$command_id = $run['command_id'];
		$command    = $run['command'];

		try {
			RunHeartbeat::attach( $command_id, $this->clock );
		} catch ( \Throwable $e ) {
			// Écouteurs non branchés : la commande, qui n'a pas encore commencé, s'exécute
			// quand même, et son résultat est le sien (jamais « appliquée en partie » pour
			// cette erreur-ci).
			unset( $e );
			self::log(
				sprintf(
					'le signe de vie de l’opération %1$s (commande %2$s) n’a pas pu être branché. L’opération s’exécute quand même ; si l’une de ses étapes dure plus de 10 minutes, elle sera déclarée interrompue en pleine activité, puis son résultat sera écrit à la fin. Cause probable : extension qui lève une erreur à l’ajout d’un crochet WordPress. Action : aucune pour cette opération ; si le message se répète, le signaler à l’équipe G2RD.',
					$command_id,
					$command
				)
			);
		}

		$error = null;
		try {
			$executed = ( $this->executor )( $command, $run['payload'] );
		} catch ( \Throwable $e ) {
			$executed = null;
			$error    = $e;
		}

		$status = null === $error ? self::status_of( $executed ) : 'failed';
		try {
			$outcome = null === $error ? $this->outcome( $command, $executed ) : $this->unexpected_error( $command, $error );
			$written = RunLifecycle::finish( $command_id, $outcome, ( $this->clock )() );
		} catch ( \Throwable $e ) {
			unset( $e );
			$written = false;
		}
		if ( ! $written ) {
			self::log(
				sprintf(
					'le résultat de l’opération %1$s (commande %2$s) n’a pas été enregistré : la commande s’est terminée (issue : %3$s), mais l’écriture de son résultat a échoué. L’opération sera déclarée interrompue (si ce n’est déjà fait) 10 minutes après son dernier signe de vie. Cause probable : base de données du site indisponible, ou qui refuse l’écriture à cet instant. Action : vérifier l’état réel du site (versions installées) depuis la plateforme, et la base de données du site si le message se répète.',
					$command_id,
					$command,
					$status
				)
			);
		}
	}

	/**
	 * Détache le signe de vie, ferme le passage de la porte des mises à jour ouvert par
	 * l'acceptation (UpdateGate::leave() : entrée du témoin retirée, verrou rendu), puis rend
	 * le créneau, chacun rattrapé à part : le créneau est rendu même si le détachement ou la
	 * fermeture lève, et rien ne remonte hors du filtre. Une base
	 * qui lève sur le rendu laisse le créneau pris : il est repris 600 s après son dernier
	 * signe de vie (ExecutionSlot, limite connue « rendu perdu »).
	 */
	private static function clean_up( string $command_id ): void {
		try {
			RunHeartbeat::detach();
		} catch ( \Throwable $e ) {
			// Écouteurs peut-être restés branchés : sans effet sur une exécution conclue,
			// un signe de vie n'écrit que sur une exécution en cours et sur un créneau
			// tenu par elle.
			unset( $e );
		}

		try {
			UpdateGate::leave();
		} catch ( \Throwable $e ) {
			// Verrou rendu par MySQL à la fin de la connexion ; entrée du témoin effacée par la
			// prochaine tranche.
			unset( $e );
		}

		try {
			ExecutionSlot::release( $command_id );
		} catch ( \Throwable $e ) {
			unset( $e );
		}
	}

	/**
	 * Extension dont la commande remplace les fichiers (AsyncCommands::TOUCHES_PLUGIN_FILES) :
	 * `file` de sa charge, comme la lisent CommandExecutor et RestoreCommands. Null pour toute
	 * autre commande, ou sans extension désignée.
	 *
	 * @param array<mixed>|null $payload
	 */
	private static function plugin_file_of( string $command, ?array $payload ): ?string {
		if ( ! in_array( $command, AsyncCommands::TOUCHES_PLUGIN_FILES, true ) ) {
			return null;
		}
		$file = $payload['file'] ?? null;

		return is_string( $file ) && '' !== $file ? $file : null;
	}

	/**
	 * Cause de l'arrêt du script pendant la commande, d'après error_get_last() :
	 * [ cause, message ]. Le message dit quoi, la cause probable et l'action, au format des
	 * messages du site ; il est coupé à 2 Ko à l'écriture (RunStore::encode()), le détail de
	 * l'erreur, placé à la fin, étant coupé le premier.
	 *
	 * Une erreur fatale (délai ou mémoire dépassés compris) : REASON_FATAL_ERROR, avec son
	 * message, son fichier et sa ligne. Aucune, ou une erreur sans gravité : aucune erreur
	 * fatale relevée, le script a le plus souvent été terminé par exit ou die (wp_die() d'une
	 * extension) : REASON_SCRIPT_EXIT, sans cette erreur, qui n'est pas la cause. Le message
	 * n'exclut pas une erreur fatale cachée avant le relevé (cf. l'en-tête de la classe) : il
	 * renvoie au journal d'erreurs PHP du site.
	 *
	 * Depuis la 1.16, le message et le fichier sont filtrés (PhpErrors\Redactor,
	 * PhpErrors\Normalizer::relative_file()) : la cause ne porte plus de chemin du serveur. La pile
	 * d'appels d'une exception non rattrapée est retirée avant le filtre, comme pour le bloc
	 * php_errors : elle porte les arguments des appels (noms, mots de passe…). Le
	 * message fixe de PHP pour la mémoire épuisée, qui ne porte que des nombres, est gardé sans
	 * passer par le filtre : c'est le moment où le dernier filet a le moins de mémoire (prouvé
	 * par le scénario « memoire » de ShutdownOrderTest).
	 *
	 * @param array{type: int, message: string, file: string, line: int}|null $last Erreur
	 *        relevée à l'arrêt, avant la reprise et la réactivation.
	 * @return array{0: string, 1: string}
	 */
	private static function interruption_cause( ?array $last ): array {
		if ( null !== $last && in_array( $last['type'], self::FATAL_ERROR_TYPES, true ) ) {
			// Filtrés (1.16) : chemin relatif à WordPress, chemins du serveur, e-mails, IP et
			// jetons retirés du message ; 2 000 caractères au plus, RunStore coupe à 2 Ko.
			// Mémoire épuisée : message fixe de PHP gardé tel quel, sans charger le filtre.
			if ( 1 === preg_match( self::MEMORY_EXHAUSTED, $last['message'] ) ) {
				$detail = (string) preg_replace( '/ at \S+?:\d+(?= \(tried)/', '', $last['message'] );
			} else {
				// Pile d'appels d'une exception non rattrapée (chemins, arguments des appels) retirée
				// avant le filtre, comme pour le bloc php_errors (Normalizer::occurrence()), sur le
				// message borné à ce que le filtre lit ; message entier gardé s'il ne reste rien.
				$message       = substr( $last['message'], 0, Normalizer::MESSAGE_MAX_BYTES );
				$without_trace = (string) preg_replace( Normalizer::STACK_TRACE, '', $message );
				$detail        = Redactor::redact( '' === trim( $without_trace ) ? $message : $without_trace, null, 2000 );
			}

			return [
				self::REASON_FATAL_ERROR,
				sprintf(
					/* translators: 1: message de l'erreur PHP ; 2: fichier où elle s'est produite ; 3: ligne. */
					__( 'La commande s’est arrêtée sur une erreur fatale de PHP avant d’avoir rendu son résultat : son travail est peut-être partiel. Cause probable : erreur d’une extension, du thème ou du connecteur, ou limite de mémoire ou de durée de PHP atteinte (détail en fin de message). Action : aucune pour cette opération, la plateforme vérifie l’état réel du site ; si l’erreur se répète, corriger ou désactiver l’extension en cause. Erreur : %1$s (%2$s, ligne %3$d)', 'g2rd-connector' ),
					$detail,
					Normalizer::relative_file( $last['file'] ),
					$last['line']
				),
			];
		}

		return [
			self::REASON_SCRIPT_EXIT,
			__( 'La commande s’est arrêtée avant d’avoir rendu son résultat : le script PHP a été terminé pendant son exécution, et aucune erreur fatale de PHP n’a été relevée à l’arrêt. Son travail est peut-être partiel. Cause probable : une extension a interrompu la requête pendant l’opération (exit, die ou wp_die()) ; plus rarement, une erreur fatale cachée, avant ce relevé, par une erreur sans gravité d’une autre fonction d’arrêt. Action : aucune pour cette opération, la plateforme vérifie l’état réel du site ; si l’arrêt se répète, chercher l’erreur dans le journal d’erreurs PHP du site, puis le signaler à l’équipe G2RD.', 'g2rd-connector' ),
		];
	}

	/**
	 * Résultat de reprise à rattacher à l'exécution interrompue : le dernier consigné dans
	 * PendingOutcomes pour l'extension `$plugin_file` depuis le démarrage (celui que la
	 * reprise de la transaction vient d'écrire, juste avant, à l'arrêt). Null sans extension,
	 * sans résultat, ou si la lecture lève : l'exécution est alors déclarée interrompue sans
	 * lui, et la plateforme le lira dans l'inventaire.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function recovery_since( ?string $plugin_file, int $started_at ): ?array {
		if ( null === $plugin_file ) {
			return null;
		}

		try {
			$found = null;
			foreach ( PendingOutcomes::all() as $outcome ) {
				if ( ( $outcome['plugin_file'] ?? null ) === $plugin_file && is_int( $outcome['at'] ?? null ) && $outcome['at'] >= $started_at ) {
					$found = $outcome;
				}
			}

			return $found;
		} catch ( \Throwable $e ) {
			unset( $e );

			return null;
		}
	}

	/**
	 * Ligne du journal pour un démarrage perdu. L'exécution est relue pour en dire la
	 * cause : ramassée (abandonnée) entre la réponse et le démarrage, ou démarrage que la
	 * base n'a pas pris.
	 */
	private static function not_started_message( string $command_id, string $command ): string {
		try {
			$record = RunStore::read( $command_id );
			$state  = is_string( $record['state'] ?? null ) ? $record['state'] : null;
		} catch ( \Throwable $e ) {
			unset( $e );
			$state = null;
		}

		if ( RunState::ABANDONED === $state ) {
			return sprintf(
				'l’opération %1$s (commande %2$s) n’a pas été exécutée : elle a été déclarée abandonnée avant son démarrage, et rien n’a été modifié. Cause probable : processus PHP du site suspendu plus de 2 minutes entre l’envoi de la réponse et le démarrage (serveur surchargé). Action : relancer l’opération depuis la plateforme si besoin ; si le message se répète, le signaler à l’équipe G2RD.',
				$command_id,
				$command
			);
		}

		return sprintf(
			'l’opération %1$s (commande %2$s) n’a pas été exécutée : son démarrage n’a pas pu être enregistré (état relu : %3$s), et rien n’a été modifié. Cause probable : base de données du site indisponible, ou qui refuse l’écriture à cet instant. Action : vérifier la base de données du site (journal d’erreurs, espace disque), puis relancer l’opération depuis la plateforme si besoin.',
			$command_id,
			$command,
			null === $state ? 'illisible' : '« ' . $state . ' »'
		);
	}

	/**
	 * Issue de la commande → résultat enregistré, de la forme de la réponse de `/command`
	 * (CommandController::handle()) : {command, status, result, error, at, stray_output?,
	 * error_code?, retry_after?, stage?, error_detail?}, sans `signature_check` (signature toujours exigée sur
	 * ces routes). `status` vaut « done » ou « failed », comme l'état que RunLifecycle::finish()
	 * en tire. Les trois derniers champs, ceux d'un refus à code stable (porte des mises à jour,
	 * sauvegarde), suivent les bornes de CommandController::refusal_fields().
	 *
	 * @param array<string, mixed>|null $executed Issue rendue par l'exécuteur ; null :
	 *                                            commande inconnue, rien n'a été exécuté.
	 * @return array<string, mixed>
	 */
	private function outcome( string $command, ?array $executed ): array {
		if ( null === $executed ) {
			return $this->failure(
				$command,
				sprintf(
					/* translators: %s: nom technique de la commande, par exemple update_plugin. */
					__( 'La commande « %s » n’a pas été exécutée : ce site ne sait pas l’exécuter. Rien n’a été modifié. Cause probable : la plateforme et le connecteur installé ne sont pas à la même version (commande nouvelle ou retirée). Action : mettre à jour le connecteur G2RD de ce site, puis relancer l’opération depuis la plateforme ; si le connecteur est déjà à jour, le signaler à l’équipe G2RD.', 'g2rd-connector' ),
					$command
				)
			);
		}

		$outcome = [
			'command' => $command,
			'status'  => self::status_of( $executed ),
			'result'  => $executed['result'] ?? null,
			'error'   => $executed['error'] ?? null,
			'at'      => gmdate( 'c', ( $this->clock )() ),
		];
		// Diagnostic : ce qu'une extension tierce ou une notice PHP a écrit pendant la
		// commande, capturé par CommandExecutor.
		if ( isset( $executed['stray_output'] ) && '' !== $executed['stray_output'] ) {
			$outcome['stray_output'] = $executed['stray_output'];
		}
		// Refus à code stable (porte des mises à jour, sauvegarde) : code, délai et étape, comme /command.
		$code = $executed['error_code'] ?? null;
		if ( is_string( $code ) && 1 === preg_match( '/^[a-z_]{1,64}$/D', $code ) ) {
			$outcome['error_code'] = $code;
			$retry                 = $executed['retry_after'] ?? null;
			if ( is_int( $retry ) && $retry >= 1 && $retry <= 3600 ) {
				$outcome['retry_after'] = $retry;
			}
			$stage = $executed['stage'] ?? null;
			if ( is_string( $stage ) && 1 === preg_match( '/^[a-z_]{1,32}$/D', $stage ) ) {
				$outcome['stage'] = $stage;
			}
			$detail = $executed['error_detail'] ?? null;
			if ( is_string( $detail ) && in_array( $detail, BackupRefused::ERROR_DETAILS, true ) ) {
				$outcome['error_detail'] = $detail;
			}
		}

		return $outcome;
	}

	/**
	 * Statut du résultat, seule règle du coureur : « done » si l'exécuteur l'a rendu,
	 * « failed » sinon (échec, issue sans statut, commande inconnue : null). Même règle que
	 * l'état que RunLifecycle::finish() en tire.
	 *
	 * @param array<string, mixed>|null $executed Issue rendue par l'exécuteur.
	 */
	private static function status_of( ?array $executed ): string {
		return 'done' === ( $executed['status'] ?? null ) ? 'done' : 'failed';
	}

	/**
	 * Résultat d'échec, de la même forme.
	 *
	 * @return array<string, mixed>
	 */
	private function failure( string $command, string $error ): array {
		return [
			'command' => $command,
			'status'  => 'failed',
			'result'  => null,
			'error'   => $error,
			'at'      => gmdate( 'c', ( $this->clock )() ),
		];
	}

	/**
	 * Résultat d'échec d'une exception levée pendant l'exécution de la commande (hors de
	 * CommandExecutor::run(), qui rattrape les siennes) : la commande a commencé, elle a
	 * pu être appliquée en partie.
	 *
	 * @return array<string, mixed>
	 */
	private function unexpected_error( string $command, \Throwable $error ): array {
		// Sans point final : la phrase en ajoute un. Message vide : le type de l'erreur. Texte tiers
		// filtré avant de partir au manager (cf. FilteredError).
		$detail = rtrim( FilteredError::message_of( $error ), '.' );
		if ( '' === $detail ) {
			$detail = FilteredError::text( get_class( $error ) );
		}

		return $this->failure(
			$command,
			sprintf(
				/* translators: 1: nom technique de la commande, par exemple update_plugin ; 2: message de l'erreur. */
				__( 'La commande « %1$s » s’est arrêtée sur une erreur inattendue : %2$s. Elle a pu être appliquée en partie. Cause probable : erreur d’une extension ou du connecteur pendant l’exécution en arrière-plan. Action : vérifier l’état du site (versions installées, fonctionnement), puis relancer l’opération depuis la plateforme si besoin.', 'g2rd-connector' ),
				$command,
				$detail
			)
		);
	}

	/**
	 * Exécuteur par défaut : CommandExecutor::run(), tel quel.
	 *
	 * Sauf la sonde `async_probe`, que CommandExecutor ne connaît pas (ni `/command` ni la
	 * file tirée par le battement de cœur ne l'exécutent) : AsyncProbe::run(), avec l'horloge
	 * du coureur. La route d'acceptation ne l'admet qu'avec sa constante. Son signe de vie
	 * est l'action `g2rd_connector_command_progress`, écoutée par RunHeartbeat, attaché à
	 * l'exécution par perform() : chaque pas de 10 s rafraîchit `alive_at` de l'exécution et
	 * du créneau. Son issue est toujours « done » : la sonde a mesuré, la plateforme compare
	 * `slept` à la durée demandée.
	 *
	 * @param array<mixed>|null $payload
	 * @return array<string, mixed>|null
	 */
	private function run_command( string $command, ?array $payload ): ?array {
		if ( AsyncCommands::PROBE === $command ) {
			return [
				'status' => 'done',
				'result' => AsyncProbe::run(
					$payload ?? [],
					$this->sleep,
					static function (): void {
						do_action( 'g2rd_connector_command_progress', AsyncCommands::PROBE );
					},
					$this->clock
				),
			];
		}

		return CommandExecutor::run( $command, $payload );
	}

	/**
	 * Termine la réponse : tampons de sortie vidés (flush_output_buffers()), puis
	 * litespeed_finish_request(), à défaut fastcgi_finish_request(). Appelées seulement si
	 * elles existent : PHP ne les définit que sous LiteSpeed (lsphp) et PHP-FPM.
	 *
	 * Elle ferme tous les tampons de sortie, ceux de PHPUnit compris : son chemin en ligne de
	 * commande (aucune des deux fonctions, donc faux, une ligne au journal, puis l'exécution)
	 * est vérifié dans un processus PHP à part (tests/fixtures/command-runs/default-finish.php) ;
	 * sous LiteSpeed et PHP-FPM, par le banc (S2, S3).
	 *
	 * @return bool Vrai si la réponse est partie ; faux si aucune fonction n'existe, ou si
	 *              elle a échoué.
	 */
	private static function finish_request(): bool {
		self::flush_output_buffers();
		flush();

		if ( function_exists( 'litespeed_finish_request' ) ) {
			return (bool) litespeed_finish_request();
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			return (bool) fastcgi_finish_request();
		}

		return false;
	}

	/**
	 * Vide et ferme les tampons de sortie au-dessus du niveau `$floor`, du plus haut au plus
	 * bas : leur contenu descend d'un niveau à chaque fermeture, jusqu'à la sortie. La
	 * boucle s'arrête, sans notice, au premier tampon qu'on ne peut pas retirer (ouvert
	 * sans PHP_OUTPUT_HANDLER_REMOVABLE) ou que PHP refuse de fermer : la fonction de fin
	 * vide de force ce qui reste.
	 *
	 * Publique pour les tests, qui ouvrent leurs propres tampons au-dessus de ceux de
	 * PHPUnit ; seule la fin de réponse par défaut l'appelle.
	 *
	 * @param int $floor Niveau à ne pas franchir : 0 (tous les tampons) pour la réponse.
	 * @return int Niveau atteint (ob_get_level()).
	 */
	public static function flush_output_buffers( int $floor = 0 ): int {
		while ( ob_get_level() > $floor ) {
			$status = ob_get_status();
			$flags  = is_int( $status['flags'] ?? null ) ? $status['flags'] : 0;
			if ( 0 === ( $flags & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_flush() ) {
				break;
			}
		}

		return ob_get_level();
	}

	/** Une ligne au journal PHP du site, pour le diagnostic. */
	private static function log( string $message ): void {
		error_log( 'G2RD Connector : ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- diagnostic d'exploitation voulu (seconde programmation écartée, réponse remplacée, fin de réponse impossible, démarrage perdu, signe de vie non branché, résultat non enregistré), sans donnée sensible.
	}
}
