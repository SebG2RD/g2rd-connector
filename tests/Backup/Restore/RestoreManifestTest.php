<?php
/**
 * Lecture du manifeste et arbre final (plan M4, R2-7) : chaque ligne est contrôlée, rien n'est deviné.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use G2RD\Connector\Backup\Restore\RestoreDir;
use G2RD\Connector\Backup\Restore\RestoreManifest;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;

final class RestoreManifestTest extends BackupTestCase {

	use DossierDeTravailTemporaire;

	private const ID = 'a1b2c3d4e5f60123456789abcdef0123';

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->preparer_dossier_de_travail();
		$this->dir = RestoreDir::for( self::ID );
	}

	protected function tearDown(): void {
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	/** @return array<string, mixed> */
	private static function tete(): array {
		return [
			't'                       => 'head',
			'format'                  => 'g2bk-manifest',
			'version'                 => 1,
			'backup_id'               => self::ID,
			'type'                    => 'full',
			'wordpress'               => [ 'version' => '6.8', 'table_prefix' => 'wp_', 'multisite' => false ],
			'php'                     => '8.3.0',
			'db_charset'              => 'utf8mb4',
			'wp_config_outside_root'  => false,
			'wp_content_outside_root' => false,
		];
	}

	/** @return array<string, mixed> */
	private static function fichier( string $chemin, string $etat = 'stored', string $genre = 'file' ): array {
		return [ 't' => 'file', 'path' => $chemin, 'kind' => $genre, 'size' => 1, 'mtime' => 1, 'mode' => 0644, 'sha256' => str_repeat( 'a', 64 ), 'state' => $etat, 'segment' => 0 ];
	}

	/** @param list<array<string, mixed>|string> $lignes */
	private function ecrire( array $lignes ): string {
		$texte = '';
		foreach ( $lignes as $ligne ) {
			$texte .= ( is_string( $ligne ) ? $ligne : json_encode( $ligne ) ) . "\n";
		}
		$chemin = $this->dir . '/manifest-' . self::ID . '.jsonl';
		file_put_contents( $chemin, $texte );

		return $chemin;
	}

	private function assert_invalide( string $chemin ): void {
		try {
			RestoreManifest::read( $chemin, self::ID );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::PAYLOAD_INVALID, $e->reason_code() );
			return;
		}
		self::fail( 'Refus attendu.' );
	}

	public function test_lecture_complete(): void {
		$lu = RestoreManifest::read(
			$this->ecrire(
				[
					self::tete(),
					[ 't' => 'table', 'name' => 'wp_options', 'rows' => 3, 'create_sha256' => str_repeat( 'b', 64 ) ],
					[ 't' => 'table', 'name_b64' => base64_encode( "wp_\xff" ), 'rows' => 0, 'create_sha256' => str_repeat( 'c', 64 ) ],
					self::fichier( 'a.txt' ),
					[ 't' => 'end', 'tables' => 2, 'files' => 1, 'unreadable' => 0 ],
				]
			),
			self::ID
		);
		self::assertSame( 'wp_', $lu['head']['table_prefix'] );
		self::assertSame( [ 'wp_options', "wp_\xff" ], array_keys( $lu['tables'] ) );
		self::assertSame( [ 'a.txt' ], array_keys( $lu['files'] ) );
	}

	/** @return iterable<string, array{list<array<string, mixed>|string>}> */
	public static function manifestes_refuses(): iterable {
		$fin = [ 't' => 'end', 'tables' => 0, 'files' => 1, 'unreadable' => 0 ];
		yield 'sans fin' => [ [ self::tete(), self::fichier( 'a.txt' ) ] ];
		yield 'sans tête' => [ [ self::fichier( 'a.txt' ), $fin ] ];
		yield 'ligne après la fin' => [ [ self::tete(), self::fichier( 'a.txt' ), $fin, self::fichier( 'b.txt' ) ] ];
		yield 'chemin en double' => [ [ self::tete(), self::fichier( 'a.txt' ), self::fichier( 'a.txt' ), [ 't' => 'end', 'tables' => 0, 'files' => 2, 'unreadable' => 0 ] ] ];
		yield 'chemin avec ..' => [ [ self::tete(), self::fichier( '../a.txt' ), $fin ] ];
		yield 'décompte de la fin faux' => [ [ self::tete(), self::fichier( 'a.txt' ), [ 't' => 'end', 'tables' => 0, 'files' => 5, 'unreadable' => 0 ] ] ];
		yield 'mauvaise sauvegarde' => [ [ [ 'backup_id' => str_repeat( '0', 32 ) ] + self::tete(), self::fichier( 'a.txt' ), $fin ] ];
		yield 'état inconnu' => [ [ self::tete(), self::fichier( 'a.txt', 'perdu' ), $fin ] ];
		yield 'genre inconnu' => [ [ self::tete(), self::fichier( 'a.txt', 'stored', 'socket' ), $fin ] ];
		yield 'empreinte mal formée' => [ [ self::tete(), [ 'sha256' => 'xyz' ] + self::fichier( 'a.txt' ), $fin ] ];
		yield 'base64 invalide' => [ [ self::tete(), [ 't' => 'table', 'name_b64' => '!!', 'rows' => 0, 'create_sha256' => str_repeat( 'b', 64 ) ], [ 't' => 'end', 'tables' => 1, 'files' => 0, 'unreadable' => 0 ] ] ];
		yield 'ligne qui n\'est pas du JSON' => [ [ self::tete(), 'pas du json', $fin ] ];
		yield 'type de ligne inconnu' => [ [ self::tete(), [ 't' => 'autre' ], $fin ] ];
	}

	/**
	 * @dataProvider manifestes_refuses
	 * @param list<array<string, mixed>|string> $lignes
	 */
	public function test_manifeste_refuse( array $lignes ): void {
		$this->assert_invalide( $this->ecrire( $lignes ) );
	}

	public function test_dernier_octet_sans_saut_de_ligne(): void {
		$chemin = $this->ecrire( [ self::tete(), self::fichier( 'a.txt' ), [ 't' => 'end', 'tables' => 0, 'files' => 1, 'unreadable' => 0 ] ] );
		file_put_contents( $chemin, rtrim( (string) file_get_contents( $chemin ), "\n" ) );
		$this->assert_invalide( $chemin );
	}

	public function test_fichier_absent(): void {
		$this->assert_invalide( $this->dir . '/manifest-' . self::ID . '.jsonl' );
	}

	/**
	 * @param string $etat    État de la ligne dans l'incrémentale.
	 * @param array<string, array<string, mixed>> $attendu Arbre attendu (chemin => propriétaire).
	 * @dataProvider arbres
	 */
	public function test_arbre_final( string $etat, array $attendu ): void {
		$ligne = static fn ( string $p, string $e ): array => [ 'kind' => 'file', 'size' => 1, 'mtime' => 1, 'mode' => 0644, 'sha256' => null, 'state' => $e ];
		$final = RestoreManifest::final_tree(
			[
				[ 'a.txt' => $ligne( 'a', 'stored' ), 'b.txt' => $ligne( 'b', 'stored' ) ],
				[ 'a.txt' => $ligne( 'a', 'unchanged' ), 'b.txt' => $ligne( 'b', $etat ) ],
			]
		);
		self::assertSame( $attendu, array_map( static fn ( array $e ): int => $e['owner'], $final['tree'] ) );
	}

	/** @return iterable<string, array{string, array<string, int>}> */
	public static function arbres(): iterable {
		yield 'stored dans l\'incrémentale' => [ 'stored', [ 'a.txt' => 0, 'b.txt' => 1 ] ];
		yield 'unchanged' => [ 'unchanged', [ 'a.txt' => 0, 'b.txt' => 0 ] ];
		yield 'deleted' => [ 'deleted', [ 'a.txt' => 0 ] ];
		yield 'unreadable' => [ 'unreadable', [ 'a.txt' => 0 ] ];
	}

	public function test_chemins_illisibles_gardes_pour_le_site_vivant(): void {
		$ligne = static fn ( string $e ): array => [ 'kind' => 'file', 'size' => 1, 'mtime' => 1, 'mode' => 0644, 'sha256' => null, 'state' => $e ];
		$final = RestoreManifest::final_tree( [ [ 'a.txt' => $ligne( 'stored' ), 'b.txt' => $ligne( 'unreadable' ) ] ] );
		self::assertSame( [ 'b.txt' ], $final['unreadable_paths'] );
		self::assertSame( 1, $final['unreadable_kept'] );
		self::assertArrayNotHasKey( 'b.txt', $final['tree'] );
	}

	public function test_inchange_de_genre_different(): void {
		$this->expectExceptionObject( new RestoreRefused( RestoreRefused::PAYLOAD_INVALID ) );
		RestoreManifest::final_tree(
			[
				[ 'a' => [ 'kind' => 'dir', 'size' => 0, 'mtime' => 1, 'mode' => 0755, 'sha256' => null, 'state' => 'stored' ] ],
				[ 'a' => [ 'kind' => 'file', 'size' => 0, 'mtime' => 1, 'mode' => 0644, 'sha256' => null, 'state' => 'unchanged' ] ],
			]
		);
	}
}
