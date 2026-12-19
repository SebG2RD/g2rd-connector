<?php
/**
 * Règles de la source d'une installation par URL, appliquées à l'adresse initiale ET à chaque
 * redirection (cf. BoundedDownloader) : https seulement, port 443, pas d'identifiants, pas
 * d'adresse IP écrite en clair ni d'hôte local, hôte dans la liste de confiance du connecteur
 * (comparaison exacte), et toutes les adresses de l'hôte (A et AAAA) publiques.
 *
 * La plateforme valide l'adresse initiale contre sa propre liste mais ne la transmet pas : la
 * liste du connecteur fait foi. Une liste reçue (`trusted_hosts`) ne peut que la restreindre.
 *
 * Limite connue : la résolution faite ici n'est pas celle de cURL (réassociation DNS possible
 * entre les deux). La liste d'hôtes et `reject_unsafe_urls` de WordPress la réduisent.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

final class SourcePolicy {

	/**
	 * Hôtes autorisés par défaut. Les trois premiers sont ceux de la plateforme
	 * (TRUSTED_INSTALL_HOSTS) ; les deux derniers sont les cibles des redirections de GitHub
	 * (fichiers joints aux releases, archives de dépôt), vérifiées le 19/12/2026.
	 */
	public const DEFAULT_HOSTS = [
		'github.com',
		'raw.githubusercontent.com',
		'objects.githubusercontent.com',
		'release-assets.githubusercontent.com',
		'codeload.github.com',
	];

	/** Filtre qui permet à un site d'ajuster la liste (même modèle que la restauration). */
	public const HOSTS_FILTER = 'g2rd_connector_install_source_hosts';

	/**
	 * Plages IPv4 que FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE laissent passer en
	 * PHP 8.1 : espace partagé (100.64/10), réservé IETF, bancs d'essai, multidiffusion.
	 */
	private const EXTRA_BLOCKED_V4 = [
		[ '100.64.0.0', 10 ],
		[ '192.0.0.0', 24 ],
		[ '198.18.0.0', 15 ],
		[ '224.0.0.0', 4 ],
	];

	/** @var list<string> */
	private array $hosts;

	/** @var \Closure(string): list<string> */
	private \Closure $resolver;

	/**
	 * @param list<string>                         $hosts    Hôtes autorisés.
	 * @param (\Closure(string): list<string>)|null $resolver Adresses d'un hôte (tests) ; DNS A et AAAA sinon.
	 */
	public function __construct( array $hosts, ?\Closure $resolver = null ) {
		$this->hosts    = array_values( array_unique( array_map( [ self::class, 'normalize_host' ], $hosts ) ) );
		$this->resolver = $resolver ?? static fn ( string $host ): array => self::resolve( $host );
	}

	/**
	 * Politique d'une demande : liste du connecteur (filtrable par le site), restreinte par celle
	 * de la plateforme si elle en envoie une.
	 *
	 * @param (\Closure(string): list<string>)|null $resolver
	 */
	public static function for_request( InstallRequest $request, ?\Closure $resolver = null ): self {
		$hosts = array_values( array_filter( (array) apply_filters( self::HOSTS_FILTER, self::DEFAULT_HOSTS ), 'is_string' ) );
		if ( null !== $request->trusted_hosts ) {
			$hosts = array_values( array_intersect( array_map( [ self::class, 'normalize_host' ], $hosts ), $request->trusted_hosts ) );
		}
		return new self( $hosts, $resolver );
	}

	public static function normalize_host( string $host ): string {
		return strtolower( rtrim( trim( $host ), '.' ) );
	}

	/**
	 * @throws InstallRefused SOURCE_NOT_ALLOWED (règle enfreinte), DOWNLOAD_FAILED (hôte introuvable).
	 */
	public function assert_allowed( string $url ): void {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['host'] ) || 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) ) ) {
			throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED );
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) ) {
			throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED );
		}

		$host = self::normalize_host( trim( (string) $parts['host'], '[]' ) );
		// Jamais d'adresse en clair ni d'hôte local, même ajoutés à la liste par un filtre.
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED );
		}
		if ( ! in_array( $host, $this->hosts, true ) ) {
			throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED, esc_html( $host ) );
		}

		$addresses = ( $this->resolver )( $host );
		if ( [] === $addresses ) {
			throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED, esc_html( $host ) );
		}
		foreach ( $addresses as $address ) {
			if ( ! self::is_public_ip( $address ) ) {
				throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED, esc_html( $host ) );
			}
		}
	}

	/** Adresse routable sur Internet : ni privée, ni réservée, ni locale, ni partagée. */
	public static function is_public_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			// NAT64 (64:ff9b::/96) : traduit vers une adresse IPv4, peut-être interne.
			return ! str_starts_with( strtolower( (string) inet_ntop( (string) inet_pton( $ip ) ) ), '64:ff9b:' );
		}
		$long = (int) ip2long( $ip );
		foreach ( self::EXTRA_BLOCKED_V4 as [ $network, $bits ] ) {
			$mask = -1 << ( 32 - $bits );
			if ( ( $long & $mask ) === ( (int) ip2long( $network ) & $mask ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Adresses IPv4 et IPv6 de l'hôte ; liste vide s'il est introuvable.
	 *
	 * @return list<string>
	 */
	private static function resolve( string $host ): array {
		$addresses = gethostbynamel( $host );
		$addresses = is_array( $addresses ) ? $addresses : [];
		// Avertissement PHP sur un échec de résolution : l'absence d'adresse suffit ici.
		$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_AAAA ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- échec DNS rendu par la valeur de retour, pas par un avertissement.
		foreach ( is_array( $records ) ? $records : [] as $record ) {
			if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}
		return array_values( array_unique( $addresses ) );
	}
}
