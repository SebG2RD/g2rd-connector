<?php
/**
 * Motifs LIKE sûrs sous NO_BACKSLASH_ESCAPES : avec ce mode de session, que WordPress garde
 * (wpdb::set_sql_mode()), `\` n'échappe plus rien dans LIKE, donc `wpdb::esc_like()` laisse `_` et `%`
 * jouer les jokers. Le motif est échappé par `!` et la requête porte `ESCAPE '!'` explicitement
 * (comme DatabaseDumper::like_prefix() et PreservedOptions).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Support;

final class SqlLike {

	/** Clause à placer après chaque `LIKE %s` dont la valeur passe par escape(). */
	public const ESCAPE_CLAUSE = "ESCAPE '!'";

	/**
	 * Texte littéral pour un motif LIKE : `!`, `_` et `%` sont échappés par `!`.
	 *
	 * @param string $text Texte à chercher tel quel.
	 */
	public static function escape( string $text ): string {
		return strtr(
			$text,
			[
				'!' => '!!',
				'_' => '!_',
				'%' => '!%',
			]
		);
	}
}
