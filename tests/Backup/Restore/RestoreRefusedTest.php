<?php
/**
 * Codes de refus des commandes restore_* (plan M4, R1-2).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\TestCase;

final class RestoreRefusedTest extends TestCase {

	public function test_chaque_code_a_une_phrase_quoi_cause_action(): void {
		foreach ( RestoreRefused::CODES as $code ) {
			$message = ( new RestoreRefused( $code ) )->getMessage();
			self::assertStringContainsString( 'Cause probable', $message, $code );
			self::assertStringContainsString( 'Action', $message, $code );
		}
	}

	public function test_les_codes_sont_uniques(): void {
		self::assertSame( RestoreRefused::CODES, array_values( array_unique( RestoreRefused::CODES ) ) );
	}

	public function test_seuls_les_codes_passagers_portent_un_delai(): void {
		self::assertSame( 30, ( new RestoreRefused( RestoreRefused::LOCK_UNAVAILABLE ) )->retry_after() );
		self::assertSame( 60, ( new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ) )->retry_after() );
		self::assertSame( 120, ( new RestoreRefused( RestoreRefused::STORAGE_UNAVAILABLE ) )->retry_after() );
		self::assertNull( ( new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ) )->retry_after() );
	}

	public function test_un_code_inconnu_est_une_erreur_de_programmation(): void {
		$this->expectException( \InvalidArgumentException::class );
		new RestoreRefused( 'restore_inconnu' );
	}

	public function test_l_issue_porte_le_code_et_jamais_de_detail_sensible(): void {
		$outcome = ( new RestoreRefused( RestoreRefused::SEGMENT_MISSING ) )->outcome();
		self::assertSame( [ 'status', 'error', 'error_code' ], array_keys( $outcome ) );
		self::assertSame( 'failed', $outcome['status'] );
		self::assertSame( 'segment_missing', $outcome['error_code'] );

		$passager = ( new RestoreRefused( RestoreRefused::LOCK_UNAVAILABLE ) )->outcome();
		self::assertSame( 30, $passager['retry_after'] );
	}
}
