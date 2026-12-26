<?php
/**
 * Report scellé de la passe `db` (plan M4 R2-7 bis) : chiffré, authentifié, lié à la restauration, à la
 * sauvegarde, au prochain segment, à un compteur et au report précédent ; toute atteinte est un refus.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Restore\DbCarry;
use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

final class DbCarryTest extends TestCase {

	use DossierDeTravailTemporaire;

	private const RESTORE = 'a1b2c3d4e5f60123456789abcdef0123';

	private const OTHER_RESTORE = 'ffeeddccbbaa99887766554433221100';

	private const BACKUP = 'b0b1b2b3b4b5b6b7b8b9babbbcbdbebf';

	private const OTHER_BACKUP = '0123456789abcdef0123456789abcdef';

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->preparer_dossier_de_travail();
		$this->dir = RestoreDir::for( self::RESTORE );
	}

	protected function tearDown(): void {
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	private function carry( ?string $dir = null, ?Sodium $sodium = null ): DbCarry {
		return new DbCarry( $dir ?? $this->dir, $sodium ?? new Sodium() );
	}

	private static function secret(): string {
		return str_repeat( 'S', 32 );
	}

	private function fichier( string $backup, int $compteur ): string {
		return $this->dir . '/dbcarry-' . $backup . '-' . $compteur . '.bin';
	}

	private function assert_refus( string $code, \Closure $action, string $message = '' ): void {
		try {
			$action();
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code(), $message );
			return;
		}
		self::fail( 'Refus attendu : ' . $code . ' ' . $message );
	}

	public function test_aller_retour_et_ancre(): void {
		$carry  = $this->carry();
		$ancre  = $carry->seal( self::secret(), self::BACKUP, 3, null, 'état du dump' );

		self::assertSame( [ 'backup', 'next', 'counter', 'sha256', 'prev' ], array_keys( $ancre ) );
		self::assertSame( [ self::BACKUP, 3, 1, '' ], [ $ancre['backup'], $ancre['next'], $ancre['counter'], $ancre['prev'] ] );
		self::assertSame( hash_file( 'sha256', $this->fichier( self::BACKUP, 1 ) ), $ancre['sha256'] );
		self::assertSame( 'état du dump', $carry->open( self::secret(), self::BACKUP, $ancre ) );
	}

	public function test_le_clair_n_est_jamais_sur_le_disque(): void {
		$this->carry()->seal( self::secret(), self::BACKUP, 1, null, 'siteurl https://client.example/secret-xyz' );

		self::assertStringNotContainsString( 'secret-xyz', (string) file_get_contents( $this->fichier( self::BACKUP, 1 ) ) );
		self::assertStringNotContainsString( 'siteurl', (string) file_get_contents( $this->fichier( self::BACKUP, 1 ) ) );
	}

	#[Group( 'sodium-compat' )]
	public function test_moteur_compat(): void {
		\ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;
		$compat = new Sodium( static fn (): bool => false, static fn (): bool => true );
		$carry  = $this->carry( null, $compat );
		$ancre  = $carry->seal( self::secret(), self::BACKUP, 2, null, str_repeat( 'x', 4096 ) );

		self::assertSame( str_repeat( 'x', 4096 ), $carry->open( self::secret(), self::BACKUP, $ancre ) );
		// Les deux moteurs lisent les mêmes octets.
		self::assertSame( str_repeat( 'x', 4096 ), $this->carry()->open( self::secret(), self::BACKUP, $ancre ) );
	}

	public function test_la_chaine_avance_et_les_anciens_rapports_partent_a_l_ouverture_du_suivant(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'un' );
		$a2    = $carry->seal( self::secret(), self::BACKUP, 2, $a1, 'deux' );

		self::assertSame( [ 2, $a1['sha256'] ], [ $a2['counter'], $a2['prev'] ] );
		self::assertFileExists( $this->fichier( self::BACKUP, 1 ), 'le n°1 reste tant que le n°2 n\'est pas acquis (tranche tuée)' );
		self::assertSame( 'deux', $carry->open( self::secret(), self::BACKUP, $a2 ) );
		self::assertFileDoesNotExist( $this->fichier( self::BACKUP, 1 ), 'acquis : l\'ancien est retiré' );
		self::assertFileExists( $this->fichier( self::BACKUP, 2 ) );
	}

	public function test_ouvrir_un_rapport_ancien_retire_le_reliquat_d_une_tranche_tuee(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'un' );
		$carry->seal( self::secret(), self::BACKUP, 2, $a1, 'deux' ); // tranche tuée : l'état garde a1.

		self::assertSame( 'un', $carry->open( self::secret(), self::BACKUP, $a1 ) );
		self::assertFileDoesNotExist( $this->fichier( self::BACKUP, 2 ) );
		$a2 = $carry->seal( self::secret(), self::BACKUP, 2, $a1, 'deux' ); // la tranche refaite réécrit le n°2.
		self::assertSame( 'deux', $carry->open( self::secret(), self::BACKUP, $a2 ) );
	}

	public function test_deux_rapports_du_meme_clair_ont_un_nonce_et_une_cle_distincts(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'meme clair' );
		$octets_1 = (string) file_get_contents( $this->fichier( self::BACKUP, 1 ) );
		$carry->seal( self::secret(), self::BACKUP, 2, $a1, 'meme clair' );
		$octets_2 = (string) file_get_contents( $this->fichier( self::BACKUP, 2 ) );
		$a1b      = $carry->seal( self::secret(), self::BACKUP, 1, null, 'meme clair' );
		$octets_1b = (string) file_get_contents( $this->fichier( self::BACKUP, 1 ) );

		self::assertNotSame( substr( $octets_1, 0, Sodium::AEAD_NONCE_BYTES ), substr( $octets_2, 0, Sodium::AEAD_NONCE_BYTES ), 'nonce tiré au hasard' );
		self::assertNotSame( $octets_1, $octets_1b, 'même compteur, même clair : nonce neuf, chiffré neuf' );
		self::assertNotSame( $a1['sha256'], $a1b['sha256'] );
	}

	/** @return iterable<string, array{string}> */
	public static function atteintes(): iterable {
		yield 'un bit du chiffré' => [ 'bit' ];
		yield 'un bit du nonce' => [ 'nonce' ];
		yield 'tronqué' => [ 'tronque' ];
		yield 'prolongé' => [ 'prolonge' ];
		yield 'vide' => [ 'vide' ];
		yield 'fichier retiré' => [ 'retire' ];
		yield 'remplacé par un lien' => [ 'lien' ];
	}

	#[DataProvider( 'atteintes' )]
	public function test_report_altere_ou_absent_est_refuse_definitivement( string $atteinte ): void {
		$carry  = $this->carry();
		$ancre  = $carry->seal( self::secret(), self::BACKUP, 2, null, 'état' );
		$chemin = $this->fichier( self::BACKUP, 1 );
		$octets = (string) file_get_contents( $chemin );

		match ( $atteinte ) {
			'bit'      => file_put_contents( $chemin, substr_replace( $octets, chr( ord( $octets[40] ) ^ 1 ), 40, 1 ) ),
			'nonce'    => file_put_contents( $chemin, substr_replace( $octets, chr( ord( $octets[3] ) ^ 1 ), 3, 1 ) ),
			'tronque'  => file_put_contents( $chemin, substr( $octets, 0, -1 ) ),
			'prolonge' => file_put_contents( $chemin, $octets . 'x' ),
			'vide'     => file_put_contents( $chemin, '' ),
			'retire'   => unlink( $chemin ),
			'lien'     => $this->remplacer_par_un_lien( $chemin ),
		};

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::BACKUP, $ancre ), $atteinte );
	}

	private function remplacer_par_un_lien( string $chemin ): void {
		$cible = $chemin . '.cible';
		rename( $chemin, $cible );
		if ( ! @symlink( $cible, $chemin ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			copy( $cible, $chemin ); // pas de lien sur ce poste : le contrôle d'empreinte suffit à l'essai.
			file_put_contents( $chemin, 'autre chose' );
		}
	}

	public function test_report_rejoue_sous_une_ancre_neuve_est_refuse(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'ancien' );
		$a2    = $carry->seal( self::secret(), self::BACKUP, 2, $a1, 'récent' );
		// Le fichier n°2 est remplacé par l'ancien n°1 ; l'attaquant corrige aussi l'empreinte de l'ancre.
		copy( $this->fichier( self::BACKUP, 1 ), $this->fichier( self::BACKUP, 2 ) );
		$a2['sha256'] = $a1['sha256'];

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::BACKUP, $a2 ) );
	}

	public function test_report_rejoue_avec_l_ancre_d_origine_est_refuse_par_l_empreinte(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'ancien' );
		$a2    = $carry->seal( self::secret(), self::BACKUP, 2, $a1, 'récent' );
		copy( $this->fichier( self::BACKUP, 1 ), $this->fichier( self::BACKUP, 2 ) );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::BACKUP, $a2 ) );
	}

	/** @return iterable<string, array{string, int|string}> */
	public static function ancres_modifiees(): iterable {
		yield 'segment sauté (next + 1)' => [ 'next', 3 ];
		yield 'segment relu (next - 1)' => [ 'next', 1 ];
		yield 'compteur modifié' => [ 'counter', 2 ];
		yield 'report précédent inventé' => [ 'prev', str_repeat( 'ab', 32 ) ];
		yield 'empreinte modifiée' => [ 'sha256', str_repeat( 'cd', 32 ) ];
	}

	#[DataProvider( 'ancres_modifiees' )]
	public function test_ancre_modifiee_est_refusee( string $champ, int|string $valeur ): void {
		$carry         = $this->carry();
		$ancre         = $carry->seal( self::secret(), self::BACKUP, 2, null, 'état' );
		$ancre[ $champ ] = $valeur;
		if ( 'counter' === $champ ) { // même fichier posé sous le nom du compteur visé.
			copy( $this->fichier( self::BACKUP, 1 ), $this->fichier( self::BACKUP, 2 ) );
			$ancre['sha256'] = hash_file( 'sha256', $this->fichier( self::BACKUP, 2 ) );
		}

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::BACKUP, $ancre ), $champ );
	}

	public function test_next_modifie_avec_empreinte_juste_est_refuse_par_les_donnees_associees(): void {
		$carry = $this->carry();
		$ancre = $carry->seal( self::secret(), self::BACKUP, 2, null, 'état' );
		$ancre['next'] = 5; // l'empreinte du fichier reste juste : seule l'AAD peut l'arrêter.

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::BACKUP, $ancre ) );
	}

	public function test_report_d_une_autre_restauration_est_refuse(): void {
		$ancre = $this->carry()->seal( self::secret(), self::BACKUP, 1, null, 'état' );
		$autre = RestoreDir::for( self::OTHER_RESTORE );
		copy( $this->fichier( self::BACKUP, 1 ), $autre . '/dbcarry-' . self::BACKUP . '-1.bin' );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $this->carry( $autre )->open( self::secret(), self::BACKUP, $ancre ) );
	}

	public function test_report_d_une_autre_sauvegarde_est_refuse(): void {
		$carry = $this->carry();
		$ancre = $carry->seal( self::secret(), self::BACKUP, 1, null, 'état' );
		copy( $this->fichier( self::BACKUP, 1 ), $this->fichier( self::OTHER_BACKUP, 1 ) );
		$faux = [ 'backup' => self::OTHER_BACKUP ] + $ancre;

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::OTHER_BACKUP, $faux ), 'ancre et fichier déplacés' );
		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( self::secret(), self::OTHER_BACKUP, $ancre ), 'ancre d\'une autre sauvegarde' );
	}

	public function test_une_autre_cle_ephemere_ne_l_ouvre_pas(): void {
		$carry = $this->carry();
		$ancre = $carry->seal( self::secret(), self::BACKUP, 1, null, 'état' );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $carry->open( str_repeat( 'T', 32 ), self::BACKUP, $ancre ) );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function ancres_mal_formees(): iterable {
		$ok = [ 'backup' => self::BACKUP, 'next' => 2, 'counter' => 1, 'sha256' => str_repeat( 'a', 64 ), 'prev' => '' ];
		yield 'clé en trop' => [ $ok + [ 'x' => 1 ] ];
		yield 'clé manquante' => [ array_diff_key( $ok, [ 'prev' => 1 ] ) ];
		yield 'next nul' => [ [ 'next' => 0 ] + $ok ];
		yield 'next trop grand' => [ [ 'next' => 4096 ] + $ok ];
		yield 'next de mauvais type' => [ [ 'next' => '2' ] + $ok ];
		yield 'compteur nul' => [ [ 'counter' => 0 ] + $ok ];
		yield 'compteur trop grand' => [ [ 'counter' => 4097 ] + $ok ];
		yield 'empreinte courte' => [ [ 'sha256' => 'abc' ] + $ok ];
		yield 'empreinte en majuscules' => [ [ 'sha256' => str_repeat( 'A', 64 ) ] + $ok ];
		yield 'premier rapport avec précédent' => [ [ 'prev' => str_repeat( 'b', 64 ) ] + $ok ];
		yield 'rapport suivant sans précédent' => [ [ 'counter' => 2 ] + $ok ];
	}

	/**
	 * @param array<string, mixed> $ancre
	 */
	#[DataProvider( 'ancres_mal_formees' )]
	public function test_ancre_mal_formee_est_refusee_avant_toute_lecture( array $ancre ): void {
		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $this->carry()->open( self::secret(), self::BACKUP, $ancre ) );
		self::assertSame( [], glob( $this->dir . '/dbcarry-*' ) ?: [] );
	}

	public function test_rapport_trop_gros_est_refuse_comme_base_trop_volumineuse(): void {
		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, fn () => $this->carry()->seal( self::secret(), self::BACKUP, 1, null, str_repeat( 'x', DbCarry::MAX_PLAIN_BYTES + 1 ) ) );
		self::assertSame( [], glob( $this->dir . '/dbcarry-*' ) ?: [] );
	}

	public function test_secret_de_mauvaise_longueur_est_une_erreur_interne(): void {
		$this->assert_refus( RestoreRefused::INTERNAL_ERROR, fn () => $this->carry()->seal( 'court', self::BACKUP, 1, null, 'x' ) );
	}

	public function test_sans_moteur_de_chiffrement_erreur_interne(): void {
		$aucun = new Sodium( static fn (): bool => false, static fn (): bool => false );

		$this->assert_refus( RestoreRefused::INTERNAL_ERROR, fn () => $this->carry( null, $aucun )->seal( self::secret(), self::BACKUP, 1, null, 'x' ) );
	}

	public function test_discard_retire_tous_les_rapports_de_la_sauvegarde_et_rien_d_autre(): void {
		$carry = $this->carry();
		$a1    = $carry->seal( self::secret(), self::BACKUP, 1, null, 'un' );
		$carry->seal( self::secret(), self::BACKUP, 2, $a1, 'deux' );
		$carry->seal( self::secret(), self::OTHER_BACKUP, 1, null, 'autre' );
		file_put_contents( $this->dir . '/dbcarry-etranger.bin', 'a moi' );

		$carry->discard( self::BACKUP );

		self::assertSame( [ 'dbcarry-' . self::OTHER_BACKUP . '-1.bin', 'dbcarry-etranger.bin' ], array_map( 'basename', glob( $this->dir . '/dbcarry-*' ) ?: [] ) );
	}

	public function test_la_cle_et_le_clair_sont_effaces_apres_usage(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Backup/Restore/DbCarry.php' );

		self::assertSame( 0, preg_match( '/sodium_memzero|\bmemzero\(/', $source ), 'jamais sodium_memzero direct : il lève en compat' );
		self::assertGreaterThanOrEqual( 2, substr_count( $source, '->wipe(' ), 'clé dérivée et clé intermédiaire passent par Sodium::wipe()' );
		self::assertGreaterThanOrEqual( 2, substr_count( $source, 'finally' ), 'effacement dans un finally' );
	}
}
