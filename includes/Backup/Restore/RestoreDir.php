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
	 * Noms créés par le module (dont les reports scellés de la passe db, dbcarry-<sauvegarde>-<compteur>.bin, R2-7 bis) ; tout autre nom est étranger et n'est jamais retiré. Le plan des
	 * tables vit dans l'état en base (D-M4-10), plus dans un `tables.json`.
	 */
	private const OWN = '/\A(index-[0-9a-f]{32}\.(bin|sig)|seg-[0-9a-f]{32}-[0-9]{1,4}\.g2bk|manifest-[0-9a-f]{32}\.jsonl|dbcarry-[0-9a-f]{32}-[0-9]{1,5}\.bin(\.[0-9a-f]{16}\.tmp)?|staged\.jsonl|probe-[0-9]{1,3}-[ab])\z/';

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
		self::remove_at( WorkDir::private_dir() . '/restore/' . $restore_id );
	}

	/**
	 * Comme remove(), pour un dossier déjà connu de l'état : il peut dépendre d'anciens sels (le dossier
	 * privé a changé de nom depuis). Refusé si sa forme n'est pas `<dossier de travail>/<32 hex>/restore/<32 hex>`
	 * ou si un lien est sur le chemin : rien n'est alors retiré.
	 *
	 * @param string $dir Dossier de la restauration, tel qu'écrit dans l'état.
	 */
	public static function remove_at( string $dir ): void {
		$dir  = str_replace( '\\', '/', $dir );
		$work = WorkDir::path();
		if ( 1 !== preg_match( '#\A' . preg_quote( $work, '#' ) . '/[0-9a-f]{32}/restore/[0-9a-f]{32}\z#', $dir ) || ! is_dir( $dir ) || WorkDir::link_between( $work, $dir ) ) {
			return;
		}
		$base = dirname( $dir, 2 );
		foreach ( (array) scandir( $dir ) as $name ) {
			if ( is_string( $name ) && 1 === preg_match( self::OWN, $name ) ) {
				WorkDir::remove_private_file( $dir . '/' . $name, $base );
			}
		}
		if ( is_dir( $dir . '/f' ) && ! WorkDir::link_between( $base, $dir . '/f' ) ) {
			foreach ( (array) scandir( $dir . '/f' ) as $name ) {
				if ( is_string( $name ) && 1 === preg_match( '/\A[0-9]{9}\z/', $name ) ) {
					WorkDir::remove_private_file( $dir . '/f/' . $name, $base );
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
		if ( ! is_dir( WorkDir::path() ) || WorkDir::link_between( dirname( WorkDir::path() ), WorkDir::path() ) ) {
			return; // aucun dossier de travail, ou un lien à sa place : rien n'est retiré (comme WorkDir::remove_all).
		}
		self::remove_under( WorkDir::private_dir() );
	}

	/**
	 * Toutes les restaurations d'un dossier privé (l'actuel ou celui d'anciens sels), puis `restore/` s'il est vide.
	 *
	 * @param string $private_dir Dossier privé (`<dossier de travail>/<32 hex>`).
	 */
	public static function remove_under( string $private_dir ): void {
		$root = $private_dir . '/restore';
		if ( ! is_dir( $root ) || WorkDir::link_between( WorkDir::path(), $root ) ) {
			return;
		}
		foreach ( (array) scandir( $root ) as $name ) {
			if ( is_string( $name ) && 1 === preg_match( self::ID, $name ) ) {
				self::remove_at( $root . '/' . $name );
			}
		}
		@rmdir( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- reste s'il n'est pas vide.
	}
}
