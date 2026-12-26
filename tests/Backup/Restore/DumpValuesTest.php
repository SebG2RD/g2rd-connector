<?php
/**
 * Lecture des colonnes et valeurs d'un INSERT admis (plan M4, R2-7) : inverse exact de
 * DatabaseDumper::quote() sur les vecteurs partagés, et refus de toute forme inattendue.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Content\DatabaseDumper;
use G2RD\Connector\Backup\Restore\DumpValues;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DumpValuesTest extends TestCase {

	private const HEAD = "INSERT INTO `wp_options` (`option_id`,`option_name`,`option_value`) VALUES\n";

	/** @return list<list<string|null>> */
	private static function lire( string $insert ): array {
		return iterator_to_array( DumpValues::tuples( $insert ), false );
	}

	public function test_valeurs_du_plan(): void {
		self::assertSame( [ [ '1', 'siteurl', 'https://a.test', 'yes' ] ], self::lire( "INSERT INTO `t` (`a`,`b`,`c`,`d`) VALUES\n('1','siteurl','https://a.test','yes')" ) );
		self::assertSame( [ [ 'z', null, "a'b" ] ], self::lire( "INSERT INTO `t` (`a`,`b`,`c`) VALUES\n(_utf8mb4 0x7a,NULL,'a\\'b')" ) );
		self::assertSame( [ [ "\x00\xff" ] ], self::lire( "INSERT INTO `t` (`a`) VALUES\n(0x00ff)" ) );
	}

	public function test_colonnes_et_plusieurs_lignes(): void {
		$insert = self::HEAD . "('1','siteurl','a'),\n('2','home',NULL)";
		self::assertSame( [ 'option_id', 'option_name', 'option_value' ], DumpValues::columns( $insert ) );
		self::assertSame( [ [ '1', 'siteurl', 'a' ], [ '2', 'home', null ] ], self::lire( $insert ) );
	}

	public function test_identifiant_avec_accent_grave_et_colonnes_vides(): void {
		self::assertSame( [ 'a`b' ], DumpValues::columns( "INSERT INTO `t` (`a``b`) VALUES\n('x')" ) );
		self::assertSame( [ [], [] ], self::lire( "INSERT INTO `t` () VALUES\n(),\n()" ) );
	}

	public function test_valeurs_de_l_ecrivain_sur_les_vecteurs(): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- fixture locale.
		$fichier  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-payload-vectors.json' );
		$vecteurs = json_decode( $fichier, true, 512, JSON_THROW_ON_ERROR );
		self::assertNotEmpty( $vecteurs['sql_values'] );
		foreach ( $vecteurs['sql_values'] as $cas ) {
			$valeur = null === $cas['value_hex'] ? null : (string) hex2bin( $cas['value_hex'] );
			$ecrit  = DatabaseDumper::quote( $valeur, $cas['binary'], $cas['charset'] );
			self::assertSame( [ [ $valeur ] ], self::lire( "INSERT INTO `t` (`a`) VALUES\n(" . $ecrit . ')' ), $cas['name'] );
		}
	}

	public function test_grosse_valeur_sans_expression_reguliere(): void {
		$grosse = str_repeat( "x\\'y", 3000000 );
		$lignes = self::lire( "INSERT INTO `t` (`a`) VALUES\n('" . $grosse . "')" );
		self::assertSame( 12000000 - 3000000, strlen( $lignes[0][0] ) );
	}

	/** @return iterable<string, array{string}> */
	public static function formes_refusees(): iterable {
		yield 'pas un INSERT' => [ 'DROP TABLE `t`' ];
		yield 'sans VALUES' => [ 'INSERT INTO `t` (`a`)' ];
		yield 'nombre nu' => [ "INSERT INTO `t` (`a`) VALUES\n(1)" ];
		yield 'chaîne non fermée' => [ "INSERT INTO `t` (`a`) VALUES\n('abc" ];
		yield 'échappement inconnu' => [ "INSERT INTO `t` (`a`) VALUES\n('a\\qb')" ];
		yield 'hexadécimal impair' => [ "INSERT INTO `t` (`a`) VALUES\n(0xabc)" ];
		yield 'hexadécimal vide' => [ "INSERT INTO `t` (`a`) VALUES\n(0x)" ];
		yield 'jeu sans nom' => [ "INSERT INTO `t` (`a`) VALUES\n(_ 0x41)" ];
		yield 'nombre de valeurs différent' => [ "INSERT INTO `t` (`a`,`b`) VALUES\n('x')" ];
		yield 'séparateur de ligne absent' => [ "INSERT INTO `t` (`a`) VALUES\n('x'),('y')" ];
		yield 'identifiant vide' => [ "INSERT INTO `t` (``) VALUES\n('x')" ];
		yield 'identifiant non fermé' => [ "INSERT INTO `t` (`a) VALUES\n('x')" ];
	}

	#[DataProvider( 'formes_refusees' )]
	public function test_forme_refusee( string $insert ): void {
		$this->expectExceptionObject( new RestoreRefused( RestoreRefused::DUMP_REFUSED ) );
		DumpValues::columns( $insert );
		self::lire( $insert );
	}
}
