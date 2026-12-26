<?php
/**
 * Téléchargement d'un segment chiffré par une URL de lecture courte (plan M4, R2-4) : https, hôte et
 * port imposés, signature non expirée, aucune redirection, reject_unsafe_urls, réponse écrite en
 * flux et bornée par l'index, puis SHA-256 du fichier comparé à l'index AVANT toute ouverture
 * (format § 7.5). Un fichier refusé est retiré. Jamais d'URL dans un message ni un rapport.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Backup\Upload\PartUploaderHooks;

final class SegmentDownloader {

	private const MIN_TIMEOUT = 5;

	private const MAX_TIMEOUT = 120;

	private const MAX_URL_BYTES = 1024;

	/** Marge d'horloge sur l'échéance d'une URL présignée. */
	private const EXPIRY_MARGIN = 30;

	/** Durée de vie maximale d'une URL de lecture (M2) : celle que présignent la plateforme et le lecteur. */
	private const MAX_EXPIRES = 900;

	/** Avance d'horloge tolérée sur X-Amz-Date (même valeur que RestoreAttestation). */
	private const MAX_CLOCK_AHEAD = 300;

	/** Octets du corps d'une erreur lus pour y reconnaître l'absence définitive d'un objet. */
	private const ERROR_BODY_BYTES = 1024;

	private const DEFAULT_PORTS = [
		'https' => 443,
		'http'  => 80,
	];

	/**
	 * @param bool $force_ipv4          IPv4 forcée vers l'hôte de stockage (réglage `force_ipv4_to_storage`).
	 * @param bool $allow_insecure_http Accepte `http` et désactive `reject_unsafe_urls` : banc local seulement, comme PartUploader.
	 */
	public function __construct(
		private readonly bool $force_ipv4 = false,
		private readonly bool $allow_insecure_http = false,
	) {
	}

	/**
	 * @param string                                         $url     URL de lecture présignée.
	 * @param array{host: string, port: int, bucket: string} $origin  Origine ATTESTÉE (état `read_origin`), jamais la charge.
	 * @param string                                         $file    Fichier de destination, dans le dossier de la restauration.
	 * @param int                                            $bytes   Taille exacte annoncée par l'index.
	 * @param string                                         $sha256  Empreinte annoncée par l'index (64 hex).
	 * @param int                                            $timeout Délai de la requête, borné de 5 à 120 s.
	 * @throws RestoreRefused URL_REFUSED, DIR_UNAVAILABLE, SEGMENT_MISSING, STORAGE_UNAVAILABLE, INTEGRITY_FAILED.
	 */
	public function download( string $url, array $origin, string $file, int $bytes, string $sha256, int $timeout ): void {
		if ( ! $this->acceptable( $url, $origin ) || $bytes < 1 || 1 !== preg_match( '/\A[0-9a-f]{64}\z/', $sha256 ) ) {
			throw new RestoreRefused( RestoreRefused::URL_REFUSED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		// Le flux WordPress ouvrirait un lien posé à ce nom : jamais écrit à travers un lien.
		if ( str_contains( $file, "\0" ) || WorkDir::link_between( dirname( $file ), $file ) ) {
			throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$timeout = max( self::MIN_TIMEOUT, min( self::MAX_TIMEOUT, $timeout ) );
		// Même mécanique que l'envoi d'une partie : crochet IPv4 posé puis retiré autour de la requête.
		$hook = $this->force_ipv4 ? PartUploaderHooks::attach_ipv4( $origin['host'] ) : null;
		try {
			$response = wp_remote_get(
				$url,
				[
					'timeout'             => $timeout,
					'redirection'         => 0,
					'sslverify'           => true,
					'reject_unsafe_urls'  => ! $this->allow_insecure_http,
					'stream'              => true,
					'filename'            => $file,
					'limit_response_size' => $bytes + 1,
					'headers'             => [ 'Accept-Encoding' => 'identity' ],
				]
			);
		} finally {
			PartUploaderHooks::detach( $hook );
		}
		$code = $this->refusal( $response, $file, $bytes, $sha256 );
		if ( null !== $code ) {
			WorkDir::remove_private_file( $file ) || @unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- notre propre fichier refusé.
			throw new RestoreRefused( $code ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Code de refus de la réponse, null si le fichier est conforme à l'index.
	 *
	 * @param mixed  $response Réponse de wp_remote_get().
	 * @param string $file     Fichier écrit en flux.
	 * @param int    $bytes    Taille attendue.
	 * @param string $sha256   Empreinte attendue.
	 */
	private function refusal( mixed $response, string $file, int $bytes, string $sha256 ): ?string {
		if ( is_wp_error( $response ) ) {
			return RestoreRefused::STORAGE_UNAVAILABLE;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 404 === $status ) {
			return RestoreRefused::SEGMENT_MISSING;
		}
		if ( 403 === $status ) {
			// Un 403 est souvent une URL expirée ou refusée : absence définitive seulement si le stockage le dit (2e relecture).
			$head = is_file( $file ) && ! is_link( $file ) ? (string) @file_get_contents( $file, false, null, 0, self::ERROR_BODY_BYTES ) : ''; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- notre fichier, lecture bornée.
			return 1 === preg_match( '#<Code>(?:NoSuchKey|NoSuchVersion)</Code>#', $head ) ? RestoreRefused::SEGMENT_MISSING : RestoreRefused::STORAGE_UNAVAILABLE;
		}
		if ( 200 !== $status ) {
			return $status >= 500 || 429 === $status ? RestoreRefused::STORAGE_UNAVAILABLE : RestoreRefused::URL_REFUSED;
		}
		clearstatcache( true, $file );
		if ( ! is_file( $file ) || filesize( $file ) !== $bytes || ! hash_equals( $sha256, (string) hash_file( 'sha256', $file ) ) ) {
			return RestoreRefused::INTEGRITY_FAILED;
		}

		return null;
	}

	/**
	 * Adresse acceptable : ASCII imprimable, https (http au banc), ni identifiants ni fragment, hôte et
	 * port ATTESTÉS, bucket attesté en tête du chemin ou de l'hôte, chemin sans détour, signature
	 * valide au plus 900 s et datée de moins de 300 s dans le futur, non expirée.
	 *
	 * @param string                                         $url    URL de lecture.
	 * @param array{host: string, port: int, bucket: string} $origin Origine attestée.
	 */
	private function acceptable( string $url, array $origin ): bool {
		// Encodée en pourcentage : tout autre caractère peut être lu autrement par cURL que par wp_parse_url().
		if ( strlen( $url ) > self::MAX_URL_BYTES || 1 !== preg_match( '/^[\x21-\x7E]+$/D', $url ) || str_contains( $url, '#' ) ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' !== $scheme && ! ( 'http' === $scheme && $this->allow_insecure_http ) ) {
			return false;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$port = (int) ( $parts['port'] ?? self::DEFAULT_PORTS[ $scheme ] );
		if ( strtolower( $origin['host'] ) !== $host || $origin['port'] !== $port ) {
			return false;
		}
		$path = (string) ( $parts['path'] ?? '' );
		// Ni « . » ni « .. », ni barre inverse, ni séparateur ou point encodé : le préfixe du bucket ne se contourne pas (2e relecture).
		if ( str_contains( $path, '\\' ) || 1 === preg_match( '#%(?:2f|5c|2e)#i', $path ) || 1 === preg_match( '#(?:\A|/)\.{1,2}(?:/|\z)#', $path ) ) {
			return false;
		}
		// Bucket attesté : en tête du chemin (adressage par chemin), ou en tête de l'hôte attesté (par hôte).
		if ( ! str_starts_with( $path, '/' . $origin['bucket'] . '/' ) && ! str_starts_with( strtolower( $origin['host'] ), strtolower( $origin['bucket'] ) . '.' ) ) {
			return false;
		}

		return $this->signature_is_current( (string) ( $parts['query'] ?? '' ) );
	}

	/**
	 * `X-Amz-Date`, `X-Amz-Expires` (1 à 900 s) et `X-Amz-Signature` présents et bien formés, date non
	 * lointaine dans le futur, échéance pas encore atteinte (marge d'horloge de 30 s).
	 *
	 * @param string $raw_query Partie requête de l'URL.
	 */
	private function signature_is_current( string $raw_query ): bool {
		$query = [];
		parse_str( $raw_query, $query );
		$signed_at = $query['X-Amz-Date'] ?? null;
		$validity  = $query['X-Amz-Expires'] ?? null;
		if ( ! is_string( $signed_at ) || ! is_string( $validity ) || ! is_string( $query['X-Amz-Signature'] ?? null ) || '' === $query['X-Amz-Signature'] ) {
			return false;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Ymd\THis\Z', $signed_at, new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $signed_at !== $date->format( 'Ymd\THis\Z' ) || 1 !== preg_match( '/\A[1-9][0-9]{0,3}\z/', $validity ) ) {
			return false;
		}
		$expires = (int) $validity;
		$now     = time();

		return $expires <= self::MAX_EXPIRES
			&& $date->getTimestamp() <= $now + self::MAX_CLOCK_AHEAD
			&& $now + self::EXPIRY_MARGIN < $date->getTimestamp() + $expires;
	}
}
