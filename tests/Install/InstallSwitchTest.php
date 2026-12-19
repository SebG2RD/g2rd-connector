<?php
/**
 * Interrupteur local de l'installation par URL : réglage faux par défaut, constante d'arrêt,
 * site secondaire d'un réseau multisite.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Install;

use Brain\Monkey\Functions;
use G2RD\Connector\Install\InstallRefused;
use G2RD\Connector\Install\InstallSwitch;
use G2RD\Connector\Settings;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class InstallSwitchTest extends InstallTestCase {

	public function test_eteint_par_defaut(): void {
		self::assertFalse( Settings::defaults()[ InstallSwitch::SETTING ] );
		self::assertSame( InstallSwitch::OFF_SETTING, InstallSwitch::off_reason() );
		self::assertNull( InstallSwitch::lock_message(), 'case réglable : aucune phrase de verrou' );
	}

	public function test_case_cochee_allume(): void {
		$this->options[ Settings::OPTION_KEY ] = [ InstallSwitch::SETTING => true ];

		self::assertNull( InstallSwitch::off_reason() );
	}

	public function test_refus_case_decochee_explicite(): void {
		$refused = InstallRefused::switched_off( InstallSwitch::OFF_SETTING );

		self::assertSame( InstallRefused::NOT_ALLOWED, $refused->reason_code() );
		self::assertMatchesRegularExpression( '/^Installation refusée : [^.]*désactivée sur ce site\. Rien n’a été téléchargé\. Cause probable : [^.]*case[^.]*réglages du connecteur G2RD[^.]*\. Action : /u', $refused->getMessage() );
		self::assertStringNotContainsString( 'DISALLOW_FILE_MODS', $refused->getMessage(), 'cause propre à la case, pas celle des droits de fichiers' );
	}

	/**
	 * Processus séparé, comme chaque test qui pose une constante ou simule is_main_site().
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_la_constante_d_arret_l_emporte_sur_la_case(): void {
		define( 'G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL', true );
		$this->options[ Settings::OPTION_KEY ] = [ InstallSwitch::SETTING => true ];

		self::assertTrue( InstallSwitch::disabled_by_constant() );
		self::assertSame( InstallSwitch::OFF_CONSTANT, InstallSwitch::off_reason() );
		self::assertStringContainsString( 'G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL', (string) InstallSwitch::lock_message() );
		self::assertStringContainsString( 'G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL', InstallRefused::switched_off( InstallSwitch::OFF_CONSTANT )->getMessage() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_secondaire_d_un_reseau_eteint_malgre_la_case(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( false );
		$this->options[ Settings::OPTION_KEY ] = [ InstallSwitch::SETTING => true ];

		self::assertSame( InstallSwitch::OFF_SECONDARY_SITE, InstallSwitch::off_reason() );
		self::assertStringContainsString( 'site principal', (string) InstallSwitch::lock_message() );
		self::assertStringContainsString( 'site principal', InstallRefused::switched_off( InstallSwitch::OFF_SECONDARY_SITE )->getMessage() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_site_principal_d_un_reseau_allume_par_la_case(): void {
		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'is_main_site' )->justReturn( true );
		$this->options[ Settings::OPTION_KEY ] = [ InstallSwitch::SETTING => true ];

		self::assertNull( InstallSwitch::off_reason() );
	}

	public function test_case_conservee_a_l_enregistrement(): void {
		$clean = Settings::sanitize( [ InstallSwitch::SETTING => '1' ] );

		self::assertTrue( $clean[ InstallSwitch::SETTING ], 'une case absente de sanitize() serait jetée à chaque enregistrement' );
	}
}
