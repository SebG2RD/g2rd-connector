<?php
/**
 * Préparation à blanc d'une restauration (plan M4, R2-7) : déchiffre et relit chaque segment dans le
 * dossier de la restauration, sans rien écrire dans le site. Un appel = une tranche bornée ; l'avancée
 * vit dans le tableau `stage` que l'appelant garde dans l'état : il n'est mis à jour qu'à la fin d'une
 * tranche réussie, donc une tranche interrompue est refaite depuis son début (blobs réécrits,
 * `staged.jsonl` tronqué à sa longueur validée).
 *
 * Ordre : les manifestes de toutes les sauvegardes d'abord (ils disent qui porte quel fichier), puis,
 * pour chaque sauvegarde, tous ses segments `db` dans une seule tranche (le dump n'est jamais écrit en
 * clair), puis un segment `files` entier par tranche. Rien du manifeste, du dump ni d'un segment n'est
 * cru avant d'avoir été recoupé avec l'index.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\FormatError;
use G2RD\Connector\Backup\Format\SegmentHeader;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Payload\PayloadError;
use G2RD\Connector\Backup\Payload\PayloadStream;
use G2RD\Connector\Backup\Run\WorkDir;

/**
 * @phpstan-type Backup array{backup_id: string, index_sha256: string, resealed: array<int, array{enc: string, sealed_dek: string}>, secret: string}
 * @phpstan-type Stage array<string, mixed>
 */
final class Stager {

	/** Droits gardés d'un fichier et d'un dossier restaurés : jamais d'exécution ni de bit spécial sur un fichier. */
	private const FILE_MODE = 0644;

	private const DIR_MODE = 0755;

	private const KINDS = [
		'db'       => SegmentHeader::KIND_DB,
		'files'    => SegmentHeader::KIND_FILES,
		'manifest' => SegmentHeader::KIND_MANIFEST,
	];

	/** @var array<string, array<string, mixed>> Index relus, par identifiant de sauvegarde (le temps d'un appel). */
	private array $indexes = [];

	/** @var array<string, array<string, mixed>> Manifestes relus, par identifiant (le temps d'un appel, revue constat 4). */
	private array $manifests = [];

	/** @var array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>}|null Arbre final calculé une fois par appel. */
	private ?array $tree = null;

	/**
	 * @param int $recheck_bytes Écart entre deux contrôles de place pendant l'écriture des blobs.
	 */
	public function __construct(
		private readonly SegmentReader $reader,
		private readonly RestoreExclusions $rules,
		private readonly string $dir,
		private readonly DiskBudget $disk,
		private readonly StageChecks $checks,
		private readonly int $recheck_bytes = DiskBudget::RECHECK_BYTES
	) {
	}

	/**
	 * Avance la préparation jusqu'à $deadline ; rend l'avancée mise à jour, `done` à la fin.
	 *
	 * @param list<Backup> $backups La complète, puis les incrémentales dans l'ordre.
	 * @param Stage        $stage   Avancée relue de l'état (vide au premier appel).
	 * @param int          $deadline Heure (time()) après laquelle aucune nouvelle étape ne commence.
	 * @return Stage
	 * @throws RestoreRefused
	 */
	public function advance( array $backups, array $stage, int $deadline ): array {
		$stage += [
			'backup'       => 0,
			'step'         => 'manifest',
			'segment'      => 0,
			'staged_bytes' => 0,
			'next_blob'    => 1,
			'written'      => 0,
			'carry'        => null,
			'disk_checked' => null,
			'counts'       => [],
			'warnings'     => [],
			'dump'         => [],
			'manifest_sha' => [],
			'done'         => false,
		];
		if ( [] === $backups ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$this->indexes   = [];
		$this->manifests = [];
		$this->tree      = null;
		$this->verify_manifests( $stage['manifest_sha'] );
		$this->truncate_staged( (int) $stage['staged_bytes'] );
		do {
			$stage = match ( $stage['step'] ) {
				'manifest' => $this->manifest( $backups, $stage ),
				'db'       => $this->database( $backups, $stage ),
				'files'    => $this->files( $backups, $stage ),
				'dirs'     => $this->directories( $backups, $stage ),
				default    => $this->checks->run( $backups, $stage, $this->tree( $backups ), $deadline, $this->restores_files( $backups ) ),
			};
		} while ( ! $stage['done'] && time() < $deadline );

		return $stage;
	}

	/**
	 * Les manifestes déjà validés n'ont pas changé sur le disque depuis (revue, constat 7) : relus à chaque tranche, ils sont recoupés avec l'empreinte gardée dans l'état.
	 *
	 * @param array<string, string> $known Empreinte SHA-256 par identifiant de sauvegarde.
	 * @throws RestoreRefused PAYLOAD_INVALID.
	 */
	private function verify_manifests( array $known ): void {
		foreach ( $known as $id => $sha ) {
			$actual = is_file( $this->dir . '/manifest-' . $id . '.jsonl' ) ? hash_file( 'sha256', $this->dir . '/manifest-' . $id . '.jsonl' ) : false;
			if ( false === $actual || ! hash_equals( (string) $sha, $actual ) ) {
				throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
	}

	/**
	 * La chaîne porte-t-elle des fichiers ? Même lecture que la portée contrôlée par SiteRestoreJob::assert_chain :
	 * une portée `db` n'a aucun segment `files`, et la restauration ne doit alors toucher à aucun fichier vivant.
	 *
	 * @param list<Backup> $backups
	 */
	private function restores_files( array $backups ): bool {
		foreach ( $backups as $backup ) {
			if ( [] !== self::segments_of( $this->index( $backup ), 'files' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Index du disque, recontrôlé à chaque tranche : son empreinte doit être celle de l'état (M9).
	 *
	 * @param Backup $backup
	 * @return array<string, mixed>
	 */
	private function index( array $backup ): array {
		$id = $backup['backup_id'];
		if ( isset( $this->indexes[ $id ] ) ) {
			return $this->indexes[ $id ];
		}
		$bytes = WorkDir::read_private( $this->dir . '/index-' . $id . '.bin' );
		if ( null === $bytes || ! hash_equals( $backup['index_sha256'], hash( 'sha256', $bytes ) ) ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			$fields = BackupIndex::parse( $bytes );
		} catch ( FormatError ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( $fields['backup_id'] !== $id ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		$this->indexes[ $id ] = $fields;

		return $fields;
	}

	/**
	 * Numéros des segments d'une nature, dans l'ordre de l'index.
	 *
	 * @param array<string, mixed> $index
	 * @return list<int>
	 */
	private static function segments_of( array $index, string $kind ): array {
		$out = [];
		foreach ( (array) $index['segments'] as $segment ) {
			if ( $kind === $segment['kind'] ) {
				$out[] = (int) $segment['index'];
			}
		}

		return $out;
	}

	/**
	 * Déchiffre un segment en flux et livre ses enregistrements à $on_record. L'empreinte du fichier
	 * et son en-tête sont recontrôlés face à l'index avant tout clair.
	 *
	 * @param Backup                    $backup
	 * @param \Closure( array<string, mixed> ): void $on_record
	 * @return int Taille du segment, d'après l'index.
	 * @throws RestoreRefused
	 */
	private function each_record( array $backup, int $n, string $kind, \Closure $on_record ): int {
		$index = $this->index( $backup );
		$entry = null;
		foreach ( (array) $index['segments'] as $segment ) {
			if ( $n === $segment['index'] && $kind === $segment['kind'] ) {
				$entry = $segment;
			}
		}
		$path = $this->dir . '/seg-' . $backup['backup_id'] . '-' . $n . '.g2bk';
		if ( null === $entry || ! isset( $backup['resealed'][ $n ] ) ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$in = WorkDir::open_private( $path, 'rb' );
		if ( null === $in ) {
			throw new RestoreRefused( RestoreRefused::SEGMENT_MISSING ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			$head = (string) fread( $in, SegmentHeader::BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- flux ouvert par open_private().
			rewind( $in );
			$sha = hash_init( 'sha256' );
			hash_update_stream( $sha, $in );
			rewind( $in );
			if ( ! hash_equals( (string) $entry['sha256'], hash_final( $sha ) ) ) {
				throw new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			try {
				$header = SegmentHeader::parse( $head );
			} catch ( FormatError ) {
				throw new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			if ( $header->backup_id() !== hex2bin( $backup['backup_id'] ) || $header->segment_index() !== $n
				|| $header->site_key_version() !== $index['site_key_version'] || $header->kind() !== self::KINDS[ $kind ] ) {
				throw new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$stream = new PayloadStream( $on_record );
			$sealed = $backup['resealed'][ $n ];
			try {
				$this->reader->decrypt_resealed( $in, $backup['secret'], $sealed['enc'], $sealed['sealed_dek'], static fn ( string $clear ) => $stream->push( $clear ) );
				$stream->finish();
			} catch ( FormatError ) {
				throw new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			} catch ( PayloadError ) {
				throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			} catch ( \Throwable $failure ) { // clé de longueur fausse, lecture imbriquée : l'exception porte la clé secrète en argument, elle ne remonte jamais (revue, constat 10).
				if ( $failure instanceof RestoreRefused ) {
					throw $failure; // refus d'un rappel (disque, charge) : déjà à code stable.
				}
				error_log( 'G2RD Connector : lecture d\'un segment de restauration impossible (' . get_class( $failure ) . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- le seul nom de la classe : le message d'une exception peut porter la clé.
				throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		} finally {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return (int) $entry['bytes'];
	}

	/**
	 * Manifeste d'une sauvegarde : concaténé tel quel dans `manifest-<id>.jsonl`, puis relu et recoupé.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function manifest( array $backups, array $stage ): array {
		$backup = $backups[ $stage['backup'] ];
		$index  = $this->index( $backup );
		$path   = $this->dir . '/manifest-' . $backup['backup_id'] . '.jsonl';
		WorkDir::remove_private_file( $path ); // reprise : refait en entier, jamais complété.
		$out = WorkDir::open_private( $path, 'xb' );
		if ( null === $out ) {
			throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$next = 0;
		try {
			$this->each_record(
				$backup,
				(int) $index['manifest_segment'],
				'manifest',
				static function ( array $record ) use ( $out, &$next ): void {
					if ( 'manifest' !== $record['type'] || $record['offset'] !== $next || $next + strlen( $record['data'] ) > RestoreManifest::MAX_BYTES ) {
						throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					if ( strlen( $record['data'] ) !== fwrite( $out, $record['data'] ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
						throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					$next += strlen( $record['data'] );
				}
			);
		} finally {
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
		$manifest = RestoreManifest::read( $path, $backup['backup_id'] );
		if ( $manifest['head']['type'] !== $index['type'] ) {
			throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$this->checks->head( $manifest['head'] );
		$this->manifests = [];
		$this->tree      = null;
		$stage['manifest_sha'][ $backup['backup_id'] ] = (string) hash_file( 'sha256', $path );

		$last = $stage['backup'] + 1 >= count( $backups );
		$stage['backup'] = $last ? 0 : $stage['backup'] + 1;
		$stage['step']   = $last ? 'db' : 'manifest';

		return $this->after_manifest( $backups, $stage );
	}

	/**
	 * Une sauvegarde sans table passe directement à ses fichiers.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function after_manifest( array $backups, array $stage ): array {
		if ( 'db' !== $stage['step'] ) {
			return $stage;
		}
		$backup = $backups[ $stage['backup'] ];
		$empty  = [] === self::segments_of( $this->index( $backup ), 'db' );
		$bare   = [] === $this->manifest_of( $backup )['tables'];
		if ( $empty !== $bare ) { // des tables sans segment `db`, ou un segment sans table : index et manifeste se contredisent (revue, constat 6).
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( $empty ) {
			$stage = $this->enter_files( $backups, $stage );
		}

		return $stage;
	}

	/**
	 * Tous les segments `db` d'une sauvegarde, dans une seule tranche : rien n'est gardé entre deux appels.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function database( array $backups, array $stage ): array {
		$backup   = $backups[ $stage['backup'] ];
		$index    = $this->index( $backup );
		$manifest = $this->manifest_of( $backup );
		$urls     = [];
		$options  = $manifest['head']['table_prefix'] . 'options';
		$suspects = PrefixGuard::candidates( array_map( 'strval', array_keys( $manifest['tables'] ) ), $manifest['head']['table_prefix'] );
		$dump     = new DumpStatements(
			$manifest['head']['table_prefix'],
			$manifest['head']['db_charset'],
			$manifest['tables'],
			static function ( string $statement, string $kind, ?string $table ) use ( &$urls, $options, $suspects ): void {
				if ( 'insert' !== $kind || null === $table || ( $table !== $options && ! in_array( $table, $suspects, true ) ) ) {
					return;
				}
				$columns = DumpValues::columns( $statement );
				$name    = array_search( 'option_name', $columns, true );
				$value   = array_search( 'option_value', $columns, true );
				if ( false === $name ) {
					return;
				}
				foreach ( DumpValues::tuples( $statement ) as $row ) {
					if ( 'siteurl' === ( $row[ $name ] ?? null ) ) {
						if ( $table !== $options ) {
							throw new RestoreRefused( RestoreRefused::PREFIX_AMBIGUOUS ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
						}
					}
					if ( $table === $options && false !== $value && in_array( $row[ $name ] ?? null, [ 'siteurl', 'home' ], true ) ) {
						$urls[ (string) $row[ $name ] ] = (string) $row[ $value ];
					}
				}
			}
		);
		// Octets du SQL en clair, comptés à la lecture : la taille des segments est celle du texte compressé et chiffré, qui sous-estime la place de l'import (revue, constat 3).
		$bytes = 0;
		foreach ( self::segments_of( $index, 'db' ) as $n ) {
			$this->each_record(
				$backup,
				$n,
				'db',
				static function ( array $record ) use ( $dump, &$bytes ): void {
					if ( 'sql' !== $record['type'] ) {
						throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					$bytes += strlen( $record['data'] );
					$dump->push( $record['data'] );
				}
			);
		}
		$done = $dump->finish();
		if ( $stage['backup'] + 1 >= count( $backups ) ) { // comparé ici, sur la dernière : les valeurs, sans borne, ne passent pas dans l'état (revue, constat 6).
			$this->checks->compare_urls( $urls );
		}
		$stage['dump'][ $backup['backup_id'] ] = [
			'foreign_keys' => $done['foreign_keys'],
			'tables'       => count( $done['tables'] ),
			'db_bytes'     => $bytes,
			'charset'      => $manifest['head']['db_charset'],
		];

		return $this->enter_files( $backups, $stage );
	}

	/**
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function enter_files( array $backups, array $stage ): array {
		$stage['step']    = 'files';
		$stage['segment'] = 0;

		return $this->skip_empty_files( $backups, $stage );
	}

	/**
	 * Passe à la sauvegarde suivante tant qu'il ne reste plus de segment `files` à lire dans celle-ci.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function skip_empty_files( array $backups, array $stage ): array {
		while ( 'files' === $stage['step'] && $stage['segment'] >= count( self::segments_of( $this->index( $backups[ $stage['backup'] ] ), 'files' ) ) ) {
			if ( $stage['backup'] + 1 < count( $backups ) ) {
				++$stage['backup'];
				$stage['step'] = 'db';
				$stage         = $this->after_manifest( $backups, $stage );
				continue;
			}
			$stage['step'] = 'dirs';
		}

		return $stage;
	}

	/**
	 * Un segment `files` entier. Seuls les éléments que cette sauvegarde porte dans l'arbre final sont retenus.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function files( array $backups, array $stage ): array {
		$rank    = (int) $stage['backup'];
		$backup  = $backups[ $rank ];
		$index   = $this->index( $backup );
		$tree    = $this->tree( $backups );
		$listed  = $this->manifest_of( $backup )['files'];
		$numbers = self::segments_of( $index, 'files' );
		$counts  = $stage['counts'] + [
			'files_staged' => 0,
			'excluded' => 0,
		];
		$state   = [
			'next_blob' => (int) $stage['next_blob'],
			'written'   => (int) $stage['written'],
			'carry'     => $stage['carry'],
			'checked'   => $stage['disk_checked'],
			'staged'    => (int) $stage['staged_bytes'],
		];
		if ( null === $state['checked'] && 0 === $state['written'] ) {
			$state['checked'] = $this->require_disk( $tree, $stage );
		}
		$total = $this->restorable_bytes( $tree );

		$this->each_record(
			$backup,
			$numbers[ $stage['segment'] ],
			'files',
			function ( array $record ) use ( $rank, $tree, $listed, &$counts, &$state, $total ): void {
				if ( 'deleted' === $record['type'] ) {
					return; // l'arbre final vient du manifeste.
				}
				$path    = $record['path'];
				$verdict = $this->rules->verdict( $path );
				if ( RestoreExclusions::REFUSED === $verdict || ! isset( $listed[ $path ] ) ) {
					throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
				$line = $listed[ $path ];
				if ( 'file' !== $record['type'] ) {
					if ( $line['kind'] !== $record['type'] ) {
						throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					return; // dossiers et liens : lus de l'arbre, jamais du flux.
				}
				if ( 'file' !== $line['kind'] || 'stored' !== $line['state'] || $record['total_size'] !== $line['size'] ) {
					throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
				if ( RestoreExclusions::EXCLUDED === $verdict ) {
					if ( 0 === $record['offset'] ) {
						++$counts['excluded'];
					}
					return;
				}
				$entry = $tree['tree'][ $path ] ?? null;
				if ( null === $entry || $entry['owner'] !== $rank ) {
					return; // remplacé ou supprimé par une sauvegarde plus récente.
				}
				if ( 0 === $record['offset'] ) {
					if ( null !== $state['carry'] ) {
						throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					$state['carry'] = [
						'path' => $path,
						'blob' => $state['next_blob']++,
					];
				} elseif ( null === $state['carry'] || $state['carry']['path'] !== $path ) {
					throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
				$blob     = (int) $state['carry']['blob'];
				$complete = $this->write_blob( $blob, $record );
				$before   = $state['written'];
				$state['written'] += strlen( $record['data'] );
				if ( $state['written'] > $total ) { // un chemin livré deux fois : la place réservée ne couvrirait plus l'écriture.
					throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
				if ( intdiv( $state['written'], $this->recheck_bytes ) > intdiv( $before, $this->recheck_bytes ) ) {
					$state['checked'] = $this->disk_for( $total - min( $total, $state['written'] ), $state['checked'] );
				}
				if ( $complete ) {
					$this->close_file( $path, $entry, $blob, $state );
					$state['carry'] = null;
					++$counts['files_staged'];
				}
			}
		);

		$stage['counts']       = $counts;
		$stage['next_blob']    = $state['next_blob'];
		$stage['written']      = $state['written'];
		$stage['carry']        = $state['carry'];
		$stage['disk_checked'] = $state['checked'];
		$stage['staged_bytes'] = $state['staged'];
		if ( null !== $stage['carry'] && $stage['segment'] + 1 >= count( $numbers ) ) { // un fichier ne passe jamais d'une sauvegarde à l'autre
			throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		++$stage['segment'];

		return $this->skip_empty_files( $backups, $stage );
	}

	/**
	 * Place nécessaire avant le premier blob : arbre final + tables neuves de la dernière sauvegarde.
	 *
	 * @param array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>} $tree
	 * @param Stage $stage
	 */
	private function require_disk( array $tree, array $stage ): bool {
		$need = $this->restorable_bytes( $tree );
		$last = [] === $stage['dump'] ? [ 'db_bytes' => 0 ] : end( $stage['dump'] );

		return $this->disk_for( $need + (int) $last['db_bytes'], null );
	}

	/**
	 * Octets des fichiers que la restauration prépare : les exclus (connecteur, wp-config.php, dossier de travail) n'en font pas partie.
	 *
	 * @param array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>} $tree
	 */
	private function restorable_bytes( array $tree ): int {
		$total = 0;
		foreach ( $tree['tree'] as $path => $entry ) {
			if ( 'file' === $entry['kind'] && RestoreExclusions::RESTORE === $this->rules->verdict( (string) $path ) ) {
				$total += (int) $entry['size'];
			}
		}

		return $total;
	}

	/**
	 * @param bool|null $previous Dernière mesure : une mesure absente reste absente.
	 */
	private function disk_for( int $bytes, ?bool $previous ): bool {
		$measured = $this->disk->require( $bytes );

		return false === $previous ? false : $measured;
	}

	/**
	 * Écrit un morceau de T_FILE dans son blob (M4, I1). Le blob naît par 'xb' (jamais d'écriture dans
	 * un fichier qui existerait déjà, ni au bout d'un lien), puis s'ouvre en 'r+b'. Un morceau doit
	 * commencer exactement où le précédent s'est arrêté.
	 *
	 * @param array<string, mixed> $record
	 * @return bool Vrai quand le fichier est complet.
	 * @throws RestoreRefused PAYLOAD_INVALID, DISK_LOW.
	 */
	private function write_blob( int $n, array $record ): bool {
		$path   = RestoreDir::blob( $this->dir, $n );
		$offset = (int) $record['offset'];
		$data   = (string) $record['data'];
		$end    = $offset + strlen( $data );
		if ( $end > $record['total_size'] ) {
			throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( 0 === $offset ) {
			// Blob d'un essai précédent : retiré, puis recréé, jamais complété ni suivi.
			WorkDir::remove_private_file( $path );
		}
		$handle = WorkDir::open_private( $path, 0 === $offset ? 'xb' : 'r+b' );
		if ( null === $handle ) {
			throw new RestoreRefused( 0 === $offset ? RestoreRefused::DISK_LOW : RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			$stat = fstat( $handle );
			if ( false === $stat || $stat['size'] < $offset ) {
				throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			// Plus long que l'offset : reprise d'un segment interrompu, la suite écrite avant la panne est refaite.
			if ( $stat['size'] > $offset && ! ftruncate( $handle, $offset ) ) {
				throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$length = strlen( $data );
			if ( 0 !== fseek( $handle, $offset ) || ( $length > 0 && fwrite( $handle, $data ) !== $length ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $end === $record['total_size'];
	}

	/**
	 * Fichier complet : empreinte du manifeste recontrôlée sur le blob, puis ligne de `staged.jsonl`.
	 *
	 * @param array<string, mixed> $entry
	 * @param array<string, mixed> $state
	 */
	private function close_file( string $path, array $entry, int $blob, array &$state ): void {
		$file   = RestoreDir::blob( $this->dir, $blob );
		$digest = hash_file( 'sha256', $file );
		if ( false === $digest || ( null !== $entry['sha256'] && ! hash_equals( (string) $entry['sha256'], $digest ) ) ) {
			throw new RestoreRefused( RestoreRefused::INTEGRITY_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$state['staged'] = $this->append_staged( $state['staged'], self::staged_line( $path, 'file', $entry['mode'] & self::FILE_MODE, (int) $entry['mtime'], (int) $entry['size'], $digest, $blob ) );
	}

	/**
	 * Dossiers de l'arbre final, ajoutés à la fin de `staged.jsonl`.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 */
	private function directories( array $backups, array $stage ): array {
		$tree   = $this->tree( $backups );
		$counts = $stage['counts'] + [
			'dirs_staged' => 0,
			'links_not_restored' => 0,
		];
		$files  = 0;
		$bytes  = (int) $stage['staged_bytes'];
		$staged = $this->staged_files();
		foreach ( $tree['tree'] as $path => $entry ) {
			$verdict = $this->rules->verdict( (string) $path );
			if ( RestoreExclusions::REFUSED === $verdict ) {
				throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			if ( RestoreExclusions::EXCLUDED === $verdict ) {
				continue; // jamais retenu : connecteur, wp-config.php, dossier de travail.
			}
			if ( 'dir' === $entry['kind'] ) {
				$bytes = $this->append_staged( $bytes, self::staged_line( (string) $path, 'dir', $entry['mode'] & self::DIR_MODE, (int) $entry['mtime'], 0, null, null ) );
				++$counts['dirs_staged'];
			} elseif ( 'link' === $entry['kind'] ) {
				++$counts['links_not_restored'];
			} else {
				++$files;
				if ( 1 !== ( $staged[ (string) $path ] ?? 0 ) ) { // chaque fichier de l'arbre exactement une fois : ni absent, ni livré deux fois (revue 2, constat 3).
					throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
			}
		}
		if ( (int) ( $counts['files_staged'] ?? 0 ) !== $files || array_sum( $staged ) !== $files ) {
			throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$counts['unreadable_kept'] = $tree['unreadable_kept'];
		$stage['counts']           = $counts;
		$stage['staged_bytes']     = $bytes;
		$stage['step']             = 'checks';

		return $stage;
	}

	/**
	 * Fichiers déjà inscrits dans `staged.jsonl` (relu du disque), avec leur nombre d'inscriptions.
	 *
	 * @return array<string, int>
	 */
	private function staged_files(): array {
		$seen = [];
		$in   = WorkDir::open_private( $this->staged_path(), 'rb' );
		if ( null === $in ) {
			return $seen;
		}
		try {
			for ( $line = fgets( $in ); false !== $line; $line = fgets( $in ) ) {
				$data = json_decode( $line, true );
				if ( ! is_array( $data ) || 'file' !== ( $data['kind'] ?? null ) ) {
					continue;
				}
				$path          = isset( $data['path'] ) ? (string) $data['path'] : (string) base64_decode( (string) ( $data['path_b64'] ?? '' ), true );
				$seen[ $path ] = ( $seen[ $path ] ?? 0 ) + 1;
			}
		} finally {
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $seen;
	}

	/**
	 * Manifeste d'une sauvegarde, relu du disque (jamais gardé entre deux tranches).
	 *
	 * @param Backup $backup
	 * @return array{head: array<string, mixed>, tables: array<string, array{rows: int, create_sha256: string}>, files: array<string, array<string, mixed>>}
	 */
	private function manifest_of( array $backup ): array {
		return $this->manifests[ $backup['backup_id'] ] ??= RestoreManifest::read( $this->dir . '/manifest-' . $backup['backup_id'] . '.jsonl', $backup['backup_id'] );
	}

	/**
	 * Arbre final de la chaîne. La complète vient en premier, chaque incrémentale a la précédente pour parent.
	 *
	 * @param list<Backup> $backups
	 * @return array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>}
	 */
	private function tree( array $backups ): array {
		if ( null !== $this->tree ) {
			return $this->tree;
		}
		$lists  = [];
		$parent = null;
		foreach ( $backups as $rank => $backup ) {
			$index = $this->index( $backup );
			if ( ( 0 === $rank && 'full' !== $index['type'] ) || ( $rank > 0 && ( 'incremental' !== $index['type'] || $index['parent_backup_id'] !== $parent ) ) ) {
				throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$lists[] = $this->manifest_of( $backup )['files'];
			$parent  = $backup['backup_id'];
		}

		$this->tree = RestoreManifest::final_tree( $lists );

		return $this->tree;
	}

	private function staged_path(): string {
		return $this->dir . '/staged.jsonl';
	}

	/** Remet `staged.jsonl` à sa longueur validée : ce qu'une tranche interrompue a ajouté est oublié. */
	private function truncate_staged( int $length ): void {
		$path = $this->staged_path();
		if ( 0 === $length ) {
			WorkDir::remove_private_file( $path );
			return;
		}
		$handle = WorkDir::open_private( $path, 'r+b' );
		if ( null === $handle ) {
			throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			$stat = fstat( $handle );
			if ( false === $stat || $stat['size'] < $length || ! ftruncate( $handle, $length ) ) {
				throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}
	}

	/** @return int Nouvelle longueur de `staged.jsonl`. */
	private function append_staged( int $length, string $line ): int {
		$path   = $this->staged_path();
		$handle = 0 === $length ? WorkDir::open_private( $path, 'xb' ) : WorkDir::open_private( $path, 'r+b' );
		if ( null === $handle ) {
			throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			if ( 0 !== fseek( $handle, $length ) || fwrite( $handle, $line ) !== strlen( $line ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return $length + strlen( $line );
	}

	/** Ligne de `staged.jsonl` : `path` ou `path_b64` (octets qui ne sont pas de l'UTF-8). */
	private static function staged_line( string $path, string $kind, int $mode, int $mtime, int $size, ?string $sha256, ?int $blob ): string {
		$name = preg_match( '//u', $path ) ? [ 'path' => $path ] : [ 'path_b64' => base64_encode( $path ) ];

		return json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- JSON_THROW_ON_ERROR : une ligne mal formée n'est jamais écrite.
			$name + [
				'kind' => $kind,
				'mode' => $mode,
				'mtime' => $mtime,
				'size' => $size,
				'sha256' => $sha256,
				'blob' => $blob,
			],
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
		) . "\n";
	}
}
