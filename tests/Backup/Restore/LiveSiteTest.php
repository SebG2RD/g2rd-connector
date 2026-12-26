<?php
/**
 * Lecture du site actuel pour la préparation à blanc (plan M4, R2-9) : droits de la base lus dans
 * SHOW GRANTS, clés étrangères, réponses prudentes quand une lecture échoue.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\LiveSite;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;

final class LiveSiteTest extends BackupTestCase {

	use DossierDeTravailTemporaire;

	/** @return iterable<string, array{list<string>, bool}> */
	public static function droits(): iterable {
		yield 'tous les droits sur la base' => [ [ 'GRANT ALL PRIVILEGES ON `wp`.* TO `u`@`localhost`' ], true ];
		yield 'tous les droits globaux' => [ [ 'GRANT ALL PRIVILEGES ON *.* TO `u`@`localhost`' ], true ];
		yield 'liste suffisante' => [ [ 'GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX ON `wp`.* TO `u`@`localhost`' ], true ];
		yield 'droits répartis en deux lignes' => [ [ 'GRANT SELECT, INSERT, DELETE ON `wp`.* TO `u`@`h`', 'GRANT CREATE, DROP, ALTER ON `wp`.* TO `u`@`h`' ], true ];
		yield 'sans DROP' => [ [ 'GRANT SELECT, INSERT, DELETE, CREATE, ALTER ON `wp`.* TO `u`@`h`' ], false ];
		yield 'autre base' => [ [ 'GRANT ALL PRIVILEGES ON `autre`.* TO `u`@`h`' ], false ];
		yield 'tiret bas échappé' => [ [ 'GRANT ALL PRIVILEGES ON `ma\_base`.* TO `u`@`h`' ], true ];
		yield 'USAGE seul' => [ [ 'GRANT USAGE ON *.* TO `u`@`h`' ], false ];
		yield 'aucune ligne' => [ [], false ];
	}

	/** @param list<string> $lignes */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'droits' )]
	public function test_droits_de_la_base( array $lignes, bool $attendu ): void {
		$base = str_contains( $lignes[0] ?? '', 'ma\\_base' ) ? 'ma_base' : 'wp';
		self::assertSame( $attendu, LiveSite::grants_ok( $lignes, $base ) );
	}

	public function test_base_inconnue_refuse_les_droits(): void {
		self::assertFalse( LiveSite::grants_ok( [ 'GRANT ALL PRIVILEGES ON *.* TO `u`@`h`' ], null ) );
	}

	/** @param array<string, mixed> $reponses */
	private function base( array $reponses ): object {
		return new class( $reponses ) {
			/** @param array<string, mixed> $r */
			public function __construct( private array $r ) {
			}

			/** @return list<string>|null */
			public function get_col( string $sql ): ?array {
				return $this->r[ $sql ] ?? null;
			}

			public function get_var( string $sql ): mixed {
				return $this->r[ $sql ] ?? null;
			}
		};
	}

	public function test_site_complete_depuis_une_base_saine(): void {
		$this->preparer_dossier_de_travail();
		try {
			$db   = $this->base(
				[
					'SHOW TABLES'                                      => [ 'wp_options', 'wp_posts' ],
					'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()' => '0',
					'SHOW GRANTS FOR CURRENT_USER()'                   => [ 'GRANT ALL PRIVILEGES ON `wp`.* TO `u`@`h`' ],
					'SELECT DATABASE()'                                => 'wp',
				]
			);
			$site = LiveSite::complete( [ 'prefix' => 'wp_', 'multisite' => false, 'siteurl' => 'https://a.test', 'home' => 'https://a.test', 'wp_version' => '6.8', 'connector_dir' => 'wp-content/plugins/g2rd-connector' ], str_repeat( 'ab', 16 ), $db, '/var/www/html/', '/var/www/html/wp-content' );
		} finally {
			$this->retirer_dossier_de_travail();
		}
		self::assertSame( [ 'wp_options', 'wp_posts' ], $site['live_tables'] );
		self::assertFalse( $site['live_foreign_keys'] );
		self::assertTrue( $site['grants_ok'] );
		self::assertSame( 'abababababab', $site['tag'] );
		self::assertSame( '/var/www/html', $site['abspath'] );
		self::assertContains( 'wp-content/plugins/g2rd-connector', $site['walk_excluded'] );
	}

	public function test_une_lecture_qui_echoue_donne_la_reponse_prudente(): void {
		$this->preparer_dossier_de_travail();
		try {
			$site = LiveSite::complete( [ 'prefix' => 'wp_', 'multisite' => false, 'siteurl' => 'x', 'home' => 'x', 'wp_version' => '6.8', 'connector_dir' => 'c' ], str_repeat( 'ab', 16 ), $this->base( [] ), '/a', '/a/wp-content' );
		} finally {
			$this->retirer_dossier_de_travail();
		}
		self::assertSame( [], $site['live_tables'] );
		self::assertTrue( $site['live_foreign_keys'], 'clés étrangères supposées présentes' );
		self::assertFalse( $site['grants_ok'], 'droits supposés insuffisants' );
	}
}
