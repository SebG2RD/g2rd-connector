<?php
/**
 * Place libre du disque du dossier de restauration (plan M4, I1). Une mesure absente (fonction
 * désactivée) n'est ni « assez » ni « plein » : l'appelant ajoute `disk_unverified`.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

final class DiskBudget {

	/** Marge gardée libre au-delà du besoin calculé (50 Mio). */
	public const MARGIN = 52428800;

	/** Écart entre deux contrôles pendant l'écriture des blobs (64 Mio). */
	public const RECHECK_BYTES = 67108864;

	/** @param \Closure( string ): ?int $free Rend les octets libres, ou null ; RestoreDir::free_bytes en production. */
	public function __construct( private readonly string $dir, private readonly \Closure $free ) {
	}

	/**
	 * @param int $bytes Octets qu'il reste à écrire.
	 * @return bool vrai si la place a été mesurée et suffit ; faux si la mesure manque.
	 * @throws RestoreRefused DISK_LOW.
	 */
	public function require( int $bytes ): bool {
		$free = ( $this->free )( $this->dir );
		if ( null === $free ) {
			return false;
		}
		if ( $free < $bytes + self::MARGIN ) {
			throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return true;
	}
}
