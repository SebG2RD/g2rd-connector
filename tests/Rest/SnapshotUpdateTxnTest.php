<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\Rest;

use G2RD\Connector\Rollback\UpdateTransaction;
use G2RD\Connector\Rollback\UpdateTransactionSnapshot;

/**
 * Inventaire 1.19.0 : bloc `update_txn` (dernière clé, `null` sans transaction) et capacité
 * `update_txn`, toujours annoncée.
 */
final class SnapshotUpdateTxnTest extends SnapshotTestCase {

	public function test_sans_transaction_le_bloc_vaut_null_et_la_capacite_est_annoncee(): void {
		$snapshot = $this->snapshot();

		self::assertArrayHasKey( 'update_txn', $snapshot );
		self::assertNull( $snapshot['update_txn'] );
		self::assertContains( UpdateTransactionSnapshot::CAPABILITY, $snapshot['capabilities'] );
		self::assertSame( 'update_txn', array_key_last( $snapshot ), 'dernière clé : les essais de forme figent l\'ordre des autres' );
	}

	public function test_une_transaction_ouverte_est_decrite(): void {
		$this->options[ UpdateTransaction::OPTION_KEY ] = [
			'plugin_file' => 'akismet/akismet.php',
			'step'        => UpdateTransaction::STEP_HEALTH,
			'started_at'  => time() - 60,
			'updated_at'  => time() - 5,
			'id'          => '0011223344556677',
		];

		$described = $this->snapshot()['update_txn'];

		self::assertIsArray( $described );
		self::assertSame( 'akismet/akismet.php', $described['plugin_file'] );
		self::assertSame( 'health', $described['step'] );
		self::assertTrue( $described['live'] );
		self::assertArrayNotHasKey( 'id', $described );
	}
}
