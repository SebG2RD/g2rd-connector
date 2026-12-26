<?php
/**
 * Câblage des commandes restore_* (plan M4, R2-10) : listes de CommandExecutor et d'AsyncCommands, refus
 * à code stable de la même forme que BackupRefused, file du cron qui les refuse, état hors du dump.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use Brain\Monkey\Functions;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Restore\SiteRestoreCommands;
use G2RD\Connector\CommandRuns\AsyncCommands;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Cron\HeartbeatJob;
use G2RD\Connector\Tests\Backup\BackupTestCase;

final class RestoreWiringTest extends BackupTestCase {

	private const RID = '6f1c0e5a9b8d47e2a3c4b5d6e7f80912';

	protected function setUp(): void {
		parent::setUp();
		$this->wpdb->base_prefix = 'wp_';
		Functions\when( 'get_option' )->justReturn( 'https://a.test' );
		Functions\when( 'wp_normalize_path' )->alias( static fn ( string $p ): string => str_replace( '\\', '/', $p ) );
		Functions\when( 'esc_html' )->returnArg();
	}

	public function test_trois_commandes_signees_admises_en_arriere_plan(): void {
		foreach ( SiteRestoreCommands::NAMES as $commande ) {
			self::assertContains( $commande, CommandExecutor::ALLOWED );
			self::assertContains( $commande, CommandExecutor::SIGNED_ONLY );
			self::assertContains( $commande, AsyncCommands::ADMITTED );
		}
	}

	public function test_restauration_eteinte_refus_a_code_stable_de_la_forme_des_sauvegardes(): void {
		$issue = CommandExecutor::run( 'restore_start', [ 'restore_id' => self::RID ] );

		self::assertIsArray( $issue );
		self::assertSame( 'failed', $issue['status'] );
		self::assertSame( RestoreRefused::DISABLED, $issue['error_code'] ?? null );
		self::assertIsString( $issue['error'] );
		self::assertArrayNotHasKey( 'retry_after', $issue );
		self::assertSame( [ 'status', 'error', 'error_code' ], array_keys( $issue ), 'même forme que BackupRefused::outcome()' );
	}

	public function test_la_file_refuse_les_commandes_de_restauration_sans_rien_executer(): void {
		foreach ( SiteRestoreCommands::NAMES as $commande ) {
			$issue = HeartbeatJob::queue_outcome( $commande, [ 'restore_id' => self::RID ] );

			self::assertSame( 'backup_queue_unsupported', $issue['error_code'] ?? null, $commande );
			self::assertSame( [ 'error_code' => 'backup_queue_unsupported' ], HeartbeatJob::result_of( (array) $issue ) );
		}
		self::assertSame( [], $this->wpdb->queries, 'rien lu, rien verrouillé' );
	}

	public function test_l_etat_de_restauration_n_entre_pas_dans_le_dump(): void {
		$exclues = ( new \ReflectionClassConstant( \G2RD\Connector\Backup\Run\BackupJob::class, 'EXCLUDED_OPTIONS' ) )->getValue();

		self::assertContains( RestoreState::OPTION, $exclues );
	}
}
