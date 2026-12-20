<?php
/**
 * Base des tests de l'installation par URL : fonctions WordPress pures simulées à l'identique.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\Tests\TestCase;

abstract class InstallTestCase extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- doublure de wp_parse_url().
		Functions\when( 'wp_parse_url' )->alias( static fn ( string $url, int $component = -1 ) => parse_url( $url, $component ) );
		Functions\when( 'is_wp_error' )->alias( static fn ( $thing ): bool => $thing instanceof \WP_Error );
	}
}
