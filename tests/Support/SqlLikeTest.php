<?php
/**
 * Échappement des motifs LIKE par `!` (sans `\`, inopérant sous NO_BACKSLASH_ESCAPES).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Support;

use G2RD\Connector\Support\SqlLike;
use PHPUnit\Framework\TestCase;

final class SqlLikeTest extends TestCase {

	public function test_jokers_et_marqueur_echappes_par_point_d_exclamation(): void {
		self::assertSame( 'g2rd!_run!_!%!!', SqlLike::escape( 'g2rd_run_%!' ) );
	}

	public function test_aucun_antislash_dans_le_motif(): void {
		self::assertStringNotContainsString( '\\', SqlLike::escape( '_transient_timeout_' ) );
		self::assertSame( '!_transient!_timeout!_', SqlLike::escape( '_transient_timeout_' ) );
	}

	public function test_texte_sans_special_inchange_et_clause(): void {
		self::assertSame( 'abc123', SqlLike::escape( 'abc123' ) );
		self::assertSame( "ESCAPE '!'", SqlLike::ESCAPE_CLAUSE );
	}
}
