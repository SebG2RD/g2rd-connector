<?php
/**
 * Colonnes et valeurs d'un INSERT du dump déjà admis par DumpStatements, pour lire siteurl et home
 * dans la table des options sans rien exécuter. Inverse exact de DatabaseDumper::quote().
 *
 * Lecture à la main, sans expression régulière : un INSERT de la table des options peut peser
 * des dizaines de Mio. Toute forme inattendue est refusée, jamais devinée.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

final class DumpValues {

	private const UNESCAPE = [
		'\\' => '\\',
		'0'  => "\0",
		'n'  => "\n",
		'r'  => "\r",
		"'"  => "'",
		'"'  => '"',
		'Z'  => "\x1a",
	];

	private const HEX_DIGITS = '0123456789abcdef';

	private const CHARSET_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789';

	/**
	 * Noms des colonnes de l'INSERT, dans l'ordre.
	 *
	 * @return list<string>
	 * @throws RestoreRefused DUMP_REFUSED.
	 */
	public static function columns( string $insert ): array {
		return self::header( $insert )[0];
	}

	/**
	 * Valeurs de chaque ligne, dans l'ordre des colonnes ; `null` pour NULL.
	 *
	 * @return \Generator<int, list<string|null>>
	 * @throws RestoreRefused DUMP_REFUSED.
	 */
	public static function tuples( string $insert ): \Generator {
		[ $columns, $i ] = self::header( $insert );
		$width           = count( $columns );
		$len             = strlen( $insert );
		while ( true ) {
			if ( '(' !== ( $insert[ $i ] ?? '' ) ) {
				self::refuse();
			}
			++$i;
			$row = [];
			if ( 0 === $width ) {
				if ( ')' !== ( $insert[ $i ] ?? '' ) ) {
					self::refuse();
				}
				++$i;
			} else {
				do {
					$row[] = self::value( $insert, $i );
					$next  = $insert[ $i++ ] ?? '';
				} while ( ',' === $next );
				if ( ')' !== $next || count( $row ) !== $width ) {
					self::refuse();
				}
			}
			yield $row;
			if ( $i >= $len ) {
				return;
			}
			if ( 0 !== substr_compare( $insert, ",\n", $i, 2 ) ) {
				self::refuse();
			}
			$i += 2;
		}
	}

	/**
	 * @return array{0: list<string>, 1: int} Colonnes et position de la première ligne.
	 */
	private static function header( string $s ): array {
		$prefix = 'INSERT INTO ';
		if ( ! str_starts_with( $s, $prefix . '`' ) ) {
			self::refuse();
		}
		$i = strlen( $prefix );
		self::ident( $s, $i );
		if ( 0 !== substr_compare( $s, ' (', $i, 2 ) ) {
			self::refuse();
		}
		$i      += 2;
		$columns = [];
		if ( ')' === ( $s[ $i ] ?? '' ) ) {
			++$i;
		} else {
			do {
				$columns[] = self::ident( $s, $i );
				$next      = $s[ $i++ ] ?? '';
			} while ( ',' === $next );
			if ( ')' !== $next ) {
				self::refuse();
			}
		}
		if ( 0 !== substr_compare( $s, " VALUES\n", $i, 8 ) ) {
			self::refuse();
		}

		return [ $columns, $i + 8 ];
	}

	/** Identifiant entre accents graves en $i (`` double l'accent) ; $i avance après l'accent fermant. */
	private static function ident( string $s, int &$i ): string {
		if ( '`' !== ( $s[ $i ] ?? '' ) ) {
			self::refuse();
		}
		$len  = strlen( $s );
		$name = '';
		++$i;
		while ( $i < $len ) {
			$run   = strcspn( $s, '`', $i );
			$name .= substr( $s, $i, $run );
			$i    += $run;
			if ( $i >= $len ) {
				break;
			}
			if ( '`' === ( $s[ $i + 1 ] ?? '' ) ) {
				$name .= '`';
				$i    += 2;
				continue;
			}
			++$i;
			if ( '' === $name ) {
				self::refuse();
			}

			return $name;
		}

		self::refuse();
	}

	/** Valeur en $i : NULL, chaîne entre apostrophes, 0x…, ou _<jeu> 0x… ; $i avance après elle. */
	private static function value( string $s, int &$i ): ?string {
		$c = $s[ $i ] ?? '';
		if ( 'N' === $c ) {
			if ( 0 !== substr_compare( $s, 'NULL', $i, 4 ) ) {
				self::refuse();
			}
			$i += 4;

			return null;
		}
		if ( "'" === $c ) {
			return self::quoted( $s, $i );
		}
		if ( '_' === $c ) {
			$name = strspn( $s, self::CHARSET_CHARS, $i + 1 );
			$i   += 1 + $name;
			if ( 0 === $name || 0 !== substr_compare( $s, ' 0x', $i, 3 ) ) {
				self::refuse();
			}
			++$i;
		}
		if ( 0 !== substr_compare( $s, '0x', $i, 2 ) ) {
			self::refuse();
		}
		$digits = strspn( $s, self::HEX_DIGITS, $i + 2 );
		if ( 0 === $digits || 0 !== $digits % 2 ) {
			self::refuse();
		}
		$bytes = (string) hex2bin( substr( $s, $i + 2, $digits ) );
		$i    += 2 + $digits;

		return $bytes;
	}

	/** Chaîne entre apostrophes en $i ; `\` échappe l'octet suivant (liste de DatabaseDumper::ESCAPES). */
	private static function quoted( string $s, int &$i ): string {
		$len = strlen( $s );
		$out = '';
		++$i;
		while ( $i < $len ) {
			$run  = strcspn( $s, "'\\", $i );
			$out .= substr( $s, $i, $run );
			$i   += $run;
			if ( $i >= $len ) {
				break;
			}
			if ( "'" === $s[ $i ] ) {
				++$i;

				return $out;
			}
			$escaped = self::UNESCAPE[ $s[ $i + 1 ] ?? '' ] ?? null;
			if ( null === $escaped ) {
				self::refuse();
			}
			$out .= $escaped;
			$i   += 2;
		}

		self::refuse();
	}

	private static function refuse(): never {
		throw new RestoreRefused( RestoreRefused::DUMP_REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}
}
