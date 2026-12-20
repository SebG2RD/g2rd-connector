<?php
/**
 * Helper d'authentification Bearer SiteToken pour les endpoints REST.
 *
 * Le manager présente le token long-lived (généré côté Symfony) dans
 * l'en-tête Authorization. On compare en hash_equals contre l'option stockée.
 *
 * En plus du Bearer, le manager SIGNE ses requêtes (cf. Security\RequestSignature).
 * La politique par défaut est `report` : la signature est vérifiée, un échec est
 * compté et remonté au manager, mais la requête est ACCEPTÉE — aucune commande
 * existante ne peut être refusée à cause de la signature tant que la politique
 * `required` n'a pas été activée explicitement. Seules les commandes listées dans
 * CommandExecutor::SIGNED_ONLY exigent une signature valide quelle que soit la
 * politique.
 *
 * Les deux routes d'exécution en arrière-plan (`POST /g2rd/v1/command-runs`,
 * `GET /g2rd/v1/command-runs/<numéro>`) passent par require_signed_run_access() :
 * jeton ET signature valide, quelle que soit la politique — aucun appelant
 * historique à ménager. Seul écart toléré : le renvoi à l'identique d'une
 * acceptation (cf. is_replayed_acceptance()).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Rest;

use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Security\RequestSignature;
use G2RD\Connector\Security\SignatureState;
use G2RD\Connector\Settings;
use WP_Error;
use WP_REST_Request;

final class Auth {

	/**
	 * Résultat de la dernière vérification de signature de la requête courante,
	 * relu par les contrôleurs pour le remonter au manager.
	 *
	 * @var array{status:string,code?:string,server_time?:int}|null
	 */
	private static ?array $last_signature_check = null;

	/**
	 * Résultat déjà calculé, par objet requête.
	 *
	 * WordPress appelle le permission_callback DEUX fois pour une même requête :
	 * au dispatch, puis dans rest_send_allow_header() pour bâtir l'en-tête Allow.
	 * Sans cette mémoire, le second passage retrouve le nonce que le premier vient
	 * d'enregistrer et compte un faux rejeu — mesuré sur le banc de test : 9 échecs
	 * comptés pour 3 réels. Un WeakMap ne retient pas la requête en mémoire et ne
	 * peut pas confondre deux requêtes distinctes.
	 *
	 * @var \WeakMap<WP_REST_Request, array{status:string,code?:string,server_time?:int}>|null
	 */
	private static ?\WeakMap $checked = null;

	/**
	 * Jeton accepté par require_site_token(), par objet requête : seule porte de la
	 * signature des réponses de GET /snapshot (Rest\SnapshotResponseProof), quel que
	 * soit l'en-tête qui portait le jeton. Absent pour une requête refusée, y compris
	 * en 401 sous la politique `required` (où last_signature_check() est pourtant
	 * renseigné).
	 *
	 * @var \WeakMap<WP_REST_Request, string>|null
	 */
	private static ?\WeakMap $accepted = null;

	/**
	 * Le jeton présenté par le manager, quel que soit l'en-tête qui le porte.
	 *
	 * `Authorization` reste la voie normale. `X-G2RD-Token` est un REPLI, parce que
	 * `Authorization` est un en-tête que les pare-feu d'hébergement mutualisé
	 * filtrent volontiers : le 2026-09-25, une règle mod_security a renvoyé 403 sur
	 * toute requête REST le portant, coupant la plateforme de 18 sites clients à la
	 * fois. Les sites fonctionnaient parfaitement pour leurs visiteurs ; seul le
	 * canal de gestion était mort, et aucun réenrôlement ne pouvait y changer quoi
	 * que ce soit puisque la requête n'atteignait jamais WordPress.
	 *
	 * Ce repli ne change RIEN à la sécurité : même jeton, même `hash_equals`, même
	 * politique de signature ensuite. Il déplace le secret d'un en-tête vers un
	 * autre, il ne l'affaiblit pas. Un en-tête n'est pas un secret ; le jeton l'est.
	 *
	 * @return string|null Le jeton, ou null si aucun en-tête exploitable.
	 */
	private static function presented_token( WP_REST_Request $request ): ?string {
		$header = (string) $request->get_header( 'authorization' );
		if ( '' !== $header && stripos( $header, 'Bearer ' ) === 0 ) {
			$token = trim( substr( $header, 7 ) );
			return '' !== $token ? $token : null;
		}

		// Repli examiné SEULEMENT si `Authorization` est absent ou inexploitable.
		// L'inverse — regarder le repli d'abord — laisserait un en-tête personnalisé
		// primer sur l'en-tête standard : un mauvais Bearer pourrait alors être
		// rattrapé par un repli valide. Deux tests gardent cet ordre.
		$fallback = trim( (string) $request->get_header( 'x-g2rd-token' ) );

		return '' !== $fallback ? $fallback : null;
	}

	/**
	 * Permission callback à brancher sur tous les endpoints sécurisés.
	 *
	 * @return true|WP_Error
	 */
	public static function require_site_token( WP_REST_Request $request ): bool|WP_Error {
		self::$last_signature_check = null;
		self::$accepted           ??= new \WeakMap();
		unset( self::$accepted[ $request ] );

		$token = self::presented_token( $request );
		if ( null === $token ) {
			return new WP_Error(
				'g2rd_connector_missing_token',
				__( 'Authorization Bearer token requis.', 'g2rd-connector' ),
				[ 'status' => 401 ]
			);
		}
		if ( ! Settings::token_matches( $token ) ) {
			return new WP_Error(
				'g2rd_connector_invalid_token',
				__( 'Token site invalide.', 'g2rd-connector' ),
				[ 'status' => 403 ]
			);
		}

		self::$checked ??= new \WeakMap();
		if ( ! isset( self::$checked[ $request ] ) ) {
			self::$checked[ $request ] = self::check_signature( $request, $token );
		}
		$check                      = self::$checked[ $request ];
		self::$last_signature_check = $check;

		if ( RequestSignature::STATUS_OK === $check['status'] || ! self::signature_is_mandatory( $request ) ) {
			self::$accepted[ $request ] = $token;
			return true;
		}

		$code = $check['code'] ?? 'signature_missing';
		$data = [ 'status' => 401 ];
		if ( isset( $check['server_time'] ) ) {
			$data['server_time'] = $check['server_time'];
		}

		return new WP_Error(
			'g2rd_connector_' . $code,
			self::refusal_message( $code ),
			$data
		);
	}

	/**
	 * Permission callback des deux routes d'exécution en arrière-plan.
	 *
	 * Même jeton et même vérification mémorisée par requête que
	 * require_site_token(), mais la signature est exigée quelle que soit la
	 * politique du site : une requête non signée, mal signée, hors de la fenêtre
	 * d'horloge ou rejouée est refusée (401 `g2rd_connector_<code>`).
	 *
	 * Une seule exception : le renvoi à l'identique d'une ACCEPTATION (même nonce,
	 * signature valide), typiquement le CDN de l'hébergeur qui rejoue un POST. Il
	 * passe, et is_replayed_acceptance() le dit au contrôleur, qui ne peut alors
	 * rendre que l'état d'une commande déjà reçue — jamais la relancer, jamais en
	 * lire le résultat. Le renvoi d'une lecture, lui, est refusé.
	 *
	 * @return true|WP_Error
	 */
	public static function require_signed_run_access( WP_REST_Request $request ): bool|WP_Error {
		self::$last_signature_check = null;

		$token = self::presented_token( $request );
		if ( null === $token ) {
			return new WP_Error(
				'g2rd_connector_missing_token',
				__( 'Authorization Bearer token requis.', 'g2rd-connector' ),
				[ 'status' => 401 ]
			);
		}
		if ( ! Settings::token_matches( $token ) ) {
			return new WP_Error(
				'g2rd_connector_invalid_token',
				__( 'Token site invalide.', 'g2rd-connector' ),
				[ 'status' => 403 ]
			);
		}

		self::$checked ??= new \WeakMap();
		if ( ! isset( self::$checked[ $request ] ) ) {
			self::$checked[ $request ] = self::check_signature( $request, $token );
		}
		$check = self::$checked[ $request ];
		// Remonté comme pour `/command` (en-tête X-G2RD-Signature-Check), renvoi compris.
		self::$last_signature_check = $check;

		if ( RequestSignature::STATUS_OK === $check['status'] || self::is_replayed_acceptance( $request ) ) {
			return true;
		}

		$code = $check['code'] ?? 'signature_missing';
		$data = [ 'status' => 401 ];
		if ( isset( $check['server_time'] ) ) {
			$data['server_time'] = $check['server_time'];
		}

		return new WP_Error(
			'g2rd_connector_' . $code,
			self::refusal_message( $code ),
			$data
		);
	}

	/**
	 * Cette requête est-elle le renvoi à l'identique d'une acceptation déjà reçue ?
	 *
	 * Vrai seulement pour un `POST /g2rd/v1/command-runs` dont le jeton est bon
	 * (sans quoi aucune vérification n'est mémorisée) et dont la vérification a
	 * rendu `signature_replayed`. Ce code n'existe qu'après une signature reconnue
	 * valide : check_signature() ne consulte le registre des nonces que sur `ok`.
	 * Le marquage est cette vérification mémorisée, lue dans le même WeakMap ; une
	 * requête jamais contrôlée n'est pas marquée.
	 *
	 * Comparaisons exactes, casse comprise : la tolérance est une exception au refus des
	 * rejeux, elle ne vaut que pour l'écriture exacte de l'acceptation. WordPress met la
	 * méthode en capitales (WP_REST_Request::set_method()), la plateforme écrit la route
	 * en minuscules, et le CDN renvoie la requête à l'identique ; une autre écriture de la
	 * route, que WordPress sert aussi (il compare les routes sans tenir compte de la
	 * casse), voit son renvoi refusé comme tout rejeu. Rien de secret ici (état, code,
	 * méthode, route) : pas de temps constant ; la signature, elle, est comparée par
	 * hash_equals() (RequestSignature::verify()). Le garde de taille, lui, reconnaît la
	 * route sans tenir compte de la casse (CommandRunsController::is_accept_route()) :
	 * un refus doit couvrir toutes les écritures que WordPress sert.
	 */
	public static function is_replayed_acceptance( WP_REST_Request $request ): bool {
		if ( null === self::$checked || ! isset( self::$checked[ $request ] ) ) {
			return false;
		}
		$check = self::$checked[ $request ];

		return RequestSignature::STATUS_FAILED === $check['status']
			&& RequestSignature::CODE_REPLAYED === ( $check['code'] ?? null )
			&& 'POST' === (string) $request->get_method()
			&& '/' . G2RD_CONNECTOR_REST_NS . '/command-runs' === (string) $request->get_route();
	}

	/**
	 * Jeton que require_site_token() a accepté pour cette requête, ou null si elle
	 * n'a pas été acceptée par lui (jeton absent ou mauvais, signature exigée et
	 * refusée, ou requête jamais contrôlée).
	 */
	public static function accepted_token( WP_REST_Request $request ): ?string {
		return null !== self::$accepted && isset( self::$accepted[ $request ] ) ? self::$accepted[ $request ] : null;
	}

	/**
	 * Résultat de la vérification de signature de la requête courante, ou null si
	 * aucune requête authentifiée n'a encore été traitée.
	 *
	 * @return array{status:string,code?:string,server_time?:int}|null
	 */
	public static function last_signature_check(): ?array {
		return self::$last_signature_check;
	}

	/**
	 * Vérifie la signature, consulte le registre des nonces, et compte les échecs.
	 *
	 * Ne lève JAMAIS : une erreur inattendue pendant la vérification ne doit pas
	 * pouvoir faire échouer une requête en politique `report`.
	 *
	 * @return array{status:string,code?:string,server_time?:int}
	 */
	private static function check_signature( WP_REST_Request $request, string $token ): array {
		$now = time();

		try {
			$nonce = (string) $request->get_header( RequestSignature::HEADER_NONCE );
			$check = RequestSignature::verify(
				$token,
				(string) $request->get_method(),
				(string) $request->get_route(),
				(string) $request->get_body(),
				(string) $request->get_header( RequestSignature::HEADER_TIMESTAMP ),
				$nonce,
				(string) $request->get_header( RequestSignature::HEADER_SIGNATURE ),
				$now
			);

			if ( RequestSignature::STATUS_OK === $check['status'] ) {
				$check = self::register_nonce( $check, $nonce, $now );
			}

			if ( RequestSignature::STATUS_FAILED === $check['status'] ) {
				SignatureState::record_failure( (string) ( $check['code'] ?? RequestSignature::CODE_INVALID ), $now );
			}

			return $check;
		} catch ( \Throwable ) {
			return RequestSignature::failed( 'signature_error' );
		}
	}

	/**
	 * Inscrit le nonce d'une signature valide au registre anti-rejeu. Un rejeu, ou
	 * un registre plein (on refuse alors d'enregistrer plutôt que d'évincer un
	 * nonce encore rejouable), devient un échec — compté, et bloquant seulement
	 * quand la signature est exigée.
	 *
	 * @param array{status:string,code?:string,server_time?:int} $check
	 * @return array{status:string,code?:string,server_time?:int}
	 */
	private static function register_nonce( array $check, string $nonce, int $now ): array {
		$outcome = SignatureState::register_nonce( $nonce, $now );

		if ( SignatureState::NONCE_REPLAYED === $outcome ) {
			return RequestSignature::failed( RequestSignature::CODE_REPLAYED );
		}
		if ( SignatureState::NONCE_STORE_FULL === $outcome ) {
			return RequestSignature::failed( RequestSignature::CODE_NONCE_STORE_FULL );
		}

		return $check;
	}

	/**
	 * Message d'un refus de signature, lisible par l'administrateur.
	 */
	private static function refusal_message( string $code ): string {
		if ( RequestSignature::CODE_NONCE_STORE_FULL === $code ) {
			return __( 'Trop de requêtes signées reçues en quelques minutes : le registre anti-rejeu du connecteur est plein, la requête a été refusée par précaution. Réessayez dans quelques minutes ; si cela se répète, contactez le support G2RD.', 'g2rd-connector' );
		}

		return __( 'Signature de la requête absente ou invalide.', 'g2rd-connector' );
	}

	/**
	 * La signature est-elle exigée pour cette requête ? Oui en politique `required`,
	 * et toujours pour les commandes de CommandExecutor::SIGNED_ONLY (rollback…),
	 * quelle que soit la politique : elles n'existaient pas avant la signature, aucun
	 * manager légitime ne les envoie sans signer.
	 */
	private static function signature_is_mandatory( WP_REST_Request $request ): bool {
		if ( 'required' === Settings::get( 'signature_policy' ) ) {
			return true;
		}
		$command = $request->get_param( 'command' );
		return is_string( $command ) && in_array( $command, CommandExecutor::SIGNED_ONLY, true );
	}
}
