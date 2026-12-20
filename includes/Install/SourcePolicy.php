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
 * Les adresses validées sont rendues : BoundedDownloader y épingle cURL (CURLOPT_RESOLVE), pour
 * qu'il ne résolve pas l'hôte une seconde fois (réassociation DNS).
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
		// phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- liste blanche d'hôtes pour télécharger un ZIP sur commande signée (SHA-256 vérifié) ; aucun script, CSS ou image n'est chargé.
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

	/**
	 * Plages IPv6 refusées, décidées sur les octets (les plages de FILTER_FLAG_NO_RES_RANGE
	 * changent entre PHP 8.1 et 8.4) : NAT64 (64:ff9b::/96, 64:ff9b:1::/48, vers une IPv4
	 * peut-être interne), rebut (100::/64), Teredo (2001::/32) et 6to4 (2002::/16), qui portent
	 * une IPv4, documentation (2001:db8::/32), unique locale (fc00::/7), lien local (fe80::/10),
	 * site local (fec0::/10), multidiffusion (ff00::/8).
	 */
	private const BLOCKED_V6 = [
		[ '64:ff9b::', 96 ],
		[ '64:ff9b:1::', 48 ],
		[ '100::', 64 ],
		[ '2001::', 32 ],
		[ '2001:db8::', 32 ],
		[ '2002::', 16 ],
		[ 'fc00::', 7 ],
		[ 'fe80::', 10 ],
		[ 'fec0::', 10 ],
		[ 'ff00::', 8 ],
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
	 * @return list<string> Adresses de l'hôte, toutes publiques (au moins une).
	 * @throws InstallRefused SOURCE_NOT_ALLOWED (règle enfreinte), DOWNLOAD_FAILED (hôte introuvable).
	 */
	public function assert_allowed( string $url ): array {
		// Antislash, espace, caractère de contrôle : analysés autrement par cURL que par wp_parse_url().
		if ( 1 === preg_match( '/[\\\\\s\x00-\x1f\x7f]/', $url ) ) {
			throw new InstallRefused( InstallRefused::SOURCE_NOT_ALLOWED );
		}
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
		return $addresses;
	}

	/** Adresse routable sur Internet : ni privée, ni réservée, ni locale, ni partagée. */
	public static function is_public_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return self::is_public_v6( (string) inet_pton( $ip ) );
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
	 * IPv6 (16 octets) hors des plages refusées ; une IPv4 incluse (::ffff:a.b.c.d mappée,
	 * ::a.b.c.d compatible) est jugée comme IPv4, en plus.
	 */
	private static function is_public_v6( string $bytes ): bool {
		foreach ( self::BLOCKED_V6 as [ $network, $bits ] ) {
			if ( self::in_prefix( $bytes, (string) inet_pton( $network ), $bits ) ) {
				return false;
			}
		}
		$head = substr( $bytes, 0, 12 );
		if ( str_repeat( "\0", 10 ) . "\xff\xff" === $head || str_repeat( "\0", 12 ) === $head ) {
			return self::is_public_ip( (string) inet_ntop( substr( $bytes, 12 ) ) );
		}
		return true;
	}

	/** Les `$bits` premiers bits de deux adresses binaires de même famille sont-ils égaux ? */
	private static function in_prefix( string $address, string $network, int $bits ): bool {
		$bytes = intdiv( $bits, 8 );
		if ( substr( $address, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}
		$rest = $bits % 8;
		if ( 0 === $rest ) {
			return true;
		}
		$mask = ( 0xff << ( 8 - $rest ) ) & 0xff;
		return ( ord( $address[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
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
