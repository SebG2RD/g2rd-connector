<?php
/**
 * Mesure de la bascule des fichiers (M4 R3, constat I6, 2e relecture) sur l'ARBRE DE SUBSTITUTION.
 * N'utilise que les vraies classes du connecteur (ReturnPoint, SwitchEstimate, RestoreExclusions, RestoreDir,
 * WorkDir) ; ni WordPress ni site réel : quelques fonctions WordPress sont simulées plus bas.
 *
 * Modes (voir README.md) :
 *   preparer                 liste les fichiers du périmètre, copie chaque fichier en blob f/NNNNNNNNN (une fois)
 *   passage A|B|W [étiquette]  A = ReturnPoint seul (aside puis place) ; B = A + relecture SHA-256 de chaque blob
 *                            avant sa mise en place (R3-4 étape 7) ; W = parcours du site (FileWalker, proxy)
 *   debit                    débit de relecture des blobs : premier passage (état du cache à l'entrée) puis second (chaud)
 *   etat                     contrôle : tout le site vivant est à sa place, rp/ vide
 * Après A et B, l'arbre est remis dans son état de départ (hors mesure).
 *
 * Garde : refuse de tourner hors de l'arbre de substitution (marqueur + variables).
 */
declare(strict_types=1);

const ARBRE = '/arbre';
const SITE  = '/arbre/site';
const ID    = '5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a5a';

if ( '1' !== getenv( 'G2RD_MESURE_FROID' ) || ! is_file( ARBRE . '/ARBRE_DE_SUBSTITUTION' ) || ! is_dir( SITE . '/wp-includes' ) ) {
	fwrite( STDERR, "Refus : ni G2RD_MESURE_FROID=1 ni l'arbre de substitution (/arbre/ARBRE_DE_SUBSTITUTION).\n" );
	exit( 2 );
}

// --- Fonctions WordPress simulées, comme dans les essais unitaires du connecteur. ---
define( 'ABSPATH', SITE . '/' );
define( 'WP_CONTENT_DIR', SITE . '/wp-content' );
define( 'G2RD_CONNECTOR_DIR', '/connector/' );
function apply_filters( string $name, $value ) {
	return 'g2rd_connector_backup_dir' === $name ? WP_CONTENT_DIR . '/g2rd-backups' : $value;
}
function wp_salt( string $scheme = 'auth' ): string {
	return 'sel-de-substitution';
}
function wp_mkdir_p( string $dir ): bool {
	return is_dir( $dir ) || mkdir( $dir, 0777, true );
}
function wp_delete_file( string $file ): void {
	if ( is_file( $file ) || is_link( $file ) ) {
		unlink( $file );
	}
}
function wp_json_encode( $data, int $flags = 0 ) {
	return json_encode( $data, $flags );
}
require G2RD_CONNECTOR_DIR . 'includes/autoload.php';

use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreExclusions;
use G2RD\Connector\Backup\Restore\ReturnPoint;
use G2RD\Connector\Backup\Restore\SwitchEstimate;
use G2RD\Connector\Backup\Run\WorkDir;

const LISTE = ARBRE . '/liste.tsv';

function ms( int $t0 ): float {
	return ( hrtime( true ) - $t0 ) / 1e6;
}

function meminfo( string $key ): int {
	foreach ( file( '/proc/meminfo' ) as $line ) {
		if ( str_starts_with( $line, $key . ':' ) ) {
			return (int) ( (int) trim( substr( $line, strlen( $key ) + 1 ) ) / 1024 ); // Mio
		}
	}
	return -1;
}

/** @return list<array{0: int, 1: string, 2: string, 3: int}> n, chemin, sha256, taille */
function charger_liste(): array {
	$rows = [];
	foreach ( new SplFileObject( LISTE ) as $line ) {
		if ( '' === trim( (string) $line ) ) {
			continue;
		}
		[ $n, $path, $sha, $size ] = explode( "\t", rtrim( (string) $line, "\n" ) );
		$rows[] = [ (int) $n, $path, $sha, (int) $size ];
	}
	return $rows;
}

function dossier_restauration(): string {
	return RestoreDir::for( ID );
}

function walk_site(): array {
	$start = hrtime( true );
	$files = 0;
	$dirs  = 0;
	$it    = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( SITE, FilesystemIterator::SKIP_DOTS ),
			static fn ( SplFileInfo $f ): bool => 'g2rd-backups' !== $f->getFilename()
		),
		RecursiveIteratorIterator::SELF_FIRST
	);
	foreach ( $it as $info ) {
		if ( $info->isLink() ) {
			continue;
		}
		if ( $info->isDir() ) {
			++$dirs;
		} else {
			$info->getSize();
			$info->getMTime();
			++$files;
		}
	}
	return [ 'files' => $files, 'dirs' => $dirs, 'ms' => ms( $start ) ];
}

function preparer(): void {
	$dir = dossier_restauration();
	foreach ( [ $dir . '/rp', $dir . '/f' ] as $d ) {
		if ( ! is_dir( $d ) && ! mkdir( $d, 0700 ) ) {
			fwrite( STDERR, "Impossible de créer $d\n" );
			exit( 1 );
		}
	}
	$rules = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', 'wp-content/g2rd-backups' );
	$paths = [];
	$excl  = 0;
	$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( SITE, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $info ) {
		$rel = substr( str_replace( '\\', '/', $info->getPathname() ), strlen( SITE ) + 1 );
		if ( str_starts_with( $rel, 'wp-content/g2rd-backups/' ) || $info->isLink() || ! $info->isFile() ) {
			continue;
		}
		if ( RestoreExclusions::RESTORE !== $rules->verdict( $rel ) ) {
			++$excl;
			continue;
		}
		$paths[] = $rel;
	}
	sort( $paths, SORT_STRING );
	$out    = fopen( LISTE, 'wb' );
	$bytes  = 0;
	$bucket = [ '<4Kio' => 0, '4-32Kio' => 0, '32-256Kio' => 0, '256Kio-1Mio' => 0, '1-10Mio' => 0, '>=10Mio' => 0 ];
	$octets = array_fill_keys( array_keys( $bucket ), 0 );
	foreach ( $paths as $i => $rel ) {
		$n    = $i + 1;
		$blob = sprintf( '%s/f/%09d', $dir, $n );
		$size = (int) filesize( SITE . '/' . $rel );
		if ( ! copy( SITE . '/' . $rel, $blob ) ) {
			fwrite( STDERR, "Copie impossible : $rel\n" );
			exit( 1 );
		}
		fwrite( $out, $n . "\t" . $rel . "\t" . hash_file( 'sha256', $blob ) . "\t" . $size . "\n" );
		$bytes += $size;
		$k = $size < 4096 ? '<4Kio' : ( $size < 32768 ? '4-32Kio' : ( $size < 262144 ? '32-256Kio' : ( $size < 1048576 ? '256Kio-1Mio' : ( $size < 10485760 ? '1-10Mio' : '>=10Mio' ) ) ) );
		++$bucket[ $k ];
		$octets[ $k ] += $size;
	}
	fclose( $out );
	echo json_encode( [ 'fichiers' => count( $paths ), 'exclus' => $excl, 'octets' => $bytes, 'distribution' => $bucket, 'octets_par_classe' => $octets ], JSON_UNESCAPED_SLASHES ) . "\n";
}

function ancre_base(): ?\mysqli {
	$host = getenv( 'MESURE_DB_HOST' );
	if ( ! is_string( $host ) || '' === $host ) {
		return null;
	}
	$db = new mysqli( $host, 'mesure', (string) getenv( 'MESURE_DB_PASSWORD' ), 'mesure' );
	$db->query( 'CREATE TABLE IF NOT EXISTS ancre (id INT PRIMARY KEY, v TEXT NOT NULL) ENGINE=InnoDB' );
	return $db;
}

/** Passage A (ReturnPoint seul) ou B (avec relecture SHA-256) : renvoie les durées. */
function passage_bascule( string $type, array $rows ): array {
	$dir   = dossier_restauration();
	$point = new ReturnPoint( SITE, $dir, stat( ... ) );
	$db    = ancre_base();
	$res   = [];
	$anchor = [ 'count' => 0, 'bytes' => 0, 'hash' => ReturnPoint::GENESIS ];
	foreach ( [ ReturnPoint::ASIDE, ReturnPoint::PLACE ] as $phase ) {
		$t = [ 'journal' => 0.0, 'ancre' => 0.0, 'application' => 0.0, 'hash' => 0.0, 'lots' => 0 ];
		$start = hrtime( true );
		foreach ( array_chunk( $rows, ReturnPoint::BATCH ) as $chunk ) {
			if ( 'B' === $type && ReturnPoint::PLACE === $phase ) {
				$t0 = hrtime( true );
				foreach ( $chunk as [ $n, $path, $sha ] ) {
					if ( ! hash_equals( $sha, (string) hash_file( 'sha256', sprintf( '%s/f/%09d', $dir, $n ) ) ) ) {
						fwrite( STDERR, "Empreinte différente : blob $n\n" );
						exit( 1 );
					}
				}
				$t['hash'] += ms( $t0 );
			}
			$ops = [];
			foreach ( $chunk as [ $n, $path ] ) {
				$ops[] = ReturnPoint::ASIDE === $phase ? [ 'op' => 'aside', 'path' => $path ] : [ 'op' => 'place', 'path' => $path, 'src' => sprintf( 'f/%09d', $n ) ];
			}
			$t0     = hrtime( true );
			$lot    = $point->journal_batch( $ops, $anchor );
			$t['journal'] += ms( $t0 );
			$anchor = $lot['anchor'];
			$t0     = hrtime( true );
			if ( null !== $db ) {
				$db->query( "REPLACE INTO ancre VALUES (1, '" . $db->real_escape_string( (string) json_encode( $anchor ) ) . "')" );
			}
			$t['ancre'] += ms( $t0 );
			$t0     = hrtime( true );
			$point->apply_batch( $lot['entries'] );
			$t['application'] += ms( $t0 );
			++$t['lots'];
		}
		$t['total_ms'] = ms( $start );
		$res[ $phase ] = array_map( static fn ( $v ) => is_float( $v ) ? round( $v, 1 ) : $v, $t );
	}
	return $res;
}

/** Remet l'arbre dans l'état de départ (hors mesure). */
function remettre( array $rows ): void {
	$dir = dossier_restauration();
	foreach ( $rows as [ $n, $path ] ) {
		$blob = sprintf( '%s/f/%09d', $dir, $n );
		$live = SITE . '/' . $path;
		if ( ! file_exists( $blob ) && file_exists( $live ) ) {
			rename( $live, $blob );
		}
	}
	// Les fichiers d'origine sont dans rp/<n°> : le numéro d'un aside est son rang dans la phase aside.
	foreach ( $rows as $i => [ $n, $path ] ) {
		$slot = $dir . '/rp/' . ( $i + 1 );
		if ( file_exists( $slot ) ) {
			rename( $slot, SITE . '/' . $path );
		}
	}
	@unlink( $dir . '/rp/journal.jsonl' ); // phpcs:ignore
	$db = ancre_base();
	$db?->query( 'DELETE FROM ancre' );
}

function etat( array $rows ): array {
	$dir  = dossier_restauration();
	$vivants = 0;
	$blobs   = 0;
	foreach ( $rows as [ $n, $path ] ) {
		$vivants += is_file( SITE . '/' . $path ) ? 1 : 0;
		$blobs   += is_file( sprintf( '%s/f/%09d', $dir, $n ) ) ? 1 : 0;
	}
	$rp = count( array_diff( (array) scandir( $dir . '/rp' ), [ '.', '..' ] ) );
	return [ 'attendus' => count( $rows ), 'vivants' => $vivants, 'blobs' => $blobs, 'rp_entrees' => $rp ];
}

function mountinfo(): string {
	foreach ( file( '/proc/self/mountinfo' ) as $l ) {
		if ( str_contains( $l, ' /arbre ' ) ) {
			return trim( $l );
		}
	}
	return '?';
}

$mode  = $argv[1] ?? '';
$label = $argv[3] ?? '';
$meta  = [ 'cached_mb_debut' => meminfo( 'Cached' ), 'sreclaimable_mb_debut' => meminfo( 'SReclaimable' ), 'memfree_mb_debut' => meminfo( 'MemFree' ) ];

if ( 'preparer' === $mode ) {
	preparer();
} elseif ( 'etat' === $mode ) {
	echo json_encode( etat( charger_liste() ) ) . "\n";
} elseif ( 'debit' === $mode ) {
	$rows  = charger_liste();
	$dir   = dossier_restauration();
	$limit = 800 * 1048576;
	$out   = [];
	mt_srand( 7 );
	shuffle( $rows ); // lecture dans le désordre des numéros, pour ne pas profiter du voisinage sur le disque
	for ( $pass = 1; $pass <= 2; $pass++ ) {
		$bytes = 0;
		$count = 0;
		$t0    = hrtime( true );
		foreach ( $rows as [ $n, , , $size ] ) {
			hash_file( 'sha256', sprintf( '%s/f/%09d', $dir, $n ) );
			$bytes += $size;
			++$count;
			if ( $bytes >= $limit ) {
				break;
			}
		}
		$s              = ms( $t0 ) / 1000;
		$out[ "passage$pass" ] = [ 'fichiers' => $count, 'Mio' => round( $bytes / 1048576 ), 's' => round( $s, 2 ), 'Mio_par_s' => round( $bytes / 1048576 / $s ) ];
	}
	echo json_encode( [ 'mode' => 'debit', 'etiquette' => $argv[2] ?? '' ] + $meta + $out ) . "\n";
} elseif ( 'debit-classes' === $mode ) {
	// Lecture SANS hachage (le calcul SHA-256 de PHP plafonne à ~200 Mio/s et masquerait le disque), par classe de taille, fichiers tirés au hasard (graine fixe).
	$rows    = charger_liste();
	$dir     = dossier_restauration();
	$classes = [ '<4Kio' => [ 0, 4096, 8000 ], '4-32Kio' => [ 4096, 32768, 5000 ], '32-256Kio' => [ 32768, 262144, 3000 ], '256Kio-1Mio' => [ 262144, 1048576, 600 ], '1-10Mio' => [ 1048576, 10485760, 150 ], '>=10Mio' => [ 10485760, PHP_INT_MAX, 20 ] ];
	mt_srand( 11 );
	shuffle( $rows );
	$out = [];
	foreach ( $classes as $name => [ $min, $max, $take ] ) {
		$bytes = 0;
		$count = 0;
		$t0    = hrtime( true );
		foreach ( $rows as [ $n, , , $size ] ) {
			if ( $size < $min || $size >= $max ) {
				continue;
			}
			$h = fopen( sprintf( '%s/f/%09d', $dir, $n ), 'rb' );
			while ( ! feof( $h ) && false !== fread( $h, 1048576 ) ) {
				// lecture seule.
			}
			fclose( $h );
			$bytes += $size;
			if ( ++$count >= $take ) {
				break;
			}
		}
		$s            = ms( $t0 ) / 1000;
		$out[ $name ] = [ 'fichiers' => $count, 'Mio' => round( $bytes / 1048576, 1 ), 's' => round( $s, 2 ), 'ms_par_fichier' => round( $s * 1000 / max( 1, $count ), 2 ), 'Mio_par_s' => round( $bytes / 1048576 / max( 0.001, $s ), 1 ) ];
	}
	echo json_encode( [ 'mode' => 'debit-classes', 'etiquette' => $argv[2] ?? '' ] + $meta + [ 'classes' => $out ], JSON_UNESCAPED_SLASHES ) . "\n";
} elseif ( 'passage' === $mode && 'W' === ( $argv[2] ?? '' ) ) {
	echo json_encode( [ 'mode' => 'W', 'etiquette' => $label ] + $meta + walk_site() ) . "\n";
} elseif ( 'passage' === $mode && in_array( $argv[2] ?? '', [ 'A', 'B' ], true ) ) {
	$rows  = charger_liste();
	$files = count( $rows );
	$bytes = array_sum( array_column( $rows, 3 ) );
	$res   = passage_bascule( $argv[2], $rows );
	$apres = etat( $rows );
	// Entrées de SwitchEstimate, mesurées comme le fait le connecteur à la préparation.
	$rename_us = SwitchEstimate::measure_rename_us( dossier_restauration() );
	$hash_rate = SwitchEstimate::measure_hash_bytes_per_ms();
	$walk_ms   = (int) ( $argv[4] ?? 0 );
	$line      = [
		'mode'            => $argv[2],
		'etiquette'       => $label,
		'fichiers'        => $files,
		'octets'          => $bytes,
		'phases'          => $res,
		'total_ms'        => round( $res['aside']['total_ms'] + $res['place']['total_ms'], 1 ),
		'etat_apres'      => $apres,
		'rename_us'       => round( $rename_us, 2 ),
		'hash_Mio_par_s'  => round( $hash_rate * 1000 / 1048576 ),
		'walk_ms_utilise' => $walk_ms,
		'estimation_ms'   => SwitchEstimate::estimate_ms( $files, 0, $rename_us, 'B' === $argv[2] ? $bytes : 0, $hash_rate, $walk_ms ),
		'estimation_avec_hachage_ms' => SwitchEstimate::estimate_ms( $files, 0, $rename_us, $bytes, $hash_rate, $walk_ms ),
		'budget_ms_max_exec_0'  => SwitchEstimate::budget_ms( 0 ),
		'budget_ms_max_exec_30' => SwitchEstimate::budget_ms( 30 ),
		'pic_memoire_Mio' => round( memory_get_peak_usage( true ) / 1048576, 1 ),
		'fsync'           => function_exists( 'fsync' ),
		'ancre_en_base'   => '' !== (string) getenv( 'MESURE_DB_HOST' ),
		'mountinfo'       => mountinfo(),
	] + $meta;
	remettre( $rows );
	$line['etat_apres_remise'] = etat( $rows );
	echo json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n";
} else {
	fwrite( STDERR, "Usage : preparer | etat | debit [étiquette] | passage A|B|W [étiquette] [walk_ms]\n" );
	exit( 1 );
}
