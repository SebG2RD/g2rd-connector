<?php
/**
 * Chemins restaurables et exclusions (plan M4, R2-5, R-D10).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreExclusions;
use G2RD\Connector\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RestoreExclusionsTest extends TestCase {

	/** @return iterable<string, array{string, string}> */
	public static function chemins(): iterable {
		yield 'fichier ordinaire' => [ 'wp-content/themes/t/style.css', 'restore' ];
		yield 'connecteur' => [ 'wp-content/plugins/g2rd-connector/g2rd-connector.php', 'excluded' ];
		yield 'dossier du connecteur lui-même' => [ 'wp-content/plugins/g2rd-connector', 'excluded' ];
		yield 'wp-config' => [ 'wp-config.php', 'excluded' ];
		yield 'maintenance' => [ '.maintenance', 'excluded' ];
		yield 'garde de bascule' => [ 'wp-content/mu-plugins/000-g2rd-restore-guard.php', 'excluded' ];
		yield 'autre mu-plugin' => [ 'wp-content/mu-plugins/autre.php', 'restore' ];
		yield 'instantanés' => [ 'wp-content/g2rd-snapshots/x', 'excluded' ];
		yield 'dossier de travail' => [ 'wp-content/g2rd-backups/job/seg-1.part', 'excluded' ];
		yield 'cache' => [ 'wp-content/cache/page.html', 'excluded' ];
		yield 'remontée' => [ 'wp-content/../../etc/passwd', 'refused' ];
		yield 'point seul' => [ 'wp-content/./x.php', 'refused' ];
		yield 'absolu' => [ '/etc/passwd', 'refused' ];
		yield 'antislash' => [ 'wp-content\\x.php', 'refused' ];
		yield 'deux-points' => [ 'C:/x.php', 'refused' ];
		yield 'octet nul' => [ "a\0.php", 'refused' ];
		yield 'composant vide' => [ 'a//b', 'refused' ];
		yield 'vide' => [ '', 'refused' ];
		yield 'trop long' => [ 'a/' . str_repeat( 'b', 4100 ), 'refused' ];
		yield 'préfixe trompeur' => [ 'wp-content/plugins/g2rd-connector-evil/x.php', 'restore' ];
		yield 'casse du connecteur' => [ 'wp-content/plugins/G2RD-Connector/x.php', 'excluded' ];
		yield 'casse de wp-config' => [ 'WP-Config.php', 'excluded' ];
		yield 'point final (Windows : wp-config.php.)' => [ 'wp-config.php.', 'refused' ];
		yield 'espace final (Windows)' => [ 'wp-config.php ', 'refused' ];
		yield 'dossier terminé par un point' => [ 'wp-content./x.php', 'refused' ];
		yield 'nom court 8.3' => [ 'WP-CON~1.PHP', 'refused' ];
		yield 'nom court du connecteur' => [ 'wp-content/plugins/G2RD-C~1/x.php', 'refused' ];
		yield 'dossier plugins en nom court + connecteur' => [ 'wp-content/PLUGIN~1/g2rd-connector/x.php', 'refused' ];
		yield 'dossier plugins en nom court (PLUGIN~2)' => [ 'wp-content/PLUGIN~2/autre/x.php', 'refused' ];
		yield 'dossier mu-plugins en nom court + garde' => [ 'wp-content/MU-PLU~1/000-g2rd-restore-guard.php', 'refused' ];
		yield 'wp-content en nom court' => [ 'WP-CON~1/plugins/g2rd-connector/x.php', 'refused' ];
		yield 'forme 2 lettres + 4 hex du connecteur' => [ 'wp-content/plugins/G2A1B2~1/x.php', 'refused' ];
		yield 'forme 2 lettres + 4 hex de plugins' => [ 'wp-content/PL1A2B~1/g2rd-connector/x.php', 'refused' ];
		yield 'nom court de .maintenance' => [ 'MAINTE~1', 'refused' ];
		yield 'fichier légitime avec tilde' => [ 'wp-content/uploads/photo~1.jpg', 'restore' ];
		yield 'script légitime avec tilde' => [ 'wp-content/themes/t/foo~1.js', 'restore' ];
		yield 'tilde ordinaire gardé' => [ 'wp-content/uploads/sauvegarde~', 'restore' ];
	}

	#[DataProvider( 'chemins' )]
	public function test_verdict( string $path, string $verdict ): void {
		$rules = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', 'wp-content/g2rd-backups' );

		self::assertSame( $verdict, $rules->verdict( $path ) );
	}

	public function test_connecteur_renomme_refuse_son_nom_court_a_tout_niveau(): void {
		$rules = new RestoreExclusions( 'wp-content/plugins/g2rd_connector', null );

		self::assertSame( 'refused', $rules->verdict( 'wp-content/plugins/G2RD_C~1/x.php' ) );
		self::assertSame( 'refused', $rules->verdict( 'wp-content/plugins/G2RD_C~1' ) );
		self::assertSame( 'refused', $rules->verdict( 'wp-content/plugins/G2A1B2~1/x.php' ) );
		self::assertSame( 'restore', $rules->verdict( 'wp-content/uploads/photo~1.jpg' ) );
	}

	public function test_dossier_de_travail_hors_abspath_ignore(): void {
		$rules = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null );

		self::assertSame( 'restore', $rules->verdict( 'wp-content/g2rd-backups/x' ) );
	}
}
