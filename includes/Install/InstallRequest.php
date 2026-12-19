<?php
/**
 * Demande d'installation par URL, validée : charge utile de `install_plugin_url` /
 * `install_theme_url` (RemoteCommandClient::installPayload() côté plateforme). Les règles de la
 * source (schéma, hôte, adresses) sont celles de SourcePolicy ; ici, la forme seulement.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

final class InstallRequest {

	public const TYPE_PLUGIN = 'plugin';
	public const TYPE_THEME  = 'theme';

	/** Plafond du connecteur (64 Mio), quelle que soit la limite envoyée par la plateforme. */
	public const MAX_BYTES_CAP = 67108864;

	private const MAX_URL_LENGTH = 2048;

	/**
	 * Nom d'un dossier d'extension ou de thème. Plus large que la règle de la plateforme
	 * (`[a-z0-9-]`) : des dossiers premium réels ont majuscules, `_` ou `.` (Divi, js_composer).
	 * Jamais de barre ni de point initial ; `..` refusé à part.
	 */
	public const FOLDER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/D';

	/**
	 * @param list<string>|null $trusted_hosts Liste envoyée par la plateforme (null : aucune).
	 */
	private function __construct(
		public readonly string $type,
		public readonly string $url,
		public readonly string $sha256,
		public readonly int $max_bytes,
		public readonly ?string $slug,
		public readonly bool $activate,
		public readonly ?array $trusted_hosts,
	) {}

	/**
	 * @param string               $type    TYPE_PLUGIN ou TYPE_THEME (vient du nom de la commande).
	 * @param array<string, mixed> $payload Charge utile reçue (données externes non fiables).
	 * @throws InstallRefused Charge mal formée (INVALID_REQUEST).
	 * @throws \InvalidArgumentException Type inconnu : erreur de programmation.
	 */
	public static function from_payload( string $type, array $payload ): self {
		if ( self::TYPE_PLUGIN !== $type && self::TYPE_THEME !== $type ) {
			throw new \InvalidArgumentException( 'Type d’installation inconnu : ' . esc_html( $type ) );
		}

		$url = $payload['url'] ?? null;
		if ( ! is_string( $url ) || strlen( $url ) > self::MAX_URL_LENGTH || ! is_string( wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			throw new InstallRefused( InstallRefused::INVALID_REQUEST );
		}

		$sha256 = is_string( $payload['sha256'] ?? null ) ? strtolower( trim( $payload['sha256'] ) ) : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/D', $sha256 ) ) {
			throw new InstallRefused( InstallRefused::INVALID_REQUEST );
		}

		$max_bytes = $payload['max_bytes'] ?? self::MAX_BYTES_CAP;
		if ( ! is_int( $max_bytes ) || $max_bytes < 1 ) {
			throw new InstallRefused( InstallRefused::INVALID_REQUEST );
		}

		$slug = $payload['slug'] ?? null;
		if ( '' === $slug ) {
			$slug = null;
		}
		if ( null !== $slug && ( ! is_string( $slug ) || ! self::is_valid_folder( $slug ) ) ) {
			throw new InstallRefused( InstallRefused::INVALID_REQUEST );
		}

		$activate = $payload['activate'] ?? false;

		return new self(
			$type,
			$url,
			$sha256,
			min( $max_bytes, self::MAX_BYTES_CAP ),
			$slug,
			true === $activate,
			self::trusted_hosts( $payload ),
		);
	}

	/** Nom de dossier d'extension ou de thème sûr (cf. FOLDER_PATTERN). */
	public static function is_valid_folder( string $name ): bool {
		return 1 === preg_match( self::FOLDER_PATTERN, $name ) && ! str_contains( $name, '..' );
	}

	/**
	 * @param array<string, mixed> $payload
	 * @return list<string>|null
	 * @throws InstallRefused Clé présente mais pas une liste.
	 */
	private static function trusted_hosts( array $payload ): ?array {
		if ( ! array_key_exists( 'trusted_hosts', $payload ) ) {
			return null;
		}
		if ( ! is_array( $payload['trusted_hosts'] ) ) {
			throw new InstallRefused( InstallRefused::INVALID_REQUEST );
		}
		$hosts = [];
		foreach ( $payload['trusted_hosts'] as $host ) {
			if ( is_string( $host ) && '' !== trim( $host ) ) {
				$hosts[] = SourcePolicy::normalize_host( $host );
			}
		}
		return $hosts;
	}
}
