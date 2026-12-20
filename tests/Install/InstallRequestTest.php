<?php
/**
 * Validation de la charge utile de install_plugin_url / install_theme_url.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\InstallRequest;

final class InstallRequestTest extends InstallTestCase {

	private const SHA = 'ABCDEF0123456789abcdef0123456789abcdef0123456789abcdef0123456789';

	/**
	 * @param array<string, mixed> $overrides
	 * @return array<string, mixed>
	 */
	private static function payload( array $overrides = [] ): array {
		return array_merge(
			[
				'url'       => 'https://github.com/acme/premium/releases/download/v1/premium.zip',
				'sha256'    => self::SHA,
				'activate'  => false,
				'max_bytes' => 1000,
			],
			$overrides
		);
	}

	private static function assert_refused( string $code, callable $action ): void {
		try {
			$action();
			self::fail( 'Refus attendu : ' . $code );
		} catch ( InstallRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
		}
	}

	public function test_charge_valide_normalisee(): void {
		$request = InstallRequest::from_payload( InstallRequest::TYPE_PLUGIN, self::payload( [ 'slug' => 'premium' ] ) );

		self::assertSame( 'plugin', $request->type );
		self::assertSame( strtolower( self::SHA ), $request->sha256 );
		self::assertSame( 1000, $request->max_bytes );
		self::assertSame( 'premium', $request->slug );
		self::assertFalse( $request->activate );
		self::assertNull( $request->trusted_hosts );
	}

	public function test_taille_absente_ou_trop_grande_ramenee_au_plafond(): void {
		$sans = self::payload();
		unset( $sans['max_bytes'] );
		self::assertSame( InstallRequest::MAX_BYTES_CAP, InstallRequest::from_payload( 'plugin', $sans )->max_bytes );
		self::assertSame( InstallRequest::MAX_BYTES_CAP, InstallRequest::from_payload( 'plugin', self::payload( [ 'max_bytes' => PHP_INT_MAX ] ) )->max_bytes );
	}

	public function test_activation_seulement_sur_true_strict(): void {
		self::assertTrue( InstallRequest::from_payload( 'theme', self::payload( [ 'activate' => true ] ) )->activate );
		self::assertFalse( InstallRequest::from_payload( 'theme', self::payload( [ 'activate' => 'yes' ] ) )->activate );
		self::assertFalse( InstallRequest::from_payload( 'theme', self::payload( [ 'activate' => 1 ] ) )->activate );
	}

	public function test_slug_vide_vaut_absent(): void {
		self::assertNull( InstallRequest::from_payload( 'plugin', self::payload( [ 'slug' => '' ] ) )->slug );
	}

	public function test_liste_d_hotes_de_la_plateforme_lue_en_minuscules(): void {
		$request = InstallRequest::from_payload( 'plugin', self::payload( [ 'trusted_hosts' => [ 'GitHub.com', 42, 'objects.githubusercontent.com.' ] ] ) );
		self::assertSame( [ 'github.com', 'objects.githubusercontent.com' ], $request->trusted_hosts );
	}

	/**
	 * @return array<string, array{0: array<string, mixed>}>
	 */
	public static function charges_invalides(): array {
		return [
			'url absente'             => [ [ 'url' => null ] ],
			'url non texte'           => [ [ 'url' => [ 'https://github.com/x.zip' ] ] ],
			'url sans hôte'           => [ [ 'url' => 'https:///x.zip' ] ],
			'url trop longue'         => [ [ 'url' => 'https://github.com/' . str_repeat( 'a', 2100 ) ] ],
			'empreinte absente'       => [ [ 'sha256' => null ] ],
			'empreinte trop courte'   => [ [ 'sha256' => 'abc' ] ],
			'empreinte non hexa'      => [ [ 'sha256' => str_repeat( 'g', 64 ) ] ],
			'taille nulle'            => [ [ 'max_bytes' => 0 ] ],
			'taille négative'         => [ [ 'max_bytes' => -5 ] ],
			'taille texte'            => [ [ 'max_bytes' => '1000' ] ],
			'slug avec barre'         => [ [ 'slug' => 'a/b' ] ],
			'slug remontée'           => [ [ 'slug' => 'a..b' ] ],
			'slug point initial'      => [ [ 'slug' => '.hidden' ] ],
			'slug non texte'          => [ [ 'slug' => 12 ] ],
			'liste d’hôtes non liste' => [ [ 'trusted_hosts' => 'github.com' ] ],
		];
	}

	/**
	 * @dataProvider charges_invalides
	 * @param array<string, mixed> $overrides
	 */
	public function test_charge_invalide_refusee( array $overrides ): void {
		self::assert_refused( InstallRefused::INVALID_REQUEST, static fn () => InstallRequest::from_payload( 'plugin', self::payload( $overrides ) ) );
	}

	public function test_type_inconnu_est_une_erreur_de_programmation(): void {
		$this->expectException( \InvalidArgumentException::class );
		InstallRequest::from_payload( 'core', self::payload() );
	}

	public function test_message_de_refus_explicite_et_code_stable(): void {
		$refus = new InstallRefused( InstallRefused::INVALID_REQUEST );
		$issue = $refus->outcome();

		self::assertSame( 'failed', $issue['status'] );
		self::assertSame( 'install_invalid_request', $issue['error_code'] );
		self::assertStringContainsString( 'Rien n’a été installé', $issue['error'] );
		self::assertStringContainsString( 'Action :', $issue['error'] );
		foreach ( InstallRefused::CODES as $code ) {
			self::assertMatchesRegularExpression( '/^[a-z_]{1,64}$/D', $code, 'Code lisible par la plateforme' );
			self::assertStringContainsString( 'Cause probable', ( new InstallRefused( $code ) )->getMessage() );
			// La plateforme requalifie en « connecteur trop ancien » tout texte qui contient l'un des deux.
			self::assertStringNotContainsString( 'HTTP 400', ( new InstallRefused( $code ) )->getMessage() );
			self::assertStringNotContainsStringIgnoringCase( 'unknown', ( new InstallRefused( $code ) )->getMessage() );
		}
	}
}
