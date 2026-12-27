<?php
/**
 * Report scellé de la passe `db` d'une restauration (plan M4, R2-7 bis) : le petit état que la
 * préparation garde entre deux tranches pour reprendre la lecture du dump au segment suivant.
 * Il ne porte aucun octet de SQL (ni tampon, ni instruction en attente) : voir
 * docs/essais/2027-01-restauration-r2/conception-r2-7-bis.md.
 *
 * Chiffrement XChaCha20-Poly1305 (Sodium), nonce aléatoire de 24 octets par report. Clé dérivée par
 * HKDF de la clé éphémère de la sauvegarde, propre à chaque report (le compteur y entre). Données
 * associées : restauration, sauvegarde, prochain segment, compteur et empreinte du report précédent,
 * donc ni rejeu d'un ancien report, ni échange entre restaurations ou sauvegardes, ni segment sauté.
 * L'ancre (`$stage['db_carry']`, rien de secret) garde le prochain segment, le compteur et l'empreinte
 * du fichier : elle est comparée avant tout déchiffrement. Toute atteinte est un refus définitif
 * (DB_CARRY_INVALID), jamais un repli.
 *
 * Fichiers `dbcarry-<sauvegarde>-<compteur>.bin` dans le dossier de la restauration. Le report n
 * reste sur le disque tant que le n+1 n'est pas acquis (l'état n'est écrit qu'après la tranche) :
 * le n n'est retiré qu'à l'ouverture réussie du n+1.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Hkdf;
use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\FormatError;
use G2RD\Connector\Backup\Run\WorkDir;

/**
 * @phpstan-type Anchor array{backup: string, next: int, counter: int, sha256: string, prev: string}
 */
final class DbCarry {

	/** Domaine de la dérivation de clé et des données associées. */
	public const CONTEXT = 'g2rd-restore-dbcarry-v1';

	/** Clair d'un report, au plus (2 Mio : des dizaines de milliers de tables) ; au-delà, base trop volumineuse. */
	public const MAX_PLAIN_BYTES = 2097152;

	/** Segments d'une sauvegarde (`BackupIndex::MAX_SEGMENTS`) : borne du prochain segment et du compteur. */
	private const MAX_SEGMENTS = 4096;

	private const KEY_BYTES = 32;

	private const ID_PATTERN = '/\A[0-9a-f]{32}\z/';

	private const SHA_PATTERN = '/\A[0-9a-f]{64}\z/';

	/**
	 * @param string $dir    Dossier de la restauration (`…/restore/<restore_id>`).
	 * @param Sodium $sodium Moteur de chiffrement (natif ou compat).
	 */
	public function __construct(
		private readonly string $dir,
		private readonly Sodium $sodium
	) {
	}

	/**
	 * Scelle un report et l'écrit ; rend la nouvelle ancre. Le report précédent reste sur le disque.
	 *
	 * @param string      $secret   Clé éphémère de la sauvegarde (32 octets), jamais écrite ni journalisée.
	 * @param string      $backup   Identifiant de la sauvegarde (32 hex).
	 * @param int         $next     Rang du prochain segment `db` à lire (au moins 1).
	 * @param Anchor|null $previous Ancre du report précédent, null pour le premier.
	 * @param string      $plain    Clair du report (JSON, sans octet de SQL).
	 * @return Anchor
	 * @throws RestoreRefused DB_TOO_LARGE, DB_CARRY_INVALID, DIR_UNAVAILABLE, INTERNAL_ERROR.
	 */
	public function seal( string $secret, string $backup, int $next, ?array $previous, string $plain ): array {
		if ( strlen( $plain ) > self::MAX_PLAIN_BYTES ) {
			throw new RestoreRefused( RestoreRefused::DB_TOO_LARGE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( $next < 1 || $next >= self::MAX_SEGMENTS || ( null !== $previous && $previous['backup'] !== $backup ) ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$counter = null === $previous ? 1 : $previous['counter'] + 1;
		$prev    = null === $previous ? '' : $previous['sha256'];
		if ( $counter > self::MAX_SEGMENTS ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$key = $this->key( $secret, $backup, $counter );
		try {
			$nonce  = random_bytes( Sodium::AEAD_NONCE_BYTES );
			$sealed = $nonce . $this->sodium->aead_seal( $key, $nonce, $this->aad( $backup, $next, $counter, $prev ), $plain );
		} catch ( FormatError ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		} finally {
			$this->sodium->wipe( $key );
		}
		if ( ! WorkDir::replace_private( $this->path( $backup, $counter ), $sealed ) ) {
			throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return [
			'backup'  => $backup,
			'next'    => $next,
			'counter' => $counter,
			'sha256'  => hash( 'sha256', $sealed ),
			'prev'    => $prev,
		];
	}

	/**
	 * Ouvre le report de l'ancre : forme de l'ancre, empreinte du fichier, puis authentification.
	 * Une fois ouvert, les autres rapports de cette sauvegarde (l'ancien, ou le reliquat d'une
	 * tranche tuée) sont retirés. Le clair rendu est à effacer par l'appelant.
	 *
	 * @param string               $secret Clé éphémère de la sauvegarde (32 octets).
	 * @param string               $backup Identifiant de la sauvegarde (32 hex).
	 * @param array<string, mixed> $anchor Ancre lue de l'état.
	 * @throws RestoreRefused DB_CARRY_INVALID, INTERNAL_ERROR.
	 */
	public function open( string $secret, string $backup, array $anchor ): string {
		$anchor = $this->checked_anchor( $anchor, $backup );
		$sealed = $this->read( $this->path( $backup, $anchor['counter'] ) );
		if ( null === $sealed || ! hash_equals( $anchor['sha256'], hash( 'sha256', $sealed ) ) || strlen( $sealed ) < Sodium::AEAD_NONCE_BYTES + Sodium::AEAD_TAG_BYTES ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$key = $this->key( $secret, $backup, $anchor['counter'] );
		try {
			$plain = $this->sodium->aead_open(
				$key,
				substr( $sealed, 0, Sodium::AEAD_NONCE_BYTES ),
				$this->aad( $backup, $anchor['next'], $anchor['counter'], $anchor['prev'] ),
				substr( $sealed, Sodium::AEAD_NONCE_BYTES )
			);
		} catch ( FormatError ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		} finally {
			$this->sodium->wipe( $key );
		}
		if ( null === $plain ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$this->remove_files( $backup, $anchor['counter'] );

		return $plain;
	}

	/**
	 * Efface le clair d'un report rendu par open() (même effacement que pour les clés, par Sodium::wipe() : l'effacement direct de l'extension lève en compat).
	 *
	 * @param string $bytes Clair à effacer, remplacé en place.
	 */
	public function wipe( string &$bytes ): void {
		$this->sodium->wipe( $bytes );
	}

	/**
	 * Retire tous les rapports d'une sauvegarde (fin de sa passe `db`). Les autres noms restent.
	 *
	 * @param string $backup Identifiant de la sauvegarde (32 hex).
	 */
	public function discard( string $backup ): void {
		$this->remove_files( $backup, null );
	}

	/**
	 * @param int|null $keep Compteur à garder ; null pour tout retirer.
	 */
	private function remove_files( string $backup, ?int $keep ): void {
		if ( 1 !== preg_match( self::ID_PATTERN, $backup ) ) {
			return;
		}
		foreach ( (array) scandir( $this->dir ) as $name ) {
			if ( ! is_string( $name ) || 1 !== preg_match( '/\Adbcarry-' . $backup . '-([0-9]{1,5})\.bin(\.[0-9a-f]{16}\.tmp)?\z/', $name, $m ) ) {
				continue;
			}
			if ( null !== $keep && $keep === (int) $m[1] && '' === ( $m[2] ?? '' ) ) {
				continue;
			}
			WorkDir::remove_private_file( $this->dir . '/' . $name );
		}
	}

	/**
	 * Forme de l'ancre : exactement ses cinq champs, bornés ; le premier report n'a pas de précédent,
	 * les suivants en ont un.
	 *
	 * @param array<string, mixed> $anchor
	 * @return Anchor
	 * @throws RestoreRefused DB_CARRY_INVALID.
	 */
	private function checked_anchor( array $anchor, string $backup ): array {
		$keys = [ 'backup', 'next', 'counter', 'sha256', 'prev' ];
		if ( count( $anchor ) !== count( $keys ) || [] !== array_diff( $keys, array_keys( $anchor ) )
			|| $anchor['backup'] !== $backup || 1 !== preg_match( self::ID_PATTERN, $backup )
			|| ! is_int( $anchor['next'] ) || $anchor['next'] < 1 || $anchor['next'] >= self::MAX_SEGMENTS
			|| ! is_int( $anchor['counter'] ) || $anchor['counter'] < 1 || $anchor['counter'] > self::MAX_SEGMENTS
			|| ! is_string( $anchor['sha256'] ) || 1 !== preg_match( self::SHA_PATTERN, $anchor['sha256'] )
			|| ! is_string( $anchor['prev'] ) || ( 1 === $anchor['counter'] ? '' !== $anchor['prev'] : 1 !== preg_match( self::SHA_PATTERN, $anchor['prev'] ) ) ) {
			throw new RestoreRefused( RestoreRefused::DB_CARRY_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return [
			'backup'  => $anchor['backup'],
			'next'    => $anchor['next'],
			'counter' => $anchor['counter'],
			'sha256'  => $anchor['sha256'],
			'prev'    => $anchor['prev'],
		];
	}

	/**
	 * Clé propre à ce report : HKDF de la clé éphémère, avec la restauration, la sauvegarde et le compteur.
	 * À effacer par l'appelant.
	 *
	 * @throws RestoreRefused INTERNAL_ERROR (clé de mauvaise longueur, dossier qui n'est pas celui d'une restauration).
	 */
	private function key( string $secret, string $backup, int $counter ): string {
		$restore = $this->restore_id();
		if ( self::KEY_BYTES !== strlen( $secret ) || 1 !== preg_match( self::ID_PATTERN, $backup ) ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$prk = Hkdf::extract( self::CONTEXT, $secret );
		try {
			return Hkdf::expand( $prk, self::CONTEXT . '/key' . hex2bin( $restore ) . hex2bin( $backup ) . pack( 'N', $counter ), self::KEY_BYTES );
		} finally {
			$this->sodium->wipe( $prk );
		}
	}

	/** Données associées : tout ce qui situe le report dans la chaîne. */
	private function aad( string $backup, int $next, int $counter, string $prev ): string {
		return self::CONTEXT . hex2bin( $this->restore_id() ) . hex2bin( $backup ) . pack( 'N', $next ) . pack( 'N', $counter ) . ( '' === $prev ? str_repeat( "\0", 32 ) : hex2bin( $prev ) );
	}

	/** Identifiant de la restauration : le nom du dossier (`RestoreDir::for()` le fixe sur 32 hex). */
	private function restore_id(): string {
		$id = basename( $this->dir );
		if ( 1 !== preg_match( self::ID_PATTERN, $id ) ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return $id;
	}

	private function path( string $backup, int $counter ): string {
		return $this->dir . '/dbcarry-' . $backup . '-' . $counter . '.bin';
	}

	/** Contenu du fichier d'un report, null s'il manque, n'est pas un fichier du module ou dépasse la taille permise. */
	private function read( string $path ): ?string {
		$handle = WorkDir::open_private( $path, 'rb' );
		if ( null === $handle ) {
			return null;
		}
		try {
			$max   = Sodium::AEAD_NONCE_BYTES + self::MAX_PLAIN_BYTES + Sodium::AEAD_TAG_BYTES;
			$bytes = stream_get_contents( $handle, $max + 1 );
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- flux ouvert par open_private().
		}

		return is_string( $bytes ) && strlen( $bytes ) <= $max ? $bytes : null;
	}
}
