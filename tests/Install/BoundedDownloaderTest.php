<?php
/**
 * Téléchargement borné : requête HTTP simulée (aucun appel réseau), fichier de destination réel.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\Install\BoundedDownloader;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\SourcePolicy;

final class BoundedDownloaderTest extends InstallTestCase {

	private string $file = '';

	/** @var list<array{url: string, args: array<string, mixed>, pin: string}> */
	private array $calls = [];

	protected function setUp(): void {
		parent::setUp();
		$this->file  = (string) tempnam( sys_get_temp_dir(), 'g2rd-dl-test' );
		$this->calls = [];
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn ( $r ) => is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( static fn ( $r, $name ) => is_array( $r ) ? ( $r['headers'][ strtolower( $name ) ] ?? '' ) : '' );
	}

	protected function tearDown(): void {
		if ( is_file( $this->file ) ) {
			unlink( $this->file );
		}
		parent::tearDown();
	}

	/**
	 * @param list<array<string, mixed>|\WP_Error|\Closure> $responses Une par appel ; une closure reçoit les arguments.
	 * @param array<string, list<string>>                   $dns
	 */
	private function downloader( array $responses, array $dns = [] ): BoundedDownloader {
		$policy = new SourcePolicy( SourcePolicy::DEFAULT_HOSTS, static fn ( string $host ): array => $dns[ $host ] ?? [ '140.82.121.3' ] );
		return new BoundedDownloader(
			$policy,
			function ( string $url, array $args, string $pin ) use ( &$responses ) {
				$this->calls[] = [
					'url'  => $url,
					'args' => $args,
					'pin'  => $pin,
				];
				$next = array_shift( $responses );
				if ( $next instanceof \Closure ) {
					return $next( $args );
				}
				if ( null === $next ) {
					self::fail( 'Requête inattendue vers ' . $url );
				}
				return $next;
			}
		);
	}

	/**
	 * @param array<string, string> $headers
	 */
	private static function ok( string $body, array $headers = [] ): \Closure {
		return static function ( array $args ) use ( $body, $headers ): array {
			$limit = (int) $args['limit_response_size'];
			file_put_contents( (string) $args['filename'], substr( $body, 0, $limit ) );
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => $headers,
			];
		};
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function redirect( string $location, int $code = 302 ): array {
		return [
			'response' => [ 'code' => $code ],
			'headers'  => [ 'location' => $location ],
		];
	}

	private function assert_refused( string $code, callable $action ): InstallRefused {
		try {
			$action();
		} catch ( InstallRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
			return $e;
		}
		self::fail( 'Refus attendu : ' . $code );
	}

	/**
	 * Pas de réassociation DNS : cURL se connecte à une adresse que SourcePolicy a validée
	 * (CURLOPT_RESOLVE), recalculée à chaque saut ; IPv4 préférée (incident IPv6 du 25/09).
	 */
	public function test_adresse_validee_epinglee_a_chaque_saut(): void {
		$this->downloader(
			[
				self::redirect( 'https://release-assets.githubusercontent.com/f?sig=x' ),
				self::ok( 'ZIP' ),
			],
			[
				'github.com'                           => [ '2606:50c0:8000::153', '140.82.121.3' ],
				'release-assets.githubusercontent.com' => [ '2606:50c0:8002::154' ],
			]
		)->download( 'https://GitHub.com/a/p.zip', $this->file, 100 );

		self::assertSame( 'github.com:443:140.82.121.3', $this->calls[0]['pin'] );
		self::assertSame( 'release-assets.githubusercontent.com:443:[2606:50c0:8002::154]', $this->calls[1]['pin'] );
	}

	public function test_telechargement_nominal_avec_les_protections_de_wordpress(): void {
		$bytes = $this->downloader( [ self::ok( 'ZIPDATA' ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 );

		self::assertSame( 7, $bytes );
		self::assertSame( 'ZIPDATA', file_get_contents( $this->file ) );
		$args = $this->calls[0]['args'];
		self::assertTrue( $args['reject_unsafe_urls'] );
		self::assertSame( 0, $args['redirection'] );
		self::assertTrue( $args['stream'] );
		self::assertSame( $this->file, $args['filename'] );
		self::assertSame( 101, $args['limit_response_size'], 'Un octet de plus que la limite : seul moyen de voir le dépassement' );
		self::assertFalse( $args['decompress'] );
		self::assertGreaterThan( 0, $args['timeout'] );
		self::assertLessThanOrEqual( BoundedDownloader::TIMEOUT_SECONDS, $args['timeout'] );
	}

	public function test_redirection_vers_un_hote_autorise_suivie_et_revalidee(): void {
		$downloader = $this->downloader(
			[
				self::redirect( 'https://release-assets.githubusercontent.com/asset?sig=SECRET' ),
				self::ok( 'ZIP' ),
			]
		);

		self::assertSame( 3, $downloader->download( 'https://github.com/a/releases/download/v1/p.zip', $this->file, 100 ) );
		self::assertSame( 'https://release-assets.githubusercontent.com/asset?sig=SECRET', $this->calls[1]['url'] );
		self::assertSame( 0, $this->calls[1]['args']['redirection'] );
	}

	public function test_redirection_relative_reste_sur_le_meme_hote(): void {
		$downloader = $this->downloader( [ self::redirect( '/a/p-v2.zip', 301 ), self::ok( 'Z' ) ] );
		$downloader->download( 'https://github.com/a/p.zip', $this->file, 100 );
		self::assertSame( 'https://github.com/a/p-v2.zip', $this->calls[1]['url'] );
	}

	public function test_redirection_vers_un_hote_hors_liste_refusee_sans_le_contacter(): void {
		$e = $this->assert_refused(
			InstallRefused::SOURCE_NOT_ALLOWED,
			fn () => $this->downloader( [ self::redirect( 'https://evil.example/p.zip?token=SECRET' ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertCount( 1, $this->calls );
		self::assertStringNotContainsString( 'SECRET', $e->getMessage() );
	}

	public function test_redirection_vers_une_adresse_interne_refusee(): void {
		$this->assert_refused(
			InstallRefused::SOURCE_NOT_ALLOWED,
			fn () => $this->downloader( [ self::redirect( 'https://objects.githubusercontent.com/p.zip' ) ], [ 'objects.githubusercontent.com' => [ '169.254.169.254' ] ] )
				->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertCount( 1, $this->calls );
	}

	public function test_redirection_en_http_refusee(): void {
		$this->assert_refused(
			InstallRefused::SOURCE_NOT_ALLOWED,
			fn () => $this->downloader( [ self::redirect( 'http://github.com/p.zip' ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
	}

	public function test_trop_de_redirections(): void {
		$loop = array_fill( 0, BoundedDownloader::MAX_REDIRECTS + 1, self::redirect( 'https://github.com/a/p.zip' ) );
		$this->assert_refused( InstallRefused::DOWNLOAD_FAILED, fn () => $this->downloader( $loop )->download( 'https://github.com/a/p.zip', $this->file, 100 ) );
		self::assertCount( BoundedDownloader::MAX_REDIRECTS + 1, $this->calls );
	}

	public function test_redirection_sans_adresse(): void {
		$this->assert_refused(
			InstallRefused::DOWNLOAD_FAILED,
			fn () => $this->downloader( [ self::redirect( '' ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
	}

	public function test_taille_recue_superieure_a_la_limite(): void {
		$this->assert_refused(
			InstallRefused::TOO_LARGE,
			fn () => $this->downloader( [ self::ok( str_repeat( 'x', 500 ) ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertSame( 101, filesize( $this->file ), 'Le transport n’a gardé que limite + 1 octets' );
	}

	public function test_taille_exactement_a_la_limite_acceptee(): void {
		self::assertSame( 100, $this->downloader( [ self::ok( str_repeat( 'x', 100 ) ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 ) );
	}

	public function test_taille_annoncee_superieure_a_la_limite(): void {
		$this->assert_refused(
			InstallRefused::TOO_LARGE,
			fn () => $this->downloader( [ self::ok( 'petit', [ 'content-length' => '999999' ] ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
	}

	public function test_erreur_reseau(): void {
		$e = $this->assert_refused(
			InstallRefused::DOWNLOAD_FAILED,
			fn () => $this->downloader( [ new \WP_Error( 'http_request_failed', 'cURL error 28: timed out for https://github.com/a/p.zip?token=SECRET' ) ] )->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertStringNotContainsString( 'SECRET', $e->getMessage() );
	}

	public function test_reponse_non_200(): void {
		$e = $this->assert_refused(
			InstallRefused::DOWNLOAD_FAILED,
			fn () => $this->downloader(
				[
					[
						'response' => [ 'code' => 404 ],
						'headers' => [],
					],
				]
			)->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertStringContainsString( '404', $e->getMessage() );
	}

	public function test_reponse_400_jamais_ecrite_http_400(): void {
		$e = $this->assert_refused(
			InstallRefused::DOWNLOAD_FAILED,
			fn () => $this->downloader(
				[
					[
						'response' => [ 'code' => 400 ],
						'headers'  => [],
					],
				]
			)->download( 'https://github.com/a/p.zip', $this->file, 100 )
		);
		self::assertStringContainsString( '400', $e->getMessage() );
		self::assertStringNotContainsString( 'HTTP 400', $e->getMessage() );
	}

	public function test_source_initiale_revalidee(): void {
		$this->assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, fn () => $this->downloader( [] )->download( 'http://github.com/a/p.zip', $this->file, 100 ) );
		self::assertCount( 0, $this->calls );
	}

	public function test_delai_partage_entre_les_sauts(): void {
		$now        = 0.0;
		$policy     = new SourcePolicy( SourcePolicy::DEFAULT_HOSTS, static fn (): array => [ '140.82.121.3' ] );
		$timeouts   = [];
		$downloader = new BoundedDownloader(
			$policy,
			static function ( string $url, array $args ) use ( &$now, &$timeouts ) {
				unset( $url );
				$timeouts[] = $args['timeout'];
				$now       += 30.0;
				return 1 === count( $timeouts ) ? self::redirect( 'https://github.com/b.zip' ) : self::ok( 'Z' )( $args );
			},
			static function () use ( &$now ): float {
				return $now;
			}
		);
		$downloader->download( 'https://github.com/a.zip', $this->file, 100 );
		self::assertEqualsWithDelta( (float) BoundedDownloader::TIMEOUT_SECONDS, $timeouts[0], 0.001 );
		self::assertEqualsWithDelta( (float) BoundedDownloader::TIMEOUT_SECONDS - 30.0, $timeouts[1], 0.001 );
	}

	public function test_delai_epuise(): void {
		$now        = 0.0;
		$policy     = new SourcePolicy( SourcePolicy::DEFAULT_HOSTS, static fn (): array => [ '140.82.121.3' ] );
		$downloader = new BoundedDownloader(
			$policy,
			static function () use ( &$now ) {
				$now += (float) BoundedDownloader::TIMEOUT_SECONDS;
				return self::redirect( 'https://github.com/b.zip' );
			},
			static function () use ( &$now ): float {
				return $now;
			}
		);
		$this->assert_refused( InstallRefused::DOWNLOAD_FAILED, fn () => $downloader->download( 'https://github.com/a.zip', $this->file, 100 ) );
	}
}
