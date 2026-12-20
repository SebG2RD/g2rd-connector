<?php
/**
 * Signature des réponses de GET /snapshot (preuve d'adresse, 1.19).
 *
 * Le manager tire lui-même l'horodatage et le nonce de sa requête : une réponse
 * correctement signée lui prouve que celui qui a répondu à l'adresse appelée
 * détient le jeton du site, et qu'elle a été calculée pour CETTE requête (un cache
 * ou un rejeu porte un ancien nonce).
 *
 *   clé    = KeyDerivation::derive( jeton, 'g2rd-response-v1' )
 *   chaîne = v1-response, MÉTHODE, route REST, code HTTP, horodatage et nonce de la
 *            requête, sha256 hexadécimal des octets du corps ; séparés par "\n"
 *   en-tête : un seul `X-G2RD-Response-Signature: v1=<64 hexadécimaux minuscules>`
 *
 * Distincte de la chaîne des requêtes (RequestSignature, première ligne `v1`) et de
 * clé distincte : une signature de requête ne vaut jamais signature de réponse.
 *
 * Classe PURE (aucun appel WordPress). Miroir de App\Service\ResponseSignature du
 * manager : les deux dépôts rejouent tests/fixtures/response-signature-vectors.json,
 * calculé par une implémentation .NET indépendante. Un jeton vide est signé comme
 * les autres (vecteur `corps_vide_jeton_vide`) : le refuser revient à l'appelant,
 * qui ne signe qu'après un jeton accepté.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Security;

final class ResponseSignature {

	public const VERSION     = 'v1-response';
	public const KEY_CONTEXT = KeyDerivation::CONTEXT_RESPONSE;

	/** En-tête de demande (forme canonique de WP_REST_Request::get_header()). */
	public const HEADER_REQUEST = 'x-g2rd-response-proof';

	/** Seule valeur de demande reconnue. */
	public const REQUEST_VERSION = 'v1';

	/** En-tête de la réponse signée. */
	public const HEADER = 'X-G2RD-Response-Signature';

	/**
	 * Chaîne canonique signée.
	 */
	public static function canonical( string $method, string $route, int $status, string $timestamp, string $nonce, string $body ): string {
		return implode(
			"\n",
			[
				self::VERSION,
				strtoupper( $method ),
				$route,
				(string) $status,
				$timestamp,
				$nonce,
				hash( 'sha256', $body ),
			]
		);
	}

	/**
	 * Signature hexadécimale (sans le préfixe `v1=`).
	 */
	public static function sign( string $site_token, string $method, string $route, int $status, string $timestamp, string $nonce, string $body ): string {
		return hash_hmac(
			'sha256',
			self::canonical( $method, $route, $status, $timestamp, $nonce, $body ),
			KeyDerivation::derive( $site_token, self::KEY_CONTEXT )
		);
	}

	/**
	 * Valeur de l'en-tête HEADER : `v1=` suivi de la signature.
	 */
	public static function header_value( string $site_token, string $method, string $route, int $status, string $timestamp, string $nonce, string $body ): string {
		return 'v1=' . self::sign( $site_token, $method, $route, $status, $timestamp, $nonce, $body );
	}
}
