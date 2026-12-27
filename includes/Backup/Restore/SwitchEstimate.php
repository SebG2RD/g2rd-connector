<?php
/**
 * Durée estimée de la bascule (plan M4, B1, D-M4-7) : elle doit tenir dans une seule requête. Le coût
 * d'un renommage est mesuré sur ce disque à la préparation (200 renommages de fichiers vides dans le
 * dossier de la restauration), jamais supposé.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Run\WorkDir;

final class SwitchEstimate {

	/** Plafond fixe (provisoire, R-D8, mesuré au banc R2-11) : bien sous les ~60 s après lesquels le CDN rejoue une requête. */
	public const MAX_BUDGET_MS = 20000;

	/** Renommages de la mesure. */
	public const SAMPLE = 200;

	/**
	 * Coût fixe de la relecture d'un blob à froid (ouverture, lecture du premier bloc), en millisecondes par fichier.
	 * Origine : mesure à froid sur un arbre de SUBSTITUTION de 100 466 fichiers / 8,87 Gio (docs/essais/2027-01-restauration-r2/mesure-bascule-froid.md) :
	 * 0,37 ms sous 4 Kio, 0,53 ms jusqu'à 32 Kio, 1,13 ms jusqu'à 256 Kio, soit ≈ 0,7 ms en moyenne sur cet arbre. Arrondi à 1,1 ms pour rester
	 * du côté sûr (surestimer plutôt que sous-estimer : un vrai site est plus fragmenté que l'arbre de mesure, écrit d'un trait).
	 * À REFAIRE sur le site réel : la mesure réelle n'est pas faite.
	 */
	public const COLD_READ_MS_PER_FILE = 1.1;

	/**
	 * Débit de lecture à froid des gros fichiers, en octets par milliseconde (≈ 500 Mio/s mesurés pour les fichiers de 10 Mio et plus,
	 * même arbre de substitution, même réserve) : terme par octet, ajouté au hachage mesuré en mémoire.
	 */
	public const COLD_READ_BYTES_PER_MS = 524288.0;

	/**
	 * Deux renommages par fichier (mise de côté, mise en place) et par table, plus la relecture de
	 * l'empreinte de chaque blob dans la requête (I3) : hachage (débit mesuré en mémoire) + lecture à froid
	 * (terme par fichier + terme par octet), plus le parcours du site vivant (mesuré par final_checks() avec FileWalker).
	 * Le terme par fichier s'applique dès qu'il y a des fichiers (même vides : l'ouverture se paie) ; les termes par octet, seulement s'il y a des octets.
	 */
	public static function estimate_ms( int $files, int $tables, float $rename_us, int $hash_bytes, float $hash_bytes_per_ms, int $walk_ms ): int {
		$renames = self::renames_ms( $files, $tables, $rename_us );
		$hashing = ( $hash_bytes > 0 ? $hash_bytes / max( 1.0, $hash_bytes_per_ms ) + $hash_bytes / self::COLD_READ_BYTES_PER_MS : 0.0 )
			+ $files * self::COLD_READ_MS_PER_FILE;

		return (int) ceil( $renames + $hashing + $walk_ms );
	}

	/** Renommages seuls (deux par fichier et par table), en millisecondes : le terme de ReturnPoint, sans relecture. */
	public static function renames_ms( int $files, int $tables, float $rename_us ): float {
		return ( 2 * $files + 2 * $tables ) * $rename_us / 1000;
	}

	/** Débit de SHA-256 sur ce serveur, en octets par milliseconde (8 Mio hachés en mémoire). */
	public static function measure_hash_bytes_per_ms(): float {
		$data  = str_repeat( "\x5a", 8388608 );
		$start = hrtime( true );
		$digest = hash( 'sha256', $data );
		$ms     = ( hrtime( true ) - $start ) / 1000000;
		unset( $digest ); // seul le temps compte.

		return 8388608 / max( 1.0, $ms );
	}

	/** Moitié de max_execution_time s'il est borné, sans dépasser MAX_BUDGET_MS. */
	public static function budget_ms( int $max_execution_time ): int {
		return $max_execution_time > 0 ? min( self::MAX_BUDGET_MS, intdiv( $max_execution_time * 1000, 2 ) ) : self::MAX_BUDGET_MS;
	}

	/**
	 * Coût moyen d'un renommage dans $dir, en microsecondes ; les fichiers de mesure sont retirés.
	 * Compte aussi la création et le retrait : il surestime, ce qui va dans le sens sûr.
	 *
	 * @throws RestoreRefused DISK_LOW si un fichier de mesure ne peut être créé.
	 */
	public static function measure_rename_us( string $dir ): float {
		$start = hrtime( true );
		for ( $i = 0; $i < self::SAMPLE; $i++ ) {
			$a = $dir . '/probe-' . $i . '-a';
			$b = $dir . '/probe-' . $i . '-b';
			$h = WorkDir::open_private( $a, 'xb' );
			if ( null === $h ) {
				throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			if ( ! rename( $a, $b ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- fichier vide de mesure, dans le dossier privé.
				WorkDir::remove_private_file( $a );
				throw new RestoreRefused( RestoreRefused::DISK_LOW ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			WorkDir::remove_private_file( $b );
		}

		return ( hrtime( true ) - $start ) / 1000 / self::SAMPLE;
	}
}
