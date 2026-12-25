<?php
/**
 * État de la restauration (plan M4, R2-1) : repos par défaut, transitions bornées, échéances d'office.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoreStateTest extends TestCase {

	public function test_absent_ou_illisible_vaut_le_repos(): void {
		self::assertSame( RestoreState::IDLE, RestoreState::decode( null )['phase'] );
		self::assertSame( RestoreState::IDLE, RestoreState::decode( '{"phase":"inventee"}' )['phase'] );
		self::assertSame( RestoreState::IDLE, RestoreState::decode( 'pas du json' )['phase'] );
	}

	/** @return iterable<string, array{string, string, bool}> */
	public static function transitions(): iterable {
		yield 'départ' => [ 'idle', 'keyed', true ];
		yield 'saut interdit' => [ 'idle', 'staged', false ];
		yield 'autorisée' => [ 'keyed', 'authorized', true ];
		yield 'téléchargement' => [ 'authorized', 'fetching', true ];
		yield 'tranche suivante' => [ 'fetching', 'fetching', true ];
		yield 'préparée' => [ 'fetching', 'staged', true ];
		yield 'R2 ne bascule jamais' => [ 'staged', 'applying', false ];
		yield 'abandon avant bascule' => [ 'staged', 'aborted', true ];
		yield 'échec' => [ 'fetching', 'failed', true ];
		yield 'nouvelle demande après abandon' => [ 'aborted', 'keyed', true ];
		yield 'pas de retour en arrière' => [ 'staged', 'keyed', false ];
	}

	#[DataProvider( 'transitions' )]
	public function test_transitions( string $from, string $to, bool $allowed ): void {
		self::assertSame( $allowed, RestoreState::can_move( $from, $to ) );
	}

	public function test_actif_seulement_entre_keyed_et_staged(): void {
		foreach ( [ 'keyed', 'authorized', 'fetching', 'staged' ] as $phase ) {
			self::assertTrue( RestoreState::is_active( [ 'phase' => $phase ] ), $phase );
		}
		foreach ( [ 'idle', 'aborted', 'failed' ] as $phase ) {
			self::assertFalse( RestoreState::is_active( [ 'phase' => $phase ] ), $phase );
		}
	}

	public function test_l_option_est_couverte_par_la_preservation(): void {
		self::assertStringStartsWith( 'g2rd_', RestoreState::OPTION );
		self::assertTrue( \G2RD\Connector\Backup\Restore\PreservedOptions::preserved( RestoreState::OPTION ) );
	}

	public function test_echeances_d_office_cote_site(): void {
		// M1 : le site oublie seul une restauration qui n'avance plus, sans attendre la plateforme.
		$now = 1766574000;
		self::assertTrue(
			RestoreState::expired(
				[
					'phase' => 'keyed',
					'started_at' => $now - RestoreState::KEYED_TTL,
				],
				$now
			)
		);
		self::assertFalse(
			RestoreState::expired(
				[
					'phase' => 'keyed',
					'started_at' => $now - 60,
				],
				$now
			)
		);
		self::assertTrue(
			RestoreState::expired(
				[
					'phase' => 'fetching',
					'authorized_until' => $now,
				],
				$now
			)
		);
		self::assertFalse(
			RestoreState::expired(
				[
					'phase' => 'fetching',
					'authorized_until' => $now + 1,
				],
				$now
			)
		);
		self::assertTrue(
			RestoreState::expired(
				[
					'phase' => 'staged',
					'staged_until' => $now - 1,
				],
				$now
			)
		);
		// À partir de applying, jamais d'abandon d'office : on termine ou on défait (B2).
		self::assertFalse(
			RestoreState::expired(
				[
					'phase' => 'applying',
					'authorized_until' => 0,
					'staged_until' => 0,
				],
				$now
			)
		);
		// Une échéance absente ou illisible vaut « échue » : jamais une restauration éternelle.
		self::assertTrue( RestoreState::expired( [ 'phase' => 'authorized' ], $now ) );
	}
}
