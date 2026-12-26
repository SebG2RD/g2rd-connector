<?php
/**
 * Relecture du dump instruction par instruction sur une liste fermée (plan M4, D-M4-5) : rien n'est
 * exécuté ici. Découpe sur `;\n` hors chaîne ('…', `\` échappe l'octet suivant) et hors identifiant
 * (`…`, `` double) ; chaque instruction est classée (en-tête, DROP, CREATE, INSERT, fin) ou refusée.
 * R2 compte ; R3 rejoue par le même lecteur, une instruction à la fois, jamais par multi_query.
 *
 * Les valeurs d'un INSERT sont lues à la main (strcspn, strspn), jamais par expression régulière :
 * un INSERT de plusieurs Mio ferait échouer les limites de PCRE (retours en arrière, pile JIT) et
 * refuserait à tort une sauvegarde saine.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Content\DatabaseDumper;

final class DumpStatements {

	public const HEADER_LINE = "-- G2RD backup dump v1\n";

	/** Plafond provisoire d'une instruction (R-D8, mesuré au banc R2-11). */
	public const MAX_STATEMENT_BYTES = 67108864;

	/** Jeux où `\` et `'` ne sont jamais le second octet d'un caractère (M3). Tout autre jeu hors HEX_CHARSETS est refusé. */
	private const PLAIN_CHARSETS = [ 'utf8mb4', 'utf8mb3', 'utf8', 'latin1', 'ascii' ];

	private const ENGINES = [ 'innodb', 'myisam', 'aria' ];

	private const FORBIDDEN_IN_CREATE = [ 'select', 'directory', 'connection', 'union' ];

	/** Mots refusés après la parenthèse fermante (corps du CREATE) : `CREATE TABLE … TABLE x`, `VALUES ROW`, `LIKE`, `WITH`. Dans la liste des colonnes `WITH PARSER` d'un index FULLTEXT reste admis. */
	private const FORBIDDEN_AFTER_COLUMNS = [ 'table', 'values', 'like', 'with' ];

	/** Une option de table admise après la parenthèse fermante (liste fermée, revue constat 8) ; la valeur d'un COMMENT, une chaîne, est déjà effacée du texte. */
	private const TABLE_OPTION = '(?:(?:default\s++)?(?:charset|character\s++set)\s*+=\s*+[a-z0-9_]++|(?:collate|engine|row_format)\s*+=\s*+[a-z0-9_]++|(?:auto_increment|key_block_size|stats_persistent|stats_auto_recalc|stats_sample_pages|checksum|delay_key_write|pack_keys|min_rows|max_rows|avg_row_length)\s*+=\s*+(?:[0-9]++|default)|comment\s*+=)';

	/** Une définition de partition : nom (déjà effacé s'il était entre accents graves), bornes, moteur. */
	private const PARTITION_DEF = 'partition(?:\s++(?!engine\b|values\b)[a-z0-9_]++)?(?:\s++values\s++(?:less\s++than\s*+\([0-9a-z_,\s]*+\)|in\s*+\([0-9,\s]*+\)))?(?:\s++engine\s*+=\s*+[a-z0-9_]++)?';

	/** Partitionnement par HASH ou KEY, en clair (SHOW CREATE TABLE le met en commentaire exécutable, refusé plus haut). */
	private const PARTITIONING = 'partition\s++by\s++(?:linear\s++)?(?:hash|key)\s*+\([a-z0-9_\s,]*+\)(?:\s++partitions\s++[0-9]++)?(?:\s*+\(\s*+' . self::PARTITION_DEF . '(?:\s*+,\s*+' . self::PARTITION_DEF . ')*+\s*+\))?';

	/** Tout ce qui suit la parenthèse fermante : des options de la liste puis un partitionnement, rien d'autre (`TABLE autre`, `VALUES ROW(…)` de MySQL 8.0.19+ sont refusés). */
	private const TABLE_TAIL = '/^\s*+(?:' . self::TABLE_OPTION . '(?:\s++' . self::TABLE_OPTION . ')*+)?(?:\s*+' . self::PARTITIONING . ')?\s*+$/';

	private const HEX_DIGITS = '0123456789abcdef';

	private const CHARSET_CHARS = 'abcdefghijklmnopqrstuvwxyz0123456789';

	/** Jeu de HEX_CHARSETS : textes en hexadécimal, chaînes vides seules, aucun octet ≥ 0x80. */
	private readonly bool $hex;

	private string $buffer = '';

	private bool $header = false;

	private int $count = 0;

	private bool $ended = false;

	private bool $in_quote = false;

	private bool $in_ident = false;

	private bool $escape = false;

	/** Prochain octet du tampon à lire pour y chercher la fin d'une instruction. */
	private int $scan = 0;

	private ?string $dropped = null;

	/** @var array<string, int> Lignes vues par table créée. */
	private array $tables = [];

	private bool $foreign_keys = false;

	/**
	 * @param string                                                  $prefix          Préfixe de tables du site.
	 * @param string                                                  $charset         Jeu de caractères du manifeste (`db_charset`).
	 * @param array<string, array{rows: int, create_sha256: string}> $manifest_tables Tables du manifeste (noms en octets).
	 * @param \Closure( string, string, string|null ): void           $sink            Reçoit chaque instruction admise.
	 * @throws RestoreRefused DUMP_REFUSED si le jeu n'est pas sur la liste fermée (M3).
	 */
	public function __construct(
		private readonly string $prefix,
		private readonly string $charset,
		private readonly array $manifest_tables,
		private readonly \Closure $sink
	) {
		$this->hex = in_array( $charset, DatabaseDumper::HEX_CHARSETS, true );
		if ( ! $this->hex && ! in_array( $charset, self::PLAIN_CHARSETS, true ) ) {
			$this->refuse();
		}
	}

	/**
	 * Ajoute des octets du dump ; chaque instruction complète est classée puis remise au `sink`.
	 *
	 * @param string $bytes Octets suivants du dump.
	 * @throws RestoreRefused DUMP_REFUSED.
	 */
	public function push( string $bytes ): void {
		$this->buffer .= $bytes;
		if ( ! $this->header ) {
			if ( strlen( $this->buffer ) < strlen( self::HEADER_LINE ) ) {
				if ( ! str_starts_with( self::HEADER_LINE, $this->buffer ) ) {
					$this->refuse();
				}
				return;
			}
			if ( ! str_starts_with( $this->buffer, self::HEADER_LINE ) ) {
				$this->refuse();
			}
			$this->buffer = (string) substr( $this->buffer, strlen( self::HEADER_LINE ) );
			$this->header = true;
		}
		$start = 0;
		$end = $this->next_end( $start );
		while ( null !== $end ) {
			$this->accept( (string) substr( $this->buffer, $start, $end - $start ) );
			$start      = $end + 2;
			$this->scan = $start;
			$end        = $this->next_end( $start );
		}
		if ( $start > 0 ) {
			$this->buffer = (string) substr( $this->buffer, $start );
			$this->scan  -= $start;
		}
		if ( strlen( $this->buffer ) > self::MAX_STATEMENT_BYTES ) {
			$this->refuse();
		}
	}

	/**
	 * Octets de l'instruction en cours de lecture (tampon). Avec checkpoint(), donne où reprendre :
	 * le début de cette instruction est à `octets lus - pending_bytes()` dans le flux du dump.
	 */
	public function pending_bytes(): int {
		return strlen( $this->buffer );
	}

	/**
	 * État à la dernière instruction complète, qui est aussi l'état au début de l'instruction en attente
	 * (R2-7 bis, reprise de la passe `db` entre deux tranches). Aucun octet du dump n'y figure : ni le
	 * tampon, ni les drapeaux d'analyse de l'instruction en attente (guillemets, échappement), que
	 * resume() remet à zéro parce que l'appelant relira cette instruction depuis son premier octet.
	 *
	 * @return array{header: bool, count: int, ended: bool, dropped: string|null, tables: array<string, int>, foreign_keys: bool}
	 */
	public function checkpoint(): array {
		return [
			'header'       => $this->header,
			'count'        => $this->count,
			'ended'        => $this->ended,
			'dropped'      => $this->dropped,
			'tables'       => $this->tables,
			'foreign_keys' => $this->foreign_keys,
		];
	}

	/**
	 * Rouvre un état de checkpoint() sur un lecteur neuf ; l'appelant relit ensuite le dump depuis le
	 * début de l'instruction en attente. Le point vient d'un report authentifié, mais sa forme est
	 * recontrôlée : un point incohérent est refusé, jamais corrigé.
	 *
	 * @param array<string, mixed> $point Résultat de checkpoint().
	 * @throws \LogicException Lecteur déjà employé : erreur de programmation.
	 * @throws RestoreRefused DB_CARRY_INVALID.
	 */
	public function resume( array $point ): void {
		if ( $this->header || 0 !== $this->count || '' !== $this->buffer || [] !== $this->tables ) {
			throw new \LogicException( 'Reprise impossible : le lecteur a déjà lu des octets. Cause probable : erreur de programmation. Action : rouvrir le point sur un lecteur neuf.' );
		}
		$tables = $this->checked_point( $point );
		$this->header       = $point['header'];
		$this->count        = $point['count'];
		$this->ended        = $point['ended'];
		$this->dropped      = $point['dropped'];
		$this->tables       = $tables;
		$this->foreign_keys = $point['foreign_keys'];
	}

	/**
	 * Forme et cohérence d'un point de reprise ; rend ses tables.
	 *
	 * @param array<string, mixed> $point
	 * @return array<string, int>
	 * @throws RestoreRefused DB_CARRY_INVALID.
	 */
	private function checked_point( array $point ): array {
		$keys = [ 'header', 'count', 'ended', 'dropped', 'tables', 'foreign_keys' ];
		if ( count( $point ) !== count( $keys ) || [] !== array_diff( $keys, array_keys( $point ) ) ) {
			$this->carry_invalid();
		}
		if ( ! is_bool( $point['header'] ) || ! is_bool( $point['ended'] ) || ! is_bool( $point['foreign_keys'] ) || ! is_int( $point['count'] ) || $point['count'] < 0 || ! is_array( $point['tables'] ) ) {
			$this->carry_invalid();
		}
		$dropped = $point['dropped'];
		if ( null !== $dropped && ( ! is_string( $dropped ) || ! isset( $this->manifest_tables[ $dropped ] ) || isset( $point['tables'][ $dropped ] ) ) ) {
			$this->carry_invalid();
		}
		$tables = [];
		foreach ( $point['tables'] as $name => $rows ) {
			if ( ! isset( $this->manifest_tables[ (string) $name ] ) || ! is_int( $rows ) || $rows < 0 ) {
				$this->carry_invalid();
			}
			$tables[ (string) $name ] = $rows;
		}
		// Avant l'en-tête, rien n'a été compté ; la fin n'est vue qu'après les trois instructions fixes.
		if ( ! $point['header'] && ( 0 !== $point['count'] || [] !== $tables || null !== $dropped || $point['ended'] || $point['foreign_keys'] ) ) {
			$this->carry_invalid();
		}
		if ( $point['ended'] && ( $point['count'] < 4 || null !== $dropped ) ) {
			$this->carry_invalid();
		}

		return $tables;
	}

	private function carry_invalid(): never {
		throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}

	/**
	 * Fin du dump : tout a été lu, chaque table du manifeste a été créée et remplie du bon nombre de lignes.
	 *
	 * @return array{tables: array<string, int>, foreign_keys: bool}
	 * @throws RestoreRefused DUMP_REFUSED.
	 */
	public function finish(): array {
		if ( ! $this->ended || '' !== $this->buffer || $this->in_quote || $this->in_ident ) {
			$this->refuse();
		}
		foreach ( $this->manifest_tables as $name => $expected ) {
			if ( ( $this->tables[ $name ] ?? -1 ) !== $expected['rows'] ) {
				$this->refuse();
			}
		}
		if ( count( $this->tables ) !== count( $this->manifest_tables ) ) {
			$this->refuse();
		}

		return [
			'tables'       => $this->tables,
			'foreign_keys' => $this->foreign_keys,
		];
	}

	/**
	 * Position du prochain `;` suivi de `\n` hors chaîne et hors identifiant, à partir de $this->scan ;
	 * null s'il faut d'autres octets.
	 *
	 * @param int $start Début de l'instruction en cours dans le tampon.
	 */
	private function next_end( int $start ): ?int {
		$length = strlen( $this->buffer );
		for ( $i = max( $this->scan, $start ); $i < $length; $i++ ) {
			$c = $this->buffer[ $i ];
			if ( $this->escape ) {
				$this->escape = false;
			} elseif ( $this->in_quote ) {
				if ( '\\' === $c ) {
					$this->escape = true;
				} elseif ( "'" === $c ) {
					$this->in_quote = false;
				}
			} elseif ( $this->in_ident ) {
				if ( '`' === $c ) {
					$this->in_ident = false;
				}
			} elseif ( "'" === $c ) {
				$this->in_quote = true;
			} elseif ( '`' === $c ) {
				$this->in_ident = true;
			} elseif ( ';' === $c ) {
				if ( $i + 1 === $length ) {
					$this->scan = $i; // `\n` pas encore reçu : relire ce `;` au prochain morceau.
					return null;
				}
				if ( "\n" === $this->buffer[ $i + 1 ] ) {
					return $i;
				}
			}
		}
		$this->scan = $length;

		return null;
	}

	/**
	 * Classe une instruction complète (sans son `;`) ou la refuse.
	 *
	 * @param string $s Instruction.
	 */
	private function accept( string $s ): void {
		// Jeu hexadécimal : un octet haut est la seule voie d'un décalage de découpe ; il est refusé avant tout classement (M3).
		if ( $this->ended || ( $this->hex && 0 !== preg_match( '/[\x80-\xff]/', $s ) ) ) {
			$this->refuse();
		}
		$n     = $this->count++;
		$fixed = [
			'/*!40101 SET NAMES ' . $this->charset . ' */',
			"/*!40103 SET TIME_ZONE='+00:00' */",
			'SET FOREIGN_KEY_CHECKS=0',
		];
		if ( $n < 3 ) {
			if ( $s !== $fixed[ $n ] ) {
				$this->refuse();
			}
			( $this->sink )( $s, [ 'set_names', 'set_time_zone', 'fk_off' ][ $n ], null );
			return;
		}
		// Un DROP n'est jamais seul : l'écrivain le fait suivre du CREATE de la même table (contrôlé plus bas).
		if ( null !== $this->dropped && ! str_starts_with( $s, 'CREATE TABLE `' ) ) {
			$this->refuse();
		}
		if ( 'SET FOREIGN_KEY_CHECKS=1' === $s ) {
			$this->ended = true;
			( $this->sink )( $s, 'fk_on', null );
			return;
		}
		if ( str_starts_with( $s, 'DROP TABLE IF EXISTS `' ) ) {
			$at    = strlen( 'DROP TABLE IF EXISTS ' );
			$table = $this->ident( $s, $at );
			// Seule une table du manifeste pas encore créée : ni une autre table du préfixe, ni une table déjà remplie.
			if ( strlen( $s ) !== $at || ! isset( $this->manifest_tables[ $table ] ) || isset( $this->tables[ $table ] ) ) {
				$this->refuse();
			}
			$this->dropped = $table;
			( $this->sink )( $s, 'drop', $table );
			return;
		}
		if ( str_starts_with( $s, 'CREATE TABLE `' ) ) {
			$at       = strlen( 'CREATE TABLE ' );
			$table    = $this->ident( $s, $at );
			$expected = $this->manifest_tables[ $table ] ?? null;
			if ( $table !== $this->dropped || isset( $this->tables[ $table ] ) || null === $expected || ! hash_equals( $expected['create_sha256'], hash( 'sha256', $s ) ) ) {
				$this->refuse();
			}
			$this->check_create( $s, $at );
			$this->tables[ $table ] = 0;
			$this->dropped          = null;
			( $this->sink )( $s, 'create', $table );
			return;
		}
		if ( str_starts_with( $s, 'INSERT INTO `' ) ) {
			$at    = strlen( 'INSERT INTO ' );
			$table = $this->ident( $s, $at );
			if ( ! isset( $this->tables[ $table ] ) ) {
				$this->refuse();
			}
			$this->tables[ $table ] += $this->rows( $s, $at );
			( $this->sink )( $s, 'insert', $table );
			return;
		}
		$this->refuse();
	}

	/**
	 * Nom de l'identifiant entre accents graves commençant en $at (le préfixe du site est exigé) ;
	 * $at avance après l'accent grave fermant.
	 *
	 * @param string $s  Instruction.
	 * @param int    $at Position de l'accent grave ouvrant ; position suivant l'identifiant au retour.
	 */
	private function ident( string $s, int &$at ): string {
		$name = '';
		$i    = $at + 1;
		$len  = strlen( $s );
		while ( $i < $len ) {
			if ( '`' === $s[ $i ] ) {
				if ( $i + 1 < $len && '`' === $s[ $i + 1 ] ) {
					$name .= '`';
					$i    += 2;
					continue;
				}
				break;
			}
			$name .= $s[ $i++ ];
		}
		if ( $i >= $len || '' === $name ) {
			$this->refuse();
		}
		$at = $i + 1;

		return $this->prefixed( $name );
	}

	/**
	 * Nom d'une table du site : il commence par le préfixe.
	 *
	 * @param string $name Nom lu.
	 */
	private function prefixed( string $name ): string {
		if ( ! str_starts_with( $name, $this->prefix ) ) {
			$this->refuse();
		}

		return $name;
	}

	/**
	 * Le CREATE est « CREATE TABLE `t` (… » et ne contient, hors chaînes et identifiants, ni
	 * sous-requête, ni répertoire, ni connexion distante, ni commentaire, ni guillemet, ni
	 * point-virgule ; chaque moteur nommé est sur la liste fermée ; clés étrangères relevées.
	 * Un échec de PCRE refuse, jamais n'admet.
	 *
	 * @param string $s  Instruction CREATE TABLE.
	 * @param int    $at Position après l'identifiant de la table.
	 */
	private function check_create( string $s, int $at ): void {
		// ` (` exigé : ni `t`.`autre_base`, ni LIKE, ni AS.
		$bare = strtolower( self::outside_literals( $s ) );
		if ( ' (' !== substr( $s, $at, 2 ) || strlen( $bare ) !== strcspn( $bare, "'`\";#" ) || str_contains( $bare, '/*' ) || str_contains( $bare, '--' ) ) {
			$this->refuse();
		}
		$tail = self::after_columns( $bare );
		if ( null === $tail || 1 !== preg_match( self::TABLE_TAIL, $tail ) ) {
			$this->refuse();
		}
		foreach ( self::FORBIDDEN_AFTER_COLUMNS as $word ) {
			if ( 0 !== preg_match( '/\b' . $word . '\b/', $tail ) ) {
				$this->refuse();
			}
		}
		foreach ( self::FORBIDDEN_IN_CREATE as $word ) {
			if ( 0 !== preg_match( '/\b' . $word . '\b/', $bare ) ) {
				$this->refuse();
			}
		}
		if ( 1 !== preg_match_all( '/\bengine=([a-z]+)\b/', $bare, $m ) || ! in_array( $m[1][0], self::ENGINES, true ) ) {
			$this->refuse();
		}
		// Tout autre `ENGINE` (`=` facultatif, espaces, partitions) nomme aussi un moteur de la liste : MySQL garde le dernier.
		if ( false === preg_match_all( '/\bengine\b\s*+(=?)\s*+([a-z0-9_]*+)/', $bare, $all, PREG_SET_ORDER ) ) {
			$this->refuse();
		}
		foreach ( $all as $engine ) {
			if ( '=' !== $engine[1] || ! in_array( $engine[2], self::ENGINES, true ) ) {
				$this->refuse();
			}
		}
		if ( 0 !== preg_match( '/\bforeign\s+key\b/', $bare ) ) {
			$this->foreign_keys = true;
		}
	}

	/**
	 * Ce qui suit la parenthèse fermante de la liste des colonnes (parenthèses appariées sur le texte
	 * hors chaînes et identifiants), null si elles ne s'apparient pas.
	 *
	 * @param string $bare CREATE hors chaînes et identifiants, en minuscules.
	 */
	private static function after_columns( string $bare ): ?string {
		$open = strpos( $bare, '(' );
		if ( false === $open ) {
			return null;
		}
		$depth = 0;
		for ( $i = $open, $n = strlen( $bare ); $i < $n; $i++ ) {
			if ( '(' === $bare[ $i ] ) {
				++$depth;
			} elseif ( ')' === $bare[ $i ] && 0 === --$depth ) {
				return substr( $bare, $i + 1 );
			}
		}

		return null;
	}

	/**
	 * Texte hors chaînes et hors identifiants, ceux-ci remplacés par une espace, en une seule passe :
	 * le premier délimiteur rencontré l'emporte, comme dans MySQL (une apostrophe dans `a'` ne
	 * commence pas de chaîne). Quantificateurs possessifs : aucun retour en arrière. Un échec de PCRE
	 * rend '' : aucun moteur, refus.
	 *
	 * @param string $s Instruction (un CREATE : petit).
	 */
	private static function outside_literals( string $s ): string {
		return (string) preg_replace( "/'(?:[^'\\\\]++|\\\\.)*+'|`(?:[^`]++|``)*+`/s", ' ', $s );
	}

	/**
	 * Nombre de lignes d'un « INSERT INTO `t` (`c`,…) VALUES\n(…),\n(…) » dont $at est la position
	 * après le nom de la table ; chaque valeur est contrôlée. Colonnes vides : « () VALUES\n(),\n() ».
	 *
	 * @param string $s  Instruction INSERT.
	 * @param int    $at Position après l'identifiant de la table.
	 */
	private function rows( string $s, int $at ): int {
		$len = strlen( $s );
		$i   = $at;
		if ( ' ' !== ( $s[ $i ] ?? '' ) || '(' !== ( $s[ $i + 1 ] ?? '' ) ) {
			$this->refuse();
		}
		$i    += 2;
		$empty = ')' === ( $s[ $i ] ?? '' );
		if ( $empty ) {
			++$i;
		} else {
			do {
				if ( '`' !== ( $s[ $i ] ?? '' ) ) {
					$this->refuse();
				}
				$this->ident_skip( $s, $i );
				$next = $s[ $i++ ] ?? '';
			} while ( ',' === $next );
			if ( ')' !== $next ) {
				$this->refuse();
			}
		}
		if ( 0 !== substr_compare( $s, " VALUES\n", $i, 8 ) ) {
			$this->refuse();
		}
		$i   += 8;
		$rows = 0;
		while ( true ) {
			if ( '(' !== ( $s[ $i ] ?? '' ) ) {
				$this->refuse();
			}
			++$i;
			if ( $empty ) {
				if ( ')' !== ( $s[ $i ] ?? '' ) ) {
					$this->refuse();
				}
				++$i;
			} else {
				do {
					$i    = $this->value( $s, $i );
					$next = $s[ $i++ ] ?? '';
				} while ( ',' === $next );
				if ( ')' !== $next ) {
					$this->refuse();
				}
			}
			++$rows;
			if ( $i === $len ) {
				return $rows;
			}
			if ( 0 !== substr_compare( $s, ",\n", $i, 2 ) ) {
				$this->refuse();
			}
			$i += 2;
		}
	}

	/**
	 * Avance $i après l'identifiant entre accents graves qui commence en $i (la colonne : aucun préfixe exigé).
	 *
	 * @param string $s Instruction.
	 * @param int    $i Position de l'accent grave ouvrant ; position suivant l'identifiant au retour.
	 */
	private function ident_skip( string $s, int &$i ): void {
		$len = strlen( $s );
		++$i;
		$empty = true;
		while ( $i < $len ) {
			if ( '`' === $s[ $i ] ) {
				if ( $i + 1 < $len && '`' === $s[ $i + 1 ] ) {
					$i    += 2;
					$empty = false;
					continue;
				}
				if ( $empty ) {
					$this->refuse();
				}
				++$i;
				return;
			}
			$empty = false;
			++$i;
		}
		$this->refuse();
	}

	/**
	 * Valeur d'un INSERT à la position $i : NULL, chaîne entre apostrophes (vide seulement en jeu
	 * hexadécimal), 0x…, ou _<jeu> 0x… ; rend la position qui suit.
	 *
	 * @param string $s Instruction.
	 * @param int    $i Position du premier octet de la valeur.
	 */
	private function value( string $s, int $i ): int {
		$c = $s[ $i ] ?? '';
		if ( 'N' === $c ) {
			return 0 === substr_compare( $s, 'NULL', $i, 4 ) ? $i + 4 : $this->refuse();
		}
		if ( "'" === $c ) {
			return $this->hex ? ( 0 === substr_compare( $s, "''", $i, 2 ) ? $i + 2 : $this->refuse() ) : $this->quoted_end( $s, $i );
		}
		if ( '_' === $c ) {
			$name = strspn( $s, self::CHARSET_CHARS, $i + 1 );
			$i   += 1 + $name;
			if ( 0 === $name || 0 !== substr_compare( $s, ' 0x', $i, 3 ) ) {
				$this->refuse();
			}
			$i += 1;
			$c  = '0';
		}
		if ( '0' === $c && 0 === substr_compare( $s, '0x', $i, 2 ) ) {
			$digits = strspn( $s, self::HEX_DIGITS, $i + 2 );

			return $digits > 0 ? $i + 2 + $digits : $this->refuse();
		}

		$this->refuse();
	}

	/**
	 * Position qui suit la chaîne entre apostrophes commençant en $i : `\` échappe l'octet suivant.
	 *
	 * @param string $s Instruction.
	 * @param int    $i Position de l'apostrophe ouvrante.
	 */
	private function quoted_end( string $s, int $i ): int {
		$len = strlen( $s );
		$j   = $i + 1;
		while ( $j < $len ) {
			$j += strcspn( $s, "'\\", $j );
			if ( $j >= $len ) {
				break;
			}
			if ( "'" === $s[ $j ] ) {
				return $j + 1;
			}
			$j += 2;
		}

		$this->refuse();
	}

	private function refuse(): never {
		throw new RestoreRefused( RestoreRefused::DUMP_REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}
}
