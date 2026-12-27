<?php
/**
 * Préparation à blanc d'une restauration (plan M4, R2-7) : déchiffre et relit chaque segment dans le
 * dossier de la restauration, sans rien écrire dans le site. Un appel = une tranche bornée ; l'avancée
 * vit dans le tableau `stage` que l'appelant garde dans l'état : il n'est mis à jour qu'à la fin d'une
 * tranche réussie, donc une tranche interrompue est refaite depuis son début (blobs réécrits,
 * `staged.jsonl` tronqué à sa longueur validée).
 *
 * Ordre : les manifestes de toutes les sauvegardes d'abord (ils disent qui porte quel fichier), puis,
 * pour chaque sauvegarde, ses segments `db` (le dump n'est jamais écrit en clair ; la passe est reprenable
 * au segment par un report scellé, DbCarry, R2-7 bis), puis un segment `files` entier par tranche. Rien du manifeste, du dump ni d'un segment n'est
 * cru avant d'avoir été recoupé avec l'index.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\FormatError;
use G2RD\Connector\Backup\Format\SegmentHeader;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Payload\PayloadError;
use G2RD\Connector\Backup\Payload\PayloadStream;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Support\ArrayShape;

/**
 * @phpstan-type Backup array{backup_id: string, index_sha256: string, resealed: array<int, array{enc: string, sealed_dek: string}>, secret: string}
 * @phpstan-type Stage array<string, mixed>
 */
final class Stager {

	/** Droits gardés d'un fichier et d'un dossier restaurés : jamais d'exécution ni de bit spécial sur un fichier. */
	private const FILE_MODE = 0644;

	private const DIR_MODE = 0755;

	/**
	 * Plafond provisoire d'un segment `db` (compressé et chiffré, d'après l'index) : le dépassement de la tranche est d'un segment
	 * (le banc R2-11 donne 2,6 s pour 53 Mo ; la taille cible d'un segment est de 64 Mio). À trancher par le propriétaire.
	 */
	public const MAX_DB_SEGMENT_BYTES = 67108864;

	/**
	 * Plafond provisoire du SQL d'une sauvegarde (2 Gio) : le banc R2-11 a mesuré 1,2 Gio (20 Mio/s), que la reprise rend faisable ;
	 * au-delà, le goulot est l'import (R3), non mesuré. À trancher par le propriétaire.
	 */
	public const MAX_DB_SQL_BYTES = 2147483648;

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

	private readonly DbCarry $carry;

	/**
	 * @param int          $recheck_bytes        Écart entre deux contrôles de place pendant l'écriture des blobs.
	 * @param DbCarry|null $carry                Report scellé de la passe `db` ; celui du dossier de la restauration par défaut.
	 * @param int          $max_db_bytes         Plafond du SQL en clair d'une sauvegarde (MAX_DB_SQL_BYTES).
	 * @param int          $max_db_segment_bytes Plafond d'un segment `db` d'après l'index (MAX_DB_SEGMENT_BYTES).
	 */
	public function __construct(
		private readonly SegmentReader $reader,
		private readonly RestoreExclusions $rules,
		private readonly string $dir,
		private readonly DiskBudget $disk,
		private readonly StageChecks $checks,
		private readonly int $recheck_bytes = DiskBudget::RECHECK_BYTES,
		?DbCarry $carry = null,
		private readonly int $max_db_bytes = self::MAX_DB_SQL_BYTES,
		private readonly int $max_db_segment_bytes = self::MAX_DB_SEGMENT_BYTES
	) {
		$this->carry = $carry ?? new DbCarry( $dir, new Sodium() );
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
			'db_carry'     => null,
			'manifest_sha' => [],
			'done'         => false,
		];
		if ( [] === $backups ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( null !== $stage['db_carry'] && 'db' !== $stage['step'] ) { // un report n'existe que pendant la passe `db` : l'état a été modifié.
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( null === $stage['db_carry'] ) { // l'état enregistré ne réclame plus aucun report : retrait ici et non en fin de passe, car une tranche tuée revient à l'ancre précédente.
			foreach ( $backups as $backup ) {
				$this->carry->discard( $backup['backup_id'] );
			}
		}
		$this->indexes   = [];
		$this->manifests = [];
		$this->tree      = null;
		$this->verify_manifests( $stage['manifest_sha'] );
		$this->truncate_staged( (int) $stage['staged_bytes'] );
		do {
			$stage = match ( $stage['step'] ) {
				'manifest' => $this->manifest( $backups, $stage ),
				'db'       => $this->database( $backups, $stage, $deadline ),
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
	 * Les segments `db` d'une sauvegarde, dans l'ordre. La passe est reprenable (R2-7 bis) : à la première
	 * frontière de segment après l'échéance, l'état de la lecture est scellé (DbCarry) et la tranche rend la
	 * main ; la suivante le rouvre. Aucun octet du SQL n'est gardé entre deux tranches, même chiffré : le
	 * report porte l'état du lecteur à sa dernière instruction complète et la position du début de
	 * l'instruction en attente, que la reprise relit depuis son segment. Une tranche lit au moins un
	 * segment neuf, donc la passe avance toujours.
	 *
	 * @param list<Backup> $backups
	 * @param Stage        $stage
	 * @return Stage
	 * @throws RestoreRefused DB_TOO_LARGE, DB_CARRY_INVALID, DUMP_REFUSED…
	 */
	private function database( array $backups, array $stage, int $deadline ): array {
		$backup   = $backups[ $stage['backup'] ];
		$index    = $this->index( $backup );
		$manifest = $this->manifest_of( $backup );
		$numbers  = self::segments_of( $index, 'db' );
		self::assert_db_size( $index, $this->max_db_bytes, $this->max_db_segment_bytes );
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
		$from   = 0;
		$skip   = 0;
		$lens   = [];
		$before = 0; // octets de SQL des segments avant `$from` (chaque octet compté une fois pour le plafond et `db_bytes`).
		$anchor = $stage['db_carry'];
		if ( null !== $anchor ) {
			[ $from, $skip, $lens, $before ] = $this->resume_database( $dump, $urls, $backup, (array) $anchor, count( $numbers ) );
		}
		// Octets du SQL en clair, comptés à la lecture : la taille des segments est celle du texte compressé et chiffré, qui sous-estime la place de l'import (revue, constat 3).
		$read = function ( int $position, int $skipped, int $already ) use ( $backup, $numbers, $dump ): int {
			$length = 0;
			$this->each_record(
				$backup,
				$numbers[ $position ],
				'db',
				function ( array $record ) use ( $dump, &$length, $skipped, $already ): void {
					if ( 'sql' !== $record['type'] ) {
						throw new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					$data    = (string) $record['data'];
					$earlier = $length;
					$length += strlen( $data );
					if ( $already + $length > $this->max_db_bytes ) {
						throw new RestoreRefused( RestoreRefused::DB_TOO_LARGE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
					}
					if ( $length <= $skipped ) {
						return; // entièrement avant le début de l'instruction en attente : déjà validé par une tranche précédente.
					}
					$dump->push( $earlier < $skipped ? (string) substr( $data, $skipped - $earlier ) : $data );
				}
			);

			return $length;
		};
		$total      = count( $numbers );
		$cumulative = $before;
		// Relecture de l'instruction en attente : jamais interrompue, elle ne compte pas comme progrès.
		foreach ( $lens as $i => $expected ) {
			$length = $read( $from + $i, 0 === $i ? $skip : 0, $cumulative );
			if ( $length !== $expected ) {
				throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$cumulative += $length;
		}
		if ( $dump->pending_bytes() !== (int) array_sum( $lens ) - $skip ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		for ( $position = $from + count( $lens ); $position < $total; $position++ ) {
			$length      = $read( $position, 0, $cumulative );
			$lens[]      = $length;
			$cumulative += $length;
			if ( $position + 1 < $total && time() >= $deadline ) {
				$stage['db_carry'] = $this->park_database( $dump, $urls, $backup, $anchor, $position + 1, $from, $skip, $lens, $before );

				return $stage;
			}
		}
		$done = $dump->finish();
		if ( $stage['backup'] + 1 >= count( $backups ) ) { // comparé ici, sur la dernière : les valeurs, sans borne, ne passent pas dans l'état (revue, constat 6).
			$this->checks->compare_urls( $urls );
		}
		$stage['db_carry']                     = null;
		$stage['dump'][ $backup['backup_id'] ] = [
			'foreign_keys' => $done['foreign_keys'],
			'tables'       => count( $done['tables'] ),
			'db_bytes'     => $cumulative,
			'charset'      => $manifest['head']['db_charset'],
		];

		return $this->enter_files( $backups, $stage );
	}

	/**
	 * Rouvre le report de la passe `db` : état du lecteur, URL du site, et où relire l'instruction en attente.
	 *
	 * @param array<string, string>                                    $urls   Reçoit siteurl et home vus avant la coupure.
	 * @param Backup                                                   $backup
	 * @param array<string, mixed>                                     $anchor
	 * @return array{0: int, 1: int, 2: list<int>, 3: int} Rang du segment de départ, octets à sauter, longueurs des segments relus, octets de SQL avant lui.
	 * @throws RestoreRefused DB_CARRY_INVALID.
	 */
	private function resume_database( DumpStatements $dump, array &$urls, array $backup, array $anchor, int $segments ): array {
		$plain = $this->carry->open( $backup['secret'], $backup['backup_id'], $anchor );
		try {
			$state = self::decode_carry( $plain );
		} finally {
			$this->carry->wipe( $plain );
		}
		$lens = $state['lens'];
		$from = $state['from'];
		$skip = $state['skip'];
		// Les segments relus et le prochain forment un intervalle du bon côté de la fin ; l'instruction en attente commence dans le premier relu.
		if ( $from + count( $lens ) !== $anchor['next'] || $anchor['next'] >= $segments
			|| ( [] === $lens ? 0 !== $skip : $skip >= $lens[0] ) ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$dump->resume( $state['point'] );
		$urls = $state['urls'];

		return [ $from, $skip, $lens, $state['bytes_before'] ];
	}

	/**
	 * Scelle l'état de la lecture à la frontière d'un segment et rend la nouvelle ancre.
	 *
	 * @param array<string, string> $urls
	 * @param Backup                $backup
	 * @param array<string, mixed>|null $previous Ancre du report ouvert par cette tranche.
	 * @param list<int>             $lens Longueurs en SQL des segments `$from` à `$next - 1`.
	 * @return array<string, mixed>
	 * @throws RestoreRefused DB_TOO_LARGE, DB_CARRY_INVALID.
	 */
	private function park_database( DumpStatements $dump, array $urls, array $backup, ?array $previous, int $next, int $from, int $skip, array $lens, int $before ): array {
		$pending = $dump->pending_bytes();
		$start   = (int) array_sum( $lens ) - $pending; // début de l'instruction en attente, compté depuis le début du segment `$from`.
		if ( $pending > 0 && $start < $skip ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$new_from = $next;
		$new_skip = 0;
		$offset   = 0;
		if ( $pending > 0 ) {
			foreach ( $lens as $i => $length ) {
				if ( $start < $offset + $length ) {
					$new_from = $from + $i;
					$new_skip = $start - $offset;
					break;
				}
				$offset += $length;
			}
		} else {
			$offset = (int) array_sum( $lens );
		}
		$bytes_before = $before + $offset; // octets des segments entièrement avant le nouveau départ.
		$plain   = self::encode_carry( $dump->checkpoint(), $urls, $new_from, $new_skip, array_slice( $lens, $new_from - $from ), $bytes_before );
		try {
			return $this->carry->seal( $backup['secret'], $backup['backup_id'], $next, $previous, $plain );
		} finally {
			$this->carry->wipe( $plain );
		}
	}

	/**
	 * Clair du report : l'état du lecteur sans aucun octet de SQL, les URL vues, et où relire.
	 * Les valeurs binaires (noms de tables, URL) passent en base64 : JSON n'admet que de l'UTF-8.
	 *
	 * @param array{header: bool, count: int, ended: bool, dropped: string|null, tables: array<string, int>, foreign_keys: bool} $point
	 * @param array<string, string> $urls
	 * @param list<int>             $lens
	 */
	private static function encode_carry( array $point, array $urls, int $from, int $skip, array $lens, int $before ): string {
		$tables = [];
		foreach ( $point['tables'] as $name => $rows ) {
			$tables[] = [ base64_encode( (string) $name ), $rows ];
		}
		$seen = [];
		foreach ( $urls as $key => $value ) {
			$seen[ $key ] = base64_encode( $value );
		}

		return json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- JSON_THROW_ON_ERROR : un report mal formé n'est jamais écrit.
			[
				'v'            => 1,
				'point'        => [
					'header'       => $point['header'],
					'count'        => $point['count'],
					'ended'        => $point['ended'],
					'dropped'      => null === $point['dropped'] ? null : base64_encode( $point['dropped'] ),
					'tables'       => $tables,
					'foreign_keys' => $point['foreign_keys'],
				],
				'urls'         => $seen,
				'from'         => $from,
				'skip'         => $skip,
				'lens'         => array_values( $lens ),
				'bytes_before' => $before,
			],
			JSON_THROW_ON_ERROR
		);
	}

	/**
	 * Relit le clair d'un report déjà authentifié ; la forme est quand même recontrôlée (refus, jamais correction).
	 *
	 * @return array{point: array<string, mixed>, urls: array<string, string>, from: int, skip: int, lens: list<int>, bytes_before: int}
	 * @throws RestoreRefused DB_CARRY_INVALID.
	 */
	private static function decode_carry( string $plain ): array {
		try {
			$data = json_decode( $plain, true, 6, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$keys = [ 'v', 'point', 'urls', 'from', 'skip', 'lens', 'bytes_before' ];
		if ( ! is_array( $data ) || array_keys( $data ) !== $keys || 1 !== $data['v'] || ! is_array( $data['point'] ) || ! is_array( $data['urls'] )
			|| ! is_int( $data['from'] ) || $data['from'] < 0 || ! is_int( $data['skip'] ) || $data['skip'] < 0
			|| ! is_int( $data['bytes_before'] ) || $data['bytes_before'] < 0 || ! is_array( $data['lens'] ) || ! ArrayShape::is_list( $data['lens'] ) ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		foreach ( $data['lens'] as $length ) {
			if ( ! is_int( $length ) || $length < 0 ) {
				throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
		$point = $data['point'];
		if ( array_keys( $point ) !== [ 'header', 'count', 'ended', 'dropped', 'tables', 'foreign_keys' ] || ! is_array( $point['tables'] ) || ! ArrayShape::is_list( $point['tables'] ) ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$tables = [];
		foreach ( $point['tables'] as $pair ) {
			$name = is_array( $pair ) && 2 === count( $pair ) && ArrayShape::is_list( $pair ) && is_string( $pair[0] ) ? base64_decode( $pair[0], true ) : false;
			if ( false === $name || isset( $tables[ $name ] ) ) {
				throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$tables[ $name ] = $pair[1];
		}
		$point['tables']  = $tables;
		$point['dropped'] = null === $point['dropped'] ? null : ( is_string( $point['dropped'] ) ? base64_decode( $point['dropped'], true ) : false );
		$urls             = [];
		foreach ( $data['urls'] as $key => $value ) {
			$decoded = is_string( $value ) ? base64_decode( $value, true ) : false;
			if ( ! in_array( $key, [ 'siteurl', 'home' ], true ) || false === $decoded ) {
				throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$urls[ (string) $key ] = $decoded;
		}
		if ( false === $point['dropped'] ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return [
			'point'        => $point,
			'urls'         => $urls,
			'from'         => $data['from'],
			'skip'         => $data['skip'],
			'lens'         => $data['lens'],
			'bytes_before' => $data['bytes_before'],
		];
	}

	/**
	 * Plafond de taille, d'après l'index signé (R2-7 bis, option C) : un segment `db` trop gros fait dépasser la tranche
	 * d'autant, et une base trop grosse n'est pas relue en un temps raisonnable. La taille de l'index est celle du texte
	 * compressé et chiffré : elle sous-estime le SQL, un second contrôle porte sur les octets en clair, pendant la passe.
	 *
	 * @param array<string, mixed> $index         Index signé et vérifié.
	 * @param int                  $max_total     Octets de segments `db`, au plus.
	 * @param int                  $max_segment   Octets d'un segment `db`, au plus.
	 * @throws RestoreRefused DB_TOO_LARGE.
	 */
	public static function assert_db_size( array $index, int $max_total = self::MAX_DB_SQL_BYTES, int $max_segment = self::MAX_DB_SEGMENT_BYTES ): void {
		$total = 0;
		foreach ( (array) $index['segments'] as $segment ) {
			if ( 'db' !== $segment['kind'] ) {
				continue;
			}
			$bytes = (int) $segment['bytes'];
			if ( $bytes > $max_segment ) {
				throw new RestoreRefused( RestoreRefused::DB_TOO_LARGE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$total += $bytes;
		}
		if ( $total > $max_total ) {
			throw new RestoreRefused( RestoreRefused::DB_TOO_LARGE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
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
