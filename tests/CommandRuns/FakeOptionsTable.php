<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\CommandRuns;

/**
 * Faux $wpdb : la table des options en mémoire, avec sa clé unique sur option_name,
 * réduite aux sept requêtes des exécutions en arrière-plan (RunStore, puis le créneau,
 * la purge et le ramassage) :
 *   - « INSERT IGNORE » : une ligne ajoutée si le nom est libre, aucune sinon ;
 *   - « SELECT option_value … WHERE option_name = %s LIMIT 1 » ;
 *   - « UPDATE … WHERE option_name = %s AND option_value = %s » : une ligne modifiée
 *     seulement si la valeur en base est encore celle attendue ;
 *   - « DELETE … WHERE option_name = %s AND option_value = %s », sur le même principe ;
 *   - « SELECT option_name, option_value … WHERE option_name LIKE %s ESCAPE '!' LIMIT %d » ;
 *   - la même, avec en plus « AND ( option_value LIKE %s OR option_value LIKE %s ) »
 *     (exécutions non terminées, cherchées par le ramassage) ;
 *   - « SELECT option_name, SUBSTRING(option_value, 1, %d) AS option_head … WHERE
 *     option_name LIKE %s ESCAPE '!' LIMIT %d » : le début de chaque valeur seulement (purge).
 * Plus la recherche de noms des tickets consommés (« SELECT option_name … LIKE »), que
 * uninstall.php lance avant de retirer les exécutions.
 *
 * Toute autre requête, ou une requête qui n'est pas passée par prepare(), lève une
 * exception : le test échoue au lieu de valider une requête que la vraie base lirait
 * autrement. Modèle : tests/DirectLogin/FakeWpdb.php.
 *
 * Comme wpdb, chaque requête remet `last_error` à vide avant de s'exécuter (flush()),
 * et une requête refusée la renseigne : une écriture refusée rend false, une lecture
 * refusée rend null (get_var()) ou une liste vide (get_results()), comme une absence.
 *
 * Écarts assumés avec MySQL :
 *   - comparaison exacte des valeurs (MySQL compare selon la collation de la colonne,
 *     souvent insensible à la casse) : les valeurs du connecteur sont du JSON en ASCII,
 *     wp_json_encode() échappant tout le reste ;
 *   - un UPDATE qui écrit la valeur déjà en place ne compte aucune ligne, comme MySQL,
 *     qui compte les lignes changées et non les lignes trouvées ;
 *   - SUBSTRING compte ici des octets, MySQL des caractères : les valeurs du connecteur
 *     sont en ASCII (cf. plus haut).
 */
final class FakeOptionsTable {

	public string $options = 'wp_options';

	/**
	 * Lignes de la table, par nom d'option.
	 *
	 * @var array<string, array{value: string, autoload: string}>
	 */
	public array $rows = [];

	/**
	 * Requêtes reçues, dans l'ordre, telles que prepare() les a rendues.
	 *
	 * @var list<string>
	 */
	public array $queries = [];

	/** Quand vrai, la base refuse toute écriture (query() rend false) ; les lectures marchent. */
	public bool $fails = false;

	/**
	 * Quand vrai, la base refuse toute lecture (« MySQL server has gone away ») ; les
	 * écritures marchent.
	 */
	public bool $read_fails = false;

	/**
	 * Quand vrai, « INSERT IGNORE » ne touche aucune ligne et n'écrit rien, même si le nom
	 * est libre : MySQL change en avertissement l'erreur que IGNORE fait taire (valeur
	 * refusée en mode non strict…), et la requête « réussit » sans rien écrire.
	 */
	public bool $insert_ignore_writes_nothing = false;

	/**
	 * Quand renseigné (« INSERT », « UPDATE » ou « DELETE »), la base LÈVE une exception sur
	 * ce type d'écriture au lieu de rendre false : mysqli remis en mode exception par une
	 * extension (MYSQLI_REPORT_STRICT), ou dépôt de base tiers (HyperDB, LudicrousDB). Les
	 * lectures marchent. Null par défaut : aucune exception.
	 */
	public ?string $throws_on = null;

	/** Erreur de la dernière requête, vide si elle a réussi (wpdb::$last_error). */
	public string $last_error = '';

	/**
	 * Appelée une fois, juste avant la prochaine écriture, puis oubliée : un autre
	 * processus qui écrit entre la lecture et l'écriture de celui qu'on observe.
	 */
	public ?\Closure $before_write = null;

	/**
	 * Appelée une fois, juste avant la prochaine lecture d'une valeur (get_var()), puis
	 * oubliée : un autre processus qui écrit entre la recherche et cette lecture.
	 */
	public ?\Closure $before_read = null;

	/**
	 * Octets de valeurs rendus par les lectures (valeurs entières et débuts de valeur) :
	 * ce que la base transfère au processus PHP.
	 */
	public int $bytes_read = 0;

	/**
	 * Requête préparée → [ modèle, valeurs ].
	 *
	 * @var array<string, array{0: string, 1: list<mixed>}>
	 */
	private array $prepared = [];

	public function esc_like( string $text ): string {
		throw new \LogicException( 'esc_like() appelé : motif échappé par \\, muet sous NO_BACKSLASH_ESCAPES (utiliser SqlLike::escape) : ' . $text );
	}

	public function prepare( string $query, mixed ...$args ): string {
		$args = array_values( $args );
		$sql  = vsprintf(
			str_replace( '%s', "'%s'", $query ),
			array_map( static fn ( $arg ) => is_string( $arg ) ? addslashes( $arg ) : $arg, $args )
		);

		$this->prepared[ $sql ] = [ $query, $args ];
		return $sql;
	}

	/**
	 * Écritures : INSERT IGNORE, UPDATE et DELETE conditionnels.
	 *
	 * @return int|false Lignes ajoutées, modifiées ou supprimées ; false si la base refuse.
	 */
	public function query( string $sql ) {
		[ $template, $args ] = $this->receive( $sql );

		if ( null !== $this->before_write ) {
			$other              = $this->before_write;
			$this->before_write = null;
			$other();
		}
		$this->last_error = '';
		if ( null !== $this->throws_on && str_starts_with( $template, $this->throws_on . ' ' ) ) {
			throw new \RuntimeException( 'Deadlock found when trying to get lock; try restarting transaction' );
		}
		if ( $this->fails ) {
			$this->last_error = 'Lock wait timeout exceeded; try restarting transaction';
			return false;
		}

		if ( $this->is( 'INSERT IGNORE INTO {options} (option_name, option_value, autoload) VALUES (%s, %s, %s)', $template ) ) {
			[ $name, $value, $autoload ] = $args;
			if ( isset( $this->rows[ $name ] ) || $this->insert_ignore_writes_nothing ) {
				return 0;
			}
			$this->rows[ $name ] = [
				'value'    => (string) $value,
				'autoload' => (string) $autoload,
			];
			return 1;
		}

		if ( $this->is( 'UPDATE {options} SET option_value = %s WHERE option_name = %s AND option_value = %s', $template ) ) {
			[ $value, $name, $expected ] = $args;
			if ( ! isset( $this->rows[ $name ] ) || $this->rows[ $name ]['value'] !== $expected || $expected === $value ) {
				return 0;
			}
			$this->rows[ $name ]['value'] = (string) $value;
			return 1;
		}

		if ( $this->is( 'DELETE FROM {options} WHERE option_name = %s AND option_value = %s', $template ) ) {
			[ $name, $expected ] = $args;
			if ( ! isset( $this->rows[ $name ] ) || $this->rows[ $name ]['value'] !== $expected ) {
				return 0;
			}
			unset( $this->rows[ $name ] );
			return 1;
		}

		throw new \LogicException( 'Écriture non prévue par le faux $wpdb : ' . $sql );
	}

	/**
	 * Lecture d'une valeur : null si l'option est absente, ou si la base refuse la
	 * lecture (`last_error` renseignée).
	 */
	public function get_var( string $sql ): ?string {
		[ $template, $args ] = $this->receive( $sql );

		if ( $this->is( 'SELECT option_value FROM {options} WHERE option_name = %s LIMIT 1', $template ) ) {
			if ( null !== $this->before_read ) {
				$other             = $this->before_read;
				$this->before_read = null;
				$other();
			}
			if ( $this->read_refused() ) {
				return null;
			}
			$value             = $this->rows[ $args[0] ]['value'] ?? null;
			$this->bytes_read += strlen( (string) $value );
			return $value;
		}

		throw new \LogicException( 'Lecture non prévue par le faux $wpdb : ' . $sql );
	}

	/**
	 * Recherche par préfixe, dans l'ordre des noms (parcours de l'index option_name) ; la
	 * même, restreinte aux valeurs qui suivent l'un de deux motifs LIKE ; et la même, qui ne
	 * rend que le début de chaque valeur (`option_head`).
	 *
	 * @return list<array<string, string>>
	 */
	public function get_results( string $sql, string $output = 'OBJECT' ): array {
		[ $template, $args ] = $this->receive( $sql );

		if ( ARRAY_A === $output && $this->is( 'SELECT option_name, option_value FROM {options} WHERE option_name LIKE %s ESCAPE \'!\' LIMIT %d', $template ) ) {
			if ( $this->read_refused() ) {
				return [];
			}
			[ $pattern, $limit ] = $args;
			return $this->find( (string) $pattern, (int) $limit );
		}

		if ( ARRAY_A === $output && $this->is( 'SELECT option_name, option_value FROM {options} WHERE option_name LIKE %s ESCAPE \'!\' AND ( option_value LIKE %s ESCAPE \'!\' OR option_value LIKE %s ESCAPE \'!\' ) LIMIT %d', $template ) ) {
			if ( $this->read_refused() ) {
				return [];
			}
			[ $pattern, $value_pattern, $other_value_pattern, $limit ] = $args;
			return $this->find( (string) $pattern, (int) $limit, [ (string) $value_pattern, (string) $other_value_pattern ] );
		}

		if ( ARRAY_A === $output && $this->is( 'SELECT option_name, SUBSTRING(option_value, 1, %d) AS option_head FROM {options} WHERE option_name LIKE %s ESCAPE \'!\' LIMIT %d', $template ) ) {
			if ( $this->read_refused() ) {
				return [];
			}
			[ $length, $pattern, $limit ] = $args;
			$heads                        = [];
			foreach ( $this->find( (string) $pattern, (int) $limit, [], false ) as $row ) {
				$head              = substr( $this->rows[ $row['option_name'] ]['value'], 0, (int) $length );
				$this->bytes_read += strlen( $head );
				$heads[]           = [
					'option_name' => $row['option_name'],
					'option_head' => $head,
				];
			}
			return $heads;
		}

		throw new \LogicException( 'Recherche non prévue par le faux $wpdb : ' . $sql );
	}

	/**
	 * Recherche de noms par préfixe (« SELECT option_name … WHERE option_name LIKE %s
	 * LIMIT %d ») : celle des tickets de connexion directe consommés
	 * (DirectLogin\UsedTickets::purge()), que uninstall.php lance avant de retirer les
	 * exécutions (cf. UninstallTest).
	 *
	 * @return list<string>
	 */
	public function get_col( string $sql ): array {
		[ $template, $args ] = $this->receive( $sql );

		if ( ! $this->is( 'SELECT option_name FROM {options} WHERE option_name LIKE %s ESCAPE \'!\' LIMIT %d', $template ) ) {
			throw new \LogicException( 'Recherche non prévue par le faux $wpdb : ' . $sql );
		}

		if ( $this->read_refused() ) {
			return [];
		}

		[ $pattern, $limit ] = $args;
		return array_column( $this->find( (string) $pattern, (int) $limit, [], false ), 'option_name' );
	}

	/**
	 * Lignes dont le nom suit le motif LIKE, `$limit` au plus, dans l'ordre des noms ; si
	 * des motifs de valeur sont donnés, seulement celles dont la valeur suit l'un d'eux.
	 * Les valeurs rendues sont comptées dans `bytes_read`, sauf si `$values_read` est faux
	 * (l'appelant n'en rend que le début, ou que le nom).
	 *
	 * @param list<string> $value_patterns
	 * @return list<array{option_name: string, option_value: string}>
	 */
	private function find( string $pattern, int $limit, array $value_patterns = [], bool $values_read = true ): array {
		$names = array_keys( $this->rows );
		sort( $names, SORT_STRING );

		$found = [];
		foreach ( $names as $name ) {
			if ( count( $found ) >= $limit ) {
				break;
			}
			if ( [] !== $value_patterns && ! $this->value_matches( $this->rows[ $name ]['value'], $value_patterns ) ) {
				continue;
			}
			if ( 1 === preg_match( self::like_to_regex( $pattern ), $name ) ) {
				$found[] = [
					'option_name'  => $name,
					'option_value' => $this->rows[ $name ]['value'],
				];
				if ( $values_read ) {
					$this->bytes_read += strlen( $this->rows[ $name ]['value'] );
				}
			}
		}

		return $found;
	}

	/**
	 * Journalise la requête et rend le modèle et les valeurs passés à prepare().
	 *
	 * @return array{0: string, 1: list<mixed>}
	 */
	private function receive( string $sql ): array {
		$this->queries[] = $sql;
		if ( ! isset( $this->prepared[ $sql ] ) ) {
			throw new \LogicException( 'Requête non préparée : ' . $sql );
		}
		return $this->prepared[ $sql ];
	}

	/**
	 * Remet `last_error` à vide, comme wpdb avant chaque requête ; si la base refuse les
	 * lectures, la renseigne et rend vrai.
	 */
	private function read_refused(): bool {
		$this->last_error = '';
		if ( ! $this->read_fails ) {
			return false;
		}
		$this->last_error = 'MySQL server has gone away';
		return true;
	}

	/**
	 * La valeur suit-elle l'un des motifs LIKE ? Comparaison exacte (cf. écarts assumés).
	 *
	 * @param list<string> $patterns
	 */
	private function value_matches( string $value, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			if ( 1 === preg_match( self::like_to_regex( $pattern ), $value ) ) {
				return true;
			}
		}
		return false;
	}

	private function is( string $expected, string $template ): bool {
		return str_replace( '{options}', $this->options, $expected ) === $template;
	}

	/**
	 * Motif LIKE (« % », « _ », échappés par « ! » comme SqlLike::escape()) → expression régulière.
	 */
	private static function like_to_regex( string $pattern ): string {
		$regex  = '';
		$length = strlen( $pattern );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $pattern[ $i ];
			if ( '!' === $char && $i + 1 < $length ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}
		return '/^' . $regex . '$/sD';
	}
}
