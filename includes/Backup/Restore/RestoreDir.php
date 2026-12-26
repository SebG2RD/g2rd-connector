<?php
/**
 * Dossier d'une restauration : `<dossier privé des sauvegardes>/restore/<restore_id>` (D-M4-6).
 * Mêmes gardes que WorkDir : jamais à travers un lien, ouverture par WorkDir::open_private(),
 * nettoyage limité aux noms du module. Hors des sauvegardes (le dossier privé en est exclu).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Run\WorkDir;

final class RestoreDir {

	private const ID = '/\A[0-9a-f]{32}\z/';

	/**
	 * Noms créés par le module ; tout autre nom est étranger et n'est jamais retiré. Le plan des
	 * tables vit dans l'état en base (D-M4-10), plus dans un `tables.json`.
	 */
	private const OWN = '/\A(index-[0-9a-f]{32}\.(bin|sig)|seg-[0-9a-f]{32}-[0-9]{1,4}\.g2bk|manifest-[0-9a-f]{32}\.jsonl|staged\.jsonl|probe-[0-9]{1,3}-[ab])\z/';

	/**
	 * Crée au besoin et rend le dossier de la restauration.
	 *
	 * @param string $restore_id Identifiant de la restauration (32 hex).
	 * @throws RestoreRefused INVALID_PAYLOAD, DIR_UNAVAILABLE.
	 */
	public static function for( string $restore_id ): string {
		if ( 1 !== preg_match( self::ID, $restore_id ) ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( ! WorkDir::ensure() ) {
			throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$base = WorkDir::private_dir();
		$dir  = $base . '/restore/' . $restore_id;
		// `rp/` n'est créé qu'en R3, au début de la bascule (Switcher) : jamais laissé vide après un abandon en R2.
		foreach ( [ $base . '/restore', $dir, $dir . '/f' ] as $path ) {
			if ( WorkDir::link_between( $base, $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			if ( ! is_dir( $path ) && ! @mkdir( $path, 0700 ) && ! is_dir( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- échec rendu par le refus qui suit.
				throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}

		return $dir;
	}

	/**
	 * Blob préparé n° $n : `f/000000123`, sans extension (D-M4-5).
	 *
	 * @param string $dir Dossier de la restauration.
	 * @param int    $n   Numéro du blob.
	 */
	public static function blob( string $dir, int $n ): string {
		return $dir . '/f/' . sprintf( '%09d', $n );
	}

	/**
	 * Octets libres du disque du dossier, ou null si la fonction est désactivée : jamais lu comme
	 * « assez de place » ni comme « plein » (DiskBudget ajoute `disk_unverified`).
	 *
	 * @param string $dir Dossier mesuré.
	 */
	public static function free_bytes( string $dir ): ?int {
		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- fonction désactivée chez certains hébergeurs : null.
		return false === $free ? null : (int) $free;
	}

	/**
	 * Retire les seuls fichiers du module, jamais `rp/` (point de retour) ni son contenu.
	 * Appelé seulement à aborted, failed d'avant applying, done et reverted (B2) : SiteRestoreJob en répond.
	 *
	 * @param string $restore_id Identifiant de la restauration (32 hex), sinon sans effet.
	 */
	public static function remove( string $restore_id ): void {
		if ( 1 !== preg_match( self::ID, $restore_id ) ) {
			return;
		}
		$base = WorkDir::private_dir();
		$dir  = $base . '/restore/' . $restore_id;
		if ( ! is_dir( $dir ) || WorkDir::link_between( $base, $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( is_string( $name ) && 1 === preg_match( self::OWN, $name ) ) {
				WorkDir::remove_private_file( $dir . '/' . $name );
			}
		}
		if ( is_dir( $dir . '/f' ) && ! WorkDir::link_between( $base, $dir . '/f' ) ) {
			foreach ( (array) scandir( $dir . '/f' ) as $name ) {
				if ( is_string( $name ) && 1 === preg_match( '/\A[0-9]{9}\z/', $name ) ) {
					WorkDir::remove_private_file( $dir . '/f/' . $name );
				}
			}
			@rmdir( $dir . '/f' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- reste si non vide (fichier étranger).
		}
		// `rp/` n'est jamais touché, même vide : le dossier de la restauration reste donc tant qu'il existe.
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- reste si non vide.
	}

	/**
	 * Désinstallation : retire, restauration par restauration, les seuls fichiers du module (`remove()`),
	 * puis `restore/` s'il est vide. Un dossier étranger, un fichier étranger et `rp/` restent.
	 */
	public static function remove_all(): void {
		if ( ! is_dir( WorkDir::path() ) ) {
			return; // aucun dossier de travail : rien à retirer (les sels ne sont pas lus).
		}
		$base = WorkDir::private_dir();
		$root = $base . '/restore';
		if ( ! is_dir( $root ) || WorkDir::link_between( $base, $root ) ) {
			return;
		}
		foreach ( (array) scandir( $root ) as $name ) {
			if ( is_string( $name ) && 1 === preg_match( self::ID, $name ) ) {
				self::remove( $name );
			}
		}
		@rmdir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- reste s'il n'est pas vide.
	}
}
