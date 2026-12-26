<?php
// phpcs:disable -- outil de banc local, hors du plugin livré (tools/ est exclu du ZIP) : script d'essai, pas du code de production.
/**
 * Pilote du banc de la restauration à blanc (plan M4, R2-11), lancé par `wp eval-file` DANS le conteneur
 * `wpcli` du banc (voir README.md). Il joue le rôle de la plateforme (service de clés et orchestration)
 * avec des clés de TEST dérivées de libellés, et appelle les vraies commandes du connecteur
 * (BackupCommands, SiteRestoreCommands) contre un vrai stockage S3 (MinIO) via un vrai WordPress.
 *
 * Il ne touche jamais un site réel : la garde ci-dessous refuse de tourner hors du banc.
 *
 * Usage : wp eval-file banc.php <commande> [arguments]
 *   init | cles | donnees [n] | gros-fichiers [Mo] | gros-db [Mo] [ligne_Mo] | empreinte
 *   scenarios [n,n|tous] | sauvegarder [both|db|files] | mesurer <id> [étiquette] | insert <id> | pcre <id>
 *
 * @package G2RD\Connector
 */

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.WP.AlternativeFunctions, WordPress.PHP.DevelopmentFunctions, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.PHP.NoSilencedErrors, WordPress.NamingConventions.PrefixAllGlobals, Generic.Commenting, Squiz.Commenting -- outil de banc local, hors du ZIP (tools/ est exclu de la release) ; jamais chargé par le plugin.

namespace G2RD\Connector\Banc;

use G2RD\Connector\Backup\Commands\BackupCommands;
use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentHeader;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Format\SiteKeyCertificate;
use G2RD\Connector\Backup\Keys\SigningKey;
use G2RD\Connector\Backup\Restore\RestoreAttestation;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Restore\SiteRestoreCommands;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Settings;

/** Garde : refus explicite hors du banc (quoi, cause probable, action). */
function refuser_hors_du_banc(): void {
	$home = defined( 'ABSPATH' ) && function_exists( 'home_url' ) ? (string) wp_parse_url( home_url(), PHP_URL_HOST ) : '';
	if ( ! defined( 'ABSPATH' ) || '1' !== getenv( 'G2RD_BANC_R2_11' ) || 'local' !== wp_get_environment_type() || ! str_ends_with( $home, '.banc.test' ) ) {
		fwrite( STDERR, "Banc refusé : ce script ne tourne que dans le conteneur wpcli du banc R2-11 (variable G2RD_BANC_R2_11=1, environnement « local », site en « .banc.test »). Cause probable : lancé sur un autre site. Action : ne rien lancer ailleurs ; utiliser « docker compose run --rm wpcli wp eval-file … » depuis tools/banc-restauration.\n" );
		exit( 2 );
	}
}
refuser_hors_du_banc();

/** Clés et identités de TEST, dérivées de libellés : aucune valeur de production. */
final class Cles {
	public const SORTIE = '/banc-out';

	public static function seed( string $label ): string {
		return hash( 'sha256', 'g2rd-banc-r2-11/' . $label, true );
	}

	/** @return array{public: string, secret: string} */
	public static function service( Sodium $s ): array {
		return $s->ed25519_keypair_from_seed( self::seed( 'cle-de-service-de-test' ) );
	}

	/** Clé de signature d'un index fabriqué (scénario 9) : le site, lui, signe avec la sienne. */
	public static function signature_fabriquee( Sodium $s ): array {
		return $s->ed25519_keypair_from_seed( self::seed( 'cle-de-signature-fabriquee' ) );
	}

	public static function site_secret(): string {
		return self::seed( 'cle-de-site-de-test' );
	}

	public static function tenant(): string {
		return substr( hash( 'sha256', 'g2rd-banc-r2-11/tenant' ), 0, 32 );
	}

	public static function site_ref(): string {
		return substr( hash( 'sha256', 'g2rd-banc-r2-11/site' ), 0, 32 );
	}
}

/** Client S3 minimal (SigV4) vers MinIO, par le nom attesté « minio.banc.test:9000 ». */
final class S3 {
	public const HOST   = 'minio.banc.test';
	public const PORT   = 9000;
	public const BUCKET = 'banc';
	private const REGION = 'us-east-1';

	public function __construct( private string $key = 'banc-acces-local', private string $secret = 'banc-secret-local-sans-valeur', private string $host = self::HOST ) {
	}

	public function base(): string {
		return 'http://' . $this->host . ':' . self::PORT;
	}

	/** @return array{status: int, headers: array<string, string>, body: string} */
	public function call( string $method, string $key, array $query = [], string $body = '', array $extra = [] ): array {
		$path   = '/' . self::BUCKET . ( '' === $key ? '' : '/' . $key );
		$now    = gmdate( 'Ymd\THis\Z' );
		$hash   = hash( 'sha256', $body );
		$heads  = [ 'host' => $this->host . ':' . self::PORT, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $now ];
		$names  = implode( ';', array_keys( $heads ) );
		$canon  = implode( "\n", [ $method, self::encode_path( $path ), self::query_string( $query ), $this->canonical_headers( $heads ), $names, $hash ] );
		$scope  = substr( $now, 0, 8 ) . '/' . self::REGION . '/s3/aws4_request';
		$sts    = implode( "\n", [ 'AWS4-HMAC-SHA256', $now, $scope, hash( 'sha256', $canon ) ] );
		$sig    = hash_hmac( 'sha256', $sts, $this->signing_key( substr( $now, 0, 8 ) ) );
		$send   = [ 'Authorization: AWS4-HMAC-SHA256 Credential=' . $this->key . '/' . $scope . ', SignedHeaders=' . $names . ', Signature=' . $sig, 'x-amz-content-sha256: ' . $hash, 'x-amz-date: ' . $now ];
		foreach ( $extra as $name => $value ) {
			$send[] = $name . ': ' . $value;
		}
		$url     = $this->base() . self::encode_path( $path ) . ( [] === $query ? '' : '?' . self::query_string( $query ) );
		$headers = [];
		$ch      = curl_init( $url );
		curl_setopt_array(
			$ch,
			[
				CURLOPT_CUSTOMREQUEST  => $method,
				CURLOPT_HTTPHEADER     => $send,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 600,
				CURLOPT_POSTFIELDS     => $body,
				CURLOPT_HEADERFUNCTION => static function ( $c, string $line ) use ( &$headers ): int {
					if ( str_contains( $line, ':' ) ) {
						[ $n, $v ]                         = explode( ':', $line, 2 );
						$headers[ strtolower( trim( $n ) ) ] = trim( $v );
					}
					return strlen( $line );
				},
			]
		);
		$out    = (string) curl_exec( $ch );
		$status = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		curl_close( $ch );

		return [ 'status' => $status, 'headers' => $headers, 'body' => $out ];
	}

	/** URL présignée (lecture ou partie d'envoi), 900 s au plus, nom et port attestés. */
	public function presign( string $method, string $key, array $query = [], int $expires = 900, ?string $host = null ): string {
		$host  = $host ?? $this->host;
		$path  = '/' . self::BUCKET . '/' . $key;
		$now   = gmdate( 'Ymd\THis\Z' );
		$scope = substr( $now, 0, 8 ) . '/' . self::REGION . '/s3/aws4_request';
		$query += [
			'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
			'X-Amz-Credential'    => $this->key . '/' . $scope,
			'X-Amz-Date'          => $now,
			'X-Amz-Expires'       => (string) $expires,
			'X-Amz-SignedHeaders' => 'host',
		];
		$canon = implode( "\n", [ $method, self::encode_path( $path ), self::query_string( $query ), 'host:' . $host . ':' . self::PORT . "\n", 'host', 'UNSIGNED-PAYLOAD' ] );
		$sts   = implode( "\n", [ 'AWS4-HMAC-SHA256', $now, $scope, hash( 'sha256', $canon ) ] );
		$sig   = hash_hmac( 'sha256', $sts, $this->signing_key( substr( $now, 0, 8 ) ) );

		return 'http://' . $host . ':' . self::PORT . self::encode_path( $path ) . '?' . self::query_string( $query ) . '&X-Amz-Signature=' . $sig;
	}

	private function signing_key( string $day ): string {
		$k = hash_hmac( 'sha256', $day, 'AWS4' . $this->secret, true );
		foreach ( [ self::REGION, 's3', 'aws4_request' ] as $part ) {
			$k = hash_hmac( 'sha256', $part, $k, true );
		}
		return $k;
	}

	private function canonical_headers( array $heads ): string {
		$out = '';
		foreach ( $heads as $n => $v ) {
			$out .= $n . ':' . $v . "\n";
		}
		return $out;
	}

	private static function encode_path( string $path ): string {
		return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
	}

	private static function query_string( array $query ): string {
		ksort( $query );
		$parts = [];
		foreach ( $query as $k => $v ) {
			$parts[] = rawurlencode( (string) $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $parts );
	}
}

/** Lignes du compte rendu : attendu / obtenu / durée, écrites en JSON dans /banc-out/resultats.jsonl. */
final class Rapport {
	public static function ligne( string $id, string $titre, string $attendu, string $obtenu, bool $ok, int $ms, array $details = [] ): array {
		$ligne = [ 'id' => $id, 'titre' => $titre, 'attendu' => $attendu, 'obtenu' => $obtenu, 'ok' => $ok, 'duree_ms' => $ms, 'moteur' => ( new Sodium() )->backend(), 'pic_memoire_mo' => round( memory_get_peak_usage( true ) / 1048576, 1 ), 'details' => $details, 'le' => gmdate( 'c' ) ];
		file_put_contents( Cles::SORTIE . '/resultats.jsonl', (string) json_encode( $ligne, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND );
		echo ( $ok ? 'OK    ' : 'ECART ' ) . $id . ' ' . $titre . ' | attendu : ' . $attendu . ' | obtenu : ' . $obtenu . ' | ' . $ms . " ms\n";

		return $ligne;
	}
}

function ms(): int {
	return (int) ( hrtime( true ) / 1000000 );
}

/** Journal d'accès d'un hôte du banc : nombre de lignes (l'écart avant/après prouve les requêtes parties). */
function lignes_du_journal( string $nom ): int {
	$f = '/journal/' . $nom . '.log';
	return is_file( $f ) ? count( file( $f ) ?: [] ) : 0;
}

/** Rôle de la plateforme : service de clés (attestations, certificats), orchestration des sauvegardes et des restaurations. */
final class Plateforme {
	private Sodium $sodium;
	private S3 $s3;
	/** @var array<string, array<string, mixed>> */
	public array $sauvegardes = [];

	public function __construct( ?Sodium $sodium = null ) {
		$this->sodium = $sodium ?? new Sodium();
		$this->s3     = new S3();
		$f            = Cles::SORTIE . '/sauvegardes.json';
		if ( is_file( $f ) ) {
			$this->sauvegardes = (array) json_decode( (string) file_get_contents( $f ), true );
		}
	}

	public function s3(): S3 {
		return $this->s3;
	}

	public function memoriser(): void {
		file_put_contents( Cles::SORTIE . '/sauvegardes.json', (string) json_encode( $this->sauvegardes ) );
	}

	public function initialiser(): void {
		$cle = Cles::service( $this->sodium );
		file_put_contents( Cles::SORTIE . '/cle-de-service.pub', bin2hex( $cle['public'] ) );
		$r = $this->s3->call( 'PUT', '' );
		if ( ! in_array( $r['status'], [ 200, 409 ], true ) ) {
			throw new \RuntimeException( 'Le stockage du banc n’a pas créé le bucket (statut ' . $r['status'] . '). Cause probable : conteneurs « stockage » ou « devant » arrêtés. Action : docker compose up -d.' );
		}
		$v = $this->s3->call( 'PUT', '', [ 'versioning' => '' ], '<VersioningConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Status>Enabled</Status></VersioningConfiguration>' );
		if ( 200 !== $v['status'] ) {
			throw new \RuntimeException( 'Le versionnement du bucket n’a pas été activé (statut ' . $v['status'] . '). Action : relire la sortie de « docker compose logs stockage ».' );
		}
		Settings::update( [ 'backup_enabled' => true, 'restore_enabled' => true, 'remote_commands_enabled' => true ] );
	}

	/** backup_set_key : clé de site de test, certificat signé par la clé de service de test. */
	public function poser_la_cle(): array {
		$pub   = $this->sodium->x25519_base( Cles::site_secret() );
		$cle   = Cles::service( $this->sodium );
		$cert  = $this->sodium->ed25519_sign( SiteKeyCertificate::message( (string) hex2bin( Cles::tenant() ), (string) hex2bin( Cles::site_ref() ), 1, $pub ), $cle['secret'] );

		return BackupCommands::run(
			'backup_set_key',
			[ 'tenant_ref' => Cles::tenant(), 'site_ref' => Cles::site_ref(), 'version' => 1, 'public_key' => bin2hex( $pub ), 'certificate' => bin2hex( $cert ), 'service_key_id' => substr( hash( 'sha256', $cle['public'] ), 0, 16 ) ]
		);
	}

	/**
	 * Sauvegarde réelle par les commandes backup_* ; segments envoyés par le connecteur vers MinIO (parties présignées).
	 *
	 * @return array<string, mixed>
	 */
	public function sauvegarder( string $type = 'full', ?string $parent = null, string $scope = 'both' ): array {
		$debut = ms();
		$id    = bin2hex( random_bytes( 16 ) );
		$base  = 't/' . Cles::tenant() . '/' . Cles::site_ref() . '/' . $id;
		$r     = BackupCommands::run( 'backup_start', [ 'backup_id' => $id, 'scope' => $scope, 'type' => $type, 'parent_backup_id' => $parent, 'key_version' => 1 ] );
		$envoi = [];
		$fait  = [];
		$index = '';
		$sig   = '';
		$pic   = 0;
		$fin   = false;
		for ( $tour = 0; $tour < 4000; $tour++ ) {
			$uploads   = [];
			$completed = [];
			$parts     = 0;
			foreach ( (array) ( $r['pending'] ?? [] ) as $seg ) {
				$n   = (int) $seg['segment'];
				$key = $base . '/seg-' . sprintf( '%04d', $n ) . '.g2bk';
				if ( ! isset( $envoi[ $n ] ) ) {
					$init = $this->s3->call( 'POST', $key, [ 'uploads' => '' ] );
					preg_match( '#<UploadId>([^<]+)</UploadId>#', $init['body'], $m );
					if ( 200 !== $init['status'] || ! isset( $m[1] ) ) {
						throw new \RuntimeException( 'Envoi par parties refusé par le stockage (statut ' . $init['status'] . '). Action : relire les journaux du conteneur stockage.' );
					}
					$envoi[ $n ] = [ 'upload_id' => $m[1], 'key' => $key, 'kind' => $seg['kind'], 'bytes' => $seg['bytes'], 'sha256' => $seg['sha256'], 'header' => $seg['header'] ];
				}
				$deja = array_column( (array) $seg['uploaded'], 'etag', 'part_number' );
				if ( count( $deja ) === count( (array) $seg['parts'] ) && ! isset( $fait[ $n ] ) ) {
					$xml = '<CompleteMultipartUpload>';
					foreach ( $deja as $num => $etag ) {
						$xml .= '<Part><PartNumber>' . $num . '</PartNumber><ETag>' . $etag . '</ETag></Part>';
					}
					$c = $this->s3->call( 'POST', $envoi[ $n ]['key'], [ 'uploadId' => $envoi[ $n ]['upload_id'] ], $xml . '</CompleteMultipartUpload>' );
					if ( 200 !== $c['status'] ) {
						throw new \RuntimeException( 'Fin d’envoi refusée par le stockage (statut ' . $c['status'] . ').' );
					}
					$envoi[ $n ]['version_id'] = $c['headers']['x-amz-version-id'] ?? null;
					$fait[ $n ]                = true;
					$completed[]               = $n;
					continue;
				}
				$liste = [];
				foreach ( (array) $seg['parts'] as $p ) {
					if ( ! isset( $deja[ $p['part_number'] ] ) && $parts < 12 ) {
						$liste[] = [ 'part_number' => $p['part_number'], 'url' => $this->s3->presign( 'PUT', $envoi[ $n ]['key'], [ 'partNumber' => (string) $p['part_number'], 'uploadId' => $envoi[ $n ]['upload_id'] ] ), 'host' => S3::HOST, 'port' => S3::PORT ];
						++$parts;
					}
				}
				if ( [] !== $liste ) {
					$uploads[] = [ 'segment' => $n, 'parts' => $liste ];
				}
			}
			$idx = $r['index'] ?? null;
			if ( is_array( $idx ) ) {
				if ( (int) $idx['offset'] === strlen( $index ) ) {
					$index .= (string) hex2bin( $idx['chunk'] );
				}
				$sig = (string) hex2bin( $idx['signature'] );
				if ( strlen( $index ) === (int) $idx['bytes'] ) {
					if ( hash( 'sha256', $index ) !== $idx['sha256'] ) {
						throw new \RuntimeException( 'Index reçu en morceaux dont l’empreinte ne correspond pas (écart du connecteur).' );
					}
					$this->s3->call( 'PUT', $base . '/index.bin', [], $index );
					$this->s3->call( 'PUT', $base . '/index.sig', [], $sig );
					$fin = true;
				}
			}
			$r     = BackupCommands::run( 'backup_step', [ 'backup_id' => $id, 'completed' => $completed, 'uploads' => $uploads, 'index_offset' => strlen( $index ), 'finished' => $fin ] );
			$pic   = max( $pic, memory_get_peak_usage( true ) );
			if ( true === ( $r['finished'] ?? false ) ) {
				break;
			}
		}
		if ( true !== ( $r['finished'] ?? false ) ) {
			throw new \RuntimeException( 'La sauvegarde du banc ne s’est pas terminée (phase ' . ( $r['phase'] ?? '?' ) . '). Action : relire le rapport du dernier pas.' );
		}
		$this->sauvegardes[ $id ] = [ 'id' => $id, 'type' => $type, 'parent' => $parent, 'scope' => $scope, 'base' => $base, 'segments' => $envoi, 'index_bytes' => bin2hex( $index ), 'index_sig' => bin2hex( $sig ), 'signing_public' => bin2hex( (string) SigningKey::public_key() ), 'duree_ms' => ms() - $debut, 'pic_octets' => $pic ];
		$this->memoriser();

		return $this->sauvegardes[ $id ];
	}

	/**
	 * Octets de l'attestation, signés par la clé de service de test (jamais une clé réelle).
	 *
	 * @param array<string, mixed> $b           Sauvegarde décrite par sauvegarder().
	 * @param array<string, mixed> $changements Champs modifiés pour un scénario négatif.
	 * @return array{0: string, 1: string}
	 */
	public function attester( array $b, string $ephemere, array $changements = [] ): array {
		$index = (string) hex2bin( $b['index_bytes'] );
		$now   = time();
		$a     = array_replace(
			[ 'v' => 1, 'approval_id' => bin2hex( random_bytes( 16 ) ), 'tenant_ref' => Cles::tenant(), 'site_ref' => Cles::site_ref(), 'backup_id' => $b['id'], 'site_key_version' => 1, 'segments' => count( BackupIndex::parse( $index )['segments'] ), 'index_sha256' => hash( 'sha256', $index ), 'signing_public_key' => $b['signing_public'], 'ephemeral_public_key' => $ephemere, 'analysis' => 'clean', 'signatures_date' => gmdate( 'Y-m-d\TH:i:s\Z', $now ), 'verifier_key_id' => substr( hash( 'sha256', 'verifier-banc' ), 0, 16 ), 'read_host' => S3::HOST, 'read_port' => S3::PORT, 'read_bucket' => S3::BUCKET, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now + 3600 ) ],
			$changements
		);
		$bytes = (string) json_encode( $a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$cle   = Cles::service( $this->sodium );

		return [ $bytes, $this->sodium->ed25519_sign( RestoreAttestation::DOMAIN . $bytes, $cle['secret'] ) ];
	}

	/** Clé de données de chaque segment rouverte avec la clé du site de test, puis rescellée vers la clé éphémère du connecteur. */
	public function resceller( array $b, string $ephemere ): array {
		$hpke   = new Hpke( $this->sodium );
		$lecteur = new SegmentReader( $hpke );
		$out    = [];
		foreach ( $b['segments'] as $n => $seg ) {
			$tete = $this->s3->call( 'GET', $seg['key'], isset( $seg['version_id'] ) ? [ 'versionId' => $seg['version_id'] ] : [], '', [ 'Range' => 'bytes=0-' . ( SegmentHeader::BYTES - 1 ) ] );
			$h    = SegmentHeader::parse( substr( $tete['body'], 0, SegmentHeader::BYTES ) );
			$dek  = $lecteur->open_key( $h, Cles::site_secret() );
			$aad  = $h->backup_id() . pack( 'N', $h->segment_index() ) . pack( 'N', $h->site_key_version() );
			$s    = $hpke->seal( (string) hex2bin( $ephemere ), SegmentReader::RESEAL_INFO, $aad, $dek );
			$out[] = [ 'segment_index' => (int) $n, 'enc' => bin2hex( $s['enc'] ), 'sealed_dek' => bin2hex( $s['ciphertext'] ) ];
		}

		return $out;
	}

	/** Site léger passé par CommandExecutor à SiteRestoreCommands : même méthode, pas de copie. */
	public static function site_leger(): array {
		$m = new \ReflectionMethod( CommandExecutor::class, 'restore_site' );
		$m->setAccessible( true );

		return (array) $m->invoke( null );
	}

	/** Une commande restore_* ; un refus devient son code stable. @return array{0: ?array, 1: ?string} */
	public static function commande( string $cmd, array $payload ): array {
		try {
			return [ SiteRestoreCommands::run( $cmd, $payload, self::site_leger() ), null ];
		} catch ( RestoreRefused $e ) {
			return [ null, $e->reason_code() ];
		}
	}

	/**
	 * Une restauration jusqu'à `$jusqua` (start, authorize, fetch, stage).
	 *
	 * @param list<array<string, mixed>> $bs   Sauvegardes (la complète d'abord).
	 * @param array<string, mixed>       $opts Mutations : attestation (id => changements), index (id => [octets, signature]), url (callable), sans_reseal, scope.
	 * @return array<string, mixed>
	 */
	public function restaurer( array $bs, string $jusqua = 'stage', array $opts = [] ): array {
		$rid = $opts['restore_id'] ?? bin2hex( random_bytes( 16 ) );
		$t0  = ms();
		$res = [ 'restore_id' => $rid, 'refus' => null, 'etape' => 'start', 'rapport' => null, 'pas' => 0, 'stage_ms' => 0, 'fetch_ms' => 0, 'slices' => [], 'pic' => 0 ];
		[ $r, $code ] = self::commande( 'restore_start', [ 'restore_id' => $rid, 'scope' => $opts['scope'] ?? 'both', 'backups' => array_map( static fn ( $b, $i ) => [ 'backup_id' => $b['id'], 'type' => 0 === $i ? 'full' : 'incremental' ], $bs, array_keys( $bs ) ) ] );
		if ( null !== $code ) {
			return $res + [ 'refus_code' => $code ];
		}
		$res['rapport'] = $r;
		if ( 'start' === $jusqua ) {
			return $res;
		}
		$eph    = array_column( (array) $r['ephemerals'], 'public_key', 'backup_id' );
		$entree = [];
		foreach ( $bs as $b ) {
			$modif                       = $opts['attestation'][ $b['id'] ] ?? [];
			[ $bytes, $sig ]             = $this->attester( $opts['attestation_de'][ $b['id'] ] ?? $b, $eph[ $b['id'] ], $modif );
			[ $index, $index_sig ]       = $opts['index'][ $b['id'] ] ?? [ (string) hex2bin( $b['index_bytes'] ), (string) hex2bin( $b['index_sig'] ) ];
			$entree[]                    = [ 'backup_id' => $b['id'], 'attestation' => bin2hex( $bytes ), 'attestation_signature' => bin2hex( $sig ), 'index' => bin2hex( $index ), 'index_signature' => bin2hex( $index_sig ), 'resealed' => $this->resceller( $opts['reseal_de'][ $b['id'] ] ?? $b, $eph[ $b['id'] ] ) ];
		}
		$pas             = 1;
		$res['etape']    = 'authorize';
		[ $r, $code ]    = self::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas, 'action' => 'authorize', 'authorize' => $entree ] );
		$res['pas']      = $pas;
		if ( null !== $code ) {
			return $res + [ 'refus_code' => $code ];
		}
		$res['rapport'] = $r;
		if ( 'authorize' === $jusqua ) {
			return $res;
		}
		$res['etape'] = 'fetch';
		for ( $tour = 0; $tour < 200 && [] !== (array) ( $r['needed'] ?? [] ); $tour++ ) {
			$urls = [];
			foreach ( array_slice( (array) $r['needed'], 0, (int) ( $opts['max_urls'] ?? 4 ) ) as $need ) {
				$b      = $this->sauvegardes[ $need['backup_id'] ];
				$seg    = $b['segments'][ $need['segment'] ];
				$url    = $this->s3->presign( 'GET', $seg['key'], isset( $seg['version_id'] ) ? [ 'versionId' => $seg['version_id'] ] : [] );
				$url    = isset( $opts['url'] ) ? ( $opts['url'] )( $url, $b, (int) $need['segment'], $tour ) : $url;
				$urls[] = [ 'backup_id' => $need['backup_id'], 'segment' => $need['segment'], 'url' => $url ];
			}
			++$pas;
			$d            = ms();
			[ $r, $code ] = self::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas, 'action' => 'fetch', 'urls' => $urls ] );
			$res['fetch_ms'] += ms() - $d;
			$res['pas']   = $pas;
			$res['pic']   = max( $res['pic'], memory_get_peak_usage( true ) );
			if ( null !== $code ) {
				return $res + [ 'refus_code' => $code, 'urls_envoyees' => count( $urls ) ];
			}
			$res['rapport'] = $r;
			if ( isset( $opts['apres_fetch'] ) && true === ( $opts['apres_fetch'] )( $pas, $r ) ) {
				return $res;
			}
		}
		if ( 'fetch' === $jusqua ) {
			return $res;
		}
		$res['etape'] = 'stage';
		for ( $tour = 0; $tour < 4000 && 'staged' !== ( $r['phase'] ?? '' ); $tour++ ) {
			++$pas;
			$d            = ms();
			[ $r, $code ] = self::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas, 'action' => 'stage' ] );
			$ecoule       = ms() - $d;
			$res['stage_ms'] += $ecoule;
			$res['slices'][]  = $ecoule;
			$res['pas']       = $pas;
			$res['pic']       = max( $res['pic'], memory_get_peak_usage( true ) );
			if ( null !== $code ) {
				return $res + [ 'refus_code' => $code ];
			}
			$res['rapport'] = $r;
			if ( isset( $opts['apres_stage'] ) && true === ( $opts['apres_stage'] )( $pas, $r ) ) {
				return $res;
			}
		}
		$res['total_ms'] = ms() - $t0;

		return $res;
	}
}

/** Empreinte du site (fichiers et tables), à exclusions écrites : la même avant et après une restauration à blanc. */
final class Empreinte {
	/** Exclusions : le dossier de travail du connecteur (c'est lui qui change), le connecteur monté, les caches. */
	public static function exclusions(): array {
		global $wpdb;
		$travail = WorkDir::relative_to( rtrim( str_replace( '\\', '/', ABSPATH ), '/' ) );

		return [ 'dossier de travail du connecteur : ' . ( $travail ?? '(hors du site)' ), 'wp-content/plugins/g2rd-connector (monté en lecture seule)', 'wp-content/cache', 'options g2rd_* , _transient*, _site_transient*, cron, recently_activated (état propre au connecteur ou à WP-Cron)' ];
	}

	/** @return array{fichiers: string, tables: string, nb_fichiers: int, nb_tables: int} */
	public static function calculer(): array {
		global $wpdb;
		$racine  = rtrim( str_replace( '\\', '/', ABSPATH ), '/' );
		$travail = (string) WorkDir::relative_to( $racine );
		$lignes  = [];
		$it      = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $racine, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $f ) {
			$rel = ltrim( substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $racine ) ), '/' );
			if ( str_starts_with( $rel, 'wp-content/plugins/g2rd-connector' ) || str_starts_with( $rel, 'wp-content/cache' ) || ( '' !== $travail && str_starts_with( $rel, $travail ) ) ) {
				continue;
			}
			$lignes[] = $rel . '|' . ( $f->isDir() ? 'd' : $f->getSize() . '|' . hash_file( 'sha256', $f->getPathname() ) ) . '|' . substr( sprintf( '%o', $f->getPerms() ), -4 );
		}
		sort( $lignes );
		$tables = [];
		foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $t ) {
			if ( $t === $wpdb->options ) {
				$rows = (array) $wpdb->get_results( "SELECT option_name, option_value FROM `{$t}` WHERE option_name NOT LIKE 'g2rd\\_%' AND option_name NOT LIKE '\\_transient%' AND option_name NOT LIKE '\\_site\\_transient%' AND option_name NOT IN ('cron','recently_activated') ORDER BY option_name", ARRAY_A );
				$tables[ $t ] = hash( 'sha256', (string) json_encode( $rows ) );
				continue;
			}
			$c            = (array) $wpdb->get_row( "CHECKSUM TABLE `{$t}`", ARRAY_A );
			$tables[ $t ] = (string) ( $c['Checksum'] ?? '?' );
		}
		ksort( $tables );

		return [ 'fichiers' => hash( 'sha256', implode( "\n", $lignes ) ), 'tables' => hash( 'sha256', (string) json_encode( $tables ) ), 'nb_fichiers' => count( $lignes ), 'nb_tables' => count( $tables ) ];
	}
}

require G2RD_CONNECTOR_DIR . 'tools/banc-restauration/scenarios.php';
