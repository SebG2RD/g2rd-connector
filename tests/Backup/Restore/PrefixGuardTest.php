<?php
/**
 * Préfixe ambigu (plan M4, R2-7, I2) : une autre installation dans la même base.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\PrefixGuard;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PrefixGuardTest extends TestCase {

	/** @return iterable<string, array{list<string>, list<string>}> */
	public static function tables(): iterable {
		yield 'site seul' => [ [ 'wp_options', 'wp_posts' ], [] ];
		yield 'autre installation wp_shop_' => [ [ 'wp_options', 'wp_shop_options', 'wp_shop_posts' ], [ 'wp_shop_options' ] ];
		yield 'table d\'extension en _options' => [ [ 'wp_options', 'wp_wc_admin_options' ], [ 'wp_wc_admin_options' ] ];
		yield 'autre préfixe sans rapport' => [ [ 'wp_options', 'blog_options' ], [] ];
		yield 'casse différente' => [ [ 'wp_options', 'WP_SHOP_OPTIONS' ], [] ];
		yield 'préfixe aux caractères spéciaux' => [ [ 'a.b_options', 'a.b_x_options', 'aXb_x_options' ], [ 'a.b_x_options' ] ];
	}

	/**
	 * @param list<string> $tables
	 * @param list<string> $attendus
	 */
	#[DataProvider( 'tables' )]
	public function test_candidats( array $tables, array $attendus ): void {
		$prefixe = str_starts_with( $tables[0], 'a.b' ) ? 'a.b_' : 'wp_';
		self::assertSame( $attendus, PrefixGuard::candidates( $tables, $prefixe ) );
	}

	public function test_ambigu_seulement_si_un_candidat_porte_siteurl(): void {
		$tables = [ 'wp_options', 'wp_shop_options', 'wp_wc_admin_options' ];
		self::assertTrue( PrefixGuard::ambiguous( $tables, 'wp_', static fn ( string $t ): bool => 'wp_shop_options' === $t ) );
		self::assertFalse( PrefixGuard::ambiguous( $tables, 'wp_', static fn (): bool => false ) );
		self::assertTrue( PrefixGuard::ambiguous( [ 'options' ], '', static fn (): bool => false ) );
	}

	public function test_la_table_des_options_du_site_n_est_jamais_interrogee(): void {
		$vues = [];
		PrefixGuard::ambiguous(
			[ 'wp_options', 'wp_shop_options' ],
			'wp_',
			static function ( string $t ) use ( &$vues ): bool {
				$vues[] = $t;
				return false;
			}
		);
		self::assertSame( [ 'wp_shop_options' ], $vues );
	}
}
