<?php
/**
 * Point de retour d'une restauration (plan M4, R2-8, conception § 7.3) : tables renommées de côté
 * par une seule instruction RENAME TABLE (atomique), fichiers DÉPLACÉS un par un sous un numéro, avec
 * un journal inscrit par lots et ancré en base avant chaque lot de déplacements. Rien n'est jamais
 * supprimé ici ; la purge éventuelle (R-D6, question n° 4) n'est pas dans ce module.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Payload\PayloadFormat;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Support\PathRules;

final class ReturnPoint {

	public const MAX_IDENT = 64;

	/** Étiquette des tables d'une restauration : les 12 premiers hex de restore_id (2e relecture, I4). */
	public const TAG_HEX = 12;

	/** Opérations au plus par lot : un seul fsync du journal par lot. */
	public const BATCH = 256;

	public const ASIDE = 'aside';

	public const PLACE = 'place';

	/** Point de départ de l'empreinte chaînée. */
	public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

	private const JOURNAL = 'journal.jsonl';

	/** Forme d'une étiquette et d'un blob préparé : rien d'autre n'entre dans un nom de table ou un chemin. */
	private const TAG = '/\A[0-9a-f]{12}\z/';

	private const SOURCE = '/\Af\/[0-9]{9}\z/';

	private readonly string $rp_dir;

	/** @var \Closure( resource ): bool Synchronise un fichier sur le disque ; fsync() en production, simulé dans les essais (Windows ne le permet pas toujours). */
	private readonly \Closure $sync;

	/**
	 * @param string                       $root        ABSPATH sans barre finale.
	 * @param string                       $restore_dir Dossier de la restauration : blobs `f/…`, et `rp/` (créé par Switcher, R3-4).
	 * @param \Closure( string ): (array<string, int>|false) $stat    stat() ; simulé dans les essais.
	 * @param \Closure( resource ): bool|null  $sync    Synchronisation du journal ; fsync() si absent.
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE si rp/ est un lien ou n'est pas sur le disque du site (I3).
	 */
	public function __construct( private readonly string $root, private readonly string $restore_dir, \Closure $stat, ?\Closure $sync = null ) {
		$this->rp_dir = $restore_dir . '/rp';
		$this->sync   = $sync ?? static fn ( $handle ): bool => function_exists( 'fsync' ) && @fsync( $handle ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- l'échec est rendu par le refus.
		$site         = $stat( $root );
		$aside        = $stat( $this->rp_dir );
		if ( ! is_array( $site ) || ! is_array( $aside ) || $site['dev'] !== $aside['dev'] || PathRules::crosses_link( $restore_dir, 'rp' ) ) {
			self::impossible();
		}
	}

	/**
	 * @param list<string>             $live        Tables vivantes (SHOW TABLES), lues au moment de la bascule.
	 * @param list<string>             $from_backup Tables de la sauvegarde (toutes au préfixe du site).
	 * @param \Closure( string ): bool $has_siteurl Même lecture que PrefixGuard (I2).
	 * @return array{staging: array<string, string>, aside: array<string, string>, switch_sql: string, revert_sql: string}
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE, PREFIX_AMBIGUOUS.
	 */
	public static function table_plan( array $live, array $from_backup, string $prefix, string $tag, \Closure $has_siteurl ): array {
		if ( 1 !== preg_match( self::TAG, $tag ) ) {
			self::impossible();
		}
		if ( PrefixGuard::ambiguous( $live, $prefix, $has_siteurl ) ) {
			throw new RestoreRefused( RestoreRefused::PREFIX_AMBIGUOUS ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$name = static function ( string $kind, string $table ) use ( $prefix, $tag ): string {
			if ( ! str_starts_with( $table, $prefix ) ) {
				self::impossible(); // une table hors du préfixe n'est jamais renommée
			}
			$new = 'g2r' . $kind . $tag . '_' . substr( $table, strlen( $prefix ) );
			if ( strlen( $new ) > self::MAX_IDENT ) {
				self::impossible();
			}

			return $new;
		};
		$staging = [];
		$aside   = [];
		$switch  = [];
		$revert  = [];
		foreach ( $from_backup as $table ) {
			$staging[ $table ] = $name( 's', $table );
		}
		foreach ( $from_backup as $table ) {
			if ( in_array( $table, $live, true ) ) {
				$aside[ $table ] = $name( 'p', $table );
				$switch[]        = [ $table, $aside[ $table ] ];
				$revert[]        = [ $table, $staging[ $table ] ];
				$revert[]        = [ $aside[ $table ], $table ];
			} else {
				$revert[] = [ $table, $staging[ $table ] ];
			}
			$switch[] = [ $staging[ $table ], $table ];
		}
		foreach ( $live as $table ) {
			if ( str_starts_with( $table, $prefix ) && ! in_array( $table, $from_backup, true ) ) {
				$aside[ $table ] = $name( 'p', $table );
				$switch[]        = [ $table, $aside[ $table ] ];
				$revert[]        = [ $aside[ $table ], $table ];
			}
		}

		return [
			'staging'    => $staging,
			'aside'      => $aside,
			'switch_sql' => self::rename( $switch ),
			'revert_sql' => self::rename( $revert ),
		];
	}

	/**
	 * Une table à l'étiquette de cette restauration qui ne lui appartient pas (2e relecture, I4) : celle
	 * d'une restauration gardée dans return_points, ou posée par un tiers. Le DROP TABLE IF EXISTS de
	 * l'import ne doit jamais l'atteindre.
	 *
	 * @param list<string> $live Tables vivantes (SHOW TABLES).
	 * @param list<string> $own  Tables que l'état de CETTE restauration dit avoir créées (apply.created) ; [] avant l'import.
	 */
	public static function foreign_tagged( array $live, string $tag, array $own ): bool {
		foreach ( $live as $table ) {
			$tagged = str_starts_with( $table, 'g2rs' . $tag . '_' ) || str_starts_with( $table, 'g2rp' . $tag . '_' );
			if ( $tagged && ! in_array( $table, $own, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Inscrit un lot au journal et le synchronise sur le disque. L'appelant écrit l'ancre rendue dans
	 * l'état AVANT apply_batch() : une ligne non ancrée n'a donc jamais été suivie d'un déplacement.
	 *
	 * @param list<array{op: string, path: string, src?: string}>                  $ops
	 * @param array{count: int, bytes: int, hash: string, places?: bool}           $anchor Ancre actuelle, lue de l'état.
	 * @return array{entries: list<array{n: int, op: string, path: string, src?: string}>, anchor: array{count: int, bytes: int, places: bool, hash: string}}
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE.
	 */
	public function journal_batch( array $ops, array $anchor ): array {
		$places = (bool) ( $anchor['places'] ?? false );
		if ( count( $ops ) > self::BATCH ) {
			self::impossible();
		}
		$n       = $anchor['count'];
		$hash    = $anchor['hash'];
		$lines   = '';
		$entries = [];
		foreach ( $ops as $op ) {
			$is_place = self::PLACE === $op['op'];
			if ( ! $is_place && self::ASIDE !== $op['op'] ) {
				self::impossible();
			}
			// Un lot ne mêle pas les deux : une panne au milieu laisserait un retour arrière qui ne sait plus
			// si la mise en place a eu lieu (revue de sécurité, constat 1).
			if ( $op['op'] !== $ops[0]['op'] ) {
				self::impossible();
			}
			// Deux phases : jamais un aside après un place (voir « Deux phases »).
			if ( ( ! $is_place && $places ) || ( $is_place && ( ! isset( $op['src'] ) || 1 !== preg_match( self::SOURCE, $op['src'] ) ) ) ) {
				self::impossible();
			}
			// Un chemin du journal est relatif, sans `..` : il ne sort jamais de la racine du site.
			if ( ! PayloadFormat::valid_path( $op['path'] ) ) {
				self::impossible();
			}
			$places    = $places || $is_place;
			$entry     = [
				'n'    => ++$n,
				'op'   => $op['op'],
				'path' => $op['path'],
			];
			$entry     = $is_place ? $entry + [ 'src' => (string) $op['src'] ] : $entry;
			$line      = self::encode( $entry );
			$hash      = hash( 'sha256', $hash . "\n" . $line );
			$lines    .= $line . "\n";
			$entries[] = $entry;
		}
		$bytes = $anchor['bytes'] + $this->write_journal( $anchor['bytes'], $lines );

		return [
			'entries' => $entries,
			'anchor'  => [
				'count'  => $n,
				'bytes'  => $bytes,
				'places' => $places,
				'hash'   => $hash,
			],
		];
	}

	/**
	 * Exécute un lot ancré ; rejouable après une panne (ne refait que ce qui manque).
	 *
	 * @param list<array{n: int, op: string, path: string, src?: string}> $entries
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE.
	 */
	public function apply_batch( array $entries ): void {
		foreach ( $entries as $entry ) {
			$live = $this->live_file( $entry['path'] );
			if ( self::ASIDE === $entry['op'] ) {
				$this->move( $live, $this->rp_dir . '/' . $entry['n'] );
				continue;
			}
			$src = $this->restore_dir . '/' . ( $entry['src'] ?? '' );
			if ( 1 !== preg_match( self::SOURCE, $entry['src'] ?? '' ) || is_link( $src ) || ( file_exists( $src ) && ! is_file( $src ) ) ) {
				self::impossible();
			}
			$this->ensure_parent( $entry['path'] );
			$this->move( $src, $live );
		}
	}

	/**
	 * Retour arrière des fichiers, du dernier au premier, sur les seules lignes ancrées.
	 *
	 * @param array{count: int, bytes: int, hash: string} $anchor
	 * @throws RestoreRefused REVERT_FAILED (journal différent de l'ancre, ou état incohérent : rien n'est deviné).
	 */
	public function revert_files( array $anchor ): void {
		foreach ( array_reverse( $this->anchored_entries( $anchor ) ) as $entry ) {
			$slot = $this->rp_dir . '/' . $entry['n'];
			$live = $this->live_file( $entry['path'], RestoreRefused::REVERT_FAILED );
			if ( file_exists( $slot ) ) {
				if ( self::ASIDE === $entry['op'] ) {
					if ( file_exists( $live ) || is_link( $live ) ) {
						self::revert_failed(); // jamais écraser : le fichier restauré aurait dû partir avant
					}
					$this->ensure_parent( $entry['path'], RestoreRefused::REVERT_FAILED );
					$this->rename_or( $slot, $live, RestoreRefused::REVERT_FAILED );
				}
				continue; // place déjà défait
			}
			// Mis de côté seulement si la mise en place a eu lieu, c'est-à-dire si le blob source a disparu : une mise
			// en place refusée ou jamais exécutée laisse le fichier vivant, qui est celui d'origine.
			if ( self::PLACE === $entry['op'] && ! file_exists( $this->restore_dir . '/' . ( $entry['src'] ?? '' ) ) && is_file( $live ) && ! is_link( $live ) ) {
				// Le fichier restauré part de côté sous le numéro de son place : jamais effacé.
				$this->rename_or( $live, $slot, RestoreRefused::REVERT_FAILED );
			}
			// aside sans place de côté : jamais déplacé (panne entre journal et déplacement), ou déjà rendu.
		}
	}

	/** Déplacement idempotent : fait s'il manque, sauté s'il est déjà fait, refusé si l'état est incohérent. */
	private function move( string $from, string $to ): void {
		$from_here = file_exists( $from ) || is_link( $from );
		$to_here   = file_exists( $to ) || is_link( $to );
		if ( ! $from_here && $to_here ) {
			return;
		}
		if ( ! $from_here || $to_here || is_link( $from ) || ! is_file( $from ) ) {
			self::impossible(); // un dossier, un lien, ou les deux côtés présents ou absents
		}
		$this->rename_or( $from, $to, RestoreRefused::RETURN_POINT_IMPOSSIBLE );
	}

	/** Chemin vivant d'un fichier, refusé si un de ses parents est un lien (I3 : crosses_link ne regarde que le dernier composant). */
	private function live_file( string $relative, string $code = RestoreRefused::RETURN_POINT_IMPOSSIBLE ): string {
		$parent = dirname( $relative );
		if ( ! PayloadFormat::valid_path( $relative ) || ( '.' !== $parent && PathRules::crosses_link( $this->root, $parent ) ) || PathRules::crosses_link( $this->root, $relative ) ) {
			throw new RestoreRefused( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return $this->root . '/' . $relative;
	}

	/** Crée les dossiers parents absents un par un (0755), chacun contrôlé : jamais un lien. Ils restent après un retour arrière. */
	private function ensure_parent( string $relative, string $code = RestoreRefused::RETURN_POINT_IMPOSSIBLE ): void {
		$dir = $this->root;
		foreach ( array_slice( explode( '/', $relative ), 0, -1 ) as $part ) {
			$dir .= '/' . $part;
			if ( is_link( $dir ) || ( file_exists( $dir ) && ! is_dir( $dir ) ) ) {
				throw new RestoreRefused( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755 ) && ! is_dir( $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- échec rendu par le refus.
				throw new RestoreRefused( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
	}

	private function rename_or( string $from, string $to, string $code ): void {
		if ( ! @rename( $from, $to ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- échec rendu par le refus.
			throw new RestoreRefused( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Lignes ancrées : les `bytes` premiers octets du journal, `count` lignes, empreinte chaînée égale.
	 *
	 * @param array{count: int, bytes: int, hash: string} $anchor
	 * @return list<array{n: int, op: string, path: string, src?: string}>
	 */
	private function anchored_entries( array $anchor ): array {
		if ( 0 === $anchor['count'] ) {
			return [];
		}
		$handle = WorkDir::open_private( $this->rp_dir . '/' . self::JOURNAL, 'rb' );
		if ( null === $handle ) {
			self::revert_failed();
		}
		$raw = $anchor['bytes'] > 0 ? fread( $handle, $anchor['bytes'] ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- les seuls octets ancrés : la suite n'a jamais été suivie d'un déplacement.
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( ! is_string( $raw ) || strlen( $raw ) !== $anchor['bytes'] || ! str_ends_with( $raw, "\n" ) ) {
			self::revert_failed();
		}
		$entries = [];
		$hash    = self::GENESIS;
		foreach ( explode( "\n", substr( $raw, 0, -1 ) ) as $i => $line ) {
			$hash  = hash( 'sha256', $hash . "\n" . $line );
			$entry = self::decode( $line );
			if ( null === $entry || $entry['n'] !== $i + 1 ) {
				self::revert_failed();
			}
			$entries[] = $entry;
		}
		if ( count( $entries ) !== $anchor['count'] || ! hash_equals( $anchor['hash'], $hash ) ) {
			self::revert_failed();
		}

		return $entries;
	}

	/** Tronque le journal à $bytes (lignes non ancrées d'un lot jamais exécuté), ajoute $lines, fsync ; rend les octets écrits. */
	private function write_journal( int $bytes, string $lines ): int {
		$path   = $this->rp_dir . '/' . self::JOURNAL;
		$exists = file_exists( $path );
		if ( ! $exists && $bytes > 0 ) {
			self::impossible(); // ancre sans journal : rien n'est deviné
		}
		$handle = WorkDir::open_private( $path, $exists ? 'r+b' : 'xb' );
		if ( null === $handle ) {
			self::impossible();
		}
		try {
			$stat = fstat( $handle );
			// Le journal ne peut qu'être plus long que l'ancre (lot jamais exécuté) ; plus court, il a été touché.
			if ( false === $stat || $stat['size'] < $bytes || ! ftruncate( $handle, $bytes ) || 0 !== fseek( $handle, $bytes ) || fwrite( $handle, $lines ) !== strlen( $lines ) || ! fflush( $handle ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				self::impossible();
			}
			if ( ! ( $this->sync )( $handle ) ) {
				self::impossible();
			}
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		}

		return strlen( $lines );
	}

	/**
	 * Le chemin est en base64 : un nom de fichier peut ne pas être de l'UTF-8 valide.
	 *
	 * @param array{n: int, op: string, path: string, src?: string} $entry
	 */
	private static function encode( array $entry ): string {
		$line = [
			'n'        => $entry['n'],
			'op'       => $entry['op'],
			'path_b64' => base64_encode( $entry['path'] ),
		];
		if ( isset( $entry['src'] ) ) {
			$line['src'] = $entry['src'];
		}

		return (string) wp_json_encode( $line, JSON_UNESCAPED_SLASHES );
	}

	/** @return array{n: int, op: string, path: string, src?: string}|null */
	private static function decode( string $line ): ?array {
		$data = json_decode( $line, true );
		$path = is_array( $data ) && is_string( $data['path_b64'] ?? null ) ? base64_decode( $data['path_b64'], true ) : false;
		if ( ! is_array( $data ) || false === $path || ! PayloadFormat::valid_path( $path ) || ! is_int( $data['n'] ?? null ) || ! in_array( $data['op'] ?? null, [ self::ASIDE, self::PLACE ], true ) ) {
			return null;
		}
		$entry = [
			'n'    => $data['n'],
			'op'   => (string) $data['op'],
			'path' => $path,
		];
		if ( self::PLACE !== $data['op'] ) {
			return $entry;
		}

		return is_string( $data['src'] ?? null ) && 1 === preg_match( self::SOURCE, $data['src'] ) ? $entry + [ 'src' => $data['src'] ] : null;
	}

	/** @param list<array{0: string, 1: string}> $pairs */
	private static function rename( array $pairs ): string {
		$q = static fn ( string $t ): string => '`' . str_replace( '`', '``', $t ) . '`';

		return 'RENAME TABLE ' . implode( ', ', array_map( static fn ( array $p ): string => $q( $p[0] ) . ' TO ' . $q( $p[1] ), $pairs ) );
	}

	private static function impossible(): never {
		throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}

	private static function revert_failed(): never {
		throw new RestoreRefused( RestoreRefused::REVERT_FAILED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}
}
