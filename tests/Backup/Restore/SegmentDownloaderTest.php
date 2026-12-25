<?php
/**
 * Téléchargement d'un segment (plan M4, R2-4) : adresse imposée par l'attestation, signature
 * courte, taille et empreinte contrôlées avant toute ouverture, fichier refusé retiré.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use Brain\Monkey\Functions;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\SegmentDownloader;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class SegmentDownloaderTest extends TestCase {

	use DossierDeTravailTemporaire;

	private const HOST = 's3.fr-par.scw.cloud';

	/** Origine attestée (M2) : celle que SiteRestoreJob tire de l'état, jamais de la charge. */
	private const ORIGIN = [
		'host'   => self::HOST,
		'port'   => 443,
		'bucket' => 'g2rd-backups',
	];

	private string $prive = '';

	protected function setUp(): void {
		parent::setUp();
		$this->prive = $this->preparer_dossier_de_travail();
		Functions\when( 'wp_parse_url' )->alias( static fn ( string $url, int $component = -1 ) => parse_url( $url, $component ) );
		Functions\when( 'is_wp_error' )->alias( static fn ( $valeur ): bool => $valeur instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn ( $reponse ) => $reponse['response']['code'] ?? 0 );
	}

	protected function tearDown(): void {
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	private function fichier_temporaire(): string {
		return $this->prive . '/seg-' . bin2hex( random_bytes( 4 ) ) . '.g2bk';
	}

	private function url( string $host = self::HOST, int $expires = 900 ): string {
		return 'https://' . $host . '/g2rd-backups/t/x/s/y/z/0?versionId=v1&X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=' . $expires . '&X-Amz-Signature=' . str_repeat( 'a', 64 );
	}

	/** @return array<string, mixed> */
	private function response( int $status, string $body, string $file ): array {
		file_put_contents( $file, $body );

		return [
			'response' => [ 'code' => $status ],
			'body'     => '',
			'headers'  => [],
			'filename' => $file,
		];
	}

	private function download( string $url, string $file, string $body = 'abc' ): void {
		( new SegmentDownloader( false ) )->download( $url, self::ORIGIN, $file, 3, hash( 'sha256', $body ), 60 );
	}

	public function test_contenu_conforme_accepte(): void {
		$file = $this->fichier_temporaire();
		Functions\expect( 'wp_remote_get' )->once()->andReturnUsing(
			function ( string $url, array $args ) use ( $file ) {
				self::assertSame( 0, $args['redirection'] );
				self::assertTrue( $args['sslverify'] );
				self::assertTrue( $args['reject_unsafe_urls'] );
				self::assertTrue( $args['stream'] );
				self::assertSame( $file, $args['filename'] );
				self::assertSame( 4, $args['limit_response_size'] );
				return $this->response( 200, 'abc', $file );
			}
		);

		$this->download( $this->url(), $file );

		self::assertSame( 'abc', file_get_contents( $file ) );
	}

	/** @return iterable<string, array{string}> */
	public static function adresses_refusees(): iterable {
		$ok = 'X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=900&X-Amz-Signature=' . str_repeat( 'a', 64 );
		yield 'autre hôte' => [ 'https://evil.example/g2rd-backups/b?' . $ok ];
		yield 'http' => [ 'http://' . self::HOST . '/g2rd-backups/b?' . $ok ];
		yield 'hôte en suffixe' => [ 'https://' . self::HOST . '.evil.example/g2rd-backups/b?' . $ok ];
		yield 'identifiants dans l’adresse' => [ 'https://u:p@' . self::HOST . '/g2rd-backups/b?' . $ok ];
		yield 'autre port' => [ 'https://' . self::HOST . ':8443/g2rd-backups/b?' . $ok ];
		yield 'fragment' => [ 'https://' . self::HOST . '/g2rd-backups/b?' . $ok . '#x' ];
		yield 'caractère hors ASCII imprimable' => [ 'https://' . self::HOST . '/g2rd-backups/b é?' . $ok ];
		yield 'autre bucket du même hôte (M2)' => [ 'https://' . self::HOST . '/autre-bucket/t/x/0?' . $ok ];
		yield 'bucket en préfixe trompeur (M2)' => [ 'https://' . self::HOST . '/g2rd-backups-evil/t/x/0?' . $ok ];
		yield 'expiration de 3 600 s (M2)' => [ 'https://' . self::HOST . '/g2rd-backups/t/x/0?X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=3600&X-Amz-Signature=a' ];
		yield 'expiration nulle' => [ 'https://' . self::HOST . '/g2rd-backups/t/x/0?X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=0&X-Amz-Signature=a' ];
		yield 'sans signature' => [ 'https://' . self::HOST . '/g2rd-backups/t/x/0?X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=900' ];
		yield 'date dans le futur (M2)' => [ 'https://' . self::HOST . '/g2rd-backups/t/x/0?X-Amz-Date=' . gmdate( 'Ymd\THis\Z', time() + 3600 ) . '&X-Amz-Expires=900&X-Amz-Signature=a' ];
		yield 'signature expirée' => [ 'https://' . self::HOST . '/g2rd-backups/b?X-Amz-Date=20200101T000000Z&X-Amz-Expires=900&X-Amz-Signature=a' ];
		yield 'remontée de dossier (2e relecture)' => [ 'https://' . self::HOST . '/g2rd-backups/../autre-bucket/t/x/0?' . $ok ];
		yield 'barre oblique encodée (2e relecture)' => [ 'https://' . self::HOST . '/g2rd-backups/..%2Fautre-bucket/t/0?' . $ok ];
		yield 'barre oblique encodée en minuscules (2e relecture)' => [ 'https://' . self::HOST . '/g2rd-backups/x%2fy/0?' . $ok ];
		yield 'barre inverse encodée (2e relecture)' => [ 'https://' . self::HOST . '/g2rd-backups/x%5Cy/0?' . $ok ];
		yield 'point encodé (2e relecture)' => [ 'https://' . self::HOST . '/g2rd-backups/%2E%2E/autre-bucket/0?' . $ok ];
		yield 'point simple en segment' => [ 'https://' . self::HOST . '/g2rd-backups/./x/0?' . $ok ];
	}

	#[DataProvider( 'adresses_refusees' )]
	public function test_adresse_refusee_sans_requete( string $url ): void {
		Functions\expect( 'wp_remote_get' )->never();

		$this->assert_refus( RestoreRefused::URL_REFUSED, fn () => $this->download( $url, $this->fichier_temporaire() ) );
	}

	public function test_adressage_par_hote_admis_seulement_si_l_hote_atteste_porte_le_bucket(): void {
		$origine = [
			'host'   => 'g2rd-backups.' . self::HOST,
			'port'   => 443,
			'bucket' => 'g2rd-backups',
		];
		$file    = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 200, 'abc', $file ) );
		$url = 'https://g2rd-backups.' . self::HOST . '/t/x/0?X-Amz-Date=' . gmdate( 'Ymd\THis\Z' ) . '&X-Amz-Expires=900&X-Amz-Signature=a';

		( new SegmentDownloader( false ) )->download( $url, $origine, $file, 3, hash( 'sha256', 'abc' ), 60 );

		self::assertSame( 'abc', file_get_contents( $file ) );
		$this->assert_refus( RestoreRefused::URL_REFUSED, fn () => ( new SegmentDownloader( false ) )->download( $url, [ 'bucket' => 'autre' ] + $origine, $file, 3, hash( 'sha256', 'abc' ), 60 ) );
	}

	public function test_empreinte_fausse_refusee_et_fichier_retire(): void {
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 200, 'abd', $file ) );

		$this->assert_refus( RestoreRefused::INTEGRITY_FAILED, fn () => $this->download( $this->url(), $file ) );

		self::assertFileDoesNotExist( $file );
	}

	public function test_taille_fausse_refusee_et_fichier_retire(): void {
		$file = $this->fichier_temporaire();
		// Réponse plus longue que l'index : la borne `limit_response_size` n'a coupé qu'à bytes + 1.
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 200, 'abcd', $file ) );

		$this->assert_refus( RestoreRefused::INTEGRITY_FAILED, fn () => $this->download( $this->url(), $file ) );

		self::assertFileDoesNotExist( $file );
	}

	public function test_objet_absent(): void {
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 404, '<Code>NoSuchVersion</Code>', $file ) );

		$this->assert_refus( RestoreRefused::SEGMENT_MISSING, fn () => $this->download( $this->url(), $file ) );
		self::assertFileDoesNotExist( $file );
	}

	public function test_403_sans_code_d_absence_reessayable(): void {
		// URL expirée en route ou signature refusée : jamais une absence définitive (2e relecture).
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 403, '<Error><Code>AccessDenied</Code><Message>Request has expired</Message></Error>', $file ) );

		$this->assert_refus( RestoreRefused::STORAGE_UNAVAILABLE, fn () => $this->download( $this->url(), $file ) );

		self::assertFileDoesNotExist( $file );
	}

	public function test_403_no_such_key_absence_definitive(): void {
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( 403, '<Error><Code>NoSuchKey</Code></Error>', $file ) );

		$this->assert_refus( RestoreRefused::SEGMENT_MISSING, fn () => $this->download( $this->url(), $file ) );
	}

	/** @return iterable<string, array{int, string}> */
	public static function statuts(): iterable {
		yield '503' => [ 503, RestoreRefused::STORAGE_UNAVAILABLE ];
		yield '429' => [ 429, RestoreRefused::STORAGE_UNAVAILABLE ];
		yield '301 sans redirection suivie' => [ 301, RestoreRefused::URL_REFUSED ];
		yield '400' => [ 400, RestoreRefused::URL_REFUSED ];
	}

	#[DataProvider( 'statuts' )]
	public function test_statuts_refuses( int $status, string $code ): void {
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( fn () => $this->response( $status, '', $file ) );

		$this->assert_refus( $code, fn () => $this->download( $this->url(), $file ) );
		self::assertFileDoesNotExist( $file );
	}

	public function test_erreur_reseau_reessayable(): void {
		$file = $this->fichier_temporaire();
		Functions\when( 'wp_remote_get' )->alias( static fn () => new \WP_Error( 'http_request_failed', 'délai' ) );

		$this->assert_refus( RestoreRefused::STORAGE_UNAVAILABLE, fn () => $this->download( $this->url(), $file ) );
	}

	public function test_l_ipv4_forcee_pose_puis_retire_le_crochet_meme_en_cas_d_erreur(): void {
		$file = $this->fichier_temporaire();
		Functions\expect( 'add_action' )->once()->with( 'http_api_curl', \Mockery::type( \Closure::class ), 10, 3 );
		Functions\expect( 'remove_action' )->once()->with( 'http_api_curl', \Mockery::type( \Closure::class ), 10 );
		Functions\when( 'wp_remote_get' )->alias( static fn () => new \WP_Error( 'http_request_failed', 'délai' ) );

		$this->assert_refus( RestoreRefused::STORAGE_UNAVAILABLE, fn () => ( new SegmentDownloader( true ) )->download( $this->url(), self::ORIGIN, $file, 3, hash( 'sha256', 'abc' ), 60 ) );
	}

	private function assert_refus( string $code, \Closure $appel ): void {
		try {
			$appel();
			self::fail( 'Refus attendu : ' . $code );
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
		}
	}
}
