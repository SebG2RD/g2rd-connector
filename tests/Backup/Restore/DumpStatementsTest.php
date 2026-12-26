<?php
/**
 * Relecture du dump sur une liste fermée (plan M4, R2-6, D-M4-5) : instructions admises, refus,
 * indépendance du découpage en morceaux, jeux hexadécimaux (M3), vecteurs de l'écrivain.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\DumpStatements;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DumpStatementsTest extends TestCase {

	private const HEAD = "-- G2RD backup dump v1\n/*!40101 SET NAMES utf8mb4 */;\n/*!40103 SET TIME_ZONE='+00:00' */;\nSET FOREIGN_KEY_CHECKS=0;\n";

	private const CREATE = "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL COMMENT 'l''avis ; \\\\ fin',\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

	private function table( string $create = self::CREATE ): string {
		return "DROP TABLE IF EXISTS `wp_options`;\n" . $create . ";\n";
	}

	private function insert(): string {
		return "INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) VALUES\n('1','siteurl','https://a.test/;\\n'),\n('2',_utf8mb4 0x7a,NULL);\n";
	}

	/**
	 * @return array{statements: list<array{kind: string, table: string|null}>, tables: array<string, int>, foreign_keys: bool}
	 */
	private function lire( string $dump, int $chunk = 7, ?string $create = null, int $rows = 2, string $charset = 'utf8mb4' ): array {
		$vus  = [];
		$lect = new DumpStatements(
			'wp_',
			$charset,
			[
				'wp_options' => [
					'rows'          => $rows,
					'create_sha256' => hash( 'sha256', $create ?? self::CREATE ),
				],
			],
			static function ( string $statement, string $kind, ?string $table ) use ( &$vus ): void {
				$vus[] = [
					'kind'  => $kind,
					'table' => $table,
				];
			}
		);
		foreach ( str_split( $dump, $chunk ) as $morceau ) {
			$lect->push( $morceau );
		}
		$fin = $lect->finish();

		return [
			'statements'   => $vus,
			'tables'       => $fin['tables'],
			'foreign_keys' => $fin['foreign_keys'],
		];
	}

	private function dump( string $middle ): string {
		return self::HEAD . $middle . "SET FOREIGN_KEY_CHECKS=1;\n";
	}

	public function test_dump_conforme_quel_que_soit_le_decoupage(): void {
		foreach ( [ 1, 3, 7, 64, 100000 ] as $chunk ) {
			$lu = $this->lire( $this->dump( $this->table() . $this->insert() ), $chunk );
			self::assertSame( [ 'wp_options' => 2 ], $lu['tables'], (string) $chunk );
			self::assertSame( [ 'set_names', 'set_time_zone', 'fk_off', 'drop', 'create', 'insert', 'fk_on' ], array_column( $lu['statements'], 'kind' ) );
		}
	}

	/** @return iterable<string, array{string}> */
	public static function dumps_refuses(): iterable {
		$head = self::HEAD;
		$fin  = "SET FOREIGN_KEY_CHECKS=1;\n";
		$pre  = $head . "DROP TABLE IF EXISTS `wp_options`;\n" . self::CREATE . ";\n";
		yield 'sans en-tête' => [ "SET FOREIGN_KEY_CHECKS=0;\n" ];
		yield 'en-tête tronquée' => [ '-- G2RD backup dump' ];
		yield 'instruction inconnue' => [ $head . "DELETE FROM `wp_users`;\n" . $fin ];
		yield 'autre préfixe' => [ $head . "DROP TABLE IF EXISTS `other_x`;\n" . $fin ];
		yield 'DROP suivi d\'un reste' => [ $head . "DROP TABLE IF EXISTS `wp_options` CASCADE;\n" . $fin ];
		yield 'appel de fonction dans un INSERT' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n(LOAD_FILE('/etc/passwd'));\n" . $fin ];
		yield 'sous-requête' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n((SELECT 1));\n" . $fin ];
		yield 'introducteur sans nom de jeu' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n(_ 0x41);\n" . $fin ];
		yield 'nombre nu' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n(1);\n" . $fin ];
		yield 'valeur suivie d\'une expression' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n('1'+SLEEP(5));\n" . $fin ];
		yield 'virgule finale' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n('1',);\n" . $fin ];
		yield 'ligne vide entre deux lignes' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n('1'),\n\n('2');\n" . $fin ];
		yield 'colonne sans nom' => [ $pre . "INSERT INTO `wp_options` (``) VALUES\n('1');\n" . $fin ];
		yield 'moteur FEDERATED (SSRF)' => [ $head . "DROP TABLE IF EXISTS `wp_options`;\n" . str_replace( 'ENGINE=InnoDB', "ENGINE=FEDERATED CONNECTION='mysql://x'", self::CREATE ) . ";\n" . $fin ];
		yield 'DATA DIRECTORY' => [ $head . "DROP TABLE IF EXISTS `wp_options`;\n" . self::CREATE . " DATA DIRECTORY='/tmp';\n" . $fin ];
		yield 'chaîne non fermée' => [ $pre . "INSERT INTO `wp_options` (`option_id`) VALUES\n('1);\n" . $fin ];
		yield 'deux instructions collées' => [ $head . "SET FOREIGN_KEY_CHECKS=1; DROP TABLE `wp_x`;\n" ];
		yield 'octets après la fin' => [ $head . $fin . "SELECT 1;\n" ];
		yield 'instruction sans fin de ligne' => [ $head . 'SET FOREIGN_KEY_CHECKS=1;' ];
		yield 'INSERT avant CREATE' => [ $head . "INSERT INTO `wp_options` () VALUES\n();\n" . $fin ];
		yield 'commentaire dans un CREATE' => [ $head . "DROP TABLE IF EXISTS `wp_options`;\n" . str_replace( 'ENGINE=InnoDB', '/*!50100 x */ ENGINE=InnoDB', self::CREATE ) . ";\n" . $fin ];
		yield 'SET NAMES différent du manifeste' => [ str_replace( 'utf8mb4 */', 'latin1 */', $head ) . $fin ];
		yield 'fuseau modifié' => [ str_replace( "'+00:00'", "'+02:00'", $head ) . $fin ];
		yield 'sans la fin' => [ $head . $pre ];
	}

	#[DataProvider( 'dumps_refuses' )]
	public function test_refus( string $dump ): void {
		try {
			$this->lire( $dump );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DUMP_REFUSED, $e->reason_code() );
		}
	}

	/**
	 * CREATE piégés dont le manifeste porte la bonne empreinte : le manifeste est dans le même domaine
	 * de confiance que le dump, seule check_create() les arrête (revue de sécurité R2-6).
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function create_pieges(): iterable {
		$debut = "CREATE TABLE `wp_options` (\n  `a` int\n)";
		yield 'apostrophe dans un identifiant qui cache DATA DIRECTORY' => [ "CREATE TABLE `wp_options` (\n  `a'` int\n) DATA DIRECTORY='/tmp' ENGINE=InnoDB" ];
		yield 'chaîne entre guillemets qui cache CONNECTION' => [ $debut . " ENGINE=InnoDB COMMENT \"'\" CONNECTION=\"mysql://x/db/t\" COMMENT \"'\"" ];
		yield 'second moteur sans signe égal' => [ $debut . " ENGINE=InnoDB ENGINE FEDERATED COMMENT='mysql://x/db/t'" ];
		yield 'second moteur avec espaces' => [ $debut . " ENGINE=InnoDB ENGINE = CONNECT TABLE_TYPE=CSV FILE_NAME='/var/www/x.php'" ];
		yield 'moteur entre apostrophes' => [ $debut . " ENGINE=InnoDB ENGINE='FEDERATED'" ];
		yield 'table dans une autre base' => [ "CREATE TABLE `wp_options`.`users` (\n  `a` int\n) ENGINE=InnoDB" ];
		yield 'copie par LIKE' => [ 'CREATE TABLE `wp_options` LIKE `wp_users`' ];
		yield 'moteur FEDERATED' => [ $debut . " ENGINE=FEDERATED CONNECTION='mysql://x/db/t'" ];
		yield 'DATA DIRECTORY' => [ $debut . " ENGINE=InnoDB DATA DIRECTORY='/tmp'" ];
		yield 'commentaire exécutable' => [ $debut . ' /*!50100 x */ ENGINE=InnoDB' ];
		yield 'commentaire de fin de ligne' => [ $debut . " ENGINE=InnoDB -- x\n" ];
		yield 'commentaire dièse' => [ $debut . " ENGINE=InnoDB # x\n" ];
		yield 'SELECT' => [ $debut . ' ENGINE=InnoDB SELECT 1' ];
		yield 'UNION' => [ $debut . ' ENGINE=MyISAM UNION=(`wp_users`)' ];
		yield 'moteur hors liste' => [ $debut . ' ENGINE=MEMORY' ];
		yield 'sans moteur' => [ $debut ];
		yield 'TABLE autre à la place du SELECT (MySQL 8.0.19+)' => [ $debut . ' ENGINE=InnoDB TABLE `wp_users`' ];
		yield 'VALUES ROW à la place du SELECT (MySQL 8.0.19+)' => [ $debut . ' ENGINE=InnoDB VALUES ROW(1)' ];
		yield 'WITH après les colonnes' => [ $debut . ' ENGINE=InnoDB WITH SYSTEM VERSIONING' ];
		yield 'LIKE après les colonnes' => [ $debut . ' ENGINE=InnoDB LIKE `wp_users`' ];
		yield 'option inconnue' => [ $debut . ' ENGINE=InnoDB TABLESPACE=ts' ];
		yield 'texte avant les options' => [ $debut . ' IGNORE ENGINE=InnoDB' ];
		yield 'point-virgule hors chaîne' => [ $debut . ' ENGINE=InnoDB; SELECT 1' ];
	}

	#[DataProvider( 'create_pieges' )]
	public function test_create_piege_refuse_meme_avec_la_bonne_empreinte( string $create ): void {
		$this->expectException( RestoreRefused::class );
		$this->lire( $this->dump( $this->table( $create ) ), 7, $create, 0 );
	}

	public function test_create_options_usuelles_admises(): void {
		$create = "CREATE TABLE `wp_options` (\n  `a` int\n) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci ROW_FORMAT=DYNAMIC COMMENT='l''avis'";

		self::assertSame( [ 'wp_options' => 0 ], $this->lire( $this->dump( $this->table( $create ) ), 7, $create, 0 )['tables'] );
	}

	public function test_create_partitionne_a_moteurs_admis(): void {
		$create = "CREATE TABLE `wp_options` (\n  `a` int\n) ENGINE=InnoDB\n PARTITION BY HASH (`a`)\n(PARTITION `p0` ENGINE = InnoDB,\n PARTITION `p1` ENGINE = InnoDB)";

		self::assertSame( [ 'wp_options' => 0 ], $this->lire( $this->dump( $this->table( $create ) ), 7, $create, 0 )['tables'] );
	}

	/**
	 * DROP hors de la paire DROP + CREATE de l'écrivain : jamais remis au `sink`.
	 *
	 * @return iterable<string, array{string}>
	 */
	public static function drops_refuses(): iterable {
		$paire = "DROP TABLE IF EXISTS `wp_options`;\n" . self::CREATE . ";\n";
		yield 'table hors manifeste' => [ "DROP TABLE IF EXISTS `wp_shop_options`;\n" . $paire ];
		yield 'table déjà créée' => [ $paire . "DROP TABLE IF EXISTS `wp_options`;\n" ];
		yield 'deux DROP de suite' => [ "DROP TABLE IF EXISTS `wp_options`;\n" . $paire ];
		yield 'DROP sans CREATE avant la fin' => [ "DROP TABLE IF EXISTS `wp_options`;\n" ];
	}

	#[DataProvider( 'drops_refuses' )]
	public function test_drop_hors_paire_refuse_avant_le_sink( string $middle ): void {
		$vus  = [];
		$lect = new DumpStatements(
			'wp_',
			'utf8mb4',
			[
				'wp_options' => [
					'rows'          => 0,
					'create_sha256' => hash( 'sha256', self::CREATE ),
				],
			],
			static function ( string $statement, string $kind, ?string $table ) use ( &$vus ): void {
				$vus[] = $kind . ':' . $table;
			}
		);
		try {
			$lect->push( $this->dump( $middle ) );
			$lect->finish();
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DUMP_REFUSED, $e->reason_code() );
		}
		// Au plus le DROP de la paire légitime ; ni l'autre table, ni un second DROP, ni la fin.
		self::assertLessThanOrEqual( 1, count( array_keys( $vus, 'drop:wp_options', true ) ) );
		self::assertNotContains( 'drop:wp_shop_options', $vus );
		self::assertNotContains( 'fk_on:', $vus );
	}

	public function test_create_modifie_par_rapport_au_manifeste(): void {
		$this->expectException( RestoreRefused::class );
		$this->lire( $this->dump( $this->table( str_replace( '191', '255', self::CREATE ) ) . $this->insert() ) );
	}

	public function test_nombre_de_lignes_different_du_manifeste(): void {
		$this->expectException( RestoreRefused::class );
		$this->lire( $this->dump( $this->table() . $this->insert() ), 7, null, 3 );
	}

	public function test_table_du_manifeste_absente_du_dump(): void {
		$this->expectException( RestoreRefused::class );
		$this->lire( $this->dump( '' ) );
	}

	public function test_cles_etrangeres_relevees(): void {
		$create = str_replace( "PRIMARY KEY (`option_id`)\n", "PRIMARY KEY (`option_id`),\n  CONSTRAINT `fk` FOREIGN KEY (`option_id`) REFERENCES `wp_posts` (`ID`)\n", self::CREATE );
		$lu     = $this->lire( $this->dump( $this->table( $create ) . $this->insert() ), 7, $create );
		self::assertTrue( $lu['foreign_keys'] );
		self::assertFalse( $this->lire( $this->dump( $this->table() . $this->insert() ) )['foreign_keys'] );
	}

	public function test_jeu_de_caracteres_hors_liste_refuse_des_la_construction(): void {
		$this->expectException( RestoreRefused::class );
		new DumpStatements( 'wp_', 'ujis', [], static function (): void {} );
	}

	public function test_un_insert_de_plusieurs_mio_est_lu_sans_limite_de_pcre(): void {
		$ligne  = "('1','" . str_repeat( "a\\'b\\\\", 50 ) . "',NULL),\n";
		$lignes = str_repeat( $ligne, 30000 ) . "('2','x',0x7a)";
		$insert = "INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) VALUES\n" . $lignes . ";\n";
		self::assertGreaterThan( 8 * 1024 * 1024, strlen( $insert ) );

		$lu = $this->lire( $this->dump( $this->table() . $insert ), 1048576, null, 30001 );

		self::assertSame( [ 'wp_options' => 30001 ], $lu['tables'] );
	}

	public function test_colonnes_vides_et_lignes_vides(): void {
		$insert = "INSERT INTO `wp_options` () VALUES\n(),\n(),\n();\n";

		self::assertSame( [ 'wp_options' => 3 ], $this->lire( $this->dump( $this->table() . $insert ), 5, null, 3 )['tables'] );
	}

	private function dump_gbk( string $values ): string {
		$create = str_replace( 'utf8mb4', 'gbk', self::CREATE );

		return str_replace( 'utf8mb4 */', 'gbk */', self::HEAD )
			. "DROP TABLE IF EXISTS `wp_options`;\n" . $create . ";\n"
			. "INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) VALUES\n" . $values . ";\n"
			. "SET FOREIGN_KEY_CHECKS=1;\n";
	}

	public function test_jeu_hexadecimal_admet_les_valeurs_de_l_ecrivain(): void {
		$create = str_replace( 'utf8mb4', 'gbk', self::CREATE );
		$lu     = $this->lire( $this->dump_gbk( "(0x31,_gbk 0x7a,''),\n(0x32,NULL,_gbk 0xbf5c)" ), 7, $create, 2, 'gbk' );
		self::assertSame( [ 'wp_options' => 2 ], $lu['tables'] );
	}

	/** @return iterable<string, array{string}> */
	public static function valeurs_gbk_refusees(): iterable {
		yield 'chaîne non vide' => [ "(0x31,'a',NULL)" ];
		yield 'octet de tête suivi d\'un antislash' => [ "(0x31,'\xbf\\',NULL)" ];
		yield 'octet haut hors chaîne' => [ "(0x31,_gbk 0x7a,NULL) \xbf" ];
	}

	#[DataProvider( 'valeurs_gbk_refusees' )]
	public function test_jeu_hexadecimal_refuse( string $values ): void {
		$create = str_replace( 'utf8mb4', 'gbk', self::CREATE );
		$this->expectException( RestoreRefused::class );
		$this->lire( $this->dump_gbk( $values ), 7, $create, 1, 'gbk' );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function vecteurs_inserts(): iterable {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-payload-vectors.json' ), true, 32, JSON_THROW_ON_ERROR );
		foreach ( $v['sql_inserts'] as $cas ) {
			yield $cas['name'] => [ $cas ];
		}
	}

	/**
	 * Chaque INSERT produit par l'écrivain est admis, sauf les noms ou valeurs non ASCII d'un jeu
	 * hexadécimal : refusés par construction (M3, limite écrite dans le plan et dans la doc).
	 *
	 * @param array<string, mixed> $cas
	 */
	#[DataProvider( 'vecteurs_inserts' )]
	public function test_les_insert_de_l_ecrivain_sont_admis( array $cas ): void {
		$table  = (string) hex2bin( $cas['table_hex'] );
		$ident  = '`' . str_replace( '`', '``', $table ) . '`';
		$create = 'CREATE TABLE ' . $ident . " (\n  `x` int\n) ENGINE=InnoDB";
		$insert = (string) hex2bin( $cas['expected_hex'] );
		$dump   = str_replace( 'utf8mb4', $cas['charset'], self::HEAD ) . 'DROP TABLE IF EXISTS ' . $ident . ";\n" . $create . ";\n" . $insert . "SET FOREIGN_KEY_CHECKS=1;\n";
		$lect   = new DumpStatements(
			'wp_',
			$cas['charset'],
			[
				$table => [
					'rows' => count( $cas['rows_hex'] ),
					'create_sha256' => hash( 'sha256', $create ),
				],
			],
			static function (): void {}
		);
		$haut   = 1 === preg_match( '/[\x80-\xff]/', $dump );
		$hex    = in_array( $cas['charset'], [ 'big5', 'cp932', 'gbk', 'sjis', 'gb18030' ], true );

		if ( $hex && $haut ) {
			$this->expectException( RestoreRefused::class );
		}
		foreach ( str_split( $dump, 13 ) as $morceau ) {
			$lect->push( $morceau );
		}
		$fin = $lect->finish();

		self::assertSame( [ $table => count( $cas['rows_hex'] ) ], $fin['tables'] );
	}

	public function test_les_en_tetes_de_l_ecrivain_sont_admis(): void {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-payload-vectors.json' ), true, 32, JSON_THROW_ON_ERROR );
		self::assertNotEmpty( $v['sql_headers'] );
		foreach ( $v['sql_headers'] as $cas ) {
			$lect = new DumpStatements( 'wp_', $cas['charset'], [], static function (): void {} );
			$lect->push( (string) hex2bin( $cas['expected_hex'] ) . "SET FOREIGN_KEY_CHECKS=1;\n" );
			self::assertSame( [], $lect->finish()['tables'], $cas['charset'] );
		}
	}

	/**
	 * Lecteur neuf sur le manifeste de test ; $vus reçoit le type de chaque instruction admise.
	 *
	 * @param list<string> $vus
	 */
	private function lecteur( array &$vus ): DumpStatements {
		return new DumpStatements(
			'wp_',
			'utf8mb4',
			[
				'wp_options' => [
					'rows'          => 2,
					'create_sha256' => hash( 'sha256', self::CREATE ),
				],
			],
			static function ( string $statement, string $kind ) use ( &$vus ): void {
				$vus[] = $kind;
			}
		);
	}

	/** Reprise (R2-7 bis) : l'état à la dernière instruction complète, puis relecture du début de l'instruction en attente. */
	public function test_reprise_a_chaque_octet_donne_le_meme_resultat_qu_une_lecture_d_un_trait(): void {
		$dump = $this->dump( $this->table() . $this->insert() );
		$tout = [];
		$ref  = $this->lecteur( $tout );
		$ref->push( $dump );
		$attendu = $ref->finish();

		for ( $coupe = 0; $coupe <= strlen( $dump ); $coupe++ ) {
			$avant = [];
			$a     = $this->lecteur( $avant );
			$a->push( substr( $dump, 0, $coupe ) );
			$point = $a->checkpoint();
			$debut = $coupe - $a->pending_bytes();

			$apres = [];
			$b     = $this->lecteur( $apres );
			$b->resume( $point );
			$b->push( substr( $dump, $debut ) );

			self::assertSame( $attendu, $b->finish(), 'coupe à ' . $coupe );
			self::assertSame( $tout, array_merge( $avant, $apres ), 'chaque instruction vue une seule fois, coupe à ' . $coupe );
		}
	}

	public function test_reprise_ne_garde_aucun_octet_de_l_instruction_en_attente(): void {
		$dump = $this->dump( $this->table() . $this->insert() );
		$vus  = [];
		$a    = $this->lecteur( $vus );
		$a->push( substr( $dump, 0, strlen( $dump ) - 40 ) ); // au milieu de l'INSERT.
		$point = $a->checkpoint();

		self::assertGreaterThan( 0, $a->pending_bytes() );
		self::assertStringNotContainsString( 'siteurl', (string) json_encode( $point ), 'le SQL en attente n\'est pas dans le report' );
		self::assertSame( [ 'header', 'count', 'ended', 'dropped', 'tables', 'foreign_keys' ], array_keys( $point ) );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function points_invalides(): iterable {
		$ok = [
			'header'       => true,
			'count'        => 5,
			'ended'        => false,
			'dropped'      => null,
			'tables'       => [ 'wp_options' => 0 ],
			'foreign_keys' => false,
		];
		yield 'clé en trop' => [ $ok + [ 'extra' => 1 ] ];
		yield 'clé manquante' => [ array_diff_key( $ok, [ 'count' => 1 ] ) ];
		yield 'compteur négatif' => [ [ 'count' => -1 ] + $ok ];
		yield 'compteur de mauvais type' => [ [ 'count' => '5' ] + $ok ];
		yield 'drapeau de mauvais type' => [ [ 'header' => 1 ] + $ok ];
		yield 'table hors manifeste' => [ [ 'tables' => [ 'wp_autre' => 0 ] ] + $ok ];
		yield 'lignes négatives' => [ [ 'tables' => [ 'wp_options' => -1 ] ] + $ok ];
		yield 'table supprimée hors manifeste' => [ [ 'dropped' => 'wp_autre' ] + $ok ];
		yield 'table supprimée déjà remplie' => [ [ 'dropped' => 'wp_options' ] + $ok ];
		yield 'sans en-tête mais déjà compté' => [ [ 'header' => false ] + $ok ];
		yield 'fin déclarée avant l\'en-tête' => [ [ 'header' => false, 'count' => 0, 'ended' => true, 'tables' => [] ] + $ok ];
	}

	/**
	 * @param array<string, mixed> $point
	 */
	#[DataProvider( 'points_invalides' )]
	public function test_reprise_refuse_un_point_incoherent_par_un_code_propre( array $point ): void {
		$vus = [];
		try {
			$this->lecteur( $vus )->resume( $point );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::DB_CARRY_INVALID, $e->reason_code() );
		}
	}

	public function test_reprise_seulement_sur_un_lecteur_neuf(): void {
		$vus = [];
		$a   = $this->lecteur( $vus );
		$a->push( self::HEAD );

		$this->expectException( \LogicException::class );
		$a->resume( $a->checkpoint() );
	}
}
