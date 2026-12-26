<?php
/**
 * Point de retour d'une restauration (plan M4, R2-8) : plan des tables, étiquettes, fichiers déplacés
 * sous un numéro, journal ancré, pannes, liens, journal falsifié.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\ReturnPoint;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;
use G2RD\Connector\Tests\Backup\Support\LiensSurDisque;

final class ReturnPointTest extends BackupTestCase {

	use DossierDeTravailTemporaire;
	use LiensSurDisque;

	private const ANCRE_VIDE = [
		'count' => 0,
		'bytes' => 0,
		'hash'  => ReturnPoint::GENESIS,
	];

	private const TAG = 'a1b2c3d4e5f6';

	private const ID = 'a1b2c3d4e5f60123456789abcdef0123';

	private string $site = '';

	protected function setUp(): void {
		parent::setUp();
		$this->preparer_dossier_de_travail();
		$this->site = str_replace( '\\', '/', sys_get_temp_dir() ) . '/g2rd-site-' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->site, 0777, true );
	}

	protected function tearDown(): void {
		$this->retirer_arbre( $this->site );
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	private function retirer_arbre( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) as $nom ) {
			$chemin = $dir . '/' . $nom;
			is_dir( $chemin ) && ! is_link( $chemin ) ? $this->retirer_arbre( $chemin ) : self::retirer_lien_ou_fichier( $chemin );
		}
		rmdir( $dir );
	}

	private static function retirer_lien_ou_fichier( string $chemin ): void {
		if ( is_link( $chemin ) || is_file( $chemin ) ) {
			@unlink( $chemin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( file_exists( $chemin ) ) {
			@rmdir( $chemin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
	}

	private static function personne(): \Closure {
		return static fn (): bool => false;
	}

	public function test_plan_des_tables(): void {
		$plan = ReturnPoint::table_plan( [ 'wp_options', 'wp_posts', 'wp_extra', 'other_t' ], [ 'wp_options', 'wp_posts' ], 'wp_', self::TAG, self::personne() );
		self::assertSame(
			[
				'wp_options' => 'g2rsa1b2c3d4e5f6_options',
				'wp_posts'   => 'g2rsa1b2c3d4e5f6_posts',
			],
			$plan['staging']
		);
		self::assertSame(
			[
				'wp_options' => 'g2rpa1b2c3d4e5f6_options',
				'wp_posts'   => 'g2rpa1b2c3d4e5f6_posts',
				'wp_extra'   => 'g2rpa1b2c3d4e5f6_extra',
			],
			$plan['aside']
		);
		self::assertSame(
			'RENAME TABLE `wp_options` TO `g2rpa1b2c3d4e5f6_options`, `g2rsa1b2c3d4e5f6_options` TO `wp_options`, `wp_posts` TO `g2rpa1b2c3d4e5f6_posts`, `g2rsa1b2c3d4e5f6_posts` TO `wp_posts`, `wp_extra` TO `g2rpa1b2c3d4e5f6_extra`',
			$plan['switch_sql']
		);
		self::assertSame(
			'RENAME TABLE `wp_options` TO `g2rsa1b2c3d4e5f6_options`, `g2rpa1b2c3d4e5f6_options` TO `wp_options`, `wp_posts` TO `g2rsa1b2c3d4e5f6_posts`, `g2rpa1b2c3d4e5f6_posts` TO `wp_posts`, `g2rpa1b2c3d4e5f6_extra` TO `wp_extra`',
			$plan['revert_sql']
		);
	}

	public function test_table_de_la_sauvegarde_absente_du_site(): void {
		$plan = ReturnPoint::table_plan( [ 'wp_options' ], [ 'wp_options', 'wp_nouvelle' ], 'wp_', self::TAG, self::personne() );
		self::assertSame( 'RENAME TABLE `wp_options` TO `g2rpa1b2c3d4e5f6_options`, `g2rsa1b2c3d4e5f6_options` TO `wp_options`, `g2rsa1b2c3d4e5f6_nouvelle` TO `wp_nouvelle`', $plan['switch_sql'] );
		self::assertSame( 'RENAME TABLE `wp_options` TO `g2rsa1b2c3d4e5f6_options`, `g2rpa1b2c3d4e5f6_options` TO `wp_options`, `wp_nouvelle` TO `g2rsa1b2c3d4e5f6_nouvelle`', $plan['revert_sql'] );
	}

	public function test_nom_trop_long_refuse_avant_toute_ecriture(): void {
		$long = 'wp_' . str_repeat( 'x', 58 );
		$this->assert_refus( fn () => ReturnPoint::table_plan( [ $long ], [ $long ], 'wp_', self::TAG, self::personne() ) );
		$limite = 'wp_' . str_repeat( 'x', 47 ); // g2rs + 12 + _ + 47 = 64
		self::assertArrayHasKey( $limite, ReturnPoint::table_plan( [ $limite ], [ $limite ], 'wp_', self::TAG, self::personne() )['staging'] );
	}

	public function test_table_hors_du_prefixe_ou_etiquette_mal_formee_refusees(): void {
		$this->assert_refus( fn () => ReturnPoint::table_plan( [ 'wp_options' ], [ 'autre_options' ], 'wp_', self::TAG, self::personne() ) );
		foreach ( [ '', 'A1B2C3D4E5F6', 'a1b2c3d4e5f', "a1b2c3d4e5f`;", 'a1b2c3d4e5f67' ] as $etiquette ) {
			$this->assert_refus( fn () => ReturnPoint::table_plan( [ 'wp_options' ], [ 'wp_options' ], 'wp_', $etiquette, self::personne() ) );
		}
	}

	public function test_table_d_une_autre_restauration_a_la_meme_etiquette(): void {
		self::assertTrue( ReturnPoint::foreign_tagged( [ 'wp_options', 'g2rsa1b2c3d4e5f6_options' ], self::TAG, [] ) );
		self::assertTrue( ReturnPoint::foreign_tagged( [ 'g2rpa1b2c3d4e5f6_posts' ], self::TAG, [ 'g2rsa1b2c3d4e5f6_posts' ] ) );
		self::assertFalse( ReturnPoint::foreign_tagged( [ 'wp_options', 'g2rsa1b2c3d4e5f6_options' ], self::TAG, [ 'g2rsa1b2c3d4e5f6_options' ] ) );
		self::assertFalse( ReturnPoint::foreign_tagged( [ 'g2rs0123456789ab_options' ], self::TAG, [] ) );
	}

	public function test_accent_grave_dans_un_nom_echappe(): void {
		$plan = ReturnPoint::table_plan( [ 'wp_a`b' ], [ 'wp_a`b' ], 'wp_', self::TAG, self::personne() );
		self::assertStringContainsString( '`wp_a``b`', $plan['switch_sql'] );
		self::assertStringNotContainsString( 'wp_a`b`', str_replace( 'wp_a``b', '', $plan['switch_sql'] ) );
	}

	public function test_autre_installation_jamais_mise_de_cote(): void {
		$this->assert_refus(
			fn () => ReturnPoint::table_plan( [ 'wp_options', 'wp_shop_options' ], [ 'wp_options' ], 'wp_', self::TAG, static fn ( string $t ): bool => 'wp_shop_options' === $t ),
			RestoreRefused::PREFIX_AMBIGUOUS
		);
	}

	/** @return array{0: string, 1: ReturnPoint} dossier de la restauration, point */
	private function point(): array {
		$dir = RestoreDir::for( self::ID );
		mkdir( $dir . '/rp', 0700 );

		// fsync() simulé : il échoue sous phpunit sur ce poste (essai dédié plus bas pour l'échec).
		return [ $dir, new ReturnPoint( $this->site, $dir, stat( ... ), static fn (): bool => true ) ];
	}

	/**
	 * Un lot inscrit puis exécuté ; rend l'ancre.
	 *
	 * @param list<array<string, string>> $ops
	 * @param array<string, mixed>        $ancre
	 * @return array<string, mixed>
	 */
	private function lot( ReturnPoint $point, array $ops, array $ancre ): array {
		$lot = $point->journal_batch( $ops, $ancre );
		$point->apply_batch( $lot['entries'] );

		return $lot['anchor'];
	}

	public function test_mise_de_cote_mise_en_place_puis_retour(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A vivant' );
		file_put_contents( $dir . '/f/000000001', 'A restauré' );
		file_put_contents( $dir . '/f/000000002', 'N nouveau' );
		$ancre = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		$ancre = $this->lot(
			$point,
			[
				[ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ],
				[ 'op' => 'place', 'path' => 'n/n.php', 'src' => 'f/000000002' ],
			],
			$ancre
		);
		self::assertSame( 'A restauré', file_get_contents( $this->site . '/a.php' ) );
		self::assertSame( 'N nouveau', file_get_contents( $this->site . '/n/n.php' ) );
		$point->revert_files( $ancre );
		self::assertSame( 'A vivant', file_get_contents( $this->site . '/a.php' ) );
		self::assertFileDoesNotExist( $this->site . '/n/n.php' );
		self::assertSame( 'A restauré', file_get_contents( $dir . '/rp/2' ), 'rien n\'est effacé' );
		self::assertSame( 'N nouveau', file_get_contents( $dir . '/rp/3' ) );
	}

	public function test_retour_rejoue_deux_fois_ne_change_plus_rien(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A vivant' );
		file_put_contents( $dir . '/f/000000001', 'A restauré' );
		$ancre = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		$ancre = $this->lot( $point, [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ] ], $ancre );
		$point->revert_files( $ancre );
		$point->revert_files( $ancre );
		self::assertSame( 'A vivant', file_get_contents( $this->site . '/a.php' ) );
		self::assertSame( 'A restauré', file_get_contents( $dir . '/rp/2' ) );
	}

	public function test_panne_entre_journal_et_deplacement_reprise_sans_perte(): void {
		[ , $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE ); // panne : apply_batch jamais appelé
		$point->revert_files( $lot['anchor'] );
		self::assertSame( 'A', file_get_contents( $this->site . '/a.php' ) );
	}

	public function test_lot_rejoue_apres_panne_ne_refait_que_ce_qui_manque(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		file_put_contents( $this->site . '/b.php', 'B' );
		$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'a.php' ], [ 'op' => 'aside', 'path' => 'b.php' ] ], self::ANCRE_VIDE );
		rename( $this->site . '/a.php', $dir . '/rp/1' ); // panne après le premier déplacement
		$point->apply_batch( $lot['entries'] );
		self::assertSame( 'A', file_get_contents( $dir . '/rp/1' ) );
		self::assertSame( 'B', file_get_contents( $dir . '/rp/2' ) );
	}

	public function test_deux_cotes_absents_ou_presents_refuses(): void {
		[ $dir, $point ] = $this->point();
		$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'absent.php' ] ], self::ANCRE_VIDE );
		$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
		file_put_contents( $this->site . '/a.php', 'A' );
		file_put_contents( $dir . '/rp/2', 'déjà là' );
		$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'a.php' ] ], $lot['anchor'] );
		$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
		self::assertSame( 'A', file_get_contents( $this->site . '/a.php' ) );
	}

	public function test_un_dossier_n_est_jamais_deplace(): void {
		[ , $point ] = $this->point();
		mkdir( $this->site . '/d' );
		$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'd' ] ], self::ANCRE_VIDE );
		$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
		self::assertDirectoryExists( $this->site . '/d' );
	}

	public function test_jamais_a_travers_un_lien(): void {
		[ , $point ] = $this->point();
		$ailleurs = $this->site . '-ailleurs';
		mkdir( $ailleurs );
		file_put_contents( $ailleurs . '/x', 'X' );
		try {
			self::lien_vers_un_dossier_ou_ignorer( $ailleurs, $this->site . '/l' );
			$lot = $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'l/x' ] ], self::ANCRE_VIDE );
			$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
			self::assertFileExists( $ailleurs . '/x' );
		} finally {
			self::retirer_lien( $this->site . '/l' );
			$this->retirer_arbre( $ailleurs );
		}
	}

	public function test_mise_en_place_dans_un_dossier_qui_est_un_lien_refusee(): void {
		[ $dir, $point ] = $this->point();
		$ailleurs = $this->site . '-ailleurs';
		mkdir( $ailleurs );
		file_put_contents( $dir . '/f/000000001', 'X' );
		try {
			self::lien_vers_un_dossier_ou_ignorer( $ailleurs, $this->site . '/l' );
			$lot = $point->journal_batch( [ [ 'op' => 'place', 'path' => 'l/x.php', 'src' => 'f/000000001' ] ], self::ANCRE_VIDE );
			$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
			self::assertFileDoesNotExist( $ailleurs . '/x.php' );
		} finally {
			self::retirer_lien( $this->site . '/l' );
			$this->retirer_arbre( $ailleurs );
		}
	}

	/** @return iterable<string, array{array<string, string>}> */
	public static function operations_refusees(): iterable {
		yield 'chemin qui remonte' => [ [ 'op' => 'aside', 'path' => '../x' ] ];
		yield 'chemin absolu' => [ [ 'op' => 'aside', 'path' => '/etc/passwd' ] ];
		yield 'chemin vide' => [ [ 'op' => 'aside', 'path' => '' ] ];
		yield 'octet nul' => [ [ 'op' => 'aside', 'path' => "a\0b" ] ];
		yield 'composant point' => [ [ 'op' => 'aside', 'path' => 'a/./b' ] ];
		yield 'point final (Windows)' => [ [ 'op' => 'aside', 'path' => 'wp-config.php.' ] ];
		yield 'espace final (Windows)' => [ [ 'op' => 'aside', 'path' => 'wp-config.php ' ] ];
		yield 'antislash' => [ [ 'op' => 'aside', 'path' => 'a\\b.php' ] ];
		yield 'deux-points (flux Windows)' => [ [ 'op' => 'aside', 'path' => 'a.php:flux' ] ];
		yield 'nom court 8.3' => [ [ 'op' => 'aside', 'path' => 'WP-CON~1.PHP' ] ];
		yield 'opération inconnue' => [ [ 'op' => 'delete', 'path' => 'a.php' ] ];
		yield 'place sans source' => [ [ 'op' => 'place', 'path' => 'a.php' ] ];
		yield 'source qui remonte' => [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/../../x' ] ];
		yield 'source hors du dossier f' => [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'rp/1' ] ];
		yield 'source mal numérotée' => [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/1' ] ];
	}

	/** @param array<string, string> $operation */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'operations_refusees' )]
	public function test_operation_refusee_avant_toute_ecriture_du_journal( array $operation ): void {
		[ $dir, $point ] = $this->point();
		$this->assert_refus( fn () => $point->journal_batch( [ $operation ], self::ANCRE_VIDE ) );
		self::assertFileDoesNotExist( $dir . '/rp/journal.jsonl' );
	}

	public function test_lot_trop_gros_refuse(): void {
		[ , $point ] = $this->point();
		$ops = array_fill( 0, ReturnPoint::BATCH + 1, [ 'op' => 'aside', 'path' => 'a.php' ] );
		$this->assert_refus( fn () => $point->journal_batch( $ops, self::ANCRE_VIDE ) );
	}

	public function test_mise_de_cote_apres_une_mise_en_place_refusee(): void {
		[ , $point ] = $this->point();
		$lot = $point->journal_batch( [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ] ], self::ANCRE_VIDE );
		$this->assert_refus( fn () => $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'b.php' ] ], $lot['anchor'] ) );
		// Dans un même lot aussi.
		$this->assert_refus(
			fn () => $point->journal_batch(
				[
					[ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ],
					[ 'op' => 'aside', 'path' => 'b.php' ],
				],
				self::ANCRE_VIDE
			)
		);
	}

	public function test_retour_apres_une_mise_en_place_refusee_laisse_le_fichier_d_origine(): void {
		// Constat 1 de la revue : la mise en place est refusée (les deux côtés existent), le fichier vivant est celui d'origine.
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A origine' );
		file_put_contents( $dir . '/f/000000001', 'A restauré' );
		$lot = $point->journal_batch( [ [ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ] ], self::ANCRE_VIDE );
		$this->assert_refus( fn () => $point->apply_batch( $lot['entries'] ) );
		$point->revert_files( $lot['anchor'] );
		self::assertSame( 'A origine', file_get_contents( $this->site . '/a.php' ), 'le fichier d\'origine n\'est pas parti de côté' );
		self::assertFileDoesNotExist( $dir . '/rp/1' );
		self::assertFileExists( $dir . '/f/000000001', 'le blob n\'a pas bougé' );
	}

	public function test_lot_mixte_jamais_inscrit(): void {
		[ $dir, $point ] = $this->point();
		$this->assert_refus(
			fn () => $point->journal_batch(
				[
					[ 'op' => 'aside', 'path' => 'a.php' ],
					[ 'op' => 'place', 'path' => 'a.php', 'src' => 'f/000000001' ],
				],
				self::ANCRE_VIDE
			)
		);
		self::assertFileDoesNotExist( $dir . '/rp/journal.jsonl', 'rien d\'écrit au journal' );
	}

	public function test_journal_modifie_refuse_le_retour_arriere_sans_rien_toucher(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		$ancre   = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		$journal = $dir . '/rp/journal.jsonl';
		file_put_contents( $journal, str_replace( base64_encode( 'a.php' ), base64_encode( 'wp-config.php' ), (string) file_get_contents( $journal ) ) );
		$this->assert_refus( fn () => $point->revert_files( $ancre ), RestoreRefused::REVERT_FAILED );
		self::assertFileExists( $dir . '/rp/1' );
		self::assertFileDoesNotExist( $this->site . '/wp-config.php' );
	}

	public function test_journal_plus_court_que_l_ancre_refuse(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		$ancre = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		file_put_contents( $dir . '/rp/journal.jsonl', '' );
		$this->assert_refus( fn () => $point->revert_files( $ancre ), RestoreRefused::REVERT_FAILED );
		unlink( $dir . '/rp/journal.jsonl' );
		$this->assert_refus( fn () => $point->revert_files( $ancre ), RestoreRefused::REVERT_FAILED );
	}

	public function test_ancre_qui_ne_correspond_pas_refuse(): void {
		[ , $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		$ancre         = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		$ancre['hash'] = str_repeat( 'f', 64 );
		$this->assert_refus( fn () => $point->revert_files( $ancre ), RestoreRefused::REVERT_FAILED );
	}

	public function test_ligne_du_journal_avec_chemin_qui_remonte_refusee_au_retour(): void {
		[ $dir, $point ] = $this->point();
		// Journal forgé AVEC une ancre cohérente : la validation du chemin ne dépend pas de l'empreinte seule.
		$ligne = '{"n":1,"op":"aside","path_b64":"' . base64_encode( '../x' ) . '"}';
		file_put_contents( $dir . '/rp/journal.jsonl', $ligne . "\n" );
		$ancre = [
			'count' => 1,
			'bytes' => strlen( $ligne ) + 1,
			'hash'  => hash( 'sha256', ReturnPoint::GENESIS . "\n" . $ligne ),
		];
		$this->assert_refus( fn () => $point->revert_files( $ancre ), RestoreRefused::REVERT_FAILED );
	}

	public function test_lignes_au_dela_de_l_ancre_ignorees_puis_tronquees(): void {
		[ $dir, $point ] = $this->point();
		file_put_contents( $this->site . '/a.php', 'A' );
		$ancre = $this->lot( $point, [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE );
		file_put_contents( $dir . '/rp/journal.jsonl', '{"n":2,"op":"aside","path_b64":"' . base64_encode( 'x.php' ) . '"}' . "\n", FILE_APPEND );
		$point->revert_files( $ancre );
		self::assertSame( 'A', file_get_contents( $this->site . '/a.php' ) );
		// Le lot suivant écrase la ligne non ancrée.
		$lot = $point->journal_batch( [ [ 'op' => 'place', 'path' => 'b.php', 'src' => 'f/000000001' ] ], $ancre );
		self::assertStringNotContainsString( base64_encode( 'x.php' ), (string) file_get_contents( $dir . '/rp/journal.jsonl' ) );
		clearstatcache( true );
		self::assertSame( $lot['anchor']['bytes'], filesize( $dir . '/rp/journal.jsonl' ) );
	}

	public function test_echec_de_synchronisation_du_journal_refuse_avant_tout_deplacement(): void {
		$dir = RestoreDir::for( self::ID );
		mkdir( $dir . '/rp', 0700 );
		$point = new ReturnPoint( $this->site, $dir, stat( ... ), static fn (): bool => false );
		file_put_contents( $this->site . '/a.php', 'A' );
		$this->assert_refus( fn () => $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'a.php' ] ], self::ANCRE_VIDE ) );
		self::assertSame( 'A', file_get_contents( $this->site . '/a.php' ) );
	}

	public function test_ancre_sans_journal_refusee(): void {
		[ , $point ] = $this->point();
		$ancre = [
			'count' => 1,
			'bytes' => 10,
			'hash'  => str_repeat( 'a', 64 ),
		];
		$this->assert_refus( fn () => $point->journal_batch( [ [ 'op' => 'aside', 'path' => 'a.php' ] ], $ancre ) );
	}

	public function test_point_de_retour_sur_un_autre_disque_refuse(): void {
		$dir = RestoreDir::for( self::ID );
		mkdir( $dir . '/rp', 0700 );
		$stat = static fn ( string $p ): array => [ 'dev' => str_ends_with( $p, '/rp' ) ? 2 : 1 ];
		$this->assert_refus( fn () => new ReturnPoint( $this->site, $dir, $stat ) );
	}

	public function test_rp_qui_est_un_lien_refuse(): void {
		$dir      = RestoreDir::for( self::ID );
		$ailleurs = $this->site . '-ailleurs';
		mkdir( $ailleurs );
		try {
			self::lien_vers_un_dossier_ou_ignorer( $ailleurs, $dir . '/rp' );
			$this->assert_refus( fn () => new ReturnPoint( $this->site, $dir, stat( ... ) ) );
		} finally {
			self::retirer_lien( $dir . '/rp' );
			$this->retirer_arbre( $ailleurs );
		}
	}

	/** @param \Closure(): mixed $appel */
	private function assert_refus( \Closure $appel, string $code = RestoreRefused::RETURN_POINT_IMPOSSIBLE ): void {
		try {
			$appel();
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code() );
		}
	}
}
