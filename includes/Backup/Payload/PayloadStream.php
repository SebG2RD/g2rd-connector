<?php
/**
 * Lecture en continu d'une charge utile (plan M4, R1-5) : reçoit le clair d'un segment bloc par
 * bloc et livre chaque enregistrement entier à $sink, avec les règles de
 * PayloadReader::read_record() (aucune règle recopiée). Un segment pouvant atteindre 1 Gio, la
 * mémoire reste bornée à un enregistrement (en-tête + MAX_PATH_BYTES + MAX_STORED_BYTES) plus le
 * dernier envoi : un en-tête qui annonce plus est refusé avant d'attendre ses octets.
 *
 * Rien n'est livré d'un enregistrement refusé ; finish() exige la fin (T_END) et aucun octet
 * après elle. Après un refus (ou une exception de $sink), le lecteur refuse tout : un appelant qui
 * attraperait l'erreur et continuerait ne recevrait jamais un enregistrement de plus.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Payload;

/**
 * @phpstan-import-type Record from PayloadReader
 */
final class PayloadStream {

	/** Octets reçus et pas encore lus (au plus un enregistrement incomplet, plus le dernier envoi). */
	private string $buffer = '';

	private bool $magic = false;

	private bool $ended = false;

	/** Vrai pendant une lecture et après un refus : plus rien n'est accepté. */
	private bool $broken = false;

	/** @var \Closure( Record ): void */
	private \Closure $sink;

	/**
	 * @param \Closure( Record ): void $sink Reçoit chaque enregistrement, dans l'ordre du flux.
	 */
	public function __construct( \Closure $sink ) {
		$this->sink = $sink;
	}

	/**
	 * Ajoute des octets du clair et livre les enregistrements devenus entiers.
	 *
	 * @param string $bytes Clair d'un bloc, ou toute autre découpe.
	 * @throws PayloadError Flux refusé (règles de PayloadReader), octet après la fin, ou lecteur déjà en échec.
	 */
	public function push( string $bytes ): void {
		if ( $this->broken || ( $this->ended && '' !== $bytes ) ) {
			$this->broken = true;
			throw new PayloadError();
		}
		if ( $this->ended ) {
			return;
		}
		$this->broken  = true;
		$this->buffer .= $bytes;
		$at            = 0;
		if ( ! $this->magic ) {
			if ( strlen( $this->buffer ) < 4 ) {
				$this->broken = false;
				return;
			}
			if ( PayloadFormat::MAGIC !== substr( $this->buffer, 0, 4 ) ) {
				throw new PayloadError();
			}
			$this->magic = true;
			$at          = 4;
		}
		// Curseur dans le tampon, une seule découpe à la fin : pas de recopie par enregistrement.
		while ( true ) {
			$need = PayloadReader::record_length( $this->buffer, $at );
			if ( null === $need || strlen( $this->buffer ) - $at < $need ) {
				break;
			}
			// Le tampon entier : un octet après T_END, déjà reçu, fait refuser T_END (règle de read_record()).
			[ $record, $at ] = PayloadReader::read_record( $this->buffer, $at );
			if ( null === $record ) {
				$this->ended = true;
				break;
			}
			( $this->sink )( $record );
		}
		$this->buffer = (string) substr( $this->buffer, $at );
		$this->broken = false;
	}

	/**
	 * Fin du clair : la charge doit être finie par T_END (après lui, tout octet est refusé par
	 * push(), le tampon est donc vide).
	 *
	 * @throws PayloadError Flux incomplet, ou lecteur déjà en échec.
	 */
	public function finish(): void {
		if ( $this->broken || ! $this->ended ) {
			$this->broken = true;
			throw new PayloadError();
		}
	}
}
