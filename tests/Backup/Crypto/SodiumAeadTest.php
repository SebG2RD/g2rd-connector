<?php
/**
 * XChaCha20-Poly1305 de Sodium (report scellé de la passe `db`, plan M4 R2-7 bis) : deux moteurs,
 * mêmes octets, altération toujours refusée.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Crypto;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\FormatError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class SodiumAeadTest extends TestCase {

	private const KEY = '000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f';

	private const NONCE = '404142434445464748494a4b4c4d4e4f5051525354555657';

	private static function natif(): Sodium {
		if ( ! extension_loaded( 'sodium' ) ) {
			self::markTestSkipped( 'Extension sodium absente : cas natifs non joués sur ce PHP.' );
		}
		return new Sodium( static fn (): bool => true, static fn (): bool => true );
	}

	private static function compat(): Sodium {
		\ParagonIE_Sodium_Compat::$disableFallbackForUnitTests = true;
		return new Sodium( static fn (): bool => false, static fn (): bool => true );
	}

	private static function bin( string $hex ): string {
		return (string) hex2bin( $hex );
	}

	public function test_aller_retour_natif(): void {
		$sodium = self::natif();
		$sealed = $sodium->aead_seal( self::bin( self::KEY ), self::bin( self::NONCE ), 'aad', 'clair du report' );

		self::assertSame( strlen( 'clair du report' ) + Sodium::AEAD_TAG_BYTES, strlen( $sealed ) );
		self::assertSame( 'clair du report', $sodium->aead_open( self::bin( self::KEY ), self::bin( self::NONCE ), 'aad', $sealed ) );
	}

	#[Group( 'sodium-compat' )]
	public function test_aller_retour_compat(): void {
		$sodium = self::compat();
		$sealed = $sodium->aead_seal( self::bin( self::KEY ), self::bin( self::NONCE ), 'aad', 'clair du report' );

		self::assertSame( 'clair du report', $sodium->aead_open( self::bin( self::KEY ), self::bin( self::NONCE ), 'aad', $sealed ) );
	}

	#[Group( 'sodium-compat' )]
	public function test_les_deux_moteurs_donnent_les_memes_octets_et_se_relisent(): void {
		$natif  = self::natif();
		$compat = self::compat();
		$args   = [ self::bin( self::KEY ), self::bin( self::NONCE ), 'données associées', str_repeat( 'SQL ', 300 ) ];

		$par_natif  = $natif->aead_seal( ...$args );
		$par_compat = $compat->aead_seal( ...$args );

		self::assertSame( bin2hex( $par_natif ), bin2hex( $par_compat ) );
		self::assertSame( $args[3], $compat->aead_open( $args[0], $args[1], $args[2], $par_natif ) );
		self::assertSame( $args[3], $natif->aead_open( $args[0], $args[1], $args[2], $par_compat ) );
	}

	/** @return array<string, array{0: string}> */
	public static function moteurs(): array {
		return [
			'natif'  => [ 'natif' ],
			'compat' => [ 'compat' ],
		];
	}

	#[DataProvider( 'moteurs' )]
	#[Group( 'sodium-compat' )]
	public function test_toute_alteration_est_refusee_sans_lever( string $moteur ): void {
		$sodium = 'natif' === $moteur ? self::natif() : self::compat();
		$key    = self::bin( self::KEY );
		$nonce  = self::bin( self::NONCE );
		$sealed = $sodium->aead_seal( $key, $nonce, 'aad', 'clair' );

		$un_bit = $sealed;
		$un_bit[0] = chr( ord( $un_bit[0] ) ^ 1 );
		$etiquette = $sealed;
		$etiquette[ strlen( $sealed ) - 1 ] = chr( ord( $etiquette[ strlen( $sealed ) - 1 ] ) ^ 1 );

		self::assertNull( $sodium->aead_open( $key, $nonce, 'aad', $un_bit ), 'un bit du chiffré' );
		self::assertNull( $sodium->aead_open( $key, $nonce, 'aad', $etiquette ), 'un bit de l\'étiquette' );
		self::assertNull( $sodium->aead_open( $key, $nonce, 'autre', $sealed ), 'données associées différentes' );
		self::assertNull( $sodium->aead_open( str_repeat( "\x01", 32 ), $nonce, 'aad', $sealed ), 'autre clé' );
		self::assertNull( $sodium->aead_open( $key, str_repeat( "\x02", 24 ), 'aad', $sealed ), 'autre nonce' );
		self::assertNull( $sodium->aead_open( $key, $nonce, 'aad', substr( $sealed, 0, -1 ) ), 'tronqué' );
		self::assertNull( $sodium->aead_open( $key, $nonce, 'aad', '' ), 'vide' );
		self::assertNull( $sodium->aead_open( $key, $nonce, 'aad', 'court' ), 'plus court que l\'étiquette' );
	}

	public function test_longueurs_de_cle_et_de_nonce_fausses_sont_une_erreur_de_programmation(): void {
		$sodium = self::compat();
		$this->expectException( \InvalidArgumentException::class );
		$sodium->aead_seal( 'trop court', self::bin( self::NONCE ), '', 'x' );
	}

	public function test_nonce_de_12_octets_refuse(): void {
		$sodium = self::compat();
		$this->expectException( \InvalidArgumentException::class );
		$sodium->aead_open( self::bin( self::KEY ), str_repeat( 'a', 12 ), '', str_repeat( 'b', 20 ) );
	}

	public function test_sans_moteur_la_panne_n_est_pas_un_refus_d_authenticite(): void {
		$sodium = new Sodium( static fn (): bool => false, static fn (): bool => false );
		try {
			$sodium->aead_seal( self::bin( self::KEY ), self::bin( self::NONCE ), '', 'x' );
			self::fail( 'FormatError attendue.' );
		} catch ( FormatError $e ) {
			self::assertSame( FormatError::CRYPTO_UNAVAILABLE, $e->reason() );
		}
		$this->expectException( FormatError::class );
		$sodium->aead_open( self::bin( self::KEY ), self::bin( self::NONCE ), '', str_repeat( 'b', 20 ) );
	}
}
