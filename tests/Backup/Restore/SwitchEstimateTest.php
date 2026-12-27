<?php
/**
 * Durée estimée de la bascule (plan M4, R2-7, B1).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\SwitchEstimate;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use G2RD\Connector\Tests\TestCase;

final class SwitchEstimateTest extends TestCase {

	use DossierDeTravailTemporaire;

	public function test_estimation_et_budget(): void {
		// 10 000 fichiers et 12 tables, 150 µs par renommage mesuré : 2 renommages par fichier, 2 par table.
		// Le terme par fichier (1,1 ms) s'applique dès qu'il y a des fichiers (M-relecture 27/12) : 3 004 ms de renommages + 11 000 ms.
		self::assertSame( 14004, SwitchEstimate::estimate_ms( 10000, 12, 150.0, 0, 1.0, 0 ) );
		self::assertEqualsWithDelta( 3003.6, SwitchEstimate::renames_ms( 10000, 12, 150.0 ), 0.001 );
		// Relecture des empreintes dans la requête (I3) : 1 000 Mio hachés à 500 000 octets/ms (2 098 ms), lus à froid à 524 288 octets/ms (2 000 ms), plus le parcours du site mesuré (1 200 ms) ; aucun fichier, donc pas de terme par fichier.
		self::assertSame( 5298, SwitchEstimate::estimate_ms( 0, 0, 150.0, 1048576000, 500000.0, 1200 ) );
		self::assertSame( 15000, SwitchEstimate::budget_ms( 30 ) );
		self::assertSame( 20000, SwitchEstimate::budget_ms( 0 ) );
		self::assertSame( 20000, SwitchEstimate::budget_ms( 300 ) );
	}

	public function test_un_debit_nul_ne_divise_pas_par_zero(): void {
		self::assertSame( 1001, SwitchEstimate::estimate_ms( 0, 0, 0.0, 1000, 0.0, 0 ) );
	}

	/**
	 * Mesures à froid sur l'arbre de substitution de 100 466 fichiers / 9 518 371 402 octets
	 * (docs/essais/2027-01-restauration-r2/mesure-bascule-froid.md). Arbre de substitution : à refaire sur le site réel.
	 */
	public function test_non_regression_sur_les_mesures_a_froid(): void {
		$files = 100466;
		$bytes = 9518371402;
		// Renommage mesuré par le banc (214 µs en moyenne) et SHA-256 en mémoire (230 Mio/s = 241 172 octets/ms).
		$a = SwitchEstimate::renames_ms( $files, 0, 214.0 ); // A n'a pas de relecture : les renommages seuls.
		$b = SwitchEstimate::estimate_ms( $files, 0, 214.0, $bytes, 241172.0, 0 );

		// A : ReturnPoint seul, 41,3 s mesurées à froid, à ± 30 %, et du côté sûr (pas sous la moyenne mesurée).
		self::assertEqualsWithDelta( 41300, $a, 0.30 * 41300 );
		self::assertGreaterThanOrEqual( 41300, $a );
		// B : avec relecture, 180,5 s mesurées à froid, à ± 30 %, et du côté sûr (pas sous le passage le plus lent des trois : 195,8 s).
		self::assertEqualsWithDelta( 180500, $b, 0.30 * 180500 );
		self::assertGreaterThanOrEqual( 195800, $b );
	}

	/** Entre ≈ 11 000 et ≈ 24 000 fichiers, l'ancienne estimation donnait à tort le feu vert (durée réelle à froid ≈ 1,8 ms par fichier, au-delà de 20 s). */
	public function test_la_fenetre_signalee_est_refusee(): void {
		$budget = SwitchEstimate::budget_ms( 0 );
		$bytes_per_file = 94744; // moyenne de l'arbre mesuré (9 518 371 402 / 100 466).
		foreach ( [ 11000, 15000, 20000, 24000 ] as $files ) {
			$estimate = SwitchEstimate::estimate_ms( $files, 0, 214.0, $files * $bytes_per_file, 241172.0, 0 );
			self::assertGreaterThan( $budget, $estimate, $files . ' fichiers doivent être refusés.' );
		}
		// Un petit site reste accepté : 2 000 fichiers, ≈ 4,2 s.
		self::assertLessThan( $budget, SwitchEstimate::estimate_ms( 2000, 0, 214.0, 2000 * $bytes_per_file, 241172.0, 0 ) );
	}

	public function test_le_debit_mesure_est_positif(): void {
		self::assertGreaterThan( 0.0, SwitchEstimate::measure_hash_bytes_per_ms() );
	}

	public function test_la_mesure_de_renommage_ne_laisse_aucun_fichier(): void {
		$prive = $this->preparer_dossier_de_travail();
		try {
			$dir = $prive . '/restore-mesure';
			mkdir( $dir, 0700 );
			self::assertGreaterThan( 0.0, SwitchEstimate::measure_rename_us( $dir ) );
			self::assertSame( [], array_values( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) ) );
			rmdir( $dir );
		} finally {
			$this->retirer_dossier_de_travail();
		}
	}
}
