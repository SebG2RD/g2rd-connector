<?php
/**
 * Installation du paquet vérifié : refus d'écraser, upgrader WordPress simulé, activation.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\InstallRequest;
use G2RD\Connector\Install\PackageInstaller;

final class PackageInstallerTest extends InstallTestCase {

	private string $base = '';

	/** @var list<array{type: string, zip: string}> */
	private array $upgrades = [];

	protected function setUp(): void {
		parent::setUp();
		$this->base = sys_get_temp_dir() . '/g2rd-installer-test-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->base . '/plugins', 0777, true );
		mkdir( $this->base . '/themes', 0777, true );
		$this->upgrades = [];
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( null );
		Functions\when( 'wp_clean_themes_cache' )->justReturn( null );
	}

	protected function tearDown(): void {
		$this->remove( $this->base );
		parent::tearDown();
	}

	private function remove( string $path ): void {
		if ( is_dir( $path ) ) {
			foreach ( (array) scandir( $path ) as $item ) {
				if ( '.' !== $item && '..' !== $item ) {
					$this->remove( $path . '/' . $item );
				}
			}
			rmdir( $path );
		} elseif ( is_file( $path ) ) {
			unlink( $path );
		}
	}

	/**
	 * @param mixed $result Ce que rend l'upgrader.
	 */
	private function installer( $result = true, bool $creates = true ): PackageInstaller {
		return new PackageInstaller(
			$this->base . '/plugins',
			$this->base . '/themes',
			function ( string $type, string $zip ) use ( $result, $creates ) {
				$this->upgrades[] = [
					'type' => $type,
					'zip'  => $zip,
				];
				if ( $creates && true === $result ) {
					$dir = $this->base . ( 'theme' === $type ? '/themes/premium' : '/plugins/premium' );
					mkdir( $dir );
				}
				return $result;
			}
		);
	}

	private static function request( string $type, bool $activate = false ): InstallRequest {
		return InstallRequest::from_payload(
			$type,
			[
				'url'      => 'https://github.com/a/p.zip',
				'sha256'   => str_repeat( 'a', 64 ),
				'activate' => $activate,
			]
		);
	}

	private static function assert_refused( string $code, callable $action ): InstallRefused {
		try {
			$action();
		} catch ( InstallRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
			return $e;
		}
		self::fail( 'Refus attendu : ' . $code );
	}

	public function test_extension_installee_depuis_le_paquet_local(): void {
		Functions\when( 'get_plugins' )->alias( static fn ( $folder = '' ) => '/premium' === $folder ? [ 'premium.php' => [ 'Version' => '2.4.0' ] ] : [] );

		$result = $this->installer()->install( self::request( 'plugin' ), '/tmp/verified.zip', 'premium' );

		self::assertSame(
			[
				[
					'type' => 'plugin',
					'zip' => '/tmp/verified.zip',
				],
			],
			$this->upgrades
		);
		self::assertSame( 'plugin', $result['type'] );
		self::assertSame( 'premium', $result['slug'] );
		self::assertSame( 'premium/premium.php', $result['file'] );
		self::assertSame( '2.4.0', $result['version_after'] );
		self::assertFalse( $result['activate_requested'] );
		self::assertFalse( $result['activated'] );
		self::assertNull( $result['activation'] );
	}

	public function test_extension_deja_installee_refusee_sans_appeler_wordpress(): void {
		mkdir( $this->base . '/plugins/premium' );
		$e = self::assert_refused( InstallRefused::ALREADY_INSTALLED, fn () => $this->installer()->install( self::request( 'plugin' ), '/tmp/v.zip', 'premium' ) );
		self::assertSame( [], $this->upgrades );
		self::assertStringContainsString( 'mise à jour', $e->getMessage() );
	}

	public function test_fichier_du_meme_nom_a_la_racine_des_extensions_refuse(): void {
		file_put_contents( $this->base . '/plugins/premium', '<?php' );
		self::assert_refused( InstallRefused::ALREADY_INSTALLED, fn () => $this->installer()->install( self::request( 'plugin' ), '/tmp/v.zip', 'premium' ) );
	}

	public function test_theme_deja_installe_refuse(): void {
		mkdir( $this->base . '/themes/premium' );
		self::assert_refused( InstallRefused::ALREADY_INSTALLED, fn () => $this->installer()->install( self::request( 'theme' ), '/tmp/v.zip', 'premium' ) );
		self::assertSame( [], $this->upgrades );
	}

	public function test_echec_de_wordpress_rendu_filtre(): void {
		$e = self::assert_refused(
			InstallRefused::FAILED,
			fn () => $this->installer( new \WP_Error( 'incompatible_archive_no_plugins', 'No valid plugins were found in /home/u123/tmp/x.zip' ) )->install( self::request( 'plugin' ), '/tmp/v.zip', 'premium' )
		);
		self::assertStringNotContainsString( '/home/u123', $e->getMessage() );
	}

	public function test_resultat_ni_vrai_ni_erreur_est_un_echec(): void {
		self::assert_refused( InstallRefused::FAILED, fn () => $this->installer( false )->install( self::request( 'theme' ), '/tmp/v.zip', 'premium' ) );
		self::assert_refused( InstallRefused::FAILED, fn () => $this->installer( null )->install( self::request( 'theme' ), '/tmp/v.zip', 'premium' ) );
	}

	public function test_extension_activee_a_la_demande_par_le_bac_a_sable(): void {
		Functions\when( 'get_plugins' )->justReturn( [ 'premium.php' => [ 'Version' => '1.0' ] ] );
		Functions\when( 'is_plugin_active' )->justReturn( false );
		Functions\expect( 'activate_plugin' )->once()->with( 'premium/premium.php', '', false, false )->andReturn( null );

		$result = $this->installer()->install( self::request( 'plugin', true ), '/tmp/v.zip', 'premium' );

		self::assertTrue( $result['activate_requested'] );
		self::assertTrue( $result['activated'] );
		self::assertSame( CommandExecutor::ACTIVATION_ACTIVE, $result['activation'] );
	}

	/**
	 * Un crochet d'activation qui appelle exit couperait le processus avant le finally de la
	 * commande : le paquet est déjà supprimé quand l'activation commence.
	 */
	public function test_paquet_supprime_apres_l_upgrader_et_avant_l_activation(): void {
		$zip = $this->base . '/paquet.zip';
		file_put_contents( $zip, 'PK' );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				unlink( $file );
			}
		);
		Functions\when( 'get_plugins' )->justReturn( [ 'premium.php' => [ 'Version' => '1.0' ] ] );
		Functions\when( 'is_plugin_active' )->justReturn( false );
		$present_a_l_activation = null;
		Functions\when( 'activate_plugin' )->alias(
			static function () use ( $zip, &$present_a_l_activation ) {
				$present_a_l_activation = file_exists( $zip );
				return null;
			}
		);

		$this->installer()->install( self::request( 'plugin', true ), $zip, 'premium' );

		self::assertSame( $zip, $this->upgrades[0]['zip'], 'WordPress reçoit le paquet local' );
		self::assertFalse( $present_a_l_activation );
		self::assertFileDoesNotExist( $zip );
	}

	public function test_paquet_supprime_meme_si_l_upgrader_echoue(): void {
		$zip = $this->base . '/paquet.zip';
		file_put_contents( $zip, 'PK' );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				unlink( $file );
			}
		);

		self::assert_refused( InstallRefused::FAILED, fn () => $this->installer( false )->install( self::request( 'theme' ), $zip, 'premium' ) );
		self::assertFileDoesNotExist( $zip );
	}

	/**
	 * Theme_Upgrader::install() ajoute lui-même check_parent_theme_filter (priorité 10), qui
	 * téléchargerait un parent manquant depuis wordpress.org, hors empreinte et hors liste
	 * d'hôtes : le crochet posé avant (priorité 9) le retire pendant l'installation.
	 * La doublure $upgrade des autres tests contourne run_upgrader() : seul ce test le couvre.
	 */
	public function test_telechargement_du_theme_parent_retire_pendant_l_installation(): void {
		$upgrader = new \Theme_Upgrader( new \stdClass() );
		add_filter( 'upgrader_post_install', [ $upgrader, 'check_parent_theme_filter' ], 10, 3 );

		$skip = PackageInstaller::without_parent_download( $upgrader );

		self::assertSame( 'réponse', $skip( 'réponse' ), 'la réponse de l’installation passe telle quelle' );
		self::assertFalse( has_filter( 'upgrader_post_install', [ $upgrader, 'check_parent_theme_filter' ] ) );
	}

	public function test_activation_ratee_ne_fait_pas_echouer_l_installation(): void {
		Functions\when( 'get_plugins' )->justReturn( [ 'premium.php' => [ 'Version' => '1.0' ] ] );
		Functions\when( 'is_plugin_active' )->justReturn( false );
		Functions\when( 'activate_plugin' )->justReturn( new \WP_Error( 'plugin_invalid', 'invalid' ) );

		$result = $this->installer()->install( self::request( 'plugin', true ), '/tmp/v.zip', 'premium' );

		self::assertSame( '1.0', $result['version_after'] );
		self::assertFalse( $result['activated'] );
		self::assertSame( CommandExecutor::ACTIVATION_INVALID, $result['activation'] );
	}

	public function test_extension_sans_fichier_principal_echec(): void {
		Functions\when( 'get_plugins' )->justReturn( [] );
		self::assert_refused( InstallRefused::FAILED, fn () => $this->installer()->install( self::request( 'plugin' ), '/tmp/v.zip', 'premium' ) );
	}

	public function test_theme_installe_et_active_a_la_demande(): void {
		Functions\when( 'wp_get_theme' )->alias( static fn ( string $stylesheet ) => new \WP_Theme( $stylesheet, [ 'Version' => '3.1' ] ) );
		Functions\expect( 'switch_theme' )->once()->with( 'premium' );
		Functions\when( 'get_stylesheet' )->justReturn( 'premium' );

		$result = $this->installer()->install( self::request( 'theme', true ), '/tmp/v.zip', 'premium' );

		self::assertSame( 'premium', $result['stylesheet'] );
		self::assertArrayNotHasKey( 'file', $result );
		self::assertSame( '3.1', $result['version_after'] );
		self::assertTrue( $result['activated'] );
		self::assertSame( 'activated', $result['activation'] );
	}

	public function test_theme_non_active_sans_demande(): void {
		Functions\when( 'wp_get_theme' )->alias( static fn ( string $stylesheet ) => new \WP_Theme( $stylesheet, [ 'Version' => '3.1' ] ) );
		Functions\expect( 'switch_theme' )->never();

		$result = $this->installer()->install( self::request( 'theme' ), '/tmp/v.zip', 'premium' );
		self::assertFalse( $result['activated'] );
	}

	/**
	 * @return array<string, array{0: \Closure(\WP_Theme): void}>
	 */
	public static function themes_non_activables(): array {
		return [
			'parent manquant' => [
				static function ( \WP_Theme $theme ): void {
					$theme->errors = new \WP_Error( 'theme_no_parent', 'parent manquant' );
				},
			],
			'non autorisé sur ce site' => [
				static function ( \WP_Theme $theme ): void {
					$theme->allowed = false;
				},
			],
		];
	}

	/**
	 * @dataProvider themes_non_activables
	 * @param \Closure(\WP_Theme): void $alter
	 */
	public function test_theme_casse_ou_interdit_jamais_active( \Closure $alter ): void {
		$theme = new \WP_Theme( 'premium', [ 'Version' => '3.1' ] );
		$alter( $theme );
		Functions\when( 'wp_get_theme' )->justReturn( $theme );
		Functions\expect( 'switch_theme' )->never();
		Functions\when( 'get_stylesheet' )->justReturn( 'twentytwentyfive' );

		$result = $this->installer()->install( self::request( 'theme', true ), '/tmp/v.zip', 'premium' );

		self::assertSame( '3.1', $result['version_after'] );
		self::assertFalse( $result['activated'] );
		self::assertSame( PackageInstaller::THEME_NOT_ACTIVATED, $result['activation'] );
	}

	public function test_theme_qui_ne_devient_pas_le_theme_actif(): void {
		Functions\when( 'wp_get_theme' )->alias( static fn ( string $stylesheet ) => new \WP_Theme( $stylesheet, [ 'Version' => '3.1' ] ) );
		Functions\when( 'switch_theme' )->justReturn( null );
		Functions\when( 'get_stylesheet' )->justReturn( 'twentytwentyfive' );

		$result = $this->installer()->install( self::request( 'theme', true ), '/tmp/v.zip', 'premium' );
		self::assertFalse( $result['activated'] );
		self::assertSame( 'theme_not_activated', $result['activation'] );
	}
}
