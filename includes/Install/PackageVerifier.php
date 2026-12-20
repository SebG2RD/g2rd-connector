<?php
/**
 * Vérification du paquet téléchargé, dans cet ordre : empreinte SHA-256 comparée en temps
 * constant AVANT toute ouverture de l'archive, puis contenu de l'archive (sans rien extraire) :
 * toutes les entrées dans un seul dossier racine au nom sûr, ni chemin absolu, ni `..`, ni octet
 * nul, nombre d'entrées et taille décompressée (déclarée par l'archive) bornés. Le dossier
 * `__MACOSX/` est ignoré pour le dossier racine, comme WordPress, sans échapper aux autres contrôles.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

final class PackageVerifier {

	public const MAX_ENTRIES = 20000;

	/** Taille décompressée maximale, d'après les tailles déclarées par l'archive (512 Mio). */
	public const MAX_UNCOMPRESSED_BYTES = 536870912;

	/**
	 * Dossier ajouté par le Finder de macOS, que WordPress n'extrait pas (_unzip_file_ziparchive :
	 * préfixe exact, casse comprise, sur le nom brut). Ses entrées passent tous les autres contrôles
	 * et comptent dans les limites ; elles sont seulement ignorées pour le dossier racine.
	 */
	private const MACOSX_PREFIX = '__MACOSX/';

	/**
	 * @param int $max_entries            Bornes (réduites par les tests).
	 * @param int $max_uncompressed_bytes
	 */
	public function __construct(
		private readonly int $max_entries = self::MAX_ENTRIES,
		private readonly int $max_uncompressed_bytes = self::MAX_UNCOMPRESSED_BYTES,
	) {}

	/**
	 * @param string      $zip_path        Fichier local téléchargé.
	 * @param string      $expected_sha256 64 caractères hexadécimaux (casse ignorée).
	 * @param string|null $slug            Dossier racine attendu (null : non imposé).
	 * @return string Dossier racine de l'archive (nom du dossier installé).
	 * @throws InstallRefused HASH_MISMATCH ou ARCHIVE_INVALID.
	 */
	public function verify( string $zip_path, string $expected_sha256, ?string $slug ): string {
		$actual = hash_file( 'sha256', $zip_path );
		if ( ! is_string( $actual ) || ! hash_equals( strtolower( $expected_sha256 ), $actual ) ) {
			throw new InstallRefused( InstallRefused::HASH_MISMATCH );
		}

		$root = $this->single_root( $zip_path );
		if ( null !== $slug && $slug !== $root ) {
			/* translators: 1: dossier attendu, 2: dossier trouvé dans l'archive. */
			throw new InstallRefused( InstallRefused::ARCHIVE_INVALID, esc_html( sprintf( __( 'dossier attendu « %1$s », trouvé « %2$s »', 'g2rd-connector' ), $slug, $root ) ) );
		}
		return $root;
	}

	/**
	 * @throws InstallRefused ARCHIVE_INVALID
	 */
	private function single_root( string $zip_path ): string {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::RDONLY ) ) {
			throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
		}
		try {
			$count = $zip->count();
			if ( $count < 1 || $count > $this->max_entries ) {
				throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
			}

			$root  = null;
			$total = 0;
			for ( $i = 0; $i < $count; $i++ ) {
				$stat = $zip->statIndex( $i );
				if ( false === $stat ) {
					throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
				}
				$total += (int) $stat['size'];
				if ( $total > $this->max_uncompressed_bytes ) {
					throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
				}

				$name       = (string) $stat['name'];
				$entry_root = self::entry_root( $name );
				// Contrôles ci-dessus faits sur toutes les entrées ; WordPress n'extrait pas ce dossier.
				if ( str_starts_with( $name, self::MACOSX_PREFIX ) ) {
					continue;
				}
				if ( ! InstallRequest::is_valid_folder( $entry_root ) || ( null !== $root && $entry_root !== $root ) ) {
					throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
				}
				$root = $entry_root;
			}
		} finally {
			$zip->close();
		}

		if ( null === $root ) {
			// Rien que des entrées __MACOSX/ : WordPress n'aurait rien à installer.
			throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
		}
		return $root;
	}

	/**
	 * Premier segment d'une entrée confinée, ou refus (le nom du dossier est contrôlé par
	 * l'appelant). Une entrée sans barre est un fichier posé à la racine de l'archive : refusé
	 * (WordPress attend un dossier par extension), `.DS_Store` compris : WordPress ne l'ignore pas
	 * et verrait deux entrées à la racine.
	 *
	 * @throws InstallRefused ARCHIVE_INVALID
	 */
	private static function entry_root( string $name ): string {
		$name = str_replace( '\\', '/', $name );
		if ( '' === $name || str_contains( $name, "\0" ) || str_starts_with( $name, '/' ) || 1 === preg_match( '#^[A-Za-z]:#', $name ) ) {
			throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
		}
		$segments = explode( '/', $name );
		if ( in_array( '..', $segments, true ) || count( $segments ) < 2 ) {
			throw new InstallRefused( InstallRefused::ARCHIVE_INVALID );
		}
		return $segments[0];
	}
}
