<?php
/**
 * Options du connecteur préservées pendant l'import d'une base restaurée (plan M4, R1-6, D-M4-4) :
 * la règle par préfixe couvre chaque option déclarée dans le code, et rien de WordPress.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\PreservedOptions;
use G2RD\Connector\Tests\TestCase;

final class PreservedOptionsTest extends TestCase {

	/** Toute option ou tout préfixe d'option déclaré par une constante OPTION* du connecteur est préservé. */
	public function test_chaque_option_declaree_dans_le_code_est_preservee(): void {
		$noms = [];
		$iter = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 3 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $fichier ) {
			if ( 'php' !== $fichier->getExtension() ) {
				continue;
			}
			preg_match_all( "/OPTION[A-Z_]*\s*=\s*'([a-z0-9_]+)'/", (string) file_get_contents( $fichier->getPathname() ), $m );
			$noms = array_merge( $noms, $m[1] );
		}
		$noms = array_values( array_diff( array_unique( $noms ), [ '_site_transient_' ] ) );
		self::assertGreaterThan( 20, count( $noms ), 'relevé des constantes trop court : motif à revoir' );
		foreach ( $noms as $nom ) {
			// Un préfixe (« g2rd_cmdrun_ ») vaut pour les options qui le prolongent.
			self::assertTrue( PreservedOptions::preserved( $nom ) || PreservedOptions::preserved( $nom . 'x' ), $nom );
		}
	}

	public function test_les_options_de_wordpress_et_les_transients_ne_sont_pas_preservees(): void {
		// Limite écrite : les lignes des transients du connecteur (`_transient_g2rd_…`) suivent la base restaurée.
		foreach ( [ 'siteurl', 'home', 'active_plugins', 'blogname', 'g2rd', 'g2rdx', 'g2rd-x', 'G2RD_setting', 'xg2rd_y', '_transient_g2rd_x', '_site_transient_g2rd_x', '' ] as $nom ) {
			self::assertFalse( PreservedOptions::preserved( $nom ), $nom );
		}
		self::assertTrue( PreservedOptions::preserved( 'g2rd_' ) );
		self::assertTrue( PreservedOptions::preserved( 'g2rd_restore_state' ) );
	}

	public function test_la_condition_sql_est_litterale_et_sensible_a_la_casse(): void {
		// « _ » échappé par « ! » (indépendant de NO_BACKSLASH_ESCAPES) ; comparaison binaire, comme
		// str_starts_with() (option_name est souvent en collation insensible à la casse).
		self::assertSame( "option_name LIKE CAST('g2rd!_%' AS BINARY) ESCAPE '!'", PreservedOptions::sql_condition() );
	}
}
