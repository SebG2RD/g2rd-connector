<?php
/**
 * Base des tests unitaires : Brain Monkey + une table d'options en mémoire.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Rollback\ProtectedUpdate;
use G2RD\Connector\Rollback\UpdateTransaction;
use G2RD\Connector\Updates\PremiumUpdatesBridge;
use G2RD\Connector\Updates\WporgAnswers;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase {

	/**
	 * Options WordPress simulées (get_option / update_option / delete_option).
	 *
	 * @var array<string, mixed>
	 */
	protected array $options = [];

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		// Site simple par défaut (BackupSwitch::network_lock() est lu par les écrans de réglages) :
		// un test multisite le redéfinit, dans un processus séparé.
		Functions\when( 'is_multisite' )->justReturn( false );

		$this->options = [];

		Functions\when( 'get_option' )->alias(
			fn ( string $key, $fallback = false ) => array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $fallback
		);
		Functions\when( 'update_option' )->alias(
			function ( string $key, $value ): bool {
				$this->options[ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'delete_option' )->alias(
			function ( string $key ): bool {
				unset( $this->options[ $key ] );
				return true;
			}
		);
		// Pas de cache d'options simulé par défaut : le vider ne change rien
		// (cf. Rollback\UpdateTransactionTest pour un cache simulé).
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'wp_cache_get' )->justReturn( false );
		Functions\when( 'wp_cache_set' )->justReturn( true );
		// Jamais de vrai filet de shutdown pendant les tests : il s'exécuterait à la fin
		// de PHPUnit, hors de Brain Monkey (cf. ProtectedUpdateTest pour l'observer).
		Functions\when( 'register_shutdown_function' )->justReturn( null );
		// Sans effet par défaut (WordPress ≥ 6.2) ; un essai la remplace (filtre
		// `wp_opcache_invalidate_file` d'une extension qui lève). Définie par Brain Monkey dans un
		// seul essai, elle lèverait dans tous les suivants.
		Functions\when( 'wp_opcache_invalidate_directory' )->justReturn( null );
		// Même raison : lue par l'inventaire (capacité `install_from_url`). Faux par défaut, comme
		// avec DISALLOW_FILE_MODS ; un essai la remplace.
		Functions\when( 'wp_is_file_mod_allowed' )->justReturn( false );

		// Aucune transaction tenue par « ce processus » au début du test, et aucun
		// filet de shutdown armé : statiques (propres à chaque processus PHP), un test
		// précédent a pu les laisser — quel que soit l'ordre des tests.
		( new \ReflectionProperty( UpdateTransaction::class, 'held' ) )->setValue( null, null );
		( new \ReflectionProperty( ProtectedUpdate::class, 'shutdown_net_armed' ) )->setValue( null, false );
		( new \ReflectionProperty( ProtectedUpdate::class, 'rollback_started' ) )->setValue( null, [] );
		( new \ReflectionProperty( ProtectedUpdate::class, 'closed_here' ) )->setValue( null, [] );
		( new \ReflectionProperty( CommandExecutor::class, 'sandbox_failed' ) )->setValue( null, [] );
		// Rejeu des mises à jour tierces : état de requête, comme les précédents.
		( new \ReflectionProperty( PremiumUpdatesBridge::class, 'replay_plugins' ) )->setValue( null, [] );
		( new \ReflectionProperty( PremiumUpdatesBridge::class, 'replay_themes' ) )->setValue( null, [] );
		( new \ReflectionProperty( PremiumUpdatesBridge::class, 'filters_installed' ) )->setValue( null, false );
		// Réponses de wordpress.org amorcées, en attente ou liées à une écriture : état de
		// requête aussi (cf. WporgAnswers).
		foreach ( [ 'primed', 'pending', 'writing' ] as $wporg_state ) {
			( new \ReflectionProperty( WporgAnswers::class, $wporg_state ) )->setValue( null, [] );
		}
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
