<?php
/**
 * Dossier d'une restauration (plan M4, R2-3, D-M4-6) : créé en 0700 dans le dossier privé, jamais à
 * travers un lien, nettoyé sans toucher à `rp/` ni aux fichiers étrangers.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use G2RD\Connector\Tests\Backup\Support\LiensSurDisque;
use G2RD\Connector\Tests\TestCase;

final class RestoreDirTest extends TestCase {

	use DossierDeTravailTemporaire;
	use LiensSurDisque;

	private const ID = 'abcdef0123456789abcdef0123456789';

	private string $prive = '';

	protected function setUp(): void {
		parent::setUp();
		$this->prive = $this->preparer_dossier_de_travail();
	}

	protected function tearDown(): void {
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	public function test_le_dossier_est_cree_dans_le_dossier_prive(): void {
		$dir = RestoreDir::for( self::ID );

		self::assertSame( WorkDir::private_dir() . '/restore/' . self::ID, $dir );
		self::assertDirectoryExists( $dir );
		self::assertDirectoryExists( $dir . '/f' );
		self::assertSame( $dir, RestoreDir::for( self::ID ), 'idempotent' );
		self::assertSame( $dir . '/f/000000123', RestoreDir::blob( $dir, 123 ) );
	}

	public function test_un_identifiant_qui_n_est_pas_32_hex_est_refuse(): void {
		foreach ( [ '', 'abc', str_repeat( 'A', 32 ), '../' . str_repeat( 'a', 29 ), str_repeat( 'a', 33 ) ] as $id ) {
			try {
				RestoreDir::for( $id );
				self::fail( 'Refus attendu pour ' . $id );
			} catch ( RestoreRefused $e ) {
				self::assertSame( RestoreRefused::INVALID_PAYLOAD, $e->reason_code() );
			}
		}
	}

	public function test_un_lien_a_la_place_de_restore_est_refuse_sans_rien_ecrire_au_bout(): void {
		$cible = $this->racine_de_travail . '-ailleurs';
		mkdir( $cible );
		self::lien_vers_un_dossier_ou_ignorer( $cible, $this->prive . '/restore' );
		try {
			RestoreDir::for( self::ID );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DIR_UNAVAILABLE, $e->reason_code() );
		} finally {
			self::retirer_lien( $this->prive . '/restore' );
		}
		self::assertSame( [], self::contenu( $cible ), 'rien n\'est écrit à la cible du lien' );
		rmdir( $cible );
	}

	public function test_un_lien_a_la_place_du_dossier_de_la_restauration_est_refuse(): void {
		mkdir( $this->prive . '/restore' );
		$cible = $this->racine_de_travail . '-ailleurs';
		mkdir( $cible );
		self::lien_vers_un_dossier_ou_ignorer( $cible, $this->prive . '/restore/' . self::ID );
		try {
			RestoreDir::for( self::ID );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DIR_UNAVAILABLE, $e->reason_code() );
		} finally {
			self::retirer_lien( $this->prive . '/restore/' . self::ID );
		}
		self::assertSame( [], self::contenu( $cible ) );
		rmdir( $cible );
	}

	public function test_remove_ne_retire_que_les_noms_du_module_et_jamais_rp(): void {
		$dir    = RestoreDir::for( self::ID );
		$backup = str_repeat( 'b', 32 );
		foreach ( [ 'index-' . $backup . '.bin', 'seg-' . $backup . '-1.g2bk', 'manifest-' . $backup . '.jsonl', 'staged.jsonl', 'probe-3-a', 'f/000000001' ] as $name ) {
			file_put_contents( $dir . '/' . $name, 'x' );
		}
		mkdir( $dir . '/rp' );
		file_put_contents( $dir . '/rp/point-de-retour', 'precieux' );
		file_put_contents( $dir . '/etranger.txt', 'a moi' );

		RestoreDir::remove( self::ID );

		self::assertSame( [ 'etranger.txt', 'rp' ], self::contenu( $dir ), 'ni rp/ ni un fichier étranger' );
		self::assertSame( 'precieux', file_get_contents( $dir . '/rp/point-de-retour' ) );
		self::assertDirectoryExists( $dir, 'le dossier reste tant qu\'il n\'est pas vide' );
	}

	public function test_remove_retire_les_reports_scelles_de_la_passe_db_et_leurs_temporaires(): void {
		$dir    = RestoreDir::for( self::ID );
		$backup = str_repeat( 'b', 32 );
		foreach ( [ 'dbcarry-' . $backup . '-1.bin', 'dbcarry-' . $backup . '-12.bin', 'dbcarry-' . $backup . '-2.bin.0123456789abcdef.tmp' ] as $name ) {
			file_put_contents( $dir . '/' . $name, 'scelle' );
		}
		file_put_contents( $dir . '/dbcarry-' . $backup . '-x.bin', 'nom étranger' );

		RestoreDir::remove( self::ID );

		self::assertSame( [ 'dbcarry-' . $backup . '-x.bin' ], self::contenu( $dir ), 'seuls les noms du module sont retirés' );
	}

	public function test_remove_efface_le_dossier_quand_il_ne_reste_que_les_noms_du_module(): void {
		$dir = RestoreDir::for( self::ID );
		file_put_contents( $dir . '/staged.jsonl', 'x' );
		file_put_contents( RestoreDir::blob( $dir, 7 ), 'x' );

		RestoreDir::remove( self::ID );

		self::assertDirectoryDoesNotExist( $dir );
		RestoreDir::remove( 'pas-un-identifiant' ); // sans effet, sans erreur.
	}

	public function test_remove_ne_suit_pas_un_lien_pose_a_la_place_du_dossier_f(): void {
		$dir   = RestoreDir::for( self::ID );
		$cible = $this->racine_de_travail . '-ailleurs';
		mkdir( $cible );
		file_put_contents( $cible . '/000000001', 'ailleurs' );
		rmdir( $dir . '/f' );
		self::lien_vers_un_dossier_ou_ignorer( $cible, $dir . '/f' );

		RestoreDir::remove( self::ID );

		self::assertFileExists( $cible . '/000000001', 'le fichier de la cible du lien est intact' );
		self::retirer_lien( $dir . '/f' );
		unlink( $cible . '/000000001' );
		rmdir( $cible );
	}

	public function test_free_bytes_rend_un_entier_ou_null(): void {
		$libre = RestoreDir::free_bytes( $this->prive );

		self::assertTrue( null === $libre || $libre > 0 );
	}
}
