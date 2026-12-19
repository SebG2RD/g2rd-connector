<?php
/**
 * Orchestration de install_plugin_url / install_theme_url : droits du site, ordre des étapes,
 * nettoyage du fichier temporaire dans tous les cas, branchement dans CommandExecutor.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\CommandRuns\AsyncCommands;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Install\InstallFromUrlCommand;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\InstallRequest;
use G2RD\Connector\Install\PackageInstaller;
use G2RD\Connector\Install\PackageVerifier;
use G2RD\Connector\Rest\SnapshotController;

/**
 * @requires extension zip
 */
final class InstallFromUrlCommandTest extends InstallTestCase {

	private string $tmp = '';

	/** @var list<string> */
	private array $steps = [];

	private string $zip_body = '';

	protected function setUp(): void {
		parent::setUp();
		$this->steps = [];
		$this->tmp   = (string) tempnam( sys_get_temp_dir(), 'g2rd-cmd-test' );
		Functions\when( 'wp_tempnam' )->justReturn( $this->tmp );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				unlink( $file );
			}
		);

		$zip_path = (string) tempnam( sys_get_temp_dir(), 'g2rd-cmd-zip' );
		$zip      = new \ZipArchive();
		$zip->open( $zip_path, \ZipArchive::OVERWRITE );
		$zip->addFromString( 'premium/premium.php', '<?php' );
		$zip->close();
		$this->zip_body = (string) file_get_contents( $zip_path );
		unlink( $zip_path );
	}

	protected function tearDown(): void {
		if ( is_file( $this->tmp ) ) {
			unlink( $this->tmp );
		}
		parent::tearDown();
	}

	/**
	 * @param \Closure(string, string): mixed|null $upgrade
	 */
	private function command( bool $site_allows = true, ?\Closure $upgrade = null ): InstallFromUrlCommand {
		return new InstallFromUrlCommand(
			function ( InstallRequest $request, string $destination ): int {
				$this->steps[] = 'download:' . $request->type . ':' . $request->max_bytes;
				file_put_contents( $destination, $this->zip_body );
				return strlen( $this->zip_body );
			},
			new PackageVerifier(),
			new PackageInstaller(
				sys_get_temp_dir() . '/g2rd-cmd-test-absent-plugins',
				sys_get_temp_dir() . '/g2rd-cmd-test-absent-themes',
				$upgrade ?? function ( string $type, string $zip ): bool {
					$this->steps[] = 'install:' . $type . ':' . ( is_file( $zip ) ? 'local' : 'absent' );
					return true;
				}
			),
			static fn (): bool => $site_allows
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function payload( ?string $sha = null ): array {
		return [
			'url'       => 'https://github.com/a/releases/download/v1/premium.zip',
			'sha256'    => $sha ?? hash( 'sha256', $this->zip_body ),
			'activate'  => false,
			'max_bytes' => 5000,
		];
	}

	public function test_installation_complete_et_fichier_temporaire_supprime(): void {
		Functions\when( 'get_plugins' )->justReturn( [ 'premium.php' => [ 'Version' => '1.2.3' ] ] );
		Functions\when( 'wp_clean_plugins_cache' )->justReturn( null );

		$result = $this->command()->run( 'install_plugin_url', $this->payload() );

		self::assertSame( [ 'download:plugin:5000', 'install:plugin:local' ], $this->steps );
		self::assertSame( '1.2.3', $result['version_after'] );
		self::assertSame( 'premium/premium.php', $result['file'] );
		self::assertSame( hash( 'sha256', $this->zip_body ), $result['sha256'] );
		self::assertSame( strlen( $this->zip_body ), $result['bytes'] );
		self::assertFileDoesNotExist( $this->tmp );
	}

	public function test_empreinte_erronee_rien_installe_et_fichier_supprime(): void {
		try {
			$this->command()->run( 'install_theme_url', $this->payload( str_repeat( 'b', 64 ) ) );
			self::fail( 'Refus attendu' );
		} catch ( InstallRefused $e ) {
			self::assertSame( InstallRefused::HASH_MISMATCH, $e->reason_code() );
		}
		self::assertSame( [ 'download:theme:5000' ], $this->steps );
		self::assertFileDoesNotExist( $this->tmp );
	}

	public function test_exception_de_wordpress_fichier_supprime_quand_meme(): void {
		try {
			$this->command(
				true,
				static function (): bool {
					throw new \RuntimeException( 'boom' );
				}
			)->run( 'install_plugin_url', $this->payload() );
			self::fail( 'Exception attendue' );
		} catch ( \RuntimeException $e ) {
			self::assertSame( 'boom', $e->getMessage() );
		}
		self::assertFileDoesNotExist( $this->tmp );
	}

	public function test_site_qui_interdit_les_modifications_de_fichiers_rien_telecharge(): void {
		try {
			$this->command( false )->run( 'install_plugin_url', $this->payload() );
			self::fail( 'Refus attendu' );
		} catch ( InstallRefused $e ) {
			self::assertSame( InstallRefused::NOT_ALLOWED, $e->reason_code() );
		}
		self::assertSame( [], $this->steps );
	}

	public function test_charge_invalide_rien_telecharge(): void {
		try {
			$this->command()->run( 'install_plugin_url', [ 'url' => 'https://github.com/x.zip' ] );
			self::fail( 'Refus attendu' );
		} catch ( InstallRefused $e ) {
			self::assertSame( InstallRefused::INVALID_REQUEST, $e->reason_code() );
		}
		self::assertSame( [], $this->steps );
	}

	public function test_fichier_temporaire_impossible(): void {
		Functions\when( 'wp_tempnam' )->justReturn( '' );
		try {
			$this->command()->run( 'install_plugin_url', $this->payload() );
			self::fail( 'Refus attendu' );
		} catch ( InstallRefused $e ) {
			self::assertSame( InstallRefused::NOT_ALLOWED, $e->reason_code() );
		}
		self::assertSame( [], $this->steps );
	}

	public function test_capacite_selon_le_site(): void {
		self::assertTrue( InstallFromUrlCommand::available( static fn (): bool => true ) );
		self::assertFalse( InstallFromUrlCommand::available( static fn (): bool => false ) );
		// Doublure par défaut des tests (faux, comme DISALLOW_FILE_MODS) : non annoncée.
		self::assertFalse( InstallFromUrlCommand::available() );
	}

	public function test_capacite_annoncee_dans_l_inventaire_quand_le_site_le_permet(): void {
		Functions\when( 'get_filesystem_method' )->justReturn( 'ftpext' );
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( true );
		self::assertContains( InstallFromUrlCommand::CAPABILITY, ( new SnapshotController() )->capabilities( static fn (): bool => false ) );
	}

	public function test_capacite_absente_quand_les_modifications_sont_interdites(): void {
		Functions\when( 'get_filesystem_method' )->justReturn( 'ftpext' );
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );
		self::assertNotContains( InstallFromUrlCommand::CAPABILITY, ( new SnapshotController() )->capabilities( static fn (): bool => false ) );
	}

	public function test_commandes_branchees_signees_et_admises_en_arriere_plan(): void {
		foreach ( array_keys( InstallFromUrlCommand::COMMANDS ) as $command ) {
			self::assertContains( $command, CommandExecutor::ALLOWED );
			self::assertContains( $command, CommandExecutor::SIGNED_ONLY, 'Jamais sans signature' );
			self::assertContains( $command, AsyncCommands::ADMITTED );
		}
		self::assertSame( [ 'install_plugin_url', 'install_theme_url' ], array_keys( InstallFromUrlCommand::COMMANDS ) );
	}

	public function test_refus_rendu_par_l_executeur_avec_son_code(): void {
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		$outcome = CommandExecutor::run( 'install_plugin_url', $this->payload() );

		self::assertIsArray( $outcome );
		self::assertSame( 'failed', $outcome['status'] );
		self::assertSame( InstallRefused::NOT_ALLOWED, $outcome['error_code'] ?? null );
		self::assertNotSame( '', $outcome['error'] ?? '' );
	}
}
