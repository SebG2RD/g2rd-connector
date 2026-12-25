<?php
/**
 * Case et constante d'arrêt de la restauration (plan M4, R2-2, R-D9).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use Brain\Monkey\Functions;
use G2RD\Connector\Backup\Restore\RestoreSwitch;
use G2RD\Connector\Settings;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class RestoreSwitchTest extends BackupTestCase {

	public function test_decochee_par_defaut(): void {
		self::assertFalse( Settings::defaults()['restore_enabled'] );
		self::assertFalse( RestoreSwitch::enabled() );
		self::assertFalse( RestoreSwitch::capability_available() );
	}

	public function test_cochee_allume_la_capacite_avec_les_commandes_a_distance(): void {
		$this->settings(
			[
				'restore_enabled'         => true,
				'remote_commands_enabled' => true,
			]
		);
		self::assertTrue( RestoreSwitch::enabled() );
		self::assertTrue( RestoreSwitch::capability_available() );
	}

	/** Processus séparé : une constante définie le reste pour toute la suite. */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_cochee_mais_constante_posee(): void {
		$this->settings(
			[
				'restore_enabled'         => true,
				'remote_commands_enabled' => true,
			]
		);
		define( 'G2RD_CONNECTOR_DISABLE_RESTORE', true );
		self::assertTrue( RestoreSwitch::disabled_by_constant() );
		self::assertFalse( RestoreSwitch::enabled() );
		self::assertFalse( RestoreSwitch::capability_available() );
	}

	/** Processus séparé : is_main_site() simulée reste définie (voir BackupSwitchTest). */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_secondaire_jamais(): void {
		$this->settings(
			[
				'restore_enabled'         => true,
				'remote_commands_enabled' => true,
			]
		);
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		self::assertFalse( RestoreSwitch::enabled() );
	}

	public function test_capacite_seulement_si_commandes_a_distance(): void {
		$this->settings(
			[
				'restore_enabled'         => true,
				'remote_commands_enabled' => false,
			]
		);
		self::assertFalse( RestoreSwitch::capability_available() );
	}

	public function test_la_case_est_verrouillee_par_le_reseau_comme_les_sauvegardes(): void {
		self::assertContains( 'restore_enabled', \G2RD\Connector\Backup\BackupSwitch::NETWORK_SETTINGS );
	}
}
