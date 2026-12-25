<?php
/**
 * Bloc `restore` du relevé (plan M4, R2-2) : clés fermées, jamais de secret ni de chemin.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Snapshot;

use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Snapshot\RestoreBlock;
use G2RD\Connector\Tests\Backup\BackupTestCase;

final class RestoreBlockTest extends BackupTestCase {

	public function test_au_repos_le_bloc_a_exactement_ses_cinq_cles(): void {
		$block = RestoreBlock::build();

		self::assertSame( [ 'contract', 'enabled', 'disabled_by_constant', 'phase', 'restore_id' ], array_keys( $block ) );
		self::assertSame( 1, $block['contract'], 'R2 : préparation à blanc seulement (R3 le passe à 2)' );
		self::assertFalse( $block['enabled'] );
		self::assertSame( 'idle', $block['phase'] );
		self::assertNull( $block['restore_id'] );
	}

	public function test_aucun_secret_ni_chemin_meme_si_l_etat_en_contient(): void {
		$id                                                       = str_repeat( 'a', 32 );
		$this->wpdb->tables['wp_options'][ RestoreState::OPTION ] = (string) json_encode(
			[
				'v'          => 1,
				'rev'        => 3,
				'phase'      => 'fetching',
				'restore_id' => $id,
				'dir'        => '/var/www/prive/restore/' . $id,
				'rp_dir'     => '/var/www/prive/restore/' . $id . '/rp',
				'backups'    => [ [ 'ephemeral' => [ 'secret_enc' => 'SECRET' ] ] ],
			]
		);

		$block = RestoreBlock::build();
		$json  = (string) json_encode( $block );

		self::assertSame( 'fetching', $block['phase'] );
		self::assertSame( $id, $block['restore_id'] );
		self::assertSame( [ 'contract', 'enabled', 'disabled_by_constant', 'phase', 'restore_id' ], array_keys( $block ) );
		foreach ( [ 'SECRET', 'secret_enc', 'ephemeral', '/var/www', 'rp_dir' ] as $forbidden ) {
			self::assertStringNotContainsString( $forbidden, $json );
		}
	}
}
