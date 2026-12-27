<?php
/**
 * Passe `db` reprenable (plan M4 R2-7 bis) : le dump est coupé en plusieurs segments, au milieu d'instructions ;
 * chaque tranche rend la main à une frontière, le report scellé fait le lien, et toute atteinte au report est
 * un refus définitif. Plafond de taille. Moteurs natif et compat.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Restore\DbCarry;
use G2RD\Connector\Backup\Restore\DiskBudget;
use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreExclusions;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\StageChecks;
use G2RD\Connector\Backup\Restore\Stager;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use G2RD\Connector\Tests\Backup\Restore\Support\SauvegardeFabriquee;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

final class StagerDbResumeTest extends BackupTestCase {

	use DossierDeTravailTemporaire;

	private const ID = 'a1b2c3d4e5f60123456789abcdef0123';

	private const URL = 'https://a.test';

	private const CREATE = "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

	/** Valeur qui ne se trouve que dans le SQL de la base : ne doit jamais apparaître sur le disque. */
	private const SECRET = 'valeur-secrete-xyz';

	private string $site = '';

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->preparer_dossier_de_travail();
		$this->site = str_replace( '\\', '/', sys_get_temp_dir() ) . '/g2rd-site-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->site . '/wp-content', 0777, true );
		$this->dir = RestoreDir::for( self::ID );
	}

	protected function tearDown(): void {
		$this->retirer_arbre( $this->site );
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	private function retirer_arbre( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) as $nom ) {
			$chemin = $dir . '/' . $nom;
			if ( is_dir( $chemin ) && ! is_link( $chemin ) ) {
				$this->retirer_arbre( $chemin );
			} else {
				@unlink( $chemin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * @param array<string, mixed> $opts sodium, max_db, max_segment.
	 */
	private function stager( array $opts = [] ): Stager {
		$sodium = $opts['sodium'] ?? new Sodium();
		$rules  = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null );
		$site   = [
			'prefix'             => 'wp_',
			'multisite'          => false,
			'siteurl'            => self::URL,
			'home'               => self::URL,
			'wp_version'         => '6.8',
			'php_version'        => PHP_VERSION,
			'abspath'            => $this->site,
			'content_dir'        => $this->site . '/wp-content',
			'private_dir'        => WorkDir::private_dir(),
			'live_tables'        => [],
			'live_foreign_keys'  => false,
			'grants_ok'          => true,
			'tag'                => 'a1b2c3d4e5f6',
			'return_tags'        => [],
			'max_execution_time' => 30,
			'walk_excluded'      => [],
		];
		$checks = new StageChecks( $site, $this->dir, $rules, static fn ( string $p ) => stat( $p ), static fn (): bool => false, static fn (): float => 1.0, static fn (): float => 1000000.0 );

		return new Stager(
			new SegmentReader( new Hpke( $sodium ) ),
			$rules,
			$this->dir,
			new DiskBudget( $this->dir, static fn (): ?int => PHP_INT_MAX >> 2 ),
			$checks,
			DiskBudget::RECHECK_BYTES,
			new DbCarry( $this->dir, $sodium ),
			$opts['max_db'] ?? Stager::MAX_DB_SQL_BYTES,
			$opts['max_segment'] ?? Stager::MAX_DB_SEGMENT_BYTES
		);
	}

	/**
	 * Une option de 1500 octets : l'INSERT qui la porte dépasse plusieurs segments de 400 octets.
	 *
	 * @return array<string, mixed>
	 */
	private function options( string $url = self::URL ): array {
		return [
			'wp_options' => [
				'create'  => self::CREATE,
				'columns' => [ 'option_id', 'option_name', 'option_value' ],
				'rows'    => [
					[ '1', 'siteurl', $url ],
					[ '2', 'home', $url ],
					[ '3', 'secret_opt', self::SECRET ],
					[ '4', 'gros', str_repeat( 'abcdef0123456789', 94 ) ],
				],
			],
		];
	}

	/**
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private function sauvegarde( int $coupe, array $extra = [] ): array {
		return SauvegardeFabriquee::build(
			$this->dir,
			$extra + [
				'tables' => $this->options(),
				'db_segment_bytes' => $coupe,
				'files' => [ 'a.txt' => 'A' ],
			]
		);
	}

	/**
	 * Les tranches une à une, l'échéance toujours dépassée : une tranche lit un segment neuf puis rend la main.
	 *
	 * @param list<array<string, mixed>> $backups
	 * @return array{stage: array<string, mixed>, anchors: list<array<string, mixed>>, db_stage: array<string, mixed>}
	 */
	private function jusqu_au_bout( Stager $stager, array $backups, array $stage = [], ?\Closure $apres_tranche = null ): array {
		$anchors  = [];
		$db_stage = [];
		for ( $i = 0; $i < 300; $i++ ) {
			$stage = $stager->advance( $backups, $stage, time() - 1 );
			if ( null !== $stage['db_carry'] ) {
				$anchors[] = $stage['db_carry'];
			} elseif ( [] === $db_stage && [] !== $stage['dump'] ) {
				$db_stage = $stage;
			}
			if ( null !== $apres_tranche ) {
				$apres_tranche( $stage, $i );
			}
			if ( $stage['done'] ) {
				return [
					'stage'    => $stage,
					'anchors'  => $anchors,
					'db_stage' => $db_stage,
				];
			}
		}
		self::fail( 'La préparation n\'aboutit pas.' );
	}

	private function assert_refus( string $code, \Closure $action, string $message = '' ): void {
		try {
			$action();
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code(), $message );
			self::assertNull( $e->retry_after(), 'définitif : ' . $message );
			return;
		}
		self::fail( 'Refus attendu : ' . $code . ' ' . $message );
	}

	private function carry_files(): array {
		return array_map( 'basename', glob( $this->dir . '/dbcarry-*' ) ?: [] );
	}

	/** @return array<string, int> Segments `db` de l'index : nombre et octets. */
	private function segments_db( array $backup ): array {
		$index = BackupIndex::parse( (string) file_get_contents( $this->dir . '/index-' . $backup['backup_id'] . '.bin' ) );
		$bytes = 0;
		$count = 0;
		foreach ( $index['segments'] as $segment ) {
			if ( 'db' === $segment['kind'] ) {
				++$count;
				$bytes += $segment['bytes'];
			}
		}

		return [
			'count' => $count,
			'bytes' => $bytes,
		];
	}

	/** @return iterable<string, array{int}> */
	public static function coupes(): iterable {
		yield 'segments de 200 octets' => [ 200 ];
		yield 'segments de 333 octets' => [ 333 ];
		yield 'segments de 400 octets' => [ 400 ];
		yield 'segments de 777 octets' => [ 777 ];
		yield 'segments de 2000 octets' => [ 2000 ];
	}

	#[DataProvider( 'coupes' )]
	public function test_reprise_a_chaque_frontiere_donne_le_meme_resultat_qu_une_passe_d_un_trait( int $coupe ): void {
		$ref = $this->jusqu_au_bout( $this->stager(), [ $this->sauvegarde( 0 ) ] );
		$b   = $this->sauvegarde( $coupe );
		$run = $this->jusqu_au_bout( $this->stager(), [ $b ] );

		self::assertGreaterThan( 1, $this->segments_db( $b )['count'] );
		self::assertSame( $this->segments_db( $b )['count'] - 1, count( $run['anchors'] ), 'un report à chaque frontière sauf la dernière' );
		self::assertSame( $ref['db_stage']['dump'][ array_key_first( $ref['db_stage']['dump'] ) ]['db_bytes'], $run['db_stage']['dump'][ $b['backup_id'] ]['db_bytes'], 'chaque octet de SQL compté une fois' );
		self::assertSame( $ref['stage']['report']['tables'], $run['stage']['report']['tables'] );
		self::assertSame( $ref['stage']['report']['warnings'], $run['stage']['report']['warnings'] );
		self::assertSame( [], $this->carry_files(), 'aucun report ne reste à la fin de la passe' );
		self::assertNull( $run['stage']['db_carry'] );
	}

	public function test_chaque_tranche_lit_au_moins_un_segment_neuf(): void {
		$b      = $this->sauvegarde( 300 );
		$stager = $this->stager();
		$stage  = [];
		$vus    = [];
		for ( $i = 0; $i < 100 && ! ( $stage['done'] ?? false ); $i++ ) {
			$stage = $stager->advance( [ $b ], $stage, time() - 1 );
			if ( null !== $stage['db_carry'] ) {
				$vus[] = $stage['db_carry']['next'];
			}
		}
		// La passe avance toujours : le prochain segment croît strictement, d'un segment neuf au moins par tranche.
		self::assertSame( $vus, array_values( array_unique( $vus ) ) );
		self::assertSame( range( 1, count( $vus ) ), $vus, 'un segment neuf par tranche, aucun sauté' );
	}

	public function test_instruction_a_cheval_sur_plusieurs_segments_le_report_ne_garde_aucun_sql(): void {
		$b      = $this->sauvegarde( 400 );
		$stager = $this->stager();
		$secret = $b['secret'];
		$stage  = [];
		$plains = [];
		for ( $i = 0; $i < 100 && ! ( $stage['done'] ?? false ); $i++ ) {
			$stage = $stager->advance( [ $b ], $stage, time() - 1 );
			if ( null !== $stage['db_carry'] ) {
				$plains[] = json_decode( ( new DbCarry( $this->dir, new Sodium() ) )->open( $secret, $b['backup_id'], $stage['db_carry'] ), true, 6, JSON_THROW_ON_ERROR );
			}
		}
		$a_cheval = array_filter( $plains, static fn ( array $p ): bool => count( $p['lens'] ) >= 2 );

		self::assertNotEmpty( $a_cheval, 'au moins un report porte une instruction qui chevauche deux segments ou plus' );
		foreach ( $plains as $plain ) {
			self::assertSame( [ 'v', 'point', 'urls', 'from', 'skip', 'lens', 'bytes_before' ], array_keys( $plain ) );
			self::assertStringNotContainsString( self::SECRET, (string) json_encode( $plain ) );
			self::assertStringNotContainsString( 'INSERT', (string) json_encode( $plain ) );
			self::assertStringNotContainsString( 'abcdef0123456789', (string) json_encode( $plain ) );
		}
	}

	public function test_aucun_clair_de_base_sur_le_disque_a_aucun_moment(): void {
		$b      = $this->sauvegarde( 400 );
		$verif  = function () use ( $b ): void {
			foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
				$contenu = is_file( $f ) ? (string) file_get_contents( $f ) : '';
				self::assertStringNotContainsString( self::SECRET, $contenu, basename( $f ) );
				self::assertStringNotContainsString( 'INSERT INTO', $contenu, basename( $f ) );
				self::assertStringNotContainsString( 'siteurl', str_starts_with( basename( $f ), 'dbcarry-' ) ? $contenu : '', basename( $f ) );
			}
			unset( $b );
		};
		$this->jusqu_au_bout( $this->stager(), [ $b ], [], $verif );
	}

	public function test_tranche_tuee_apres_l_ecriture_du_report_est_refaite_depuis_le_report_precedent(): void {
		$ref     = $this->jusqu_au_bout( $this->stager(), [ $this->sauvegarde( 0 ) ] );
		$b       = $this->sauvegarde( 300 );
		$stager  = $this->stager();
		$stage   = [];
		$tuees   = 0;
		for ( $i = 0; $i < 200 && ! ( $stage['done'] ?? false ); $i++ ) {
			if ( null !== ( $stage['db_carry'] ?? null ) && $tuees < 2 ) {
				// La tranche écrit son report, puis est tuée avant que l'état n'en garde la trace : l'état reste celui d'avant.
				$stager->advance( [ $b ], $stage, time() - 1 );
				++$tuees;
			}
			$stage = $stager->advance( [ $b ], $stage, time() - 1 );
		}

		self::assertSame( 2, $tuees );
		self::assertTrue( $stage['done'] );
		self::assertSame( $ref['stage']['report']['tables'], $stage['report']['tables'] );
		self::assertSame( [], $this->carry_files() );
	}

	public function test_tranche_tuee_apres_la_fin_de_la_passe_db_est_refaite_sans_report_invalide(): void {
		$b      = $this->sauvegarde( 300 );
		$stager = $this->stager();
		$stage  = [];
		$rejouee = false;
		for ( $i = 0; $i < 200 && ! ( $stage['done'] ?? false ); $i++ ) {
			$apres = $stager->advance( [ $b ], $stage, time() - 1 );
			if ( null !== ( $stage['db_carry'] ?? null ) && null === $apres['db_carry'] ) {
				// La tranche qui termine la passe db est tuée avant l'enregistrement de l'état : l'état d'avant, avec son ancre, revient.
				$rejoue  = $stager->advance( [ $b ], $stage, time() - 1 );
				$rejouee = true;
				self::assertSame( $apres['step'], $rejoue['step'] );
			}
			$stage = $apres;
		}

		self::assertTrue( $rejouee );
		self::assertTrue( $stage['done'] );
		self::assertSame( [], $this->carry_files() );
	}

	public function test_deux_sauvegardes_chainees_ont_chacune_leurs_rapports(): void {
		$full = $this->sauvegarde( 400 );
		$inc  = SauvegardeFabriquee::build(
			$this->dir,
			[
				'type'             => 'incremental',
				'parent'           => $full['backup_id'],
				'tables'           => $this->options(),
				'db_segment_bytes' => 500,
				'files'            => [ 'b.txt' => 'B' ],
				'unchanged'        => [ 'a.txt' => 'A' ],
			]
		);
		$run = $this->jusqu_au_bout( $this->stager(), [ $full, $inc ] );

		self::assertTrue( $run['stage']['done'] );
		self::assertSame( 2, $run['stage']['report']['tables'] === 1 ? 2 : 0, 'une table, deux sauvegardes' );
		self::assertSame( [], $this->carry_files() );
		self::assertGreaterThan( 2, count( array_unique( array_map( static fn ( array $a ): string => $a['backup'] . $a['counter'], $run['anchors'] ) ) ) );
		self::assertContains( $full['backup_id'], array_column( $run['anchors'], 'backup' ) );
		self::assertContains( $inc['backup_id'], array_column( $run['anchors'], 'backup' ) );
	}

	public function test_url_du_site_vue_avant_la_coupure_est_recoupee_a_la_fin(): void {
		// siteurl et home sont dans le premier segment, le contrôle se fait après le dernier : ils passent par le report.
		$b = $this->sauvegarde( 300, [ 'tables' => $this->options( 'https://autre.test' ) ] );
		$this->assert_refus( RestoreRefused::SITE_MISMATCH, fn () => $this->jusqu_au_bout( $this->stager(), [ $b ] ) );
	}

	public function test_dump_refuse_apres_une_reprise(): void {
		$b = $this->sauvegarde( 300, [ 'raw_dump_tail' => "DROP DATABASE `x`;\n" ] );
		$this->assert_refus( RestoreRefused::DUMP_REFUSED, fn () => $this->jusqu_au_bout( $this->stager(), [ $b ] ) );
	}

	// -----------------------------------------------------------------------------------------
	// Atteintes au report : refus définitif, rien en clair.
	// -----------------------------------------------------------------------------------------

	/** @return array{0: Stager, 1: array<string, mixed>, 2: array<string, mixed>} Stager, sauvegarde, état avec un report. */
	private function avec_un_report( int $tranches = 1 ): array {
		$b      = $this->sauvegarde( 300 );
		$stager = $this->stager();
		$stage  = [];
		$vus    = 0;
		while ( $vus < $tranches ) {
			$stage = $stager->advance( [ $b ], $stage, time() - 1 );
			$vus   = null !== $stage['db_carry'] ? $stage['db_carry']['counter'] : $vus;
		}

		return [ $stager, $b, $stage ];
	}

	public function test_report_altere_refus_definitif(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$fichier = $this->dir . '/dbcarry-' . $b['backup_id'] . '-1.bin';
		$octets  = (string) file_get_contents( $fichier );
		file_put_contents( $fichier, substr_replace( $octets, chr( ord( $octets[60] ) ^ 1 ), 60, 1 ) );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_report_retire_refus_definitif(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		unlink( $this->dir . '/dbcarry-' . $b['backup_id'] . '-1.bin' );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_report_rejoue_un_ancien_report_valide_refuse(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$ancien_fichier = $this->dir . '/dbcarry-' . $b['backup_id'] . '-1.bin';
		$ancien         = (string) file_get_contents( $ancien_fichier );
		$stage          = $stager->advance( [ $b ], $stage, time() - 1 ); // report n°2 ; le n°1 est retiré.
		self::assertSame( 2, $stage['db_carry']['counter'] );
		$courant = $this->dir . '/dbcarry-' . $b['backup_id'] . '-2.bin';
		file_put_contents( $courant, $ancien ); // l'ancien report posé à la place du courant.
		$rejoue            = $stage;
		$rejoue['db_carry']['sha256'] = hash( 'sha256', $ancien ); // et l'empreinte de l'ancre refaite par l'attaquant.

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $rejoue, time() - 1 ), 'empreinte refaite' );
		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ), 'empreinte d\'origine' );
	}

	public function test_etat_revenu_en_arriere_sur_un_report_deja_consomme_refuse(): void {
		[ $stager, $b, $stage1 ] = $this->avec_un_report();
		$stage2 = $stager->advance( [ $b ], $stage1, time() - 1 );
		self::assertSame( 2, $stage2['db_carry']['counter'] );
		// Tant que le n°2 n'est pas ouvert, rejouer l'état n°1 est une reprise légitime (tranche tuée) : le n°1 est encore là.
		$stage2 = $stager->advance( [ $b ], $stage1, time() - 1 ); // la reprise réécrit le n°2 : l'état de la tranche tuée n'est plus bon.
		// Le n°2 ouvert, le n°1 est retiré : l'état n°1 ne sert plus.
		$stager->advance( [ $b ], $stage2, time() - 1 );
		self::assertFileDoesNotExist( $this->dir . '/dbcarry-' . $b['backup_id'] . '-1.bin' );

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage1, time() - 1 ), 'l\'état du n°1 sans le fichier du n°1' );
	}

	public function test_report_echange_avec_celui_d_une_autre_restauration_refuse(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$autre_dir = RestoreDir::for( 'ffeeddccbbaa99887766554433221100' );
		$b2        = SauvegardeFabriquee::build(
			$autre_dir,
			[
				'tables' => $this->options(),
				'db_segment_bytes' => 300,
				'files' => [ 'a.txt' => 'A' ],
				'backup_id' => $b['backup_id'],
				'secret' => $b['secret'],
			]
		);
		$autre     = new Stager(
			new SegmentReader( new Hpke( new Sodium() ) ),
			new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null ),
			$autre_dir,
			new DiskBudget( $autre_dir, static fn (): ?int => PHP_INT_MAX >> 2 ),
			new StageChecks(
				[
					'prefix' => 'wp_',
					'multisite' => false,
					'siteurl' => self::URL,
					'home' => self::URL,
					'wp_version' => '6.8',
					'php_version' => PHP_VERSION,
					'abspath' => $this->site,
					'content_dir' => $this->site . '/wp-content',
					'private_dir' => WorkDir::private_dir(),
					'live_tables' => [],
					'live_foreign_keys' => false,
					'grants_ok' => true,
					'tag' => 'ffeeddccbbaa',
					'return_tags' => [],
					'max_execution_time' => 30,
					'walk_excluded' => [],
				],
				$autre_dir,
				new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null ),
				static fn ( string $p ) => stat( $p ),
				static fn (): bool => false,
				static fn (): float => 1.0,
				static fn (): float => 1000000.0
			)
		);
		// Même clé éphémère, même identifiant de sauvegarde, même contenu : seul le dossier (donc l'identifiant de la restauration) diffère.
		copy( $this->dir . '/dbcarry-' . $b['backup_id'] . '-1.bin', $autre_dir . '/dbcarry-' . $b['backup_id'] . '-1.bin' );
		$etat = $stage;
		$etat['step'] = 'db';
		$etat['backup'] = 0;
		$etat = $autre->advance( [ $b2 ], [], time() - 1 ) + [ 'x' => 1 ]; // manifeste de l'autre restauration.
		$etat['db_carry'] = $stage['db_carry'];
		$etat['step']     = 'db';

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $autre->advance( [ $b2 ], $etat, time() - 1 ) );
	}

	public function test_report_d_une_autre_sauvegarde_de_la_chaine_refuse(): void {
		$full = $this->sauvegarde( 400 );
		$inc  = SauvegardeFabriquee::build(
			$this->dir,
			[
				'type' => 'incremental',
				'parent' => $full['backup_id'],
				'tables' => $this->options(),
				'db_segment_bytes' => 400,
				'files' => [ 'b.txt' => 'B' ],
				'unchanged' => [ 'a.txt' => 'A' ],
			]
		);
		$stager = $this->stager();
		$stage  = [];
		for ( $i = 0; $i < 100; $i++ ) {
			$stage = $stager->advance( [ $full, $inc ], $stage, time() - 1 );
			if ( 1 === $stage['backup'] && 'db' === $stage['step'] && null !== $stage['db_carry'] ) {
				break;
			}
		}
		self::assertSame( $inc['backup_id'], $stage['db_carry']['backup'] );
		// Le report de la complète (même numéro de compteur n'existe plus) : l'ancre vise l'incrémentale, son fichier est remplacé par un report de la complète.
		$faux = $stage;
		$faux['db_carry']['backup'] = $full['backup_id'];

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $full, $inc ], $faux, time() - 1 ), 'ancre d\'une autre sauvegarde' );
	}

	/** @return iterable<string, array{string, int|string}> */
	public static function ancres_modifiees(): iterable {
		yield 'segment sauté' => [ 'next', 3 ];
		yield 'segment relu' => [ 'next', 0 ];
		yield 'compteur' => [ 'counter', 7 ];
		yield 'empreinte' => [ 'sha256', 'ab' ];
		yield 'précédent inventé' => [ 'prev', 'cd' ];
	}

	#[DataProvider( 'ancres_modifiees' )]
	public function test_ancre_modifiee_dans_l_etat_refus_definitif( string $champ, int|string $valeur ): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$stage['db_carry'][ $champ ] = is_string( $valeur ) ? str_repeat( $valeur, 32 ) : $valeur;

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ), $champ );
	}

	public function test_segment_saute_avec_l_empreinte_juste_refuse_par_les_donnees_associees(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		++$stage['db_carry']['next']; // l'empreinte du fichier reste juste : seule l'AAD arrête.

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_report_present_hors_de_la_passe_db_refuse(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$stage['step'] = 'files';

		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_une_autre_cle_ephemere_ne_rouvre_pas_le_report(): void {
		[ $stager, $b, $stage ] = $this->avec_un_report();
		$b['secret'] = random_bytes( 32 );

		// Les segments ne se déchiffrent plus non plus, mais le report est ouvert avant : c'est lui qui refuse.
		$this->assert_refus( RestoreRefused::DB_CARRY_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_abandon_pendant_la_reprise_ne_laisse_rien_de_clair(): void {
		[ , $b ] = $this->avec_un_report( 2 );
		self::assertNotEmpty( $this->carry_files(), 'un report existe en cours de passe' );

		RestoreDir::remove( self::ID ); // restore_abort.

		self::assertSame( [], $this->carry_files() );
		self::assertSame( [], glob( $this->dir . '/*' ) ?: [], 'plus aucun fichier du module' );
		unset( $b );
	}

	public function test_refus_du_dump_apres_reprise_puis_nettoyage_sans_clair(): void {
		$b      = $this->sauvegarde( 300, [ 'raw_dump_tail' => "DROP DATABASE `x`;\n" ] );
		$stager = $this->stager();
		$stage  = [];
		try {
			for ( $i = 0; $i < 50; $i++ ) {
				$stage = $stager->advance( [ $b ], $stage, time() - 1 );
			}
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DUMP_REFUSED, $e->reason_code() );
		}
		RestoreDir::remove( self::ID ); // clôture en échec de SiteRestoreJob.

		self::assertSame( [], glob( $this->dir . '/*' ) ?: [] );
	}

	// -----------------------------------------------------------------------------------------
	// Moteur compat (sodium_compat en PHP pur).
	// -----------------------------------------------------------------------------------------

	#[Group( 'sodium-compat' )]
	public function test_passe_reprise_en_moteur_compat(): void {
		\ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;
		$compat = new Sodium( static fn (): bool => false, static fn (): bool => true );
		$b      = $this->sauvegarde( 500 );
		$run    = $this->jusqu_au_bout( $this->stager( [ 'sodium' => $compat ] ), [ $b ] );

		self::assertNotEmpty( $run['anchors'] );
		self::assertTrue( $run['stage']['done'] );
		self::assertSame( [], $this->carry_files() );
	}

	#[Group( 'sodium-compat' )]
	public function test_un_report_ecrit_en_compat_s_ouvre_en_natif_et_inversement(): void {
		\ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;
		$compat = new Sodium( static fn (): bool => false, static fn (): bool => true );
		$b      = $this->sauvegarde( 500 );
		$stage  = $this->stager( [ 'sodium' => $compat ] )->advance( [ $b ], [], time() - 1 ); // manifeste.
		$stage  = $this->stager( [ 'sodium' => $compat ] )->advance( [ $b ], $stage, time() - 1 ); // premier segment : report en compat.
		self::assertNotNull( $stage['db_carry'] );

		$run = $this->jusqu_au_bout( $this->stager(), [ $b ], $stage ); // la suite en natif.

		self::assertTrue( $run['stage']['done'] );
	}

	// -----------------------------------------------------------------------------------------
	// Plafond de taille.
	// -----------------------------------------------------------------------------------------

	public function test_segment_db_trop_gros_pour_l_index_est_refuse_avant_toute_lecture(): void {
		$b      = $this->sauvegarde( 400 );
		$stager = $this->stager( [ 'max_segment' => 200 ] );
		$stage  = $stager->advance( [ $b ], [], time() - 1 ); // manifeste : pas encore de passe db.

		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
		self::assertSame( [], $this->carry_files() );
		self::assertSame( [], glob( $this->dir . '/f/*' ) ?: [] );
	}

	public function test_somme_des_segments_db_trop_grosse_pour_l_index_est_refusee(): void {
		$b     = $this->sauvegarde( 400 );
		$somme = $this->segments_db( $b )['bytes'];
		$stager = $this->stager( [ 'max_db' => $somme - 1 ] );
		$stage  = $stager->advance( [ $b ], [], time() - 1 );

		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_taille_exacte_au_plafond_est_admise(): void {
		$b     = $this->sauvegarde( 400 );
		$somme = $this->segments_db( $b )['bytes'];

		$run = $this->jusqu_au_bout( $this->stager( [ 'max_db' => max( $somme, 4000 ) ] ), [ $b ] );
		self::assertTrue( $run['stage']['done'] );
	}

	public function test_sql_en_clair_au_dela_du_plafond_est_refuse_pendant_la_passe(): void {
		// L'index annonce le texte compressé et chiffré (petit) ; le SQL en clair, lui, dépasse le plafond.
		$b      = $this->sauvegarde( 400 );
		$somme  = $this->segments_db( $b )['bytes'];
		$clair  = strlen( \G2RD\Connector\Backup\Content\DatabaseDumper::header( 'utf8mb4' ) ) + 2500;
		$plafond = $somme + 1;
		self::assertLessThan( $clair, $plafond, 'le plafond de l\'essai est entre la taille de l\'index et celle du SQL' );
		$stager = $this->stager( [ 'max_db' => $plafond ] );

		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, fn () => $this->jusqu_au_bout( $stager, [ $b ] ) );
	}

	public function test_assert_db_size_sur_un_index(): void {
		$index = [
			'segments' => [
				[
					'kind' => 'db',
					'bytes' => 100,
				],
				[
					'kind' => 'db',
					'bytes' => 100,
				],
				[
					'kind' => 'files',
					'bytes' => 999999,
				],
				[
					'kind' => 'manifest',
					'bytes' => 999999,
				],
			],
		];
		Stager::assert_db_size( $index, 200, 100 ); // exactement aux plafonds : admis ; les autres natures ne comptent pas.
		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, static fn () => Stager::assert_db_size( $index, 199, 100 ), 'somme' );
		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, static fn () => Stager::assert_db_size( $index, 200, 99 ), 'segment' );
		Stager::assert_db_size( $index ); // plafonds par défaut.
		self::assertGreaterThanOrEqual( 1288490188, Stager::MAX_DB_SQL_BYTES, 'ne refuse pas les 1,2 Gio du banc R2-11' );
		self::assertGreaterThanOrEqual( 64 * 1048576, Stager::MAX_DB_SEGMENT_BYTES, 'ne refuse pas un segment de la taille cible (64 Mio)' );
	}

	public function test_le_message_de_la_base_trop_volumineuse_dit_quoi_cause_action(): void {
		$message = ( new RestoreRefused( RestoreRefused::DB_TOO_LARGE ) )->getMessage();

		self::assertStringContainsString( 'trop volumineuse', $message );
		self::assertStringContainsString( 'Cause probable', $message );
		self::assertStringContainsString( 'Action', $message );
		self::assertNull( ( new RestoreRefused( RestoreRefused::DB_TOO_LARGE ) )->retry_after() );
	}
}
