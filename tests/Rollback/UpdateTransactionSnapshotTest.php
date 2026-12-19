<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\Rollback;

use G2RD\Connector\Rollback\UpdateTransaction;
use G2RD\Connector\Rollback\UpdateTransactionSnapshot;
use G2RD\Connector\Tests\TestCase;

/**
 * Bloc `update_txn` de l'inventaire (1.19.0) : la transaction ouverte, décrite sans identifiant,
 * sans jeton de reprise ni contexte, avec des âges mesurés par l'horloge du site.
 */
final class UpdateTransactionSnapshotTest extends TestCase {

	private const NOW  = 1789000000;
	private const FILE = 'woocommerce/woocommerce.php';

	public function test_aucune_transaction_donne_null(): void {
		self::assertNull( UpdateTransactionSnapshot::describe( self::NOW ) );
	}

	public function test_une_transaction_vivante_est_decrite_sans_identifiant_ni_contexte(): void {
		$this->options[ UpdateTransaction::OPTION_KEY ] = self::txn( UpdateTransaction::STEP_HEALTH, self::NOW - 20 );

		self::assertSame(
			[
				'plugin_file'  => self::FILE,
				'step'         => 'health',
				'age_seconds'  => 20,
				'open_seconds' => 90,
				'live'         => true,
				'recovered'    => false,
			],
			UpdateTransactionSnapshot::describe( self::NOW )
		);
	}

	public function test_une_transaction_sans_etape_depuis_plus_de_dix_minutes_n_est_plus_vivante(): void {
		$this->options[ UpdateTransaction::OPTION_KEY ] = self::txn( UpdateTransaction::STEP_UPGRADING, self::NOW - UpdateTransaction::STALE_AFTER_SECONDS - 1 );

		$described = UpdateTransactionSnapshot::describe( self::NOW );

		self::assertNotNull( $described );
		self::assertFalse( $described['live'] );
		self::assertFalse( $described['recovered'], 'morte, pas encore reprise : la plateforme attend la reprise' );
	}

	public function test_une_reprise_deja_faite_est_signalee(): void {
		$txn = self::txn( UpdateTransaction::STEP_UPGRADING, self::NOW - 30 );
		$this->options[ UpdateTransaction::OPTION_KEY ]         = $txn;
		$this->options[ UpdateTransaction::RECOVERY_TRACE_KEY ] = [
			'txn'         => UpdateTransaction::identity( $txn ),
			'plugin_file' => self::FILE,
			'outcome'     => 'recovered_rolled_back',
			'at'          => self::NOW - 10,
		];

		$described = UpdateTransactionSnapshot::describe( self::NOW );

		self::assertNotNull( $described );
		self::assertTrue( $described['recovered'] );
		self::assertFalse( $described['live'] );
	}

	public function test_une_reprise_en_cours_ne_montre_jamais_son_jeton(): void {
		$this->options[ UpdateTransaction::OPTION_KEY ] = self::txn( UpdateTransaction::STEP_RECOVERING, self::NOW - 5 ) + [
			'recovering_from'   => UpdateTransaction::STEP_UPGRADING,
			'recovery_token'    => 'fedcba9876543210',
			'recovery_attempts' => 1,
		];

		$described = UpdateTransactionSnapshot::describe( self::NOW );

		self::assertNotNull( $described );
		self::assertSame( 'recovering', $described['step'] );
		self::assertSame( [ 'plugin_file', 'step', 'age_seconds', 'open_seconds', 'live', 'recovered' ], array_keys( $described ) );
		$encoded = (string) json_encode( $described );
		self::assertStringNotContainsString( 'fedcba9876543210', $encoded, 'jamais le jeton de reprise' );
		self::assertStringNotContainsString( '0011223344556677', $encoded, 'jamais l\'identifiant interne' );
		self::assertStringNotContainsString( '11.2.0', $encoded, 'jamais le contexte (version de départ)' );
	}

	public function test_une_valeur_abimee_donne_null(): void {
		$this->options[ UpdateTransaction::OPTION_KEY ] = 'valeur abîmée';

		self::assertNull( UpdateTransactionSnapshot::describe( self::NOW ) );
	}

	public function test_la_forme_est_celle_du_contrat_partage_avec_la_plateforme(): void {
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/snapshot-update-txn-v1.json' ), true );
		self::assertIsArray( $fixture );
		$this->options[ UpdateTransaction::OPTION_KEY ] = self::txn( UpdateTransaction::STEP_HEALTH, self::NOW - 20 );

		self::assertSame( $fixture['update_txn'], UpdateTransactionSnapshot::describe( self::NOW ) );
		self::assertContains( UpdateTransactionSnapshot::CAPABILITY, $fixture['capabilities'] );
	}

	/**
	 * Transaction telle que l'écrit UpdateTransaction::open(), ouverte 90 s avant NOW.
	 *
	 * @return array<string, mixed>
	 */
	private static function txn( string $step, int $updated_at ): array {
		return [
			'plugin_file'    => self::FILE,
			'was_active'     => true,
			'network_active' => false,
			'version_before' => '11.2.0',
			'id'             => '0011223344556677',
			'step'           => $step,
			'started_at'     => self::NOW - 90,
			'updated_at'     => $updated_at,
		];
	}
}
