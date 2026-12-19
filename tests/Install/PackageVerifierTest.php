<?php
/**
 * Vérification du paquet téléchargé : empreinte d'abord, puis contenu de l'archive.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\PackageVerifier;

/**
 * @requires extension zip
 */
final class PackageVerifierTest extends InstallTestCase {

	/** @var list<string> */
	private array $files = [];

	protected function tearDown(): void {
		foreach ( $this->files as $file ) {
			if ( is_file( $file ) ) {
				unlink( $file );
			}
		}
		parent::tearDown();
	}

	/**
	 * @param array<string, string> $entries Nom d'entrée => contenu.
	 */
	private function zip( array $entries ): string {
		$path          = (string) tempnam( sys_get_temp_dir(), 'g2rd-zip-test' );
		$this->files[] = $path;
		$zip           = new \ZipArchive();
		self::assertTrue( $zip->open( $path, \ZipArchive::OVERWRITE ) );
		foreach ( $entries as $name => $content ) {
			$zip->addFromString( $name, $content );
		}
		$zip->close();

		// Le nom stocké doit être celui voulu : sinon un test de refus passerait pour une autre raison.
		self::assertTrue( $zip->open( $path, \ZipArchive::RDONLY ) );
		$stored = [];
		for ( $i = 0; $i < $zip->count(); $i++ ) {
			$stored[] = (string) $zip->getNameIndex( $i );
		}
		$zip->close();
		self::assertSame( array_map( 'strval', array_keys( $entries ) ), $stored );
		return $path;
	}

	private static function sha( string $path ): string {
		return (string) hash_file( 'sha256', $path );
	}

	private static function assert_refused( string $code, callable $action ): void {
		try {
			$action();
			self::fail( 'Refus attendu : ' . $code );
		} catch ( InstallRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
		}
	}

	public function test_archive_valide_rend_son_dossier_racine(): void {
		$zip = $this->zip(
			[
				'premium/premium.php'  => '<?php // Plugin Name: Premium',
				'premium/inc/a.php'    => '<?php',
				'premium/'             => '',
			]
		);
		self::assertSame( 'premium', ( new PackageVerifier() )->verify( $zip, self::sha( $zip ), null ) );
		self::assertSame( 'premium', ( new PackageVerifier() )->verify( $zip, strtoupper( self::sha( $zip ) ), 'premium' ) );
	}

	public function test_empreinte_differente_refusee_avant_d_ouvrir_l_archive(): void {
		// Un fichier qui n'est même pas une archive : avec la mauvaise empreinte, le refus doit
		// être « empreinte », preuve qu'il n'a pas été ouvert.
		$path          = (string) tempnam( sys_get_temp_dir(), 'g2rd-zip-test' );
		$this->files[] = $path;
		file_put_contents( $path, 'pas une archive' );
		self::assert_refused( InstallRefused::HASH_MISMATCH, static fn () => ( new PackageVerifier() )->verify( $path, str_repeat( 'a', 64 ), null ) );
	}

	public function test_empreinte_d_une_archive_valide_mais_modifiee(): void {
		$zip = $this->zip( [ 'premium/premium.php' => '<?php' ] );
		$sha = self::sha( $zip );
		file_put_contents( $zip, 'x', FILE_APPEND );
		self::assert_refused( InstallRefused::HASH_MISMATCH, static fn () => ( new PackageVerifier() )->verify( $zip, $sha, null ) );
	}

	public function test_fichier_qui_n_est_pas_une_archive(): void {
		$path          = (string) tempnam( sys_get_temp_dir(), 'g2rd-zip-test' );
		$this->files[] = $path;
		file_put_contents( $path, 'pas une archive' );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier() )->verify( $path, self::sha( $path ), null ) );
	}

	/**
	 * @return array<string, array{0: array<string, string>}>
	 */
	public static function archives_piegees(): array {
		return [
			'remontée relative'      => [
				[
					'premium/a.php' => '1',
					'../evil.php' => '2',
				],
			],
			'remontée dans le dossier' => [ [ 'premium/../../evil.php' => '2' ] ],
			'chemin absolu'          => [
				[
					'premium/a.php' => '1',
					'/etc/evil.php' => '2',
				],
			],
			'lecteur windows'        => [ [ 'C:/evil.php' => '2' ] ],
			'barre inverse'          => [ [ 'premium\\..\\..\\evil.php' => '2' ] ],
			'deux dossiers racine'   => [
				[
					'premium/a.php' => '1',
					'autre/b.php' => '2',
				],
			],
			'fichier à la racine'    => [ [ 'premium.php' => '<?php' ] ],
			'fichier racine en plus' => [
				[
					'premium/a.php' => '1',
					'readme.txt' => '2',
				],
			],
			'racine invalide'        => [ [ '.hidden/a.php' => '1' ] ],
			'__MACOSX avec remontée' => [
				[
					'premium/a.php'        => '1',
					'__MACOSX/../evil.php' => '2',
				],
			],
			'__MACOSX remontée profonde' => [
				[
					'premium/a.php'                   => '1',
					'__MACOSX/premium/../../evil.php' => '2',
				],
			],
			// WordPress ne saute que le préfixe exact « __MACOSX/ » : avec une barre inverse, il extrairait l'entrée.
			'__MACOSX barre inverse' => [
				[
					'premium/a.php'     => '1',
					'__MACOSX\\evil.php' => '2',
				],
			],
			'__macosx en minuscules' => [
				[
					'premium/a.php'     => '1',
					'__macosx/evil.php' => '2',
				],
			],
			'seulement __MACOSX'     => [
				[
					'__MACOSX/'           => '',
					'__MACOSX/._premium'  => 'x',
				],
			],
			// WordPress ne l'ignore pas : il verrait deux entrées à la racine et n'installerait pas le dossier.
			'.DS_Store à la racine'  => [
				[
					'premium/a.php' => '1',
					'.DS_Store'     => 'x',
				],
			],
		];
	}

	public function test_archive_du_finder_avec_macosx_et_ds_store_acceptee(): void {
		$zip = $this->zip(
			[
				'premium/'                    => '',
				'premium/premium.php'         => '<?php // Plugin Name: Premium',
				'premium/.DS_Store'           => 'x',
				'__MACOSX/'                   => '',
				'__MACOSX/._premium'          => 'x',
				'__MACOSX/.DS_Store'          => 'x',
				'__MACOSX/premium/._premium.php' => 'x',
			]
		);
		self::assertSame( 'premium', ( new PackageVerifier() )->verify( $zip, self::sha( $zip ), null ) );
		self::assertSame( 'premium', ( new PackageVerifier() )->verify( $zip, self::sha( $zip ), 'premium' ) );
	}

	public function test_les_entrees_macosx_comptent_dans_les_limites(): void {
		$zip = $this->zip(
			[
				'premium/a.php'          => '1',
				'__MACOSX/premium/._a'   => '2',
				'__MACOSX/premium/._b'   => str_repeat( 'b', 5000 ),
			]
		);
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier( 2 ) )->verify( $zip, self::sha( $zip ), null ) );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier( 100, 4000 ) )->verify( $zip, self::sha( $zip ), null ) );
		self::assertSame( 'premium', ( new PackageVerifier( 3, 6000 ) )->verify( $zip, self::sha( $zip ), null ) );
	}

	/**
	 * @dataProvider archives_piegees
	 * @param array<string, string> $entries
	 */
	public function test_archive_piegee_refusee( array $entries ): void {
		$zip = $this->zip( $entries );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier() )->verify( $zip, self::sha( $zip ), null ) );
	}

	public function test_archive_vide(): void {
		$path          = (string) tempnam( sys_get_temp_dir(), 'g2rd-zip-test' );
		$this->files[] = $path;
		// Archive ZIP vide : seule la fin du répertoire central (22 octets).
		file_put_contents( $path, "PK\x05\x06" . str_repeat( "\0", 18 ) );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier() )->verify( $path, self::sha( $path ), null ) );
	}

	public function test_dossier_racine_different_du_slug_demande(): void {
		$zip = $this->zip( [ 'premium/premium.php' => '<?php' ] );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier() )->verify( $zip, self::sha( $zip ), 'autre' ) );
	}

	public function test_trop_d_entrees(): void {
		$zip = $this->zip(
			[
				'premium/a.php' => '1',
				'premium/b.php' => '2',
				'premium/c.php' => '3',
			]
		);
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier( 2 ) )->verify( $zip, self::sha( $zip ), null ) );
	}

	public function test_trop_volumineuse_une_fois_decompressee(): void {
		$zip = $this->zip( [ 'premium/a.txt' => str_repeat( 'a', 5000 ) ] );
		self::assert_refused( InstallRefused::ARCHIVE_INVALID, static fn () => ( new PackageVerifier( 100, 4000 ) )->verify( $zip, self::sha( $zip ), null ) );
	}
}
