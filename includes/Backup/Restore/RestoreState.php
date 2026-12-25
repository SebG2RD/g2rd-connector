<?php
/**
 * État de la restauration (plan M4, § 3.4) : option `g2rd_restore_state` du site principal,
 * écrite par OptionRow sous condition (rev croissant), comme `g2rd_backup_state`. Elle commence par
 * `g2rd_` : l'import d'une base restaurée la garde (PreservedOptions, D-M4-4). R2 s'arrête à
 * `staged` ; `applying` et la suite n'existent qu'avec R3 (TRANSITIONS étendue alors).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\State\MainSite;
use G2RD\Connector\CommandRuns\OptionRow;

final class RestoreState {

	public const OPTION = 'g2rd_restore_state';

	public const IDLE = 'idle';

	public const KEYED = 'keyed';

	public const AUTHORIZED = 'authorized';

	public const FETCHING = 'fetching';

	public const STAGED = 'staged';

	public const ABORTED = 'aborted';

	public const FAILED = 'failed';

	public const PHASES = [ self::IDLE, self::KEYED, self::AUTHORIZED, self::FETCHING, self::STAGED, self::ABORTED, self::FAILED ];

	private const ACTIVE = [ self::KEYED, self::AUTHORIZED, self::FETCHING, self::STAGED ];

	/** Clôtures d'où une nouvelle demande peut repartir. */
	private const CLOSED = [ self::IDLE, self::ABORTED, self::FAILED ];

	private const TRANSITIONS = [
		self::KEYED      => [ self::AUTHORIZED, self::ABORTED, self::FAILED ],
		self::AUTHORIZED => [ self::FETCHING, self::ABORTED, self::FAILED ],
		self::FETCHING   => [ self::FETCHING, self::STAGED, self::ABORTED, self::FAILED ],
		self::STAGED     => [ self::ABORTED, self::FAILED ],
	];

	/** Durée de vie de `keyed` (M1) : approbation en attente (900 s) + fenêtre de livraison (12 h). */
	public const KEYED_TTL = 44100;

	/** Durée de vie d'`authorized` et de `fetching` (M1), comptée depuis `authorize` : `authorized_until`. */
	public const AUTHORIZED_TTL = 43200;

	public static function can_move( string $from, string $to ): bool {
		if ( in_array( $from, self::CLOSED, true ) ) {
			return self::KEYED === $to;
		}
		return in_array( $to, self::TRANSITIONS[ $from ] ?? [], true );
	}

	/** @param array<string, mixed> $state */
	public static function is_active( array $state ): bool {
		return in_array( $state['phase'] ?? null, self::ACTIVE, true );
	}

	/**
	 * Restauration à abandonner d'office (M1) : avant `applying` seulement. Une échéance absente vaut
	 * échue. Appelée par toute commande restore_* et par HeartbeatJob (SiteRestoreJob::expire_if_stale()).
	 *
	 * @param array<string, mixed> $state
	 */
	public static function expired( array $state, int $now ): bool {
		$at = static fn ( string $key ): int => is_int( $state[ $key ] ?? null ) ? $state[ $key ] : 0;

		return match ( $state['phase'] ?? null ) {
			self::KEYED                      => $now >= $at( 'started_at' ) + self::KEYED_TTL,
			self::AUTHORIZED, self::FETCHING => $now >= $at( 'authorized_until' ),
			self::STAGED                     => $now >= $at( 'staged_until' ),
			default                          => false,
		};
	}

	/**
	 * @return array{raw: string|null, state: array<string, mixed>}
	 * @throws \Throwable La base a refusé la lecture (l'appelant rend STORE_UNAVAILABLE).
	 */
	public static function load(): array {
		$raw = MainSite::run( static fn (): ?string => OptionRow::read_raw( self::OPTION ) );

		return [
			'raw'   => $raw,
			'state' => self::decode( $raw ),
		];
	}

	/**
	 * Écrit si l'option vaut encore $raw ; refuse une transition interdite (erreur de programmation).
	 *
	 * @param string|null          $raw   Valeur lue, null si l'option n'existe pas.
	 * @param array<string, mixed> $state Nouvel état.
	 * @return string|null Le JSON écrit, null si une autre requête est passée avant.
	 */
	public static function save( ?string $raw, array $state ): ?string {
		$before = self::decode( $raw )['phase'];
		if ( $before !== $state['phase'] && ! self::can_move( (string) $before, (string) $state['phase'] ) ) {
			throw new \LogicException( 'Transition de restauration interdite : ' . esc_html( $before . ' → ' . (string) $state['phase'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase interne échappée.
		}
		$state['v']          = 1;
		$state['rev']        = ( is_int( $state['rev'] ?? null ) ? $state['rev'] : 0 ) + 1;
		$state['updated_at'] = time();
		$json                = wp_json_encode( $state, JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $json ) ) {
			return null;
		}
		$written = MainSite::run(
			static fn () => null === $raw ? OptionRow::insert_ignore( self::OPTION, $json ) : OptionRow::replace( self::OPTION, $raw, $json )
		);

		return 1 === $written ? $json : null;
	}

	/**
	 * @param array<string, mixed>|null $last Issue de la dernière restauration (sans secret).
	 * @return array<string, mixed>
	 */
	public static function idle( ?array $last = null ): array {
		return [
			'v'          => 1,
			'rev'        => 0,
			'phase'      => self::IDLE,
			'restore_id' => null,
			'last'       => $last,
		];
	}

	/**
	 * @param string|null $raw Valeur brute de l'option.
	 * @return array<string, mixed>
	 */
	public static function decode( ?string $raw ): array {
		$data = null === $raw ? null : json_decode( $raw, true );
		if ( ! is_array( $data ) || ! in_array( $data['phase'] ?? null, self::PHASES, true ) ) {
			return self::idle();
		}

		/** @var array<string, mixed> $data */
		return $data;
	}
}
