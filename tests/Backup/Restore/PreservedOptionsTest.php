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
		foreach ( [ 'siteurl', 'home', 'active_plugins', 'blogname', 'g2rd', 'g2rdx', 'g2rd-x', 'G2RDx', 'xg2rd_y', '_transient_g2rd_x', '_site_transient_g2rd_x', '' ] as $nom ) {
			self::assertFalse( PreservedOptions::preserved( $nom ), $nom );
		}
		foreach ( [ 'g2rd_', 'g2rd_restore_state', 'G2RD_setting', 'G2rd_x', 'g2RD_restore_state' ] as $nom ) {
			self::assertTrue( PreservedOptions::preserved( $nom ), $nom );
		}
	}

	public function test_la_regle_ne_tient_pas_compte_de_la_casse_comme_la_collation_et_l_index_unique(): void {
		// Décision du propriétaire (24/12/2026) : option_name est en collation insensible à la casse et
		// son index unique aussi ; une ligne « G2RD_… » du dump non écartée heurterait la ligne vivante
		// « g2rd_… ». preserved() suit donc la condition SQL, sans exception de casse.
		self::assertSame( PreservedOptions::preserved( 'g2rd_restore_state' ), PreservedOptions::preserved( 'G2RD_RESTORE_STATE' ) );
	}

	public function test_la_condition_sql_echappe_le_souligne_sans_antislash(): void {
		// Sous NO_BACKSLASH_ESCAPES (que wpdb::set_sql_mode() garde) « \ » n'échappe rien dans LIKE :
		// l'échappement est explicite (ESCAPE '!'), comme DatabaseDumper::like_prefix(). Sa casse suit
		// la collation d'option_name, comme l'index unique de la table et comme preserved().
		$condition = PreservedOptions::sql_condition();
		self::assertSame( "option_name LIKE 'g2rd!_%' ESCAPE '!'", $condition );
		self::assertStringNotContainsString( '\\', $condition );
	}
}
