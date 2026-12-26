<?php
/**
 * Contrôle de l'attestation de restauration v1 (plan M4, § 3.2, D-M4-1), puis de l'index signé
 * qu'elle désigne. C'est la racine de confiance du site : sans elle, aucune clé rescellée n'est
 * utilisée et rien n'est téléchargé. Le pendant du service de clés est
 * tools/backup-keys/src/restore/attestation.ts (dépôt de la plateforme) ; le vecteur partagé
 * tests/fixtures/backup-restore-vectors.json est identique à l'octet dans les trois dépôts.
 *
 * Message signé : « g2rd-keys/restore-attestation-v1 » ‖ 00 ‖ octets JSON tels que reçus, Ed25519
 * par une clé épinglée du service (Keys\PinnedServiceKeys). Lecture stricte, comme le service :
 * clés exactes et dans l'ordre, types et formes, dates qui se relisent à l'identique, validité de
 * 1 s à 6 h (ATTESTATION_MAX_VALIDITY_SECONDS du service), forme canonique (un JSON accepté se
 * réencode exactement en ses propres octets : clé en double, blanc ou échappement refusés).
 *
 * Ordre : taille, signature, lecture stricte, site et demande, verdict et fraîcheur, échéance,
 * empreinte de l'index, signature de l'index par la clé attestée, champs de l'index. Le premier
 * écart lève RestoreRefused, sans dire lequel (rien à apprendre pour un faussaire).
 *
 * R1 (dormant) : aucun appelant hors des essais ; R2 l'appelle à l'étape « autoriser ».
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\FormatError;

final class RestoreAttestation {

	public const DOMAIN = "g2rd-keys/restore-attestation-v1\x00";

	public const MAX_BYTES = 2048;

	/** Âge maximal des bases de signatures de l'analyse (Q9, écart E2 du plan T6a) : 7 jours. */
	public const MAX_SIGNATURES_AGE = 604800;

	/**
	 * Durée maximale `expires_at` − `issued_at` (ATTESTATION_MAX_VALIDITY_SECONDS du service, R4-0) :
	 * 6 h couvrent un relais tardif de la plateforme ; au-delà, une attestation volée resterait
	 * rejouable plus longtemps que nécessaire.
	 */
	public const MAX_VALIDITY_SECONDS = 21600;

	/** Avance d'horloge tolérée sur `issued_at` et `signatures_date`. */
	private const MAX_CLOCK_AHEAD = 300;

	private const MAX_SEGMENTS = 4096;

	private const MAX_U32 = 4294967295;

	private const MAX_PORT = 65535;

	/** Profondeur de json_decode() : un objet plat (une valeur imbriquée est refusée). */
	private const JSON_DEPTH = 2;

	private const KEYS = [ 'v', 'approval_id', 'tenant_ref', 'site_ref', 'backup_id', 'site_key_version', 'segments', 'index_sha256', 'signing_public_key', 'ephemeral_public_key', 'analysis', 'signatures_date', 'verifier_key_id', 'read_host', 'read_port', 'read_bucket', 'issued_at', 'expires_at' ];

	/** Mêmes motifs que HOST, BUCKET et BUCKET_IP de attestation.ts (M2) : nom DNS en minuscules sans IP, bucket S3. */
	private const HOST = '/\A(?=.{4,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/';

	private const BUCKET = '/\A(?!.*\.\.)[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/';

	private const BUCKET_IP = '/\A[0-9]{1,3}(?:\.[0-9]{1,3}){3}\z/';

	private const DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

	private const HEX = [
		'approval_id'          => 32,
		'tenant_ref'           => 32,
		'site_ref'             => 32,
		'backup_id'            => 32,
		'index_sha256'         => 64,
		'signing_public_key'   => 64,
		'ephemeral_public_key' => 64,
		'verifier_key_id'      => 16,
	];

	/**
	 * @param string                                                                                    $bytes           Octets JSON de l'attestation, tels que reçus.
	 * @param string                                                                                    $signature       Signature Ed25519 détachée, 64 octets bruts.
	 * @param list<string>                                                                              $service_keys    Clés épinglées, 32 octets bruts (PinnedServiceKeys::all()).
	 * @param array{tenant_ref: string, site_ref: string, backup_id: string, ephemeral_public_key: string} $expected        Ce que le site attend, en hexadécimal minuscule.
	 * @param string                                                                                    $index_bytes     Octets de l'index, tels que reçus.
	 * @param string                                                                                    $index_signature Signature de l'index, 64 octets bruts.
	 * @param Sodium                                                                                    $sodium          Moteur Ed25519.
	 * @param int                                                                                       $now             Heure du site (secondes Unix).
	 * @return array{attestation: array<string, mixed>, index: array<string, mixed>}
	 * @throws RestoreRefused ATTESTATION_INVALID, ATTESTATION_EXPIRED, NOT_CLEAN, INDEX_INVALID.
	 * @throws FormatError    CRYPTO_UNAVAILABLE : une panne du moteur n'est pas une signature invalide.
	 */
	public static function verify( string $bytes, string $signature, array $service_keys, array $expected, string $index_bytes, string $index_signature, Sodium $sodium, int $now ): array {
		if ( '' === $bytes || strlen( $bytes ) > self::MAX_BYTES || ! self::signed( $bytes, $signature, $service_keys, $sodium ) ) {
			throw new RestoreRefused( RestoreRefused::ATTESTATION_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante de RestoreRefused.
		}
		$a = json_decode( $bytes, true, self::JSON_DEPTH );
		if ( ! is_array( $a ) || array_keys( $a ) !== self::KEYS || ! self::well_formed( $a ) || ! self::canonical( $a, $bytes ) ) {
			throw new RestoreRefused( RestoreRefused::ATTESTATION_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		foreach ( [ 'tenant_ref', 'site_ref', 'backup_id', 'ephemeral_public_key' ] as $field ) {
			if ( ! hash_equals( $expected[ $field ], $a[ $field ] ) ) {
				throw new RestoreRefused( RestoreRefused::ATTESTATION_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
		if ( 'clean' !== $a['analysis'] || ! self::signatures_fresh( $a['signatures_date'], $now ) ) {
			throw new RestoreRefused( RestoreRefused::NOT_CLEAN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( self::epoch( $a['issued_at'] ) > $now + self::MAX_CLOCK_AHEAD || $now >= self::epoch( $a['expires_at'] ) ) {
			throw new RestoreRefused( RestoreRefused::ATTESTATION_EXPIRED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return [
			'attestation' => $a,
			'index'       => self::index( $a, $index_bytes, $index_signature, $sodium ),
		];
	}

	/**
	 * Bases de signatures de moins de 7 jours, et pas plus de 5 minutes dans le futur.
	 *
	 * @param string $date Date `AAAA-MM-JJTHH:MM:SSZ`.
	 * @param int    $now  Heure du site.
	 */
	public static function signatures_fresh( string $date, int $now ): bool {
		$at = self::epoch( $date );
		return $at > 0 && $at <= $now + self::MAX_CLOCK_AHEAD && $now - $at <= self::MAX_SIGNATURES_AGE;
	}

	/**
	 * Signature valide pour l'une des clés épinglées.
	 *
	 * @param list<string> $service_keys
	 * @throws FormatError CRYPTO_UNAVAILABLE.
	 */
	private static function signed( string $bytes, string $signature, array $service_keys, Sodium $sodium ): bool {
		foreach ( $service_keys as $key ) {
			if ( $sodium->ed25519_verify( $signature, self::DOMAIN . $bytes, $key ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Index désigné par l'attestation : empreinte, signature par la clé attestée, champs.
	 *
	 * @param array<string, mixed> $a Attestation lue.
	 * @return array<string, mixed>
	 * @throws RestoreRefused INDEX_INVALID.
	 */
	private static function index( array $a, string $index_bytes, string $index_signature, Sodium $sodium ): array {
		$public = (string) hex2bin( $a['signing_public_key'] );
		if ( ! hash_equals( $a['index_sha256'], hash( 'sha256', $index_bytes ) ) || ! BackupIndex::verify( $index_bytes, $index_signature, $public, $sodium ) ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		try {
			$index = BackupIndex::parse( $index_bytes );
		} catch ( FormatError ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( BackupIndex::signing_key_id( $public ) !== $index['signing_key_id'] || $a['backup_id'] !== $index['backup_id']
			|| $a['site_ref'] !== $index['site_ref'] || $a['site_key_version'] !== $index['site_key_version'] || count( $index['segments'] ) !== $a['segments'] ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		return $index;
	}

	/** @param array<string, mixed> $a */
	private static function well_formed( array $a ): bool {
		if ( 1 !== $a['v'] || ! self::int_between( $a['site_key_version'], 1, self::MAX_U32 ) || ! self::int_between( $a['segments'], 1, self::MAX_SEGMENTS )
			|| ! self::int_between( $a['read_port'], 1, self::MAX_PORT ) ) {
			return false;
		}
		foreach ( self::HEX as $field => $length ) {
			if ( ! is_string( $a[ $field ] ) || 1 !== preg_match( '/\A[0-9a-f]{' . $length . '}\z/', $a[ $field ] ) ) {
				return false;
			}
		}
		foreach ( [ 'analysis', 'signatures_date', 'issued_at', 'expires_at', 'read_host', 'read_bucket' ] as $field ) {
			if ( ! is_string( $a[ $field ] ) ) {
				return false;
			}
		}
		if ( 1 !== preg_match( self::HOST, $a['read_host'] ) || 1 !== preg_match( self::BUCKET, $a['read_bucket'] ) || 1 === preg_match( self::BUCKET_IP, $a['read_bucket'] ) ) {
			return false;
		}
		$issued   = self::epoch( $a['issued_at'] );
		$validity = self::epoch( $a['expires_at'] ) - $issued;
		return self::epoch( $a['signatures_date'] ) > 0 && $issued > 0 && $validity > 0 && $validity <= self::MAX_VALIDITY_SECONDS;
	}

	/**
	 * Le JSON lu se réencode exactement en ses octets, comme JSON.stringify() du service (aucun
	 * échappement de « / » ni de l'Unicode ; les champs contrôlés sont ASCII).
	 *
	 * @param array<string, mixed> $a
	 */
	private static function canonical( array $a, string $bytes ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- octets exacts du contrat (vecteur partagé) ; wp_json_encode() n'est pas un encodeur canonique.
		return json_encode( $a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) === $bytes;
	}

	private static function int_between( mixed $value, int $min, int $max ): bool {
		return is_int( $value ) && $value >= $min && $value <= $max;
	}

	/** Secondes Unix d'une date `AAAA-MM-JJTHH:MM:SSZ` qui se relit à l'identique, sinon 0. */
	private static function epoch( string $date ): int {
		$parsed = \DateTimeImmutable::createFromFormat( '!' . self::DATE_FORMAT, $date, new \DateTimeZone( 'UTC' ) );
		return false === $parsed || $parsed->format( self::DATE_FORMAT ) !== $date ? 0 : $parsed->getTimestamp();
	}
}
