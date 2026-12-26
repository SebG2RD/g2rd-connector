<?php
/**
 * Verdict d'un chemin du manifeste à la restauration (R-D10, backup-payload.md § 2 et § 7) :
 * `restore`, `excluded` (compté, jamais écrit : connecteur, wp-config.php, .maintenance, dossiers de
 * travail, exclusions de la sauvegarde) ou `refused` (forme interdite : la restauration entière
 * est refusée).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Payload\PayloadFormat;
use G2RD\Connector\Backup\Run\BackupJob;

final class RestoreExclusions {

	public const RESTORE = 'restore';

	public const EXCLUDED = 'excluded';

	public const REFUSED = 'refused';

	/** Chemin de la garde de bascule (D-M4-8) : la même constante sert à SwitchGuard (R3-4). */
	public const GUARD_FILE = 'wp-content/mu-plugins/000-g2rd-restore-guard.php';

	private const FILES = [ 'wp-config.php', '.maintenance', self::GUARD_FILE ];

	/** Éléments protégés dont Windows peut fabriquer un nom court (nom sans extension, minuscules). */
	private const PROTECTED_STEMS = [ 'wp-config', '.maintenance', '000-g2rd-restore-guard', 'g2rd-connector', 'g2rd-snapshots', 'g2rd-backups' ];

	/** @var list<string> */
	private array $dirs;

	/**
	 * @param string      $connector_dir Dossier du connecteur, relatif à ABSPATH.
	 * @param string|null $work_dir      Dossier de travail des sauvegardes, relatif à ABSPATH (null s'il est hors d'ABSPATH).
	 */
	public function __construct( string $connector_dir, ?string $work_dir ) {
		$dirs = array_merge( [ $connector_dir, 'wp-content/g2rd-snapshots' ], BackupJob::DEFAULT_EXCLUDES );
		if ( null !== $work_dir ) {
			$dirs[] = $work_dir;
		}
		// Comparés sans casse : un hébergement insensible à la casse écrirait sinon dans le dossier du connecteur.
		$this->dirs = array_values( array_unique( array_map( static fn ( string $d ): string => strtolower( trim( $d, '/' ) ), $dirs ) ) );
	}

	/**
	 * Forme d'un chemin relatif sûr, sur tous les systèmes : ni `\\` ni `:` (Windows), pas de composant vide,
	 * `.` ou `..`, ni de composant terminé par un point ou une espace (Windows les retire : `wp-config.php.`
	 * désignerait `wp-config.php`), ni de nom court 8.3 d'un élément protégé (`WP-CON~1.PHP`). Partagé avec le point de retour.
	 * shortcut: seuls les noms courts des éléments protégés (PROTECTED_STEMS) sont refusés, `photo~1.jpg` reste permis ; un
	 * dossier de travail renommé par filtre n'est pas couvert. À durcir si Windows devient une cible d'hébergement.
	 *
	 * @param string $path Chemin relatif à ABSPATH.
	 */
	public static function safe_path( string $path ): bool {
		if ( '' === $path || strlen( $path ) > PayloadFormat::MAX_PATH_BYTES || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || str_starts_with( $path, '/' ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part || str_ends_with( $part, '.' ) || str_ends_with( $part, ' ' ) || self::is_short_name_of_protected( $part ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * `WP-CON~1.PHP` : base de 1 à 6 caractères suivie de `~chiffres`, base qui est le début (points et espaces ôtés) d'un élément protégé.
	 */
	private static function is_short_name_of_protected( string $part ): bool {
		if ( 1 !== preg_match( '/^([^.~]{1,6})~[0-9]+(?:\.[^.]{0,3})?$/', $part, $m ) ) {
			return false;
		}
		$base = strtolower( $m[1] );
		foreach ( self::PROTECTED_STEMS as $stem ) {
			if ( str_starts_with( str_replace( [ ' ', '.' ], '', $stem ), $base ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $path Chemin du manifeste, relatif à ABSPATH.
	 * @return string RESTORE, EXCLUDED ou REFUSED.
	 */
	public function verdict( string $path ): string {
		if ( ! self::safe_path( $path ) ) {
			return self::REFUSED;
		}
		$lower = strtolower( $path );
		if ( in_array( $lower, self::FILES, true ) ) {
			return self::EXCLUDED;
		}
		foreach ( $this->dirs as $dir ) {
			if ( $lower === $dir || str_starts_with( $lower, $dir . '/' ) ) {
				return self::EXCLUDED;
			}
		}

		return self::RESTORE;
	}
}
