<?php
/**
 * Ouverture d'une clé de données rescellée vers la clé éphémère d'une restauration (plan M4,
 * R1-4) : vecteur partagé du service de clés, aller-retour, et refus d'une clé d'un autre
 * segment, d'une autre clé éphémère ou d'une clé qui ne tient pas l'engagement de l'en-tête.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Format;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\FormatError;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentHeader;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Format\SegmentWriter;
use G2RD\Connector\Tests\TestCase;

final class SegmentReaderResealedTest extends TestCase {

	public function test_le_rescelle_du_vecteur_s_ouvre_avec_la_cle_ephemere(): void {
		$v    = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-restore-vectors.json' ), true, 16, JSON_THROW_ON_ERROR )['reseal'];
		$hpke = new Hpke( new Sodium() );
		$aad  = (string) hex2bin( $v['backup_id'] ) . pack( 'N', $v['segment_index'] ) . pack( 'N', $v['site_key_version'] );
		$cle  = $hpke->open( (string) hex2bin( $v['ephemeral_secret'] ), (string) hex2bin( $v['enc'] ), SegmentReader::RESEAL_INFO, $aad, (string) hex2bin( $v['sealed_dek'] ) );
		self::assertSame( $v['data_key'], bin2hex( (string) $cle ) );
		self::assertSame( $v['ephemeral_public'], bin2hex( ( new Sodium() )->x25519_base( (string) hex2bin( $v['ephemeral_secret'] ) ) ) );
	}

	public function test_aller_retour_ecrit_pour_le_site_puis_rescelle_vers_la_cle_ephemere(): void {
		[ $octets, $clair, $ephemere, $enc, $scelle ] = $this->segment_rescelle( 'contenu du site, en clair' );
		$livre = '';
		$lu    = $this->lecteur()->decrypt_resealed(
			self::flux( $octets ),
			$ephemere,
			$enc,
			$scelle,
			static function ( string $bloc ) use ( &$livre ): void {
				$livre .= $bloc;
			}
		);
		self::assertSame( $clair, $livre );
		self::assertSame( strlen( $octets ), $lu['bytes'] );
		self::assertSame( 1, $lu['header']->segment_index() );
	}

	public function test_une_cle_rescellee_pour_un_autre_segment_ne_s_ouvre_pas(): void {
		[ $octets, , $ephemere ] = $this->segment_rescelle( 'a' );
		[ , , , $enc_autre, $scelle_autre ] = $this->segment_rescelle( 'b', $ephemere, 2 );
		$this->assert_refus( FormatError::SEAL_OPEN_FAILED, fn () => $this->lecteur()->decrypt_resealed( self::flux( $octets ), $ephemere, $enc_autre, $scelle_autre, static function (): void {} ) );
	}

	public function test_une_autre_cle_ephemere_ne_s_ouvre_pas(): void {
		[ $octets, , , $enc, $scelle ] = $this->segment_rescelle( 'a' );
		$this->assert_refus( FormatError::SEAL_OPEN_FAILED, fn () => $this->lecteur()->decrypt_resealed( self::flux( $octets ), random_bytes( 32 ), $enc, $scelle, static function (): void {} ) );
	}

	public function test_une_cle_qui_ne_tient_pas_l_engagement_est_refusee_sans_rien_livrer(): void {
		// Le service rescelle une autre clé sous les bonnes données associées : HPKE s'ouvre,
		// l'engagement de l'en-tête la refuse avant tout bloc.
		[ $octets, , $ephemere ] = $this->segment_rescelle( 'a' );
		$sodium = new Sodium();
		$entete = SegmentHeader::parse( substr( $octets, 0, SegmentHeader::BYTES ) );
		$aad    = $entete->backup_id() . pack( 'N', $entete->segment_index() ) . pack( 'N', $entete->site_key_version() );
		$faux   = ( new Hpke( $sodium ) )->seal( $sodium->x25519_base( $ephemere ), SegmentReader::RESEAL_INFO, $aad, random_bytes( 32 ) );
		$livre  = false;
		$this->assert_refus(
			FormatError::KEY_COMMITMENT_MISMATCH,
			fn () => $this->lecteur()->decrypt_resealed(
				self::flux( $octets ),
				$ephemere,
				$faux['enc'],
				$faux['ciphertext'],
				static function () use ( &$livre ): void {
					$livre = true;
				}
			)
		);
		self::assertFalse( $livre );
	}

	public function test_la_cle_d_origine_du_site_ne_s_ouvre_pas_comme_un_rescelle(): void {
		// info « g2bk-v1/dek » et aad = préfixe : jamais accepté par l'ouverture d'un rescelle.
		$sodium = new Sodium();
		$secret = random_bytes( 32 );
		$octets = $this->segment( 'a', $sodium->x25519_base( $secret ), 0 );
		$entete = SegmentHeader::parse( substr( $octets, 0, SegmentHeader::BYTES ) );
		$this->assert_refus( FormatError::SEAL_OPEN_FAILED, fn () => $this->lecteur()->open_resealed_key( $entete, $secret, $entete->enc(), $entete->sealed_dek() ) );
	}

	private function lecteur(): SegmentReader {
		return new SegmentReader( new Hpke( new Sodium() ) );
	}

	/**
	 * Segment écrit pour une clé de site neuve, puis sa clé de données rescellée vers une clé
	 * éphémère, comme le fait le service de clés.
	 *
	 * @return array{0: string, 1: string, 2: string, 3: string, 4: string} segment, clair, secret éphémère, enc, clé rescellée.
	 */
	private function segment_rescelle( string $clair, ?string $ephemere = null, int $segment_index = 1 ): array {
		$sodium      = new Sodium();
		$hpke        = new Hpke( $sodium );
		$site_secret = random_bytes( 32 );
		$ephemere    = $ephemere ?? random_bytes( 32 );
		$octets      = $this->segment( $clair, $sodium->x25519_base( $site_secret ), $segment_index );
		$entete      = SegmentHeader::parse( substr( $octets, 0, SegmentHeader::BYTES ) );
		$dek         = $this->lecteur()->open_key( $entete, $site_secret );
		$aad         = $entete->backup_id() . pack( 'N', $entete->segment_index() ) . pack( 'N', $entete->site_key_version() );
		$scelle      = $hpke->seal( $sodium->x25519_base( $ephemere ), SegmentReader::RESEAL_INFO, $aad, $dek );
		return [ $octets, $clair, $ephemere, $scelle['enc'], $scelle['ciphertext'] ];
	}

	private function segment( string $clair, string $site_public, int $segment_index ): string {
		$flux     = fopen( 'php://memory', 'w+b' );
		$ecrivain = new SegmentWriter( new Hpke( new Sodium() ) );
		$ecrivain->begin( $flux, SegmentHeader::SUITE_GCM, random_bytes( 16 ), $segment_index, SegmentHeader::KIND_FILES, 1, 1024, $site_public );
		$ecrivain->write( $clair );
		$ecrivain->finish();
		rewind( $flux );
		return (string) stream_get_contents( $flux );
	}

	/** @return resource */
	private static function flux( string $octets ) {
		$flux = fopen( 'php://memory', 'w+b' );
		fwrite( $flux, $octets );
		rewind( $flux );
		return $flux;
	}

	private function assert_refus( string $code, \Closure $appel ): void {
		try {
			$appel();
			self::fail( 'Refus attendu : ' . $code );
		} catch ( FormatError $e ) {
			self::assertSame( $code, $e->reason() );
		}
	}
}
