<?php
/**
 * Préparation à blanc d'une restauration (plan M4, R2-7) : vraies sauvegardes chiffrées fabriquées par
 * SauvegardeFabriquee, lues par le vrai SegmentReader. Le site de test n'est jamais touché.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentReader;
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
use G2RD\Connector\Tests\Backup\Support\LiensSurDisque;

final class StagerTest extends BackupTestCase {

	use DossierDeTravailTemporaire;
	use LiensSurDisque;

	private const ID = 'a1b2c3d4e5f60123456789abcdef0123';

	private const URL = 'https://a.test';

	private const CREATE = "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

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

	/** @return array<string, mixed> */
	private function site( array $over = [] ): array {
		return $over + [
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
	}

	/**
	 * @param array<string, mixed> $site
	 * @param array<string, mixed> $opts free, recheck, stat, has_siteurl, rename_us.
	 */
	private function stager( array $site = [], array $opts = [] ): Stager {
		$rules  = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null );
		$stat   = $opts['stat'] ?? static fn ( string $p ) => stat( $p );
		$checks = new StageChecks(
			$this->site( $site ),
			$this->dir,
			$rules,
			$stat,
			$opts['has_siteurl'] ?? static fn (): bool => false,
			$opts['rename_us'] ?? static fn (): float => 1.0,
			static fn (): float => 1000000.0
		);

		return new Stager(
			new SegmentReader( new Hpke( new Sodium() ) ),
			$rules,
			$this->dir,
			new DiskBudget( $this->dir, $opts['free'] ?? static fn (): ?int => PHP_INT_MAX >> 2 ),
			$checks,
			$opts['recheck'] ?? DiskBudget::RECHECK_BYTES
		);
	}

	/** Les tranches une à une jusqu'à la fin ; rend l'avancée finale. @return array<string, mixed> */
	private function preparer( Stager $stager, array $backups, array $stage = [] ): array {
		for ( $i = 0; $i < 200; $i++ ) {
			$stage = $stager->advance( $backups, $stage, time() - 1 );
			if ( $stage['done'] ) {
				return $stage;
			}
		}
		self::fail( 'La préparation n\'aboutit pas.' );
	}

	/** @return array<string, mixed> */
	private function options( string $url = self::URL ): array {
		return [
			'wp_options' => [
				'create'  => self::CREATE,
				'columns' => [ 'option_id', 'option_name', 'option_value' ],
				'rows'    => [ [ '1', 'siteurl', $url ], [ '2', 'home', $url ], [ '3', 'secret_opt', 'valeur-secrete-xyz' ] ],
			],
		];
	}

	/** @return list<array<string, mixed>> */
	private function staged(): array {
		$text = (string) file_get_contents( $this->dir . '/staged.jsonl' );
		$out  = [];
		foreach ( array_filter( explode( "\n", $text ) ) as $line ) {
			$out[] = json_decode( $line, true, 8, JSON_THROW_ON_ERROR );
		}

		return $out;
	}

	/** @return array<string, string> Chemin => contenu du blob. */
	private function contenus(): array {
		$out = [];
		foreach ( $this->staged() as $line ) {
			if ( null !== $line['blob'] ) {
				$out[ $line['path'] ] = (string) file_get_contents( RestoreDir::blob( $this->dir, $line['blob'] ) );
			}
		}
		ksort( $out );

		return $out;
	}

	private function assert_refus( string $code, \Closure $action ): void {
		try {
			$action();
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
			return;
		}
		self::fail( 'Refus attendu : ' . $code );
	}

	/** @return string Empreinte de l'arbre du site (noms, tailles). */
	private function empreinte_du_site(): string {
		$out = [];
		$it  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->site, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$out[] = $f->getPathname() . ':' . $f->getSize();
		}
		sort( $out );

		return hash( 'sha256', implode( "\n", $out ) );
	}

	public function test_complete_preparee_sans_toucher_au_site(): void {
		$avant = $this->empreinte_du_site();
		$b     = SauvegardeFabriquee::build(
			$this->dir,
			[
				'tables' => $this->options(),
				'dirs'   => [ 'wp-content', 'wp-content/uploads' ],
				'files'  => [
					'wp-content/uploads/a.txt' => 'contenu A',
					'wp-content/uploads/b.txt' => 'contenu B',
				],
			]
		);
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame(
			[
				'wp-content/uploads/a.txt' => 'contenu A',
				'wp-content/uploads/b.txt' => 'contenu B',
			],
			$this->contenus()
		);
		self::assertCount( 4, $this->staged(), '2 fichiers et 2 dossiers' );
		self::assertSame( 2, $stage['report']['files_added'] );
		self::assertSame( 1, $stage['report']['tables'] );
		self::assertSame( $avant, $this->empreinte_du_site() );
		self::assertContains( 'inodes_unverified', $stage['report']['warnings'] );
	}

	public function test_modes_masques_et_blob_sans_nom(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'x.txt' => 'x' ] ] );
		$this->preparer( $this->stager(), [ $b ] );
		$ligne = $this->staged()[0];

		self::assertSame( 0644, $ligne['mode'] );
		self::assertSame( 1, $ligne['blob'] );
		self::assertSame( hash( 'sha256', 'x' ), $ligne['sha256'] );
		self::assertFileExists( $this->dir . '/f/000000001' );
	}

	public function test_incrementale_prend_unchanged_dans_la_complete_et_ignore_deleted(): void {
		$full = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options(), 'files' => [ 'a.txt' => 'A1', 'b.txt' => 'B1', 'c.txt' => 'C1' ] ] );
		$inc  = SauvegardeFabriquee::build(
			$this->dir,
			[
				'type'      => 'incremental',
				'parent'    => $full['backup_id'],
				'tables'    => $this->options(),
				'files'     => [ 'b.txt' => 'B2' ],
				'unchanged' => [ 'a.txt' => 'A1' ],
				'deleted'   => [ 'c.txt' ],
			]
		);
		$stage = $this->preparer( $this->stager(), [ $full, $inc ] );

		self::assertSame( [ 'a.txt' => 'A1', 'b.txt' => 'B2' ], $this->contenus() );
		self::assertCount( 2, $this->staged() );
		self::assertSame( 2, $stage['report']['files_staged'] );
	}

	public function test_incrementale_qui_n_a_pas_la_complete_pour_parent(): void {
		$full = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$inc  = SauvegardeFabriquee::build( $this->dir, [ 'type' => 'incremental', 'parent' => str_repeat( '0', 32 ), 'files' => [ 'b.txt' => 'B' ], 'unchanged' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->preparer( $this->stager(), [ $full, $inc ] ) );
	}

	public function test_inchange_que_la_precedente_n_a_pas(): void {
		$full = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$inc  = SauvegardeFabriquee::build( $this->dir, [ 'type' => 'incremental', 'parent' => $full['backup_id'], 'files' => [ 'b.txt' => 'B' ], 'unchanged' => [ 'z.txt' => 'Z' ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $full, $inc ] ) );
	}

	public function test_chemin_refuse_fait_echouer_toute_la_restauration(): void {
		$ligne = [ 't' => 'file', 'path' => '../x', 'kind' => 'file', 'size' => 1, 'mtime' => 1, 'mode' => 0644, 'sha256' => str_repeat( 'a', 64 ), 'state' => 'stored', 'segment' => 0 ];
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'raw_lines' => [ $ligne ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
		self::assertSame( [], glob( $this->dir . '/f/*' ) ?: [] );
	}

	public function test_fichier_du_segment_absent_du_manifeste(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'unlisted' => [ 'intrus.php' => '<?php' ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_fichier_livre_deux_fois_a_la_place_d_un_autre_refuse(): void {
		// a.txt livré deux fois, b.txt listé mais jamais livré : mêmes totaux, mêmes décomptes (revue 2, constat 3).
		$b_ligne = [ 't' => 'file', 'path' => 'b.txt', 'kind' => 'file', 'size' => 2, 'mtime' => 1700000000, 'mode' => 0644, 'sha256' => null, 'state' => 'stored', 'segment' => 0 ];
		$b       = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'aa' ], 'twice' => [ 'a.txt' ], 'raw_lines' => [ $b_ligne ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_chemin_livre_deux_fois_refuse(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'twice' => [ 'ok.txt' ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_connecteur_et_wp_config_comptes_jamais_prepares(): void {
		$b     = SauvegardeFabriquee::build(
			$this->dir,
			[
				'files' => [
					'wp-config.php'                            => '<?php // secret',
					'wp-content/plugins/g2rd-connector/x.php'  => '<?php',
					'ok.txt'                                   => 'ok',
				],
			]
		);
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( [ 'ok.txt' => 'ok' ], $this->contenus() );
		self::assertSame( 2, $stage['report']['excluded'] );
	}

	public function test_fichiers_exclus_non_comptes_ajoutes(): void {
		// Banc R2-11, défaut 3 : le connecteur et wp-config.php ne sont jamais restaurés, donc jamais « ajoutés ».
		$b     = SauvegardeFabriquee::build(
			$this->dir,
			[
				'files' => [
					'wp-config.php'                           => '<?php // secret',
					'wp-content/plugins/g2rd-connector/x.php' => '<?php',
					'ok.txt'                                  => 'ok',
				],
			]
		);
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 1, $stage['report']['files_added'], 'seul ok.txt serait ajouté' );
	}

	public function test_portee_db_ne_compte_aucun_fichier_vivant_supprime(): void {
		// Banc R2-11, défaut 1 : une sauvegarde de base seule ne retire, ne change ni n'ajoute aucun fichier vivant.
		mkdir( $this->site . '/wp-content/uploads', 0777, true );
		file_put_contents( $this->site . '/wp-content/uploads/vivant.txt', 'vivant' );
		file_put_contents( $this->site . '/index.php', '<?php' );
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options() ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 0, $stage['report']['files_deleted'] );
		self::assertSame( 0, $stage['report']['files_changed'] );
		self::assertSame( 0, $stage['report']['files_added'] );
		self::assertSame( 1, $stage['report']['tables'] );
		self::assertSame( [], glob( $this->dir . '/f/*' ) ?: [], 'aucun fichier préparé' );
	}

	public function test_portee_complete_compte_toujours_le_fichier_vivant_en_trop(): void {
		// Garde-fou : la correction de la portée `db` ne désactive pas le parcours des portées avec fichiers.
		file_put_contents( $this->site . '/en-trop.txt', 'vivant' );
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options(), 'files' => [ 'ok.txt' => 'ok' ] ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 1, $stage['report']['files_deleted'] );
		self::assertSame( 1, $stage['report']['files_added'] );
	}

	public function test_lien_symbolique_compte_jamais_recree(): void {
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'links' => [ 'raccourci' => 'ok.txt' ] ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 1, $stage['report']['links_not_restored'] );
		self::assertSame( [ 'ok.txt' ], array_column( $this->staged(), 'path' ) );
	}

	public function test_non_lisible_compte_et_non_prepare(): void {
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'unreadable' => [ 'prive.txt' ] ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 1, $stage['report']['unreadable_kept'] );
		self::assertSame( [ 'ok.txt' ], array_column( $this->staged(), 'path' ) );
	}

	public function test_fichier_vivant_illisible_a_la_sauvegarde_n_est_pas_compte_supprime(): void {
		// Revue, constat 2 : le fichier vivant reste, il n'est ni préparé ni compté comme supprimé.
		file_put_contents( $this->site . '/prive.txt', 'vivant' );
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'unreadable' => [ 'prive.txt' ] ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 0, $stage['report']['files_deleted'] );
		self::assertSame( 1, $stage['report']['unreadable_kept'] );
	}

	public function test_dossier_illisible_a_la_sauvegarde_garde_son_contenu_vivant(): void {
		mkdir( $this->site . '/prive' );
		file_put_contents( $this->site . '/prive/dedans.txt', 'vivant' );
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'ok.txt' => 'ok' ], 'unreadable' => [ 'prive' ] ] );
		$stage = $this->preparer( $this->stager(), [ $b ] );

		self::assertSame( 0, $stage['report']['files_deleted'] );
	}

	public function test_place_de_la_base_comptee_sur_le_sql_en_clair(): void {
		// Revue, constat 3 : un dump très compressible occupe bien plus de place que ses segments.
		$tables = $this->options();
		$tables['wp_options']['rows'][] = [ '4', 'gros', str_repeat( 'x', 200000 ) ];
		$b      = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $tables ] );
		$stage  = $this->preparer( $this->stager(), [ $b ] );
		$sql    = $stage['dump'][ $b['backup_id'] ]['db_bytes'];

		self::assertGreaterThan( 200000, $sql );
		self::assertGreaterThan( filesize( $this->dir . '/seg-' . $b['backup_id'] . '-0.g2bk' ) * 3, $sql, 'plus que le segment compressé' );
	}

	public function test_empreinte_du_manifeste_differente(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ], 'bad_sha' => [ 'a.txt' ] ] );
		$this->assert_refus( RestoreRefused::INTEGRITY_FAILED, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_prefixe_different(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'prefix' => 'xx_', 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::PREFIX_MISMATCH, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_multisite_refuse(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::MULTISITE_UNSUPPORTED, fn () => $this->preparer( $this->stager( [ 'multisite' => true ] ), [ $b ] ) );
	}

	public function test_tables_au_manifeste_sans_segment_db_refusees(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options(), 'no_dump' => true, 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_segment_db_sans_table_au_manifeste_refuse(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'raw_dump_tail' => "-- rien\n" ] );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_home_different(): void {
		$tables = $this->options();
		$tables['wp_options']['rows'][1][2] = 'https://autre.test';
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $tables ] );
		$this->assert_refus( RestoreRefused::SITE_MISMATCH, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_manifeste_modifie_sur_le_disque_entre_deux_tranches_refuse(): void {
		$b      = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$stager = $this->stager();
		$stage  = $stager->advance( [ $b ], [], time() - 1 ); // le manifeste est validé, l'empreinte gardée.
		self::assertNotSame( [], $stage['manifest_sha'] );
		file_put_contents( $this->dir . '/manifest-' . $b['backup_id'] . '.jsonl', "\n", FILE_APPEND );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_cle_secrete_de_longueur_fausse_refus_constant_sans_la_cle(): void {
		$b           = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$b['secret'] = 'cle-trop-courte-SECRET';
		$journal     = (string) tempnam( sys_get_temp_dir(), 'g2rd-log' );
		$ancien      = (string) ini_set( 'error_log', $journal );
		try {
			$this->preparer( $this->stager(), [ $b ] );
			self::fail( 'Un refus était attendu.' );
		} catch ( RestoreRefused $e ) {
			$trace = (string) file_get_contents( $journal );
			ini_set( 'error_log', $ancien );
			unlink( $journal );
			self::assertStringContainsString( 'InvalidArgumentException', $trace, 'le nom de la classe seulement' );
			self::assertStringNotContainsString( 'SECRET', $trace );
			self::assertSame( RestoreRefused::INTERNAL_ERROR, $e->reason_code() );
			self::assertNull( $e->retry_after(), 'définitif' );
			self::assertNull( $e->getPrevious() );
			self::assertStringNotContainsString( 'SECRET', $e->getMessage() . $e->getTraceAsString() );
		}
	}

	public function test_siteurl_different(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options( 'https://autre.test' ) ] );
		$this->assert_refus( RestoreRefused::SITE_MISMATCH, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_dump_avec_instruction_interdite(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options(), 'raw_dump_tail' => "DROP DATABASE `x`;\n" ] );
		$this->assert_refus( RestoreRefused::DUMP_REFUSED, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_aucun_clair_de_base_sur_le_disque(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options(), 'files' => [ 'a.txt' => 'A' ] ] );
		$this->preparer( $this->stager(), [ $b ] );
		$tout = '';
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			$tout .= is_file( $f ) ? (string) file_get_contents( $f ) : '';
		}
		self::assertStringNotContainsString( 'valeur-secrete-xyz', $tout );
		self::assertStringNotContainsString( 'INSERT INTO', $tout );
	}

	public function test_reprise_apres_tranche_interrompue(): void {
		$b       = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => str_repeat( 'a', 250 ), 'b.txt' => 'bb', 'c.txt' => 'cc' ], 'chunk' => 100, 'records_per_segment' => 2 ] );
		$appels  = 0;
		$tombe   = function () use ( &$appels ): ?int {
			if ( ++$appels >= 4 ) {
				throw new \RuntimeException( 'panne simulée' );
			}
			return PHP_INT_MAX >> 2;
		};
		$stager  = $this->stager( [], [ 'free' => $tombe, 'recheck' => 100 ] );
		$stage   = [];
		$dernier = [];
		try {
			for ( $i = 0; $i < 50; $i++ ) {
				$dernier = $stage;
				$stage   = $stager->advance( [ $b ], $stage, time() - 1 );
			}
			self::fail( 'La panne aurait dû survenir.' );
		} catch ( \RuntimeException ) {
			// l'état gardé est celui d'avant la tranche interrompue.
		}
		$repris = $this->preparer( $this->stager( [], [ 'recheck' => 100 ] ), [ $b ], $dernier );
		$repris_contenus = $this->contenus();
		$repris_lignes   = file_get_contents( $this->dir . '/staged.jsonl' );
		$neuf   = $this->preparer( $this->stager( [], [ 'recheck' => 100 ] ), [ $b ] );

		self::assertSame( $repris_contenus, $this->contenus() );
		self::assertSame( $repris_lignes, file_get_contents( $this->dir . '/staged.jsonl' ) );
		self::assertSame( [ 'a.txt' => str_repeat( 'a', 250 ), 'b.txt' => 'bb', 'c.txt' => 'cc' ], $this->contenus() );
		self::assertSame( $neuf['report']['files_staged'], $repris['report']['files_staged'] );
	}

	public function test_place_insuffisante_avant_le_premier_blob(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::DISK_LOW, fn () => $this->preparer( $this->stager( [], [ 'free' => static fn (): ?int => DiskBudget::MARGIN ] ), [ $b ] ) );
		self::assertSame( [], glob( $this->dir . '/f/*' ) ?: [] );
	}

	public function test_place_recontrolee_tous_les_n_octets(): void {
		$b       = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => str_repeat( 'a', 250 ) ], 'chunk' => 100 ] );
		$appels  = 0;
		$compte  = static function () use ( &$appels ): ?int {
			++$appels;
			return PHP_INT_MAX >> 2;
		};
		$this->preparer( $this->stager( [], [ 'free' => $compte, 'recheck' => 100 ] ), [ $b ] );
		self::assertSame( 3, $appels, 'avant le premier blob, à 100 et à 200 octets' );
	}

	public function test_mesure_de_place_absente_avertit(): void {
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$stage = $this->preparer( $this->stager( [], [ 'free' => static fn (): ?int => null ] ), [ $b ] );
		self::assertContains( 'disk_unverified', $stage['report']['warnings'] );
	}

	public function test_morceau_qui_ne_suit_pas_le_precedent(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => str_repeat( 'a', 300 ) ], 'chunk' => 100, 'gap' => 10 ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_total_different_de_la_taille_du_manifeste(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'abc' ], 'manifest_size' => [ 'a.txt' => 99 ] ] );
		$this->assert_refus( RestoreRefused::PAYLOAD_INVALID, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_blob_existant_d_un_essai_precedent_recree(): void {
		file_put_contents( $this->dir . '/f/000000001', str_repeat( 'VIEUX', 100 ) );
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'neuf' ] ] );
		$this->preparer( $this->stager(), [ $b ] );
		self::assertSame( [ 'a.txt' => 'neuf' ], $this->contenus() );
	}

	public function test_lien_pose_a_la_place_d_un_blob(): void {
		$cible = $this->site . '/cible.txt';
		file_put_contents( $cible, 'intact' );
		self::lien_vers_un_fichier_ou_ignorer( $cible, $this->dir . '/f/000000001' );
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'pirate' ] ] );
		try {
			$this->preparer( $this->stager(), [ $b ] );
		} catch ( RestoreRefused ) {
			// refus attendu : le blob n'est jamais écrit au bout d'un lien.
		} finally {
			$lien = $this->dir . '/f/000000001';
			is_link( $lien ) ? @unlink( $lien ) : @rmdir( $lien ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- jonction Windows : rmdir.
		}
		self::assertSame( 'intact', file_get_contents( $cible ) );
	}

	public function test_prefixe_ambigu_dans_le_dump(): void {
		$tables                    = $this->options();
		$tables['wp_shop_options'] = [
			'create'  => str_replace( 'wp_options', 'wp_shop_options', self::CREATE ),
			'columns' => [ 'option_id', 'option_name', 'option_value' ],
			'rows'    => [ [ '1', 'siteurl', 'https://boutique.test' ] ],
		];
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $tables ] );
		$this->assert_refus( RestoreRefused::PREFIX_AMBIGUOUS, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_prefixe_ambigu_dans_la_base(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options() ] );
		$this->assert_refus(
			RestoreRefused::PREFIX_AMBIGUOUS,
			fn () => $this->preparer( $this->stager( [ 'live_tables' => [ 'wp_options', 'wp_shop_options' ] ], [ 'has_siteurl' => static fn ( string $t ): bool => 'wp_shop_options' === $t ] ), [ $b ] )
		);
	}

	public function test_dossier_prive_sur_un_autre_disque(): void {
		$b    = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$prive = WorkDir::private_dir();
		$stat = static fn ( string $p ): array => [ 'dev' => rtrim( $p, '/' ) === rtrim( $prive, '/' ) ? 2 : 1 ];
		$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager( [], [ 'stat' => $stat ] ), [ $b ] ) );
	}

	public function test_racine_qui_passe_par_un_lien(): void {
		$vrai = $this->site . '-reel';
		mkdir( $vrai . '/wp-content', 0777, true );
		$lien = $this->site . '-lien';
		self::lien_vers_un_dossier( $vrai, $lien );
		if ( ! is_dir( $lien ) && ! file_exists( $lien ) ) {
			self::markTestSkipped( 'Liens indisponibles sur ce poste.' );
		}
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		try {
			$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager( [ 'abspath' => $lien, 'content_dir' => $lien . '/wp-content' ] ), [ $b ] ) );
		} finally {
			@unlink( $lien ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@rmdir( $lien ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->retirer_arbre( $vrai );
		}
	}

	public function test_tables_a_l_etiquette_de_la_restauration_deja_presentes(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'tables' => $this->options() ] );
		$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager( [ 'live_tables' => [ 'wp_options', 'g2rsa1b2c3d4e5f6_options' ] ] ), [ $b ] ) );
	}

	public function test_bascule_trop_longue(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::SWITCH_TOO_LONG, fn () => $this->preparer( $this->stager( [ 'max_execution_time' => 2 ], [ 'rename_us' => static fn (): float => 1000000.0 ] ), [ $b ] ) );
	}

	public function test_garde_deja_presente(): void {
		mkdir( $this->site . '/wp-content/mu-plugins', 0777, true );
		file_put_contents( $this->site . '/wp-content/mu-plugins/000-g2rd-restore-guard.php', '<?php' );
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}

	public function test_cles_etrangeres_ou_droits_manquants(): void {
		$b = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager( [ 'live_foreign_keys' => true ] ), [ $b ] ) );
		$this->assert_refus( RestoreRefused::RETURN_POINT_IMPOSSIBLE, fn () => $this->preparer( $this->stager( [ 'grants_ok' => false ] ), [ $b ] ) );
	}

	public function test_avertissements_de_version(): void {
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ], 'head' => [ 'php' => '99.0.0', 'wp_config_outside_root' => true ] ] );
		$stage = $this->preparer( $this->stager( [ 'wp_version' => '6.9' ] ), [ $b ] );
		foreach ( [ 'wp_version_differs', 'php_version_older', 'wp_config_not_restored' ] as $code ) {
			self::assertContains( $code, $stage['report']['warnings'] );
		}
	}

	public function test_index_modifie_entre_deux_tranches(): void {
		$b     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$stager = $this->stager();
		$stage = $stager->advance( [ $b ], [], time() - 1 );
		$index = $this->dir . '/index-' . $b['backup_id'] . '.bin';
		$bytes = (string) file_get_contents( $index );
		file_put_contents( $index, substr( $bytes, 0, -2 ) . ( 'a' === substr( $bytes, -2, 1 ) ? 'b' : 'a' ) . substr( $bytes, -1 ) );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $stager->advance( [ $b ], $stage, time() - 1 ) );
	}

	public function test_en_tete_de_segment_d_une_autre_sauvegarde(): void {
		$a     = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$autre = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		// Le segment 0 de A est remplacé par celui de B, et l'index de A (donc son empreinte dans l'état) suit :
		// seul le contrôle de l'en-tête face à l'index peut encore refuser.
		$index = BackupIndex::parse( (string) file_get_contents( $this->dir . '/index-' . $a['backup_id'] . '.bin' ) );
		$autre_index = BackupIndex::parse( (string) file_get_contents( $this->dir . '/index-' . $autre['backup_id'] . '.bin' ) );
		copy( $this->dir . '/' . $autre['segments'][0], $this->dir . '/' . $a['segments'][0] );
		$index['segments'][0] = $autre_index['segments'][0];
		$bytes = BackupIndex::encode( $index );
		file_put_contents( $this->dir . '/index-' . $a['backup_id'] . '.bin', $bytes );
		$a['index_sha256'] = hash( 'sha256', $bytes );
		$this->assert_refus( RestoreRefused::INTEGRITY_FAILED, fn () => $this->preparer( $this->stager(), [ $a ] ) );
	}

	public function test_segment_dont_l_empreinte_ne_suit_pas_l_index(): void {
		$b      = SauvegardeFabriquee::build( $this->dir, [ 'files' => [ 'a.txt' => 'A' ] ] );
		$chemin = $this->dir . '/' . $b['segments'][0];
		$octets = (string) file_get_contents( $chemin );
		file_put_contents( $chemin, substr( $octets, 0, -1 ) . chr( ord( substr( $octets, -1 ) ) ^ 1 ) );
		$this->assert_refus( RestoreRefused::INTEGRITY_FAILED, fn () => $this->preparer( $this->stager(), [ $b ] ) );
	}
}
