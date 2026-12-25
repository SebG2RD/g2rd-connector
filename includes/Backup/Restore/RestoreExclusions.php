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
	 * @param string $path Chemin du manifeste, relatif à ABSPATH.
	 * @return string RESTORE, EXCLUDED ou REFUSED.
	 */
	public function verdict( string $path ): string {
		if ( '' === $path || strlen( $path ) > PayloadFormat::MAX_PATH_BYTES || str_contains( $path, "\0" ) || str_contains( $path, '\\' ) || str_contains( $path, ':' ) || str_starts_with( $path, '/' ) ) {
			return self::REFUSED;
		}
		foreach ( explode( '/', $path ) as $part ) {
			if ( '' === $part || '.' === $part || '..' === $part ) {
				return self::REFUSED;
			}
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
