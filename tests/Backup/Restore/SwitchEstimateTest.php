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
		self::assertSame( 3004, SwitchEstimate::estimate_ms( 10000, 12, 150.0, 0, 1.0, 0 ) );
		// Relecture des empreintes dans la requête (I3) : 1 000 Mio à 500 000 octets/ms, plus le parcours du site mesuré (1 200 ms).
		self::assertSame( 3298, SwitchEstimate::estimate_ms( 0, 0, 150.0, 1048576000, 500000.0, 1200 ) );
		self::assertSame( 15000, SwitchEstimate::budget_ms( 30 ) );
		self::assertSame( 20000, SwitchEstimate::budget_ms( 0 ) );
		self::assertSame( 20000, SwitchEstimate::budget_ms( 300 ) );
	}

	public function test_un_debit_nul_ne_divise_pas_par_zero(): void {
		self::assertSame( 1000, SwitchEstimate::estimate_ms( 0, 0, 0.0, 1000, 0.0, 0 ) );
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
