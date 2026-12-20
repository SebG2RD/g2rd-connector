<?php
/**
 * Case de l'installation par adresse enregistrée par le panneau React (POST /g2rd/v1/admin/save) :
 * retenue sur un site réglable, valeur enregistrée gardée quand le réglage est verrouillé.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\Install\InstallSwitch;
use G2RD\Connector\Rest\AdminController;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use WP_REST_Request;

final class InstallSettingsTest extends InstallTestCase {

	public function test_case_envoyee_par_le_panneau_retenue(): void {
		$settings = ( new AdminController() )->collect_settings( $this->request() );

		self::assertTrue( $settings['install_from_url_enabled'] );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_constante_d_arret_valeur_enregistree_gardee(): void {
		define( 'G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL', true );

		$settings = ( new AdminController() )->collect_settings( $this->request() );

		self::assertArrayNotHasKey( 'install_from_url_enabled', $settings );
		self::assertTrue( $settings['allow_direct_login'], 'les autres réglages restent enregistrés' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_secondaire_jamais_enregistree(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );

		$settings = ( new AdminController() )->collect_settings( $this->request() );

		self::assertArrayNotHasKey( 'install_from_url_enabled', $settings );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_non_super_admin_jamais_enregistree(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( false );

		$settings = ( new AdminController() )->collect_settings( $this->request() );

		self::assertArrayNotHasKey( 'install_from_url_enabled', $settings );
		self::assertStringContainsString( 'super-administrateur', (string) InstallSwitch::lock_message() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_multisite_super_admin_enregistree(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( true );
		Functions\when( 'is_super_admin' )->justReturn( true );

		$settings = ( new AdminController() )->collect_settings( $this->request() );

		self::assertTrue( $settings['install_from_url_enabled'] );
	}

	private function request(): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/g2rd/v1/admin/save' );
		$request->set_param( 'manager_url', 'https://wp-manager.g2rd.fr' );
		$request->set_param( 'install_from_url_enabled', true );
		$request->set_param( 'allow_direct_login', true );
		return $request;
	}
}
