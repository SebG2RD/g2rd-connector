<?php
/**
 * Préfixe ambigu (plan M4, I2) : une autre installation WordPress dont le préfixe commence par celui
 * du site (wp_ et wp_shop_) partage la base. Le motif LIKE de la sauvegarde la prendrait, et le point
 * de retour la mettrait de côté : la restauration est donc refusée.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

final class PrefixGuard {

	/**
	 * Tables qui pourraient être la table des options d'une autre installation : `<préfixe>…_options`,
	 * à l'octet près (MySQL range les noms tels quels sous Linux), sauf `<préfixe>options` lui-même.
	 *
	 * @param list<string> $tables
	 * @return list<string>
	 */
	public static function candidates( array $tables, string $prefix ): array {
		$pattern = '/\A' . preg_quote( $prefix, '/' ) . '.+_options\z/s';

		return array_values( array_filter( $tables, static fn ( string $t ): bool => $t !== $prefix . 'options' && 1 === preg_match( $pattern, $t ) ) );
	}

	/**
	 * @param list<string>             $tables
	 * @param \Closure( string ): bool $has_siteurl Vrai si la table a une colonne option_name et une ligne siteurl.
	 */
	public static function ambiguous( array $tables, string $prefix, \Closure $has_siteurl ): bool {
		if ( '' === $prefix ) {
			return true; // préfixe vide : toute table de la base suit le motif, celles d'une restauration passée comprises
		}
		foreach ( self::candidates( $tables, $prefix ) as $table ) {
			if ( $has_siteurl( $table ) ) {
				return true;
			}
		}

		return false;
	}
}
