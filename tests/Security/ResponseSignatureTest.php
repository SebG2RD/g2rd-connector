<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\Security;

use G2RD\Connector\Security\KeyDerivation;
use G2RD\Connector\Security\ResponseSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Signature des réponses de GET /snapshot (preuve d'adresse, 1.19). Classe pure : pas
 * de Brain Monkey ici.
 *
 * Les vecteurs (tests/fixtures/response-signature-vectors.json) ont été calculés par une
 * implémentation .NET indépendante, pas par le code testé ; le manager (lot M2a) rejoue
 * le même fichier, copié à l'octet.
 */
final class ResponseSignatureTest extends TestCase {

	private const VECTORS = __DIR__ . '/../fixtures/response-signature-vectors.json';

	/**
	 * @return iterable<string, array{array{name: string, site_token: string, method: string, route: string, status: int, timestamp: string, nonce: string, body: string, body_sha256: string, signature: string, header_value: string}}>
	 */
	public static function shared_vectors(): iterable {
		$json = json_decode( (string) file_get_contents( self::VECTORS ), true, 16, JSON_THROW_ON_ERROR );
		foreach ( $json['vectors'] as $vector ) {
			yield $vector['name'] => [ $vector ];
		}
	}

	/**
	 * @param array{name: string, site_token: string, method: string, route: string, status: int, timestamp: string, nonce: string, body: string, body_sha256: string, signature: string, header_value: string} $vector
	 */
	#[DataProvider( 'shared_vectors' )]
	public function test_les_vecteurs_independants_sont_reproduits_a_l_octet( array $vector ): void {
		self::assertSame( $vector['body_sha256'], hash( 'sha256', $vector['body'] ) );
		self::assertSame(
			$vector['signature'],
			ResponseSignature::sign( $vector['site_token'], $vector['method'], $vector['route'], $vector['status'], $vector['timestamp'], $vector['nonce'], $vector['body'] )
		);
		self::assertSame(
			$vector['header_value'],
			ResponseSignature::header_value( $vector['site_token'], $vector['method'], $vector['route'], $vector['status'], $vector['timestamp'], $vector['nonce'], $vector['body'] )
		);
	}

	public function test_le_fichier_couvre_les_quatre_cas_du_contrat(): void {
		self::assertSame(
			[ 'snapshot_minimal', 'snapshot_utf8_autre_jeton', 'snapshot_echappements_wp_json_encode', 'corps_vide_jeton_vide' ],
			array_keys( iterator_to_array( self::shared_vectors() ) )
		);
	}

	/**
	 * Le fichier est la copie à l'octet de celui du manager. Comparé quand le dépôt du
	 * manager est cloné à côté de celui-ci ; ignoré sinon (CI, copies de travail).
	 */
	public function test_le_fichier_est_celui_du_manager(): void {
		$manager = dirname( __DIR__, 2 ) . '/../G2RD_manager_projet/backend/tests/fixtures/response-signature-vectors.json';
		if ( ! is_file( $manager ) ) {
			self::markTestSkipped( 'Dépôt du manager absent à côté de celui-ci.' );
		}

		self::assertFileEquals( $manager, self::VECTORS );
	}

	public function test_la_chaine_signee_suit_le_contrat(): void {
		self::assertSame(
			"v1-response\nGET\n/g2rd/v1/snapshot\n200\n1789000000\nabc\n" . hash( 'sha256', '{}' ),
			ResponseSignature::canonical( 'get', '/g2rd/v1/snapshot', 200, '1789000000', 'abc', '{}' )
		);
	}

	/** Clé propre aux réponses : une signature de requête ne vaut jamais signature de réponse. */
	public function test_la_cle_est_celle_du_contexte_des_reponses(): void {
		self::assertSame( 'g2rd-response-v1', ResponseSignature::KEY_CONTEXT );
		self::assertSame(
			hash_hmac( 'sha256', ResponseSignature::canonical( 'GET', '/r', 200, '1', 'n', '' ), KeyDerivation::derive( 'jeton', KeyDerivation::CONTEXT_RESPONSE ) ),
			ResponseSignature::sign( 'jeton', 'GET', '/r', 200, '1', 'n', '' )
		);
		self::assertNotSame(
			ResponseSignature::sign( 'jeton', 'GET', '/r', 200, '1', 'n', '' ),
			hash_hmac( 'sha256', ResponseSignature::canonical( 'GET', '/r', 200, '1', 'n', '' ), KeyDerivation::derive( 'jeton', KeyDerivation::CONTEXT_SIGN ) )
		);
	}
}
