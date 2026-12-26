<?php
/**
 * Site actuel tel que la préparation à blanc le lit (plan M4, R2-9) : tables, clés étrangères, droits
 * de la base, dossiers. Lu seulement au pas `stage`, jamais aux autres pas : ces lectures (SHOW TABLES,
 * information_schema, SHOW GRANTS) ne servent qu'à décider si un point de retour est possible. Toute
 * lecture qui échoue donne la réponse prudente (clés étrangères présentes, droits insuffisants) : un
 * refus de la restauration, jamais une bascule sans point de retour.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Run\BackupJob;
use G2RD\Connector\Backup\Run\WorkDir;

final class LiveSite {

	/** Droits nécessaires au point de retour et à la bascule (tables de préparation créées, renommées, retirées). */
	private const REQUIRED_PRIVILEGES = [ 'SELECT', 'INSERT', 'DELETE', 'CREATE', 'DROP', 'ALTER' ];

	/**
	 * Préparateur de production : le site complété, les dossiers réels et les mesures du serveur.
	 *
	 * @param array<string, mixed> $site Site léger lu par CommandExecutor.
	 */
	public static function stager( string $dir, array $site, string $restore_id ): Stager {
		$full   = self::complete( $site, $restore_id, $GLOBALS['wpdb'], (string) ABSPATH, (string) WP_CONTENT_DIR );
		$rules  = new RestoreExclusions( (string) $site['connector_dir'], WorkDir::relative_to( $full['abspath'] ) );
		$checks = new StageChecks(
			$full,
			$dir,
			$rules,
			static fn ( string $path ): array|false => @stat( $path ), // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- chemin absent : faux, lu par l'appelant.
			static fn ( string $table ): bool => self::has_siteurl( $GLOBALS['wpdb'], $table ),
			static fn ( string $path ): float => SwitchEstimate::measure_rename_us( $path ),
			static fn (): float => SwitchEstimate::measure_hash_bytes_per_ms()
		);

		return new Stager(
			new SegmentReader( new Hpke( new Sodium() ) ),
			$rules,
			$dir,
			new DiskBudget( $dir, static fn ( string $path ): ?int => RestoreDir::free_bytes( $path ) ),
			$checks
		);
	}

	/**
	 * @param array<string, mixed> $site Site léger : prefix, multisite, siteurl, home, wp_version, connector_dir.
	 * @param object               $db   $wpdb.
	 * @return array{prefix: string, multisite: bool, siteurl: string, home: string, wp_version: string, php_version: string, abspath: string, content_dir: string, private_dir: string, live_tables: list<string>, live_foreign_keys: bool, grants_ok: bool, tag: string, return_tags: list<string>, max_execution_time: int, walk_excluded: list<string>}
	 */
	public static function complete( array $site, string $restore_id, object $db, string $abspath, string $content_dir ): array {
		$abspath  = rtrim( str_replace( '\\', '/', $abspath ), '/' );
		$work     = WorkDir::relative_to( $abspath );
		$excluded = array_merge( [ (string) $site['connector_dir'], 'wp-content/g2rd-snapshots' ], BackupJob::DEFAULT_EXCLUDES, null === $work ? [] : [ $work ] );

		return [
			'prefix'             => (string) $site['prefix'],
			'multisite'          => (bool) $site['multisite'],
			'siteurl'            => (string) $site['siteurl'],
			'home'               => (string) $site['home'],
			'wp_version'         => (string) $site['wp_version'],
			'php_version'        => PHP_VERSION,
			'abspath'            => $abspath,
			'content_dir'        => rtrim( str_replace( '\\', '/', $content_dir ), '/' ),
			'private_dir'        => WorkDir::private_dir(),
			'live_tables'        => self::tables( $db ),
			'live_foreign_keys'  => self::foreign_keys( $db ),
			'grants_ok'          => self::grants_ok( self::grants( $db ), self::database( $db ) ),
			// Étiquette des tables de préparation de cette restauration ; aucun point de retour n'existe encore en R2.
			'tag'                => substr( $restore_id, 0, ReturnPoint::TAG_HEX ),
			'return_tags'        => [],
			'max_execution_time' => (int) ini_get( 'max_execution_time' ),
			'walk_excluded'      => array_values( array_unique( $excluded ) ),
		];
	}

	/**
	 * Les droits couvrent-ils la base courante ? Union des lignes `GRANT … ON *.*` ou `GRANT … ON `base`.*`.
	 *
	 * @param list<string> $grants Lignes de SHOW GRANTS.
	 */
	public static function grants_ok( array $grants, ?string $database ): bool {
		if ( null === $database || [] === $grants ) {
			return false;
		}
		$have = [];
		foreach ( $grants as $line ) {
			if ( 1 !== preg_match( '/\AGRANT (.+?) ON (\S+) TO /s', $line, $m ) ) {
				continue;
			}
			// MySQL écrit `ma\_base` dans une portée : le tiret bas échappé est le tiret bas.
			$scope = str_replace( [ '\\_', '\\%', '`' ], [ '_', '%', '' ], $m[2] );
			if ( '*.*' !== $scope && $database . '.*' !== $scope ) {
				continue;
			}
			foreach ( explode( ',', strtoupper( $m[1] ) ) as $privilege ) {
				$have[] = trim( preg_replace( '/\(.*\)/', '', $privilege ) ?? '' );
			}
		}
		if ( in_array( 'ALL PRIVILEGES', $have, true ) || in_array( 'ALL', $have, true ) ) {
			return true;
		}

		return [] === array_diff( self::REQUIRED_PRIVILEGES, $have );
	}

	/** @return list<string> */
	private static function tables( object $db ): array {
		$rows = $db->get_col( 'SHOW TABLES' );

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : [];
	}

	/** Clés étrangères dans la base : vrai aussi quand la lecture échoue (réponse prudente). */
	private static function foreign_keys( object $db ): bool {
		$count = $db->get_var( 'SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()' );

		return ! is_numeric( $count ) || (int) $count > 0;
	}

	/** @return list<string> */
	private static function grants( object $db ): array {
		$rows = $db->get_col( 'SHOW GRANTS FOR CURRENT_USER()' );

		return is_array( $rows ) ? array_values( array_map( 'strval', $rows ) ) : [];
	}

	private static function database( object $db ): ?string {
		$name = $db->get_var( 'SELECT DATABASE()' );

		return is_string( $name ) && '' !== $name ? $name : null;
	}

	/** Lecture préparée de PrefixGuard (I2) : la table d'options d'une autre installation garde-t-elle un `siteurl` ? */
	private static function has_siteurl( object $db, string $table ): bool {
		$quoted = '`' . str_replace( '`', '``', $table ) . '`';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- nom de table lu de SHOW TABLES, entouré d'accents graves ; valeur préparée.
		return null !== $db->get_var( $db->prepare( "SELECT 1 FROM {$quoted} WHERE option_name = %s LIMIT 1", 'siteurl' ) );
	}
}
