<?php
/**
 * Réponse signée de GET /snapshot (preuve d'adresse, 1.19).
 *
 * Filtre `rest_pre_serve_request`, branché tard : quand le manager le demande
 * (`X-G2RD-Response-Proof: v1`), le connecteur encode lui-même la réponse, signe CES
 * octets (Security\ResponseSignature), pose l'en-tête `X-G2RD-Response-Signature` et
 * écrit le corps, comme WP_REST_Server::serve_request() l'aurait fait
 * (wp_json_encode() des données, sans option), sur le modèle de
 * CommandRuns\AfterResponseRunner::maybe_serve().
 *
 * Signée seulement si TOUT est vrai : route `/g2rd/v1/snapshot` en GET, réponse 200,
 * demande `v1`, horodatage et nonce présents dans la requête, et jeton accepté par
 * Auth::require_site_token() pour cette requête, quel que soit l'en-tête qui le
 * portait (`Authorization` ou `X-G2RD-Token`). Une réponse d'erreur d'authentification
 * n'est donc jamais signée. Sans la demande, rien ne change : WordPress sert la
 * réponse comme avant (managers antérieurs).
 *
 * Pas de signature non plus si une autre extension a déjà servi la réponse, si
 * WordPress l'enveloppe (`_jsonp`, `_envelope`) ou si les en-têtes sont déjà partis.
 * Ce dernier cas est compté et remonté dans l'instantané suivant (bloc
 * `response_proof`, cf. block()) : le manager y voit pourquoi la preuve est absente.
 *
 * Ne lève jamais : un échec laisse WordPress servir la réponse, non signée.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Rest;

use G2RD\Connector\CommandRuns\AfterResponseRunner;
use G2RD\Connector\Security\RequestSignature;
use G2RD\Connector\Security\ResponseSignature;
use WP_REST_Request;

final class SnapshotResponseProof {

	/** Capacité annoncée dans l'instantané : le site sait signer la réponse de /snapshot. */
	public const CAPABILITY = 'response_signature';

	/**
	 * Nombre de réponses à signer dont les en-têtes étaient déjà partis, depuis le
	 * dernier instantané servi. Option non autochargée, créée seulement quand le cas se
	 * produit ; retirée à la désinstallation.
	 */
	public const OPTION = 'g2rd_connector_response_proof';

	/** Statut seul signé : le manager ne lit l'inventaire que sur un 200. */
	private const STATUS = 200;

	/**
	 * Écriture du corps : echo, remplacé en test.
	 *
	 * @var \Closure(string): void
	 */
	private \Closure $output;

	public function __construct( ?\Closure $output = null ) {
		$this->output = $output ?? static function ( string $json ): void {
			echo $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- corps JSON de la réponse REST, écrit comme WP_REST_Server::serve_request().
		};
	}

	/**
	 * Filtre `rest_pre_serve_request`.
	 *
	 * @param mixed $served  Vrai si un filtre précédent a déjà servi la réponse.
	 * @param mixed $result  Réponse à servir (WP_HTTP_Response).
	 * @param mixed $request Requête REST courante.
	 * @param mixed $server  Serveur REST (non utilisé).
	 * @return mixed Vrai si la réponse signée a été écrite ; sinon `$served` tel quel.
	 */
	public function maybe_serve( mixed $served, mixed $result = null, mixed $request = null, mixed $server = null ): mixed {
		unset( $server );
		if ( $served || ! $request instanceof WP_REST_Request || ! $result instanceof \WP_HTTP_Response ) {
			return $served;
		}

		try {
			$token = self::signing_token( $result, $request );
			if ( null === $token ) {
				return $served;
			}
			if ( headers_sent() ) {
				self::count_headers_already_sent();
				return $served;
			}
			$json = wp_json_encode( $result->get_data() );
			if ( ! is_string( $json ) ) {
				return $served;
			}

			header(
				ResponseSignature::HEADER . ': ' . ResponseSignature::header_value(
					$token,
					'GET',
					self::route(),
					self::STATUS,
					(string) $request->get_header( RequestSignature::HEADER_TIMESTAMP ),
					(string) $request->get_header( RequestSignature::HEADER_NONCE ),
					$json
				),
				true
			);
			( $this->output )( $json );

			return true;
		} catch ( \Throwable ) {
			return $served;
		}
	}

	/**
	 * Bloc `response_proof` de l'instantané : compteur relevé puis remis à zéro.
	 *
	 * @return array{entetes_deja_envoyes: int}
	 */
	public static function block(): array {
		$count = max( 0, (int) get_option( self::OPTION, 0 ) );
		if ( $count > 0 ) {
			delete_option( self::OPTION );
		}

		return [ 'entetes_deja_envoyes' => $count ];
	}

	/**
	 * Jeton avec lequel signer cette réponse, ou null si elle ne doit pas l'être.
	 */
	private static function signing_token( \WP_HTTP_Response $result, WP_REST_Request $request ): ?string {
		if (
			'GET' !== (string) $request->get_method()
			|| self::route() !== (string) $request->get_route()
			|| ResponseSignature::REQUEST_VERSION !== (string) $request->get_header( ResponseSignature::HEADER_REQUEST )
			|| self::STATUS !== $result->get_status()
			|| '' === (string) $request->get_header( RequestSignature::HEADER_TIMESTAMP )
			|| '' === (string) $request->get_header( RequestSignature::HEADER_NONCE )
			|| AfterResponseRunner::wordpress_wraps( $request )
		) {
			return null;
		}

		return Auth::accepted_token( $request );
	}

	private static function route(): string {
		return '/' . G2RD_CONNECTOR_REST_NS . '/snapshot';
	}

	private static function count_headers_already_sent(): void {
		update_option( self::OPTION, max( 0, (int) get_option( self::OPTION, 0 ) ) + 1, false );
	}
}
