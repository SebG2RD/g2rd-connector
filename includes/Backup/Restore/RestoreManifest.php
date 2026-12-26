<?php
/**
 * Lecture du manifeste d'une sauvegarde déjà déchiffré dans le dossier de la restauration (plan M4,
 * R2-7, backup-payload.md § 5), et arbre final d'une chaîne complète puis incrémentale. Le manifeste
 * vient de la même sauvegarde que le dump : chaque ligne est contrôlée, rien n'est deviné.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Payload\PayloadFormat;
use G2RD\Connector\Backup\Run\WorkDir;

/**
 * @phpstan-type Head array{backup_id: string, type: string, table_prefix: string, multisite: bool, wp_version: string, php: string, db_charset: string, wp_config_outside_root: bool, wp_content_outside_root: bool}
 * @phpstan-type Line array{kind: string, size: int, mtime: int, mode: int, sha256: string|null, state: string}
 * @phpstan-type Tree array<string, array{kind: string, size: int, mtime: int, mode: int, sha256: string|null, owner: int}>
 */
final class RestoreManifest {

	/** Taille du manifeste relu en mémoire, au plus (R-D8, provisoire : mesuré au banc R2-11). */
	public const MAX_BYTES = 67108864;

	/** Lignes de l'arbre final, au plus (R-D8, provisoire). */
	public const MAX_FILES = 200000;

	public const MAX_TABLES = 50000;

	/** Une ligne : un chemin de 4 096 octets en base64 tient largement dedans. */
	private const MAX_LINE = 16384;

	private const STATES = [ 'stored', 'unchanged', 'deleted', 'unreadable' ];

	private const KINDS = [ 'file', 'dir', 'link' ];

	/**
	 * @param string $path      Fichier `manifest-<id>.jsonl` du dossier de la restauration.
	 * @param string $backup_id Identifiant attendu (32 hex), celui de l'index.
	 * @return array{head: Head, tables: array<string, array{rows: int, create_sha256: string}>, files: array<string, Line>}
	 * @throws RestoreRefused PAYLOAD_INVALID.
	 */
	public static function read( string $path, string $backup_id ): array {
		$handle = WorkDir::open_private( $path, 'rb' );
		$stat   = null === $handle ? false : fstat( $handle );
		if ( null === $handle || false === $stat || $stat['size'] > self::MAX_BYTES ) {
			self::invalid();
		}
		$head   = null;
		$tables = [];
		$files  = [];
		$end    = null;
		try {
			while ( false !== ( $line = fgets( $handle, self::MAX_LINE + 1 ) ) ) { // phpcs:ignore WordPress.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition, Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- lecture ligne à ligne bornée.
				if ( null !== $end || ! str_ends_with( $line, "\n" ) || strlen( $line ) > self::MAX_LINE ) {
					self::invalid(); // rien après la fin, aucune ligne sans saut ni trop longue
				}
				$row = json_decode( $line, true, 4 );
				if ( ! is_array( $row ) || ! is_string( $row['t'] ?? null ) || ( null === $head && 'head' !== $row['t'] ) ) {
					self::invalid();
				}
				switch ( $row['t'] ) {
					case 'head':
						null === $head ? $head = self::head( $row, $backup_id ) : self::invalid();
						break;
					case 'table':
						$name = self::bytes( $row, 'name' );
						if ( isset( $tables[ $name ] ) || count( $tables ) >= self::MAX_TABLES || ! is_int( $row['rows'] ?? null ) || $row['rows'] < 0 || ! self::sha( $row['create_sha256'] ?? null ) ) {
							self::invalid();
						}
						$tables[ $name ] = [
							'rows'          => $row['rows'],
							'create_sha256' => (string) $row['create_sha256'],
						];
						break;
					case 'file':
						$file = self::bytes( $row, 'path' );
						if ( isset( $files[ $file ] ) || count( $files ) >= self::MAX_FILES || ! PayloadFormat::valid_path( $file ) ) {
							self::invalid();
						}
						$files[ $file ] = self::line( $row );
						break;
					case 'end':
						$end = $row;
						break;
					default:
						self::invalid();
				}
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		if ( null === $head || null === $end || ( $end['tables'] ?? null ) !== count( $tables ) || ( $end['files'] ?? null ) !== count( $files ) ) {
			self::invalid();
		}

		return [
			'head'   => $head,
			'tables' => $tables,
			'files'  => $files,
		];
	}

	/**
	 * Arbre final : chaque entrée garde le rang (dans $manifests) de la sauvegarde qui porte son contenu.
	 * Une incrémentale liste l'arbre entier : `deleted` sort de l'arbre, `unchanged` garde le propriétaire
	 * de la sauvegarde précédente (qui doit l'avoir), `unreadable` n'est pas restauré (le fichier vivant reste).
	 *
	 * @param list<array<string, Line>> $manifests Lignes `file` de chaque sauvegarde, la complète en premier.
	 * @return array{tree: Tree, unreadable_kept: int, unreadable_paths: list<string>}
	 * @throws RestoreRefused PAYLOAD_INVALID.
	 */
	public static function final_tree( array $manifests ): array {
		$tree       = [];
		$unreadable = [];
		foreach ( $manifests as $rank => $lines ) {
			$next       = [];
			$unreadable = [];
			foreach ( $lines as $path => $line ) {
				if ( 'deleted' === $line['state'] ) {
					continue;
				}
				if ( 'unreadable' === $line['state'] ) {
					$unreadable[] = (string) $path;
					continue;
				}
				if ( 'unchanged' === $line['state'] ) {
					if ( ! isset( $tree[ $path ] ) || $tree[ $path ]['kind'] !== $line['kind'] ) {
						self::invalid(); // inchangé : la sauvegarde précédente doit l'avoir, du même genre
					}
					$next[ $path ] = $tree[ $path ];
					continue;
				}
				$next[ $path ] = [
					'kind'   => $line['kind'],
					'size'   => $line['size'],
					'mtime'  => $line['mtime'],
					'mode'   => $line['mode'],
					'sha256' => $line['sha256'],
					'owner'  => $rank,
				];
			}
			$tree = $next; // une incrémentale liste l'arbre entier : ce qu'elle ne liste pas n'existe plus.
		}

		return [
			'tree'            => $tree,
			'unreadable_kept' => count( $unreadable ),
			// R3 ne met pas de côté ces fichiers vivants : ils restent à leur place (le plan promet « le fichier vivant reste »).
			'unreadable_paths' => $unreadable,
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return Head
	 */
	private static function head( array $row, string $backup_id ): array {
		$wp = $row['wordpress'] ?? null;
		if ( 'g2bk-manifest' !== ( $row['format'] ?? null ) || 1 !== ( $row['version'] ?? null ) || ( $row['backup_id'] ?? null ) !== $backup_id
			|| ! in_array( $row['type'] ?? null, [ 'full', 'incremental' ], true )
			|| ! is_array( $wp ) || ! is_string( $wp['table_prefix'] ?? null ) || ! is_bool( $wp['multisite'] ?? null ) || ! is_string( $wp['version'] ?? null )
			|| ! is_string( $row['php'] ?? null ) || ! is_string( $row['db_charset'] ?? null ) || 1 !== preg_match( '/\A[a-z0-9]{1,32}\z/', $row['db_charset'] )
			|| ! is_bool( $row['wp_config_outside_root'] ?? null ) || ! is_bool( $row['wp_content_outside_root'] ?? null ) ) {
			self::invalid();
		}

		return [
			'backup_id'               => $backup_id,
			'type'                    => (string) $row['type'],
			'table_prefix'            => $wp['table_prefix'],
			'multisite'               => $wp['multisite'],
			'wp_version'              => $wp['version'],
			'php'                     => $row['php'],
			'db_charset'              => $row['db_charset'],
			'wp_config_outside_root'  => $row['wp_config_outside_root'],
			'wp_content_outside_root' => $row['wp_content_outside_root'],
		];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return Line
	 */
	private static function line( array $row ): array {
		$sha = $row['sha256'] ?? null;
		if ( ! in_array( $row['kind'] ?? null, self::KINDS, true ) || ! in_array( $row['state'] ?? null, self::STATES, true )
			|| ! is_int( $row['size'] ?? null ) || $row['size'] < 0 || ! is_int( $row['mtime'] ?? null ) || $row['mtime'] < 0
			|| ! is_int( $row['mode'] ?? null ) || $row['mode'] < 0 || $row['mode'] > PayloadFormat::MAX_MODE
			|| ( null !== $sha && ! self::sha( $sha ) ) ) {
			self::invalid();
		}

		return [
			'kind'   => (string) $row['kind'],
			'size'   => $row['size'],
			'mtime'  => $row['mtime'],
			'mode'   => $row['mode'],
			'sha256' => $sha,
			'state'  => (string) $row['state'],
		];
	}

	/**
	 * Octets d'un nom ou d'un chemin : `<clé>` en UTF-8, ou `<clé>_b64` en base64 strict.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function bytes( array $row, string $key ): string {
		$plain = $row[ $key ] ?? null;
		$b64   = $row[ $key . '_b64' ] ?? null;
		if ( is_string( $plain ) && null === $b64 ) {
			return $plain;
		}
		$decoded = is_string( $b64 ) && null === $plain ? base64_decode( $b64, true ) : false;
		if ( false === $decoded ) {
			self::invalid();
		}

		return $decoded;
	}

	private static function sha( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9a-f]{64}\z/', $value );
	}

	private static function invalid(): never {
		throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}
}
