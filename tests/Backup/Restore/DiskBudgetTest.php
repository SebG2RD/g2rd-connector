<?php
/**
 * Place libre du dossier de restauration (plan M4, R2-7, I1).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\DiskBudget;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\TestCase;

final class DiskBudgetTest extends TestCase {

	public function test_assez_de_place(): void {
		self::assertTrue( ( new DiskBudget( '/d', static fn (): ?int => 200 * 1048576 ) )->require( 100 * 1048576 ) );
	}

	public function test_pas_assez_de_place_marge_comprise(): void {
		$this->expectExceptionObject( new RestoreRefused( RestoreRefused::DISK_LOW ) );
		( new DiskBudget( '/d', static fn (): ?int => 120 * 1048576 ) )->require( 100 * 1048576 );
	}

	public function test_la_limite_est_exacte(): void {
		$besoin = 1000;
		self::assertTrue( ( new DiskBudget( '/d', static fn (): ?int => $besoin + DiskBudget::MARGIN ) )->require( $besoin ) );
		$this->expectExceptionObject( new RestoreRefused( RestoreRefused::DISK_LOW ) );
		( new DiskBudget( '/d', static fn (): ?int => $besoin + DiskBudget::MARGIN - 1 ) )->require( $besoin );
	}

	public function test_mesure_absente_n_est_ni_assez_ni_plein(): void {
		self::assertFalse( ( new DiskBudget( '/d', static fn (): ?int => null ) )->require( PHP_INT_MAX >> 1 ) );
	}

	public function test_le_dossier_mesure_est_celui_du_constructeur(): void {
		$vu = null;
		( new DiskBudget(
			'/mon/dossier',
			static function ( string $dir ) use ( &$vu ): ?int {
				$vu = $dir;
				return null;
			}
		) )->require( 1 );
		self::assertSame( '/mon/dossier', $vu );
	}
}
