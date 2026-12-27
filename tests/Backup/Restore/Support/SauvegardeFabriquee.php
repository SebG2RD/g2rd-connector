<?php
/**
 * Fabrique une sauvegarde G2BK complète ou incrémentale, avec ses segments chiffrés, son manifeste,
 * son index et ses clés rescellées vers une clé éphémère de test : de quoi faire tourner Stager sans
 * réseau (plan M4, R2-7). N'emploie que l'interface publique des classes de production.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore\Support;

use G2RD\Connector\Backup\Content\DatabaseDumper;
use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentHeader;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Format\SegmentWriter;
use G2RD\Connector\Backup\Payload\PayloadWriter;

/**
 * Description rendue : `backup_id`, `index_sha256`, `secret` (clé éphémère), `resealed` (par segment),
 * `segments` (index => nom de fichier), `manifest_lines`.
 *
 * @phpstan-type Spec array<string, mixed>
 */
final class SauvegardeFabriquee {

	public const MTIME = 1700000000;

	/**
	 * @param string $dir  Dossier de la restauration : les segments et l'index y sont écrits comme SegmentDownloader l'aurait fait.
	 * @param Spec   $spec Clés : type, parent, prefix, charset, tables, raw_dump_tail, files, dirs, links, unchanged, deleted,
	 *                     unreadable, chunk, records_per_segment, db_segment_bytes (taille en octets d'un segment db : le dump est coupé là, au milieu d'une instruction au besoin), gap (octets sautés avant le 2e morceau d'un fichier),
	 *                     bad_sha (chemins à l'empreinte fausse dans le manifeste), manifest_size (chemin => taille fausse),
	 *                     raw_lines (lignes `file` du manifeste ajoutées telles quelles, sans fichier), unlisted (chemin => contenu écrit dans un segment
	 *                     sans ligne de manifeste), head (surcharges de la tête du manifeste), secret (clé éphémère).
	 * @return array{backup_id: string, index_sha256: string, secret: string, resealed: array<int, array{enc: string, sealed_dek: string}>, segments: array<int, string>, manifest_lines: list<string>}
	 */
	public static function build( string $dir, array $spec = [] ): array {
		$spec    = $spec + [
			'type'                => 'full',
			'parent'              => null,
			'prefix'              => 'wp_',
			'charset'             => 'utf8mb4',
			'tables'              => [],
			'raw_dump_tail'       => '',
			'files'               => [],
			'dirs'                => [],
			'links'               => [],
			'unchanged'           => [],
			'deleted'             => [],
			'unreadable'          => [],
			'chunk'               => 1048576,
			'gap'                 => 0,
			'bad_sha'             => [],
			'manifest_size'       => [],
			'raw_lines'           => [],
			'unlisted'            => [],
			'twice'               => [],
			'no_dump'             => false,
			'db_segment_bytes'     => 0,
			'records_per_segment' => 0,
			'head'                => [],
			'secret'              => random_bytes( 32 ),
			'backup_id'           => null,
			'site_ref'            => str_repeat( 'ab', 16 ),
			'signing_key_id'      => str_repeat( 'cd', 8 ),
			'site_secret'         => null,
		];
		$sodium  = new Sodium();
		$hpke    = new Hpke( $sodium );
		$site    = null === $spec['site_secret'] ? random_bytes( 32 ) : (string) $spec['site_secret']; // site_secret : le banc R2-11 rouvre les clés avec le secret de site de test.
		$raw_id  = null === $spec['backup_id'] ? random_bytes( 16 ) : (string) hex2bin( (string) $spec['backup_id'] );
		$id      = bin2hex( $raw_id );
		$layout  = self::layout( $spec );
		$kinds   = [];
		$streams = [];

		[ $dump, $tables ] = self::dump( $spec );
		if ( '' !== $dump && ! $spec['no_dump'] ) { // no_dump : les tables restent au manifeste, sans segment `db`.
			// db_segment_bytes : le dump est coupé tous les N octets, sans égard aux instructions (une instruction peut chevaucher deux segments).
			$part = (int) $spec['db_segment_bytes'] > 0 ? (int) $spec['db_segment_bytes'] : strlen( $dump );
			for ( $from = 0; $from < strlen( $dump ); $from += $part ) {
				$kinds[]   = 'db';
				$streams[] = static function ( PayloadWriter $w ) use ( $dump, $from, $part ): void {
					$piece = substr( $dump, $from, $part );
					for ( $at = 0; $at < strlen( $piece ); $at += 65536 ) {
						$w->sql( $from + $at, substr( $piece, $at, 65536 ) );
					}
				};
			}
		}
		foreach ( $layout['segments'] as $records ) {
			$kinds[]   = 'files';
			$streams[] = static function ( PayloadWriter $w ) use ( $records ): void {
				foreach ( $records as $r ) {
					match ( $r['type'] ) {
						'dir'  => $w->directory( $r['path'], self::MTIME, 0755 ),
						'link' => $w->link( $r['path'], $r['target'], self::MTIME ),
						default => $w->file_chunk( $r['path'], $r['offset'], $r['total'], self::MTIME, 0644, $r['data'], false ),
					};
				}
			};
		}
		$first_files = array_search( 'files', $kinds, true );
		$manifest    = self::manifest( $spec, $id, $tables, $layout, false === $first_files ? 0 : (int) $first_files );
		$kinds[]     = 'manifest';
		$streams[]   = static function ( PayloadWriter $w ) use ( $manifest ): void {
			for ( $at = 0; $at < strlen( $manifest ); $at += 65536 ) {
				$w->manifest( $at, substr( $manifest, $at, 65536 ) );
			}
		};

		$entries  = [];
		$resealed = [];
		$names    = [];
		$secret   = (string) $spec['secret'];
		foreach ( $streams as $n => $stream ) {
			$flux   = fopen( 'php://memory', 'w+b' );
			$writer = new SegmentWriter( $hpke );
			$kind   = [
				'db'       => SegmentHeader::KIND_DB,
				'files'    => SegmentHeader::KIND_FILES,
				'manifest' => SegmentHeader::KIND_MANIFEST,
			][ $kinds[ $n ] ];
			$writer->begin( $flux, SegmentHeader::SUITE_GCM, $raw_id, $n, $kind, 1, 4096, $sodium->x25519_base( $site ) );
			$payload = new PayloadWriter( static fn ( string $b ) => $writer->write( $b ) );
			$stream( $payload );
			$payload->end();
			$done = $writer->finish();
			rewind( $flux );
			$bytes = (string) stream_get_contents( $flux );
			fclose( $flux );
			$names[ $n ] = 'seg-' . $id . '-' . $n . '.g2bk';
			file_put_contents( $dir . '/' . $names[ $n ], $bytes );
			$entries[] = [
				'index'  => $n,
				'kind'   => $kinds[ $n ],
				'blocks' => $done['blocks'],
				'bytes'  => $done['bytes'],
				'sha256' => bin2hex( $done['sha256'] ),
			];

			$header = SegmentHeader::parse( substr( $bytes, 0, SegmentHeader::BYTES ) );
			$dek    = ( new SegmentReader( $hpke ) )->open_key( $header, $site );
			$aad    = $header->backup_id() . pack( 'N', $header->segment_index() ) . pack( 'N', $header->site_key_version() );
			$sealed = $hpke->seal( $sodium->x25519_base( $secret ), SegmentReader::RESEAL_INFO, $aad, $dek );

			$resealed[ $n ] = [
				'enc'        => $sealed['enc'],
				'sealed_dek' => $sealed['ciphertext'],
			];
		}

		$index = BackupIndex::encode(
			[
				'format'           => 'g2bk-index',
				'version'          => 1,
				'suite'            => 1,
				'backup_id'        => $id,
				'site_ref'         => $spec['site_ref'],
				'site_key_version' => 1,
				'signing_key_id'   => $spec['signing_key_id'],
				'created_at'       => '2026-12-25T10:00:00Z',
				'type'             => $spec['type'],
				'parent_backup_id' => $spec['parent'],
				'payload_format'   => 1,
				'segments'         => $entries,
				'manifest_segment' => count( $entries ) - 1,
			]
		);
		file_put_contents( $dir . '/index-' . $id . '.bin', $index );

		return [
			'backup_id'      => $id,
			'index_sha256'   => hash( 'sha256', $index ),
			'secret'         => $secret,
			'resealed'       => $resealed,
			'segments'       => $names,
			'manifest_lines' => explode( "\n", rtrim( $manifest, "\n" ) ),
		];
	}

	/**
	 * Dump de l'écrivain réel (en-tête, DROP, CREATE, INSERT, pied) et tables du manifeste.
	 *
	 * @param Spec $spec
	 * @return array{0: string, 1: array<string, array{rows: int, create_sha256: string}>}
	 */
	private static function dump( array $spec ): array {
		if ( [] === $spec['tables'] && '' === $spec['raw_dump_tail'] ) {
			return [ '', [] ];
		}
		$charset = (string) $spec['charset'];
		$dump    = DatabaseDumper::header( $charset );
		$tables  = [];
		foreach ( (array) $spec['tables'] as $name => $table ) {
			$create = (string) $table['create'];
			$dump  .= 'DROP TABLE IF EXISTS ' . DatabaseDumper::ident( (string) $name, $charset ) . ";\n" . $create . ";\n";
			$rows   = [];
			foreach ( (array) $table['rows'] as $row ) {
				$rows[] = array_combine( (array) $table['columns'], $row );
			}
			if ( [] !== $rows ) {
				$dump .= DatabaseDumper::insert( (string) $name, (array) $table['columns'], (array) ( $table['binary'] ?? [] ), $rows, $charset );
			}
			$tables[ (string) $name ] = [
				'rows'          => count( $rows ),
				'create_sha256' => hash( 'sha256', $create ),
			];
		}

		return [ $dump . (string) $spec['raw_dump_tail'] . DatabaseDumper::FOOTER, $tables ];
	}

	/**
	 * Enregistrements des segments de fichiers et lignes `file` du manifeste.
	 *
	 * @param Spec $spec
	 * @return array{segments: list<list<array<string, mixed>>>, lines: list<array<string, mixed>>}
	 */
	private static function layout( array $spec ): array {
		$records = [];
		$lines   = [];
		foreach ( (array) $spec['dirs'] as $dir ) {
			$records[] = [
				'type' => 'dir',
				'path' => $dir,
			];
			$lines[]   = self::file_line( $dir, 'dir', 0, null, 'stored' );
		}
		foreach ( (array) $spec['files'] as $path => $content ) {
			$path    = (string) $path;
			$content = (string) $content;
			$total   = strlen( $content );
			$chunk   = max( 1, (int) $spec['chunk'] );
			$at      = 0;
			$gap     = (int) $spec['gap'];
			do {
				$records[] = [
					'type'   => 'file',
					'path'   => $path,
					'offset' => $at,
					'total'  => $total,
					'data'   => substr( $content, $at, $chunk ),
				];
				$at       += $chunk + ( 0 === $at ? $gap : 0 );
			} while ( $at < $total );
			$sha     = in_array( $path, (array) $spec['bad_sha'], true ) ? str_repeat( 'f', 64 ) : hash( 'sha256', $content );
			$lines[] = self::file_line( $path, 'file', (int) ( $spec['manifest_size'][ $path ] ?? $total ), $sha, 'stored' );
		}
		foreach ( (array) $spec['twice'] as $path ) { // le même fichier livré une seconde fois, depuis l'offset 0.
			$content   = (string) ( (array) $spec['files'] )[ $path ];
			$records[] = [
				'type'   => 'file',
				'path'   => (string) $path,
				'offset' => 0,
				'total'  => strlen( $content ),
				'data'   => $content,
			];
		}
		foreach ( (array) $spec['unlisted'] as $path => $content ) {
			$records[] = [
				'type'   => 'file',
				'path'   => (string) $path,
				'offset' => 0,
				'total'  => strlen( (string) $content ),
				'data'   => (string) $content,
			];
		}
		foreach ( (array) $spec['raw_lines'] as $raw ) {
			$lines[] = $raw;
		}
		foreach ( (array) $spec['links'] as $path => $target ) {
			$records[] = [
				'type'   => 'link',
				'path'   => (string) $path,
				'target' => (string) $target,
			];
			$lines[]   = self::file_line( (string) $path, 'link', 0, null, 'stored' );
		}
		foreach ( (array) $spec['unchanged'] as $path => $content ) {
			$lines[] = self::file_line( (string) $path, 'file', strlen( (string) $content ), hash( 'sha256', (string) $content ), 'unchanged' );
		}
		foreach ( (array) $spec['unreadable'] as $path ) {
			$lines[] = self::file_line( (string) $path, 'file', 0, null, 'unreadable' );
		}
		foreach ( (array) $spec['deleted'] as $path ) {
			$lines[]   = self::file_line( (string) $path, 'file', 0, null, 'deleted' );
			$records[] = [
				'type' => 'deleted',
				'path' => (string) $path,
			];
		}
		$records = array_values( array_filter( $records, static fn ( array $r ): bool => 'deleted' !== $r['type'] ) );
		$per     = (int) $spec['records_per_segment'];
		$cut     = $per > 0 ? array_chunk( $records, $per ) : ( [] === $records ? [] : [ $records ] );

		return [
			'segments' => $cut,
			'lines'    => $lines,
		];
	}

	/** @return array<string, mixed> */
	private static function file_line( string $path, string $kind, int $size, ?string $sha, string $state ): array {
		return [
			't'       => 'file',
			'path'    => $path,
			'kind'    => $kind,
			'size'    => $size,
			'mtime'   => self::MTIME,
			'mode'    => 'dir' === $kind ? 0755 : 0644,
			'sha256'  => $sha,
			'state'   => $state,
			'segment' => 'stored' === $state ? 0 : null,
		];
	}

	/**
	 * @param Spec                                                      $spec
	 * @param array<string, array{rows: int, create_sha256: string}>    $tables
	 * @param array{segments: list<list<array<string, mixed>>>, lines: list<array<string, mixed>>} $layout
	 */
	private static function manifest( array $spec, string $id, array $tables, array $layout, int $first_files ): string {
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
		$head  = (array) $spec['head'] + [
			't'                       => 'head',
			'format'                  => 'g2bk-manifest',
			'version'                 => 1,
			'backup_id'               => $id,
			'type'                    => $spec['type'],
			'parent_backup_id'        => $spec['parent'],
			'scope'                   => 'full',
			'created_at'              => '2026-12-25T10:00:00Z',
			'site_key_version'        => 1,
			'wordpress'               => [
				'version'      => '6.8',
				'table_prefix' => $spec['prefix'],
				'multisite'    => false,
			],
			'php'                     => '8.3.0',
			'connector'               => '2.0.0',
			'db_charset'              => $spec['charset'],
			'wp_config_outside_root'  => false,
			'wp_content_outside_root' => false,
		];
		$out   = json_encode( $head, $flags ) . "\n";
		$segment_of = [];
		foreach ( $layout['segments'] as $i => $records ) {
			foreach ( $records as $r ) {
				$segment_of[ $r['path'] ][ $i ] = true;
			}
		}
		foreach ( $tables as $name => $table ) {
			$out .= json_encode(
				[
					't'             => 'table',
					'name'          => $name,
					'rows'          => $table['rows'],
					'create_sha256' => $table['create_sha256'],
					'segment'       => 0,
				],
				$flags
			) . "\n";
		}
		foreach ( $layout['lines'] as $line ) {
			$spans = $segment_of[ $line['path'] ] ?? [];
			if ( 'stored' === $line['state'] ) {
				$line['segment'] = $first_files + ( [] === $spans ? 0 : (int) min( array_keys( $spans ) ) );
				if ( count( $spans ) > 1 ) {
					$line['sha256'] = null;
				}
			}
			$out .= json_encode( $line, $flags ) . "\n";
		}
		$out .= json_encode(
			[
				't'          => 'end',
				'tables'     => count( $tables ),
				'files'      => count( $layout['lines'] ),
				'unreadable' => count( (array) $spec['unreadable'] ),
			],
			$flags
		) . "\n";

		return $out;
	}
}
