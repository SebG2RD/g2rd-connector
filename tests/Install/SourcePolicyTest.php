<?php
/**
 * Règles de la source d'une installation par URL : schéma, identifiants, port, hôte, adresses.
 * Résolution DNS simulée : aucun appel réseau.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Filters;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\InstallRequest;
use G2RD\Connector\Install\SourcePolicy;

final class SourcePolicyTest extends InstallTestCase {

	/**
	 * @param array<string, list<string>> $dns Adresses rendues par hôte (public par défaut).
	 */
	private static function policy( array $dns = [], ?array $hosts = null ): SourcePolicy {
		return new SourcePolicy(
			$hosts ?? SourcePolicy::DEFAULT_HOSTS,
			static fn ( string $host ): array => $dns[ $host ] ?? [ '140.82.121.3' ]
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

	public function test_url_github_acceptee(): void {
		self::policy()->assert_allowed( 'https://github.com/acme/p/releases/download/v1/p.zip' );
		self::policy()->assert_allowed( 'https://GitHub.com:443/acme/p.zip' );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function urls_refusees(): array {
		return [
			'schéma http'              => [ 'http://github.com/acme/p.zip' ],
			'schéma ftp'               => [ 'ftp://github.com/acme/p.zip' ],
			'identifiants'             => [ 'https://user:pass@github.com/acme/p.zip' ],
			'utilisateur seul'         => [ 'https://user@github.com/acme/p.zip' ],
			'port non standard'        => [ 'https://github.com:8443/acme/p.zip' ],
			'port 80'                  => [ 'https://github.com:80/acme/p.zip' ],
			'hôte hors liste'          => [ 'https://evil.example/p.zip' ],
			'hôte qui imite'           => [ 'https://github.com.evil.example/p.zip' ],
			'sous-domaine non listé'   => [ 'https://api.github.com/p.zip' ],
			'ip v4 littérale'          => [ 'https://140.82.121.3/p.zip' ],
			'ip v6 littérale'          => [ 'https://[2606:50c0:8000::153]/p.zip' ],
			'métadonnées nuage'        => [ 'https://169.254.169.254/latest/meta-data' ],
			'localhost'                => [ 'https://localhost/p.zip' ],
			'antislash'                => [ 'https://github.com\\@evil.example/p.zip' ],
			'espace'                   => [ 'https://github.com/acme/p .zip' ],
			'retour à la ligne'        => [ "https://github.com/acme/p.zip\n" ],
			'caractère nul'            => [ "https://github.com/acme/p\0.zip" ],
		];
	}

	/**
	 * @dataProvider urls_refusees
	 */
	public function test_source_refusee( string $url ): void {
		self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => self::policy()->assert_allowed( $url ) );
	}

	public function test_ip_v4_ou_localhost_refuses_meme_si_ajoutes_a_la_liste(): void {
		$policy = self::policy( [], [ '127.0.0.1', 'localhost', '10.0.0.5' ] );
		foreach ( [ 'https://127.0.0.1/p.zip', 'https://localhost/p.zip', 'https://10.0.0.5/p.zip' ] as $url ) {
			self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => $policy->assert_allowed( $url ) );
		}
	}

	/**
	 * @return array<string, array{0: list<string>}>
	 */
	public static function resolutions_internes(): array {
		return [
			'privée 10/8'           => [ [ '10.1.2.3' ] ],
			'privée 192.168'        => [ [ '192.168.1.10' ] ],
			'privée 172.16'         => [ [ '172.20.0.1' ] ],
			'boucle locale'         => [ [ '127.0.0.1' ] ],
			'lien local métadonnées' => [ [ '169.254.169.254' ] ],
			'partagée 100.64'       => [ [ '100.64.0.7' ] ],
			'zéro'                  => [ [ '0.0.0.0' ] ],
			'multidiffusion'        => [ [ '224.0.0.1' ] ],
			'v6 boucle'             => [ [ '::1' ] ],
			'v6 lien local'         => [ [ 'fe80::1' ] ],
			'v6 unique locale'      => [ [ 'fd12:3456::1' ] ],
			'v6 v4 mappée'          => [ [ '::ffff:127.0.0.1' ] ],
			'v6 nat64'              => [ [ '64:ff9b::a00:1' ] ],
			// Plages décidées sur les octets (inet_pton), pas par filter_var dont les plages
			// IPv6 changent entre PHP 8.1 et 8.4.
			'v6 nat64 local'        => [ [ '64:ff9b:1::a00:1' ] ],
			'v6 6to4 publique'      => [ [ '2002:8c52:7903::1' ] ],
			'v6 6to4 privée'        => [ [ '2002:a00:1::1' ] ],
			'v6 site local'         => [ [ 'fec0::1' ] ],
			'v6 rebut 100::/64'     => [ [ '100::1' ] ],
			'v6 teredo'             => [ [ '2001:0:4136:e378:8000:63bf:3fff:fdd2' ] ],
			'v6 documentation'      => [ [ '2001:db8::1' ] ],
			'v6 multidiffusion'     => [ [ 'ff02::1' ] ],
			'v6 v4 mappée privée'   => [ [ '::ffff:10.0.0.1' ] ],
			'v6 v4 mappée métadonnées' => [ [ '::ffff:169.254.169.254' ] ],
			'v6 v4 compatible privée' => [ [ '::10.0.0.1' ] ],
			'v6 v4 compatible partagée' => [ [ '::100.64.0.7' ] ],
			'v6 non spécifiée'      => [ [ '::' ] ],
			'une publique une privée' => [ [ '140.82.121.3', '10.0.0.1' ] ],
			'adresse illisible'     => [ [ 'pas-une-ip' ] ],
		];
	}

	/**
	 * @dataProvider resolutions_internes
	 * @param list<string> $addresses
	 */
	public function test_hote_resolu_vers_une_adresse_non_publique_refuse( array $addresses ): void {
		$policy = self::policy( [ 'github.com' => $addresses ] );
		self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => $policy->assert_allowed( 'https://github.com/p.zip' ) );
	}

	public function test_hote_introuvable_echec_de_telechargement(): void {
		$policy = self::policy( [ 'github.com' => [] ] );
		self::assert_refused( InstallRefused::DOWNLOAD_FAILED, static fn () => $policy->assert_allowed( 'https://github.com/p.zip' ) );
	}

	public function test_adresses_publiques_v4_et_v6_acceptees(): void {
		$addresses = self::policy( [ 'github.com' => [ '140.82.121.3', '2606:50c0:8000::153' ] ] )->assert_allowed( 'https://github.com/p.zip' );

		self::assertSame( [ '140.82.121.3', '2606:50c0:8000::153' ], $addresses, 'adresses validées rendues pour l’épinglage' );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function ipv6_non_publiques(): array {
		return [
			'boucle'                => [ '::1' ],
			'non spécifiée'         => [ '::' ],
			'lien local'            => [ 'fe80::1' ],
			'unique locale'         => [ 'fd12:3456::1' ],
			'site local'            => [ 'fec0::1' ],
			'multidiffusion'        => [ 'ff02::1' ],
			'rebut 100::/64'        => [ '100::1' ],
			'documentation'         => [ '2001:db8::1' ],
			'teredo'                => [ '2001:0:4136:e378:8000:63bf:3fff:fdd2' ],
			'6to4 publique'         => [ '2002:8c52:7903::1' ],
			'6to4 privée'           => [ '2002:a00:1::1' ],
			'nat64'                 => [ '64:ff9b::a00:1' ],
			'nat64 local'           => [ '64:ff9b:1::a00:1' ],
			'v4 mappée boucle'      => [ '::ffff:127.0.0.1' ],
			'v4 mappée privée'      => [ '::ffff:10.0.0.1' ],
			'v4 mappée métadonnées' => [ '::ffff:169.254.169.254' ],
			'v4 compatible privée'  => [ '::10.0.0.1' ],
			'v4 compatible partagée' => [ '::100.64.0.7' ],
		];
	}

	/**
	 * La table d'octets seule, sans filter_var : en PHP 8.4, ses drapeaux refusent déjà une
	 * partie de ces adresses, et masqueraient une table incomplète, qui seule protège en 8.1.
	 *
	 * @dataProvider ipv6_non_publiques
	 */
	public function test_table_ipv6_refuse_sans_filter_var( string $ip ): void {
		self::assertFalse( self::is_public_v6( $ip ) );
	}

	public function test_table_ipv6_laisse_passer_une_adresse_publique(): void {
		self::assertTrue( self::is_public_v6( '2606:50c0:8000::153' ) );
		self::assertTrue( self::is_public_v6( '2a01:4f8::1' ) );
	}

	private static function is_public_v6( string $ip ): bool {
		return ( new \ReflectionMethod( SourcePolicy::class, 'is_public_v6' ) )->invoke( null, (string) inet_pton( $ip ) );
	}

	/**
	 * IPv4 incluse dans une IPv6 (::ffff:a.b.c.d, ::a.b.c.d) : jugée comme l'IPv4 qu'elle porte,
	 * en plus des contrôles IPv6 (jamais d'assouplissement).
	 */
	public function test_ipv4_incluse_jugee_comme_ipv4(): void {
		self::assertFalse( SourcePolicy::is_public_ip( '::ffff:192.168.1.1' ) );
		self::assertFalse( SourcePolicy::is_public_ip( '::192.168.1.1' ) );
		self::assertFalse( SourcePolicy::is_public_ip( '::ffff:198.18.0.1' ), 'banc d’essai, hors filter_var en 8.1' );
		self::assertTrue( SourcePolicy::is_public_ip( '2606:50c0:8000::153' ) );
		self::assertTrue( SourcePolicy::is_public_ip( '2a01:4f8::1' ) );
	}

	public function test_message_ne_contient_ni_url_ni_chemin(): void {
		try {
			self::policy()->assert_allowed( 'https://evil.example/secret/path.zip?token=abc123' );
			self::fail( 'Refus attendu' );
		} catch ( InstallRefused $e ) {
			self::assertStringNotContainsString( 'token', $e->getMessage() );
			self::assertStringNotContainsString( 'secret/path', $e->getMessage() );
			self::assertStringContainsString( 'evil.example', $e->getMessage() );
		}
	}

	public function test_liste_de_la_plateforme_restreint_sans_jamais_elargir(): void {
		Filters\expectApplied( 'g2rd_connector_install_source_hosts' )->andReturnFirstArg();
		$request = InstallRequest::from_payload(
			'plugin',
			[
				'url'           => 'https://github.com/p.zip',
				'sha256'        => str_repeat( 'a', 64 ),
				'trusted_hosts' => [ 'objects.githubusercontent.com', 'evil.example' ],
			]
		);
		$policy = SourcePolicy::for_request( $request, static fn (): array => [ '140.82.121.3' ] );

		$policy->assert_allowed( 'https://objects.githubusercontent.com/p.zip' );
		self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => $policy->assert_allowed( 'https://github.com/p.zip' ) );
		self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => $policy->assert_allowed( 'https://evil.example/p.zip' ) );
	}

	public function test_filtre_du_site_peut_ajuster_la_liste(): void {
		Filters\expectApplied( 'g2rd_connector_install_source_hosts' )->andReturn( [ 'downloads.vendor.example' ] );
		$request = InstallRequest::from_payload(
			'plugin',
			[
				'url' => 'https://downloads.vendor.example/p.zip',
				'sha256' => str_repeat( 'a', 64 ),
			]
		);
		$policy  = SourcePolicy::for_request( $request, static fn (): array => [ '93.184.216.34' ] );

		$policy->assert_allowed( 'https://downloads.vendor.example/p.zip' );
		self::assert_refused( InstallRefused::SOURCE_NOT_ALLOWED, static fn () => $policy->assert_allowed( 'https://github.com/p.zip' ) );
	}
}
