<?php
/**
 * Crochet `http_api_curl` qui force l'IPv4 vers l'hôte de stockage, pour la seule durée d'une
 * requête : posé juste avant, retiré dans un `finally`. Extrait de PartUploader (plan M4, R2-4)
 * pour que l'envoi d'une partie et le téléchargement d'un segment de restauration l'emploient
 * sans recopie ; le comportement de l'envoi n'a pas changé.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Upload;

use G2RD\Connector\Outbound\ManagerIpv4Guard;

final class PartUploaderHooks {

	/** Priorité du crochet `http_api_curl`, la même à la pose et au retrait (sinon remove_action ne le trouve pas). */
	private const PRIORITY = 10;

	/**
	 * Pose le crochet qui force l'IPv4 vers l'hôte de stockage annoncé. Une fermeture propre à la
	 * requête : c'est elle, et elle seule, que detach() retire ensuite.
	 *
	 * @param string $expected_host Hôte de stockage annoncé, sans port (déjà comparé à celui de l'URL).
	 * @return \Closure(mixed, mixed, mixed): void
	 */
	public static function attach_ipv4( string $expected_host ): \Closure {
		$storage_url = 'https://' . $expected_host;
		$hook        = static function ( $handle, $parsed_args, $url ) use ( $storage_url ): void {
			unset( $parsed_args );
			self::force_ipv4_to_storage( $handle, $url, $storage_url );
		};
		add_action( 'http_api_curl', $hook, self::PRIORITY, 3 );

		return $hook;
	}

	/**
	 * Retire le crochet posé par attach_ipv4() ; sans effet pour null (IPv4 non demandée).
	 *
	 * @param \Closure|null $hook Valeur rendue par attach_ipv4().
	 */
	public static function detach( ?\Closure $hook ): void {
		if ( null !== $hook ) {
			remove_action( 'http_api_curl', $hook, self::PRIORITY );
		}
	}

	/**
	 * Pose CURLOPT_IPRESOLVE (IPv4) sur le handle d'une requête vers l'hôte de stockage, et
	 * d'aucune autre : une requête lancée pendant ce temps par un autre code, vers un autre hôte,
	 * n'est pas touchée.
	 *
	 * La décision est celle de ManagerIpv4Guard::applies_to(), appelée avec l'hôte seul : elle
	 * compare les hôtes, jamais les ports, donc `http://stockage:9000/…` est visé par l'hôte
	 * `stockage`. Le port, lui, a déjà été contrôlé avant tout envoi.
	 *
	 * @param mixed  $handle      CurlHandle (PHP 8) de la requête ; tout autre chose (WordPress en fsockopen) est ignoré.
	 * @param mixed  $url         URL de la requête.
	 * @param string $storage_url `https://` suivi de l'hôte de stockage annoncé.
	 * @return bool Vrai si l'IPv4 a été posée.
	 */
	private static function force_ipv4_to_storage( $handle, $url, string $storage_url ): bool {
		if ( ! is_string( $url ) || ! defined( 'CURL_IPRESOLVE_V4' ) || ! ( $handle instanceof \CurlHandle ) ) {
			return false;
		}
		if ( ! ManagerIpv4Guard::applies_to( $url, $storage_url ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- le crochet http_api_curl existe précisément pour ajuster le handle cURL de WP_Http.
		return curl_setopt( $handle, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4 );
	}
}
