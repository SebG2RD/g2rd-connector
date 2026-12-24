<?php
/**
 * Lecture en continu de la charge utile (plan M4, R1-5) : même verdict et mêmes enregistrements
 * que PayloadReader::parse() sur chaque vecteur, quel que soit le découpage du clair ; mémoire
 * bornée ; aucun enregistrement livré d'un flux refusé au-delà du point de refus.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Payload;

use G2RD\Connector\Backup\Payload\PayloadError;
use G2RD\Connector\Backup\Payload\PayloadFormat;
use G2RD\Connector\Backup\Payload\PayloadReader;
use G2RD\Connector\Backup\Payload\PayloadStream;
use G2RD\Connector\Tests\TestCase;

final class PayloadStreamTest extends TestCase {

	/** @return list<array{name: string, stream: string}> Flux valides (records, inflate) et refusés (malformed) des vecteurs. */
	private static function vecteurs(): array {
		$v   = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-payload-vectors.json' ), true, 32, JSON_THROW_ON_ERROR );
		$cas = [];
		foreach ( [ 'records', 'inflate', 'malformed' ] as $famille ) {
			foreach ( $v[ $famille ] as $c ) {
				$cas[] = [
					'name'   => $famille . '/' . $c['name'],
					'stream' => (string) hex2bin( $c['stream_hex'] ),
				];
			}
		}
		return $cas;
	}

	/**
	 * Lit $flux par morceaux de $taille octets ; 'refus' si PayloadError.
	 *
	 * @return list<array<string, mixed>>|string
	 */
	private static function lire_en_continu( string $flux, int $taille ): array|string {
		$lus = [];
		try {
			$lecteur = new PayloadStream(
				static function ( array $record ) use ( &$lus ): void {
					$lus[] = $record;
				}
			);
			foreach ( '' === $flux ? [] : str_split( $flux, $taille ) as $morceau ) {
				$lecteur->push( $morceau );
			}
			$lecteur->finish();
			return $lus;
		} catch ( PayloadError ) {
			return 'refus';
		}
	}

	public function test_meme_resultat_que_le_lecteur_entier_quel_que_soit_le_decoupage(): void {
		$cas = self::vecteurs();
		self::assertGreaterThan( 30, count( $cas ), 'vecteurs introuvables : clés du fichier à revoir' );
		$refuses = 0;
		foreach ( $cas as $c ) {
			try {
				$attendu = PayloadReader::parse( $c['stream'] );
			} catch ( PayloadError ) {
				$attendu = 'refus';
				++$refuses;
			}
			foreach ( [ 1, 7, 40, 41, 4096, max( 1, strlen( $c['stream'] ) ) ] as $taille ) {
				self::assertSame( $attendu, self::lire_en_continu( $c['stream'], $taille ), $c['name'] . ', morceaux de ' . $taille );
			}
		}
		self::assertSame( 23, $refuses, 'chaque flux « malformed » doit être refusé par les deux lecteurs' );
	}

	public function test_la_memoire_tamponnee_reste_bornee(): void {
		// En-tête qui annonce un chemin plus long que MAX_PATH_BYTES : refus dès l'en-tête, sans attendre ses octets.
		$lecteur = new PayloadStream( static function (): void {} );
		$this->expectException( PayloadError::class );
		$lecteur->push( PayloadFormat::MAGIC . PayloadFormat::header( PayloadFormat::T_FILE, 0, PayloadFormat::MAX_PATH_BYTES + 1, 0, 0, 0, 0, 0, 0 ) );
	}

	public function test_un_contenu_trop_grand_est_refuse_des_l_en_tete(): void {
		$lecteur = new PayloadStream( static function (): void {} );
		$this->expectException( PayloadError::class );
		$lecteur->push( PayloadFormat::MAGIC . PayloadFormat::header( PayloadFormat::T_FILE, 0, 1, PayloadFormat::MAX_STORED_BYTES + 1, 0, 0, 0, 0, 0 ) );
	}

	public function test_un_octet_apres_la_fin_dans_un_envoi_suivant_est_refuse(): void {
		$flux    = $this->flux_valide();
		$lecteur = new PayloadStream( static function (): void {} );
		$lecteur->push( $flux );
		try {
			$lecteur->push( 'x' );
			self::fail( 'Refus attendu : octet après la fin' );
		} catch ( PayloadError ) {
			$this->addToAssertionCount( 1 );
		}
		// La charge entière est fausse : finish() ne la dit jamais complète.
		$this->expectException( PayloadError::class );
		$lecteur->finish();
	}

	public function test_un_flux_sans_fin_est_refuse_a_finish(): void {
		$flux    = $this->flux_valide();
		$lus     = 0;
		$lecteur = new PayloadStream(
			static function () use ( &$lus ): void {
				++$lus;
			}
		);
		$lecteur->push( substr( $flux, 0, -PayloadFormat::HEADER_BYTES ) );
		self::assertGreaterThan( 0, $lus, 'les enregistrements entiers sont livrés au fil de l\'eau' );
		$this->expectException( PayloadError::class );
		$lecteur->finish();
	}

	public function test_apres_un_refus_le_lecteur_refuse_tout(): void {
		// Un appelant qui attraperait le refus et continuerait ne doit jamais recevoir un enregistrement de plus.
		$flux    = $this->flux_valide();
		$lus     = 0;
		$lecteur = new PayloadStream(
			static function () use ( &$lus ): void {
				++$lus;
			}
		);
		// Premier enregistrement dans un premier envoi ; puis le reste, avec un enregistrement de type
		// inconnu à la place de T_END, dans un second envoi.
		$premier = 4 + (int) PayloadReader::record_length( $flux, 4 );
		$lecteur->push( substr( $flux, 0, $premier ) );
		self::assertSame( 1, $lus );
		$inconnu = PayloadFormat::header( 0x07, 0, 0, 0, 0, 0, 0, 0, 0 );
		try {
			$lecteur->push( substr( $flux, $premier, -PayloadFormat::HEADER_BYTES ) . $inconnu );
			self::fail( 'Refus attendu : type inconnu' );
		} catch ( PayloadError ) {
			self::assertGreaterThan( 1, $lus );
		}
		$livres = $lus;
		foreach ( [ fn () => $lecteur->push( '' ), fn () => $lecteur->push( PayloadFormat::header( PayloadFormat::T_END, 0, 0, 0, 0, 0, 0, 0, 0 ) ), fn () => $lecteur->finish() ] as $appel ) {
			try {
				$appel();
				self::fail( 'Refus attendu après un refus' );
			} catch ( PayloadError ) {
				self::assertSame( $livres, $lus, 'aucun enregistrement relivré ni ajouté après un refus' );
			}
		}
	}

	public function test_un_mauvais_magique_est_refuse_sans_rien_livrer(): void {
		$lus     = 0;
		$lecteur = new PayloadStream(
			static function () use ( &$lus ): void {
				++$lus;
			}
		);
		$lecteur->push( 'G2' );
		$this->expectException( PayloadError::class );
		try {
			$lecteur->push( 'P0' . substr( $this->flux_valide(), 4 ) );
		} finally {
			self::assertSame( 0, $lus );
		}
	}

	public function test_apres_la_fin_finish_peut_etre_appele_et_un_envoi_vide_est_sans_effet(): void {
		$lecteur = new PayloadStream( static function (): void {} );
		$lecteur->push( $this->flux_valide() );
		$lecteur->push( '' );
		$lecteur->finish();
		$this->addToAssertionCount( 1 );
	}

	/** Plus long flux valide des vecteurs, au moins deux enregistrements avant T_END. */
	private function flux_valide(): string {
		$valides = array_filter( self::vecteurs(), static fn ( array $c ): bool => str_starts_with( $c['name'], 'records/' ) && count( PayloadReader::parse( $c['stream'] ) ) >= 2 );
		self::assertNotEmpty( $valides );
		usort( $valides, static fn ( array $a, array $b ): int => strlen( $b['stream'] ) <=> strlen( $a['stream'] ) );
		return $valides[0]['stream'];
	}
}
