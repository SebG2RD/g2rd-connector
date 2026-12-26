<?php
/**
 * Contrôle de l'attestation de restauration v1 (plan M4, R1-3), sur le vecteur partagé
 * backup-restore-vectors.json (identique à l'octet à celui du service de clés et de la plateforme).
 * Les refus d'une attestation bien signée mais fautive emploient une clé de service propre à
 * l'essai, passée comme seule clé épinglée.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Restore\RestoreAttestation;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\TestCase;

final class RestoreAttestationTest extends TestCase {

	/** 2026-12-20T03:00:00Z, `signatures_date` du vecteur. */
	private const SIGNATURES_AT = 1797735600;

	/** 2026-12-24T10:00:00Z et 2026-12-24T16:00:00Z, `issued_at` et `expires_at` du vecteur. */
	private const ISSUED_AT = 1798106400;

	private const EXPIRES_AT = 1798128000;

	/** @var array<string, mixed> */
	private array $v;

	/** Paire Ed25519 d'un faux service propre à l'essai (sodium). */
	private string $paire = '';

	protected function setUp(): void {
		parent::setUp();
		$this->v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-restore-vectors.json' ), true, 16, JSON_THROW_ON_ERROR );
	}

	/** @return array{tenant_ref: string, site_ref: string, backup_id: string, ephemeral_public_key: string} */
	private function attendu(): array {
		return [
			'tenant_ref'           => '4aee4529e217d9e1651b6e1e72592095',
			'site_ref'             => 'a5249f70814246f98358a6f092664dcb',
			'backup_id'            => '8985695e536befd8b249c869f62ee42b',
			'ephemeral_public_key' => $this->v['reseal']['ephemeral_public'],
		];
	}

	/**
	 * @param array<string, string>|null $attendu
	 * @param list<string>|null          $cles
	 * @return array{attestation: array<string, mixed>, index: array<string, mixed>}
	 */
	private function verifier( ?array $attendu = null, ?int $now = null, ?string $index = null, ?array $cles = null, ?string $octets = null, ?string $signature = null ): array {
		return RestoreAttestation::verify(
			$octets ?? (string) hex2bin( $this->v['attestation']['bytes_hex'] ),
			$signature ?? (string) hex2bin( $this->v['attestation']['signature'] ),
			$cles ?? [ (string) hex2bin( $this->v['service_public_key'] ) ],
			$attendu ?? $this->attendu(),
			(string) hex2bin( $index ?? $this->v['index']['bytes_hex'] ),
			(string) hex2bin( $this->v['index']['signature'] ),
			new Sodium(),
			$now ?? (int) $this->v['now_valide']
		);
	}

	/** Octets canoniques du vecteur. */
	private function canon(): string {
		return (string) hex2bin( $this->v['attestation']['bytes_hex'] );
	}

	/** Octets du vecteur avec un champ changé, réencodés à la forme canonique. */
	private function avec( string $champ, mixed $valeur ): string {
		$a           = json_decode( $this->canon(), true, 2, JSON_THROW_ON_ERROR );
		$a[ $champ ] = $valeur;
		return (string) json_encode( $a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}

	/**
	 * Vérifie des octets signés par le faux service de l'essai, seule clé épinglée.
	 *
	 * @return array{attestation: array<string, mixed>, index: array<string, mixed>}
	 */
	private function verifier_signe( string $octets, ?int $now = null ): array {
		if ( '' === $this->paire ) {
			$this->paire = sodium_crypto_sign_keypair();
		}
		$signature = sodium_crypto_sign_detached( RestoreAttestation::DOMAIN . $octets, sodium_crypto_sign_secretkey( $this->paire ) );
		return $this->verifier( now: $now, cles: [ sodium_crypto_sign_publickey( $this->paire ) ], octets: $octets, signature: $signature );
	}

	public function test_le_vecteur_est_accepte_et_rend_les_segments_de_l_index(): void {
		$lu = $this->verifier();
		self::assertSame( 'clean', $lu['attestation']['analysis'] );
		self::assertSame( 4, $lu['attestation']['segments'] );
		self::assertCount( 4, $lu['index']['segments'] );
		self::assertSame( $lu['attestation']['backup_id'], $lu['index']['backup_id'] );
	}

	public function test_l_origine_de_lecture_attestee_est_rendue(): void {
		// M2 : c'est elle, et non la charge de la plateforme, que le téléchargement imposera (R2).
		$lu = $this->verifier();
		self::assertSame( [ 's3.fr-par.scw.cloud', 443, 'g2rd-backups-test' ], [ $lu['attestation']['read_host'], $lu['attestation']['read_port'], $lu['attestation']['read_bucket'] ] );
	}

	public function test_la_signature_du_faux_service_de_l_essai_est_acceptee(): void {
		// Témoin des essais qui suivent : un refus vient du champ changé, pas de la clé de l'essai.
		self::assertSame( 'clean', $this->verifier_signe( $this->canon() )['attestation']['analysis'] );
	}

	public function test_sans_cle_epinglee_tout_est_refuse(): void {
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier( cles: [] ) );
	}

	public function test_une_signature_d_une_autre_cle_est_refusee(): void {
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier( cles: [ sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) ] ) );
	}

	public function test_une_signature_tronquee_est_refusee(): void {
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier( signature: substr( (string) hex2bin( $this->v['attestation']['signature'] ), 0, 63 ) ) );
	}

	public function test_un_autre_site_une_autre_agence_une_autre_demande_sont_refuses(): void {
		foreach ( [ 'tenant_ref' => 32, 'site_ref' => 32, 'backup_id' => 32, 'ephemeral_public_key' => 64 ] as $champ => $longueur ) {
			$autre           = $this->attendu();
			$autre[ $champ ] = str_repeat( '0', $longueur );
			$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier( attendu: $autre ), $champ );
		}
	}

	public function test_l_echeance_est_exclue(): void {
		self::assertSame( 'clean', $this->verifier( now: self::EXPIRES_AT - 1 )['attestation']['analysis'] );
		$this->assert_refus( RestoreRefused::ATTESTATION_EXPIRED, fn () => $this->verifier( now: self::EXPIRES_AT ) );
		$this->assert_refus( RestoreRefused::ATTESTATION_EXPIRED, fn () => $this->verifier( now: self::EXPIRES_AT + 86400 ) );
	}

	public function test_une_emission_au_plus_cinq_minutes_dans_le_futur(): void {
		self::assertSame( 'clean', $this->verifier( now: self::ISSUED_AT - 300 )['attestation']['analysis'] );
		$this->assert_refus( RestoreRefused::ATTESTATION_EXPIRED, fn () => $this->verifier( now: self::ISSUED_AT - 301 ) );
	}

	public function test_bases_de_signatures_de_plus_de_sept_jours_refusees(): void {
		self::assertTrue( RestoreAttestation::signatures_fresh( '2026-12-20T03:00:00Z', self::SIGNATURES_AT + RestoreAttestation::MAX_SIGNATURES_AGE ) );
		self::assertFalse( RestoreAttestation::signatures_fresh( '2026-12-20T03:00:00Z', self::SIGNATURES_AT + RestoreAttestation::MAX_SIGNATURES_AGE + 1 ) );
		self::assertFalse( RestoreAttestation::signatures_fresh( '2026-12-20T03:00:00Z', self::SIGNATURES_AT - 301 ), 'date dans le futur' );
		self::assertFalse( RestoreAttestation::signatures_fresh( '2026-02-30T03:00:00Z', self::SIGNATURES_AT ), 'date impossible' );
		// Par verify() : bases du 16/12 à 23:59:59, plus de 7 jours avant now_valide (24/12 11:00).
		$this->assert_refus( RestoreRefused::NOT_CLEAN, fn () => $this->verifier_signe( $this->avec( 'signatures_date', '2026-12-16T23:59:59Z' ) ) );
	}

	public function test_un_verdict_autre_que_clean_meme_signe_est_refuse(): void {
		foreach ( [ 'infected', 'suspicious', 'not_analyzed', 'Clean' ] as $verdict ) {
			$this->assert_refus( RestoreRefused::NOT_CLEAN, fn () => $this->verifier_signe( $this->avec( 'analysis', $verdict ) ), $verdict );
		}
	}

	public function test_un_index_different_est_refuse_avant_toute_lecture(): void {
		$index = bin2hex( str_replace( '"type":"full"', '"type":"incremental"', (string) hex2bin( $this->v['index']['bytes_hex'] ) ) );
		self::assertNotSame( $this->v['index']['bytes_hex'], $index, 'remplacement sans effet : essai à revoir' );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->verifier( index: $index ) );
	}

	public function test_un_index_signe_par_une_autre_cle_que_celle_attestee_est_refuse(): void {
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->verifier_signe( $this->avec( 'signing_public_key', bin2hex( sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) ) ) ) );
	}

	public function test_un_index_qui_ne_correspond_pas_aux_champs_attestes_est_refuse(): void {
		foreach ( [ [ 'segments', 3 ], [ 'segments', 5 ], [ 'site_key_version', 2 ] ] as [ $champ, $valeur ] ) {
			$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $this->verifier_signe( $this->avec( $champ, $valeur ) ), $champ );
		}
	}

	public function test_un_octet_de_l_attestation_change_est_refuse(): void {
		$octets     = $this->canon();
		$octets[10] = 'x' === $octets[10] ? 'y' : 'x';
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier( octets: $octets ) );
	}

	public function test_une_origine_mal_formee_meme_signee_est_refusee(): void {
		$cas = [
			[ 'read_host', '10.0.0.1' ],
			[ 'read_host', 'S3.example.com' ],
			[ 'read_host', 'localhost' ],
			[ 'read_host', 'a..b.fr' ],
			[ 'read_host', 's3.fr-par.scw.cloud.' ],
			[ 'read_port', 0 ],
			[ 'read_port', 65536 ],
			[ 'read_port', '443' ],
			[ 'read_bucket', 'UN_BUCKET' ],
			[ 'read_bucket', 'ab' ],
			[ 'read_bucket', 'a..b' ],
			[ 'read_bucket', '192.168.0.1' ],
		];
		foreach ( $cas as [ $champ, $valeur ] ) {
			$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $this->avec( $champ, $valeur ) ), $champ . '=' . $valeur );
		}
	}

	public function test_une_date_impossible_meme_signee_est_refusee(): void {
		$cas = [
			[ 'signatures_date', '2026-13-45T99:99:99Z' ],
			[ 'signatures_date', '2026-02-30T03:00:00Z' ],
			[ 'issued_at', '2026-12-24T24:00:00Z' ],
			[ 'expires_at', '2026-12-24T16:00:60Z' ],
			[ 'issued_at', '2026-12-24 10:00:00Z' ],
			[ 'issued_at', '2026-12-24T10:00:00+00:00' ],
		];
		foreach ( $cas as [ $champ, $valeur ] ) {
			$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $this->avec( $champ, $valeur ) ), $champ . '=' . $valeur );
		}
	}

	public function test_la_duree_de_validite_est_bornee_a_six_heures(): void {
		// Le vecteur dure exactement MAX_VALIDITY_SECONDS (6 h) : accepté plus haut. Une seconde de plus est refusée.
		self::assertSame( 21600, RestoreAttestation::MAX_VALIDITY_SECONDS );
		self::assertSame( RestoreAttestation::MAX_VALIDITY_SECONDS, self::EXPIRES_AT - self::ISSUED_AT );
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $this->avec( 'expires_at', '2026-12-24T16:00:01Z' ) ) );
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $this->avec( 'expires_at', '2026-12-25T10:00:00Z' ) ) );
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $this->avec( 'expires_at', '2026-12-24T10:00:00Z' ) ), 'durée nulle' );
	}

	public function test_une_forme_non_canonique_meme_signee_est_refusee(): void {
		$canon = $this->canon();
		$cas   = [
			'clé en double'  => substr( str_replace( '"analysis":"clean"', '"analysis":"infected"', $canon ), 0, -1 ) . ',"analysis":"clean"}',
			'espace ajouté'  => preg_replace( '/,/', ', ', $canon, 1 ),
			'clé en trop'    => substr( $canon, 0, -1 ) . ',"extra":1}',
			'clé manquante'  => (string) json_encode( array_diff_key( json_decode( $canon, true ), [ 'verifier_key_id' => true ] ), JSON_UNESCAPED_SLASHES ),
			'ordre changé'   => (string) json_encode( array_reverse( json_decode( $canon, true ) ), JSON_UNESCAPED_SLASHES ),
			'nombre décimal' => str_replace( '"v":1,', '"v":1.0,', $canon ),
			'barre échappée' => str_replace( '"site_ref"', '"site\/ref"', $canon ),
		];
		foreach ( $cas as $nom => $octets ) {
			self::assertNotSame( $canon, $octets, $nom . ' : essai sans effet' );
			$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( (string) $octets ), $nom );
		}
	}

	public function test_une_taille_hors_bornes_est_refusee(): void {
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( str_repeat( ' ', RestoreAttestation::MAX_BYTES + 1 ) ) );
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( '' ) );
	}

	public function test_un_json_qui_n_est_pas_un_objet_est_refuse(): void {
		foreach ( [ '[1,2]', '"chaine"', '{"v":{"x":1}}', 'null' ] as $octets ) {
			$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $this->verifier_signe( $octets ), $octets );
		}
	}

	private function assert_refus( string $code, \Closure $appel, string $cas = '' ): void {
		try {
			$appel();
			self::fail( 'Refus attendu : ' . $code . ' ' . $cas );
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code(), $cas );
		}
	}
}
