<?php
/**
 * Téléchargement borné de l'archive vers un fichier local : chaque adresse (initiale et
 * redirections) passe par SourcePolicy avant d'être contactée, les redirections sont suivies à la
 * main (WordPress les suivrait sans la liste d'hôtes), la taille gardée est bornée par le
 * transport et la durée totale partagée entre les sauts.
 *
 * `limit_response_size` tronque sans erreur (cf. ReleaseNotes\HttpLimits) : il est posé à
 * limite + 1, et un fichier de plus de `limite` octets révèle le dépassement. `decompress` est
 * coupé : les octets écrits sont ceux envoyés, ceux dont la plateforme a l'empreinte.
 *
 * Chaque saut épingle cURL sur une adresse validée par SourcePolicy (CURLOPT_RESOLVE, crochet
 * `http_api_curl`) : pas de seconde résolution, donc pas de réassociation DNS. IPv4 préférée
 * (incident IPv6 du 25/09). Limite : sans le transport cURL de WordPress, le crochet ne se
 * déclenche pas et l'épinglage n'a pas lieu.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

use G2RD\Connector\Commands\FilteredError;

final class BoundedDownloader {

	/** Redirections suivies au plus (une release GitHub en fait une). */
	public const MAX_REDIRECTS = 3;

	/**
	 * Durée totale du téléchargement, redirections comprises, en secondes. Bornée aussi pour un
	 * envoi par `/command` en synchrone, où la plateforme attend 120 s
	 * (RemoteCommandClient::TIMEOUT_SECONDS), installation comprise.
	 */
	public const TIMEOUT_SECONDS = 90;

	/** Délai minimal laissé à un saut ; en dessous, le délai est épuisé. */
	private const MIN_SECONDS = 1.0;

	private const REDIRECT_CODES = [ 301, 302, 303, 307, 308 ];

	/** @var \Closure(string, array<string, mixed>, string): mixed */
	private \Closure $http;

	/** @var \Closure(): float */
	private \Closure $clock;

	/**
	 * @param (\Closure(string, array<string, mixed>, string): mixed)|null $http  Requête GET ( adresse, arguments, entrée CURLOPT_RESOLVE ) (tests) ; wp_safe_remote_get() épinglée sinon.
	 * @param (\Closure(): float)|null                                    $clock Horloge en secondes (tests) ; monotone sinon.
	 */
	public function __construct( private readonly SourcePolicy $policy, ?\Closure $http = null, ?\Closure $clock = null ) {
		$this->http  = $http ?? static fn ( string $url, array $args, string $pin ) => self::pinned_get( $url, $args, $pin );
		$this->clock = $clock ?? static fn (): float => hrtime( true ) / 1e9;
	}

	/**
	 * Télécharge `$url` dans `$destination` (écrasé).
	 *
	 * @return int Taille du fichier reçu, en octets (≤ $max_bytes).
	 * @throws InstallRefused SOURCE_NOT_ALLOWED, DOWNLOAD_FAILED ou TOO_LARGE.
	 */
	public function download( string $url, string $destination, int $max_bytes ): int {
		$deadline = ( $this->clock )() + self::TIMEOUT_SECONDS;

		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			$pin  = self::resolve_entry( $url, $this->policy->assert_allowed( $url ) );
			$left = $deadline - ( $this->clock )();
			if ( $left < self::MIN_SECONDS ) {
				throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED );
			}

			$response = ( $this->http )(
				$url,
				[
					'timeout'             => $left,
					'redirection'         => 0,
					'reject_unsafe_urls'  => true,
					'stream'              => true,
					'filename'            => $destination,
					'limit_response_size' => $max_bytes + 1,
					'decompress'          => false,
				],
				$pin
			);
			if ( is_wp_error( $response ) ) {
				// Texte de WordPress ou de cURL : il peut citer l'adresse, jeton compris ; filtré.
				throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED, esc_html( FilteredError::text( self::without_urls( $response->get_error_message() ) ) ) );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $status, self::REDIRECT_CODES, true ) ) {
				$url = self::next_location( $url, self::header( $response, 'location' ) );
				continue;
			}
			if ( 200 !== $status ) {
				// Jamais « HTTP 400 » dans le texte : la plateforme y lit « connecteur trop ancien »
				// (RunSiteInstallRequestHandler::friendlyError()).
				/* translators: %d: code de réponse HTTP du serveur source. */
				throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED, sprintf( esc_html__( 'code de réponse %d du serveur source', 'g2rd-connector' ), (int) $status ) );
			}

			$announced = self::header( $response, 'content-length' );
			clearstatcache( true, $destination );
			$size = is_file( $destination ) ? (int) filesize( $destination ) : 0;
			if ( $size > $max_bytes || ( is_numeric( $announced ) && (int) $announced > $max_bytes ) ) {
				throw new InstallRefused( InstallRefused::TOO_LARGE );
			}
			return $size;
		}

		throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED, esc_html__( 'trop de redirections', 'g2rd-connector' ) );
	}

	/**
	 * Entrée CURLOPT_RESOLVE « hôte:443:adresse » : une seule adresse (forme comprise par les
	 * anciennes versions de cURL), IPv4 si l'hôte en a une, IPv6 entre crochets sinon.
	 *
	 * @param list<string> $addresses Adresses validées par SourcePolicy (au moins une).
	 */
	private static function resolve_entry( string $url, array $addresses ): string {
		$host = SourcePolicy::normalize_host( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$ipv4 = array_values( array_filter( $addresses, static fn ( string $ip ): bool => false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) );
		return $host . ':443:' . ( $ipv4[0] ?? '[' . $addresses[0] . ']' );
	}

	/**
	 * wp_safe_remote_get() avec cURL épinglé sur l'adresse validée, le temps de cette requête.
	 *
	 * @param array<string, mixed> $args
	 * @return mixed Réponse de l'API HTTP de WordPress.
	 */
	private static function pinned_get( string $url, array $args, string $pin ) {
		$pin_curl = static function ( $handle ) use ( $pin ): void {
			curl_setopt( $handle, CURLOPT_RESOLVE, [ $pin ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- poignée cURL de l'API HTTP de WordPress (crochet http_api_curl), seul moyen d'épingler l'adresse.
		};
		add_action( 'http_api_curl', $pin_curl );
		try {
			return wp_safe_remote_get( $url, $args );
		} finally {
			remove_action( 'http_api_curl', $pin_curl );
		}
	}

	/**
	 * Adresse de la redirection, rendue absolue. Une adresse relative reste sur l'hôte courant ;
	 * toute autre forme est laissée telle quelle : SourcePolicy la jugera au saut suivant.
	 *
	 * @throws InstallRefused DOWNLOAD_FAILED Redirection sans adresse.
	 */
	private static function next_location( string $current, string $location ): string {
		$location = trim( $location );
		if ( '' === $location ) {
			throw new InstallRefused( InstallRefused::DOWNLOAD_FAILED );
		}
		if ( str_starts_with( $location, '/' ) && ! str_starts_with( $location, '//' ) ) {
			return 'https://' . (string) wp_parse_url( $current, PHP_URL_HOST ) . $location;
		}
		return $location;
	}

	/**
	 * Dernière valeur d'un en-tête (WordPress rend une liste quand il est répété).
	 *
	 * @param mixed $response Réponse de l'API HTTP de WordPress.
	 */
	private static function header( $response, string $name ): string {
		$value = wp_remote_retrieve_header( $response, $name );
		if ( is_array( $value ) ) {
			$value = end( $value );
		}
		return is_string( $value ) ? $value : '';
	}

	/** Retire toute adresse http(s) d'un texte tiers : elle peut porter un jeton signé. */
	private static function without_urls( string $text ): string {
		return (string) preg_replace( '#https?://\S+#i', '[adresse]', $text );
	}
}
