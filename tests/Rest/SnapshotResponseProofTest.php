<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\Rest;

use Brain\Monkey\Functions;
use G2RD\Connector\Rest\Auth;
use G2RD\Connector\Rest\SnapshotResponseProof;
use G2RD\Connector\Settings;
use G2RD\Connector\Tests\TestCase;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;

/**
 * Réponse signée de GET /snapshot (preuve d'adresse, 1.19), dans le filtre
 * `rest_pre_serve_request`. Ancrée sur le vecteur indépendant
 * `snapshot_echappements_wp_json_encode` (tests/fixtures/response-signature-vectors.json) :
 * mêmes données, jeton, horodatage et nonce, même en-tête attendu, à l'octet.
 *
 * header() et headers_sent() sont simulés (patchwork.json).
 */
final class SnapshotResponseProofTest extends TestCase {

	private const ROUTE = '/g2rd/v1/snapshot';

	/** @var array{site_token: string, timestamp: string, nonce: string, body: string, header_value: string} */
	private array $vector;

	/** @var list<string> */
	private array $headers = [];

	private ?string $written = null;

	private bool $headers_sent = false;

	protected function setUp(): void {
		parent::setUp();
		$json = json_decode( (string) file_get_contents( __DIR__ . '/../fixtures/response-signature-vectors.json' ), true, 16, JSON_THROW_ON_ERROR );
		foreach ( $json['vectors'] as $vector ) {
			if ( 'snapshot_echappements_wp_json_encode' === $vector['name'] ) {
				$this->vector = $vector;
			}
		}
		// Jeton stocké en clair (valeur legacy, acceptée telle quelle par decrypt_token).
		$this->options[ Settings::OPTION_KEY ] = [
			'site_id'    => 7,
			'site_token' => $this->vector['site_token'],
		];
		$this->headers      = [];
		$this->written      = null;
		$this->headers_sent = false;
		// wp_json_encode() sans option, comme WordPress.
		Functions\when( 'wp_json_encode' )->alias(
			static fn ( $data, int $options = 0, int $depth = 512 ) => json_encode( $data, $options, $depth )
		);
		Functions\when( 'headers_sent' )->alias( fn (): bool => $this->headers_sent );
		Functions\when( 'header' )->alias(
			function ( string $header ): void {
				$this->headers[] = $header;
			}
		);
	}

	public function test_les_donnees_encodees_sont_les_octets_du_vecteur(): void {
		self::assertSame( $this->vector['body'], json_encode( $this->data() ) );
	}

	// ── Signée, quel que soit l'en-tête du jeton ─────────────────────────────────

	public function test_signee_avec_le_jeton_dans_authorization(): void {
		$request = $this->request();
		$request->set_header( 'Authorization', 'Bearer ' . $this->vector['site_token'] );

		$this->assert_signed( $request );
	}

	/** almagy.fr rejette `Authorization` : le manager porte alors le jeton dans `X-G2RD-Token`. */
	public function test_signee_avec_le_jeton_dans_x_g2rd_token(): void {
		$request = $this->request();
		$request->set_header( 'X-G2RD-Token', $this->vector['site_token'] );

		$this->assert_signed( $request );
	}

	/** La signature de la requête n'est pas exigée (ici `signature_invalid` : aucun X-G2RD-Signature) : seul le jeton compte. */
	public function test_signee_meme_si_la_signature_de_la_requete_a_echoue_en_politique_report(): void {
		$request = $this->authorized();
		self::assertTrue( Auth::require_site_token( $request ) );
		self::assertSame( 'failed', Auth::last_signature_check()['status'] ?? null );

		self::assertTrue( $this->serve( $request ) );
		self::assertSame( [ 'X-G2RD-Response-Signature: ' . $this->vector['header_value'] ], $this->headers );
	}

	// ── Comportement inchangé sans la demande ────────────────────────────────────

	public function test_sans_en_tete_de_demande_rien_ne_change(): void {
		$request = $this->authorized( false );
		self::assertTrue( Auth::require_site_token( $request ) );

		$this->assert_untouched( $request );
	}

	public function test_demande_d_une_autre_version_ignoree(): void {
		foreach ( [ 'v2', 'V1', ' v1x' ] as $value ) {
			$request = $this->authorized( false );
			$request->set_header( 'X-G2RD-Response-Proof', $value );
			self::assertTrue( Auth::require_site_token( $request ) );

			$this->assert_untouched( $request );
		}
	}

	// ── Jamais signée sans jeton accepté ─────────────────────────────────────────

	public function test_jeton_absent_jamais_signe(): void {
		$request = $this->request();
		self::assertInstanceOf( WP_Error::class, Auth::require_site_token( $request ) );

		$this->assert_untouched( $request, new WP_HTTP_Response( [ 'code' => 'g2rd_connector_missing_token' ], 401 ) );
		// Même avec une réponse 200 (servie par une autre voie) : la porte est le jeton accepté.
		$this->assert_untouched( $request );
	}

	public function test_mauvais_jeton_jamais_signe(): void {
		foreach ( [ 'Authorization' => 'Bearer mauvais-jeton', 'X-G2RD-Token' => 'mauvais-jeton' ] as $header => $value ) {
			$request = $this->request();
			$request->set_header( $header, $value );
			self::assertInstanceOf( WP_Error::class, Auth::require_site_token( $request ) );

			$this->assert_untouched( $request, new WP_HTTP_Response( [ 'code' => 'g2rd_connector_invalid_token' ], 403 ) );
			$this->assert_untouched( $request );
		}
	}

	/** Politique `required`, requête non signée : refus 401, alors que last_signature_check() est renseigné. */
	public function test_refus_de_la_politique_required_jamais_signe(): void {
		$this->options[ Settings::OPTION_KEY ]['signature_policy'] = 'required';
		$request = $this->authorized();
		self::assertInstanceOf( WP_Error::class, Auth::require_site_token( $request ) );
		self::assertNotNull( Auth::last_signature_check() );

		$this->assert_untouched( $request, new WP_HTTP_Response( [ 'code' => 'g2rd_connector_signature_invalid' ], 401 ) );
		$this->assert_untouched( $request );
	}

	public function test_requete_jamais_controlee_jamais_signee(): void {
		$this->assert_untouched( $this->authorized() );
	}

	// ── Autres cas sans signature ────────────────────────────────────────────────

	public function test_sans_horodatage_ou_sans_nonce_pas_de_signature(): void {
		foreach ( [ 'X-G2RD-Timestamp', 'X-G2RD-Nonce' ] as $missing ) {
			$request = $this->authorized();
			$request->set_header( $missing, '' );
			self::assertTrue( Auth::require_site_token( $request ) );

			$this->assert_untouched( $request );
		}
	}

	public function test_autre_route_autre_methode_ou_autre_statut_pas_de_signature(): void {
		foreach ( [ [ 'HEAD', self::ROUTE ], [ 'GET', '/g2rd/v1/health' ], [ 'GET', '/G2RD/v1/snapshot' ] ] as [ $method, $route ] ) {
			$request = $this->authorized( true, $method, $route );
			self::assertTrue( Auth::require_site_token( $request ) );
			$this->assert_untouched( $request );
		}

		$request = $this->authorized();
		self::assertTrue( Auth::require_site_token( $request ) );
		$this->assert_untouched( $request, new WP_HTTP_Response( $this->data(), 500 ) );
	}

	public function test_reponse_enveloppee_par_wordpress_pas_de_signature(): void {
		$request = $this->authorized();
		$request->set_query_params( [ '_jsonp' => 'f' ] );
		self::assertTrue( Auth::require_site_token( $request ) );

		$this->assert_untouched( $request );
	}

	public function test_reponse_deja_servie_par_une_autre_extension(): void {
		$request = $this->authorized();
		self::assertTrue( Auth::require_site_token( $request ) );

		self::assertTrue( ( new SnapshotResponseProof( $this->ecriture() ) )->maybe_serve( true, new WP_HTTP_Response( $this->data(), 200 ), $request, null ) );
		self::assertSame( [], $this->headers );
		self::assertNull( $this->written );
		self::assertSame( [ 'entetes_deja_envoyes' => 0 ], SnapshotResponseProof::block() );
	}

	// ── En-têtes déjà partis : compté, remonté une fois ──────────────────────────

	public function test_en_tetes_deja_partis_comptes_puis_remontes_une_fois(): void {
		$this->headers_sent = true;
		foreach ( [ 1, 2 ] as $unused ) {
			$request = $this->authorized();
			self::assertTrue( Auth::require_site_token( $request ) );
			$this->assert_untouched( $request );
		}

		self::assertSame( 2, $this->options[ SnapshotResponseProof::OPTION ] ?? null );
		self::assertSame( [ 'entetes_deja_envoyes' => 2 ], SnapshotResponseProof::block() );
		self::assertArrayNotHasKey( SnapshotResponseProof::OPTION, $this->options );
		self::assertSame( [ 'entetes_deja_envoyes' => 0 ], SnapshotResponseProof::block() );
	}

	public function test_sans_cas_le_bloc_n_ecrit_rien(): void {
		$writes = 0;
		Functions\when( 'update_option' )->alias(
			function () use ( &$writes ): bool {
				++$writes;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function () use ( &$writes ): bool {
				++$writes;
				return true;
			}
		);

		self::assertSame( [ 'entetes_deja_envoyes' => 0 ], SnapshotResponseProof::block() );
		self::assertSame( 0, $writes );
	}

	public function test_une_erreur_laisse_wordpress_servir(): void {
		Functions\when( 'wp_json_encode' )->justReturn( false );
		$request = $this->authorized();
		self::assertTrue( Auth::require_site_token( $request ) );

		$this->assert_untouched( $request );
	}

	// ── Outils ───────────────────────────────────────────────────────────────────

	/**
	 * Le vecteur signé de bout en bout : en-tête unique, corps écrit à l'octet, réponse servie.
	 */
	private function assert_signed( WP_REST_Request $request ): void {
		self::assertTrue( Auth::require_site_token( $request ) );

		self::assertTrue( $this->serve( $request ) );
		self::assertSame( [ 'X-G2RD-Response-Signature: ' . $this->vector['header_value'] ], $this->headers );
		self::assertSame( $this->vector['body'], $this->written );
	}

	/**
	 * Rien de posé, rien d'écrit, `$served` rendu tel quel : WordPress sert comme avant.
	 */
	private function assert_untouched( WP_REST_Request $request, ?WP_HTTP_Response $response = null ): void {
		$this->headers = [];
		$this->written = null;

		self::assertFalse( ( new SnapshotResponseProof( $this->ecriture() ) )->maybe_serve( false, $response ?? new WP_HTTP_Response( $this->data(), 200 ), $request, null ) );
		self::assertSame( [], $this->headers );
		self::assertNull( $this->written );
	}

	private function serve( WP_REST_Request $request ): mixed {
		return ( new SnapshotResponseProof( $this->ecriture() ) )->maybe_serve( false, new WP_HTTP_Response( $this->data(), 200 ), $request, null );
	}

	private function ecriture(): \Closure {
		return function ( string $json ): void {
			$this->written = $json;
		};
	}

	/** Requête du manager, sans jeton : horodatage, nonce et (par défaut) demande de signature. */
	private function request( bool $proof = true, string $method = 'GET', string $route = self::ROUTE ): WP_REST_Request {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'X-G2RD-Timestamp', $this->vector['timestamp'] );
		$request->set_header( 'X-G2RD-Nonce', $this->vector['nonce'] );
		if ( $proof ) {
			$request->set_header( 'X-G2RD-Response-Proof', 'v1' );
		}
		return $request;
	}

	private function authorized( bool $proof = true, string $method = 'GET', string $route = self::ROUTE ): WP_REST_Request {
		$request = $this->request( $proof, $method, $route );
		$request->set_header( 'Authorization', 'Bearer ' . $this->vector['site_token'] );
		return $request;
	}

	/** Données du vecteur, telles que le contrôleur les rendrait. */
	private function data(): array {
		return [
			'wp_core' => [ 'version_installed' => '6.8.3' ],
			'site'    => [
				'url'  => 'https://exemple.fr/',
				'name' => "Caf\u{e9}",
			],
			'plugins' => [],
			'themes'  => [],
		];
	}
}
