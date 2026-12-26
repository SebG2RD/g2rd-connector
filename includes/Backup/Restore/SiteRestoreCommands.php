<?php
/**
 * Commandes restore_* (plan M4, R2-9) : point d'entrée appelé par CommandExecutor. Toutes sous le
 * verrou des sauvegardes (BackupLock::for_slice) : une sauvegarde et une restauration ne tournent
 * jamais ensemble, une tranche à la fois. Refus du site secondaire avant le verrou, comme
 * BackupCommands. `restore_abort` reste permis case décochée : la décocher doit pouvoir arrêter une
 * restauration en cours et effacer son dossier.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\BackupSwitch;
use G2RD\Connector\Backup\Commands\BackupRefused;
use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Gate\BackupLock;

final class SiteRestoreCommands {

	/** R2 ; R3 ajoute restore_apply et restore_revert. */
	public const NAMES = [ 'restore_start', 'restore_step', 'restore_abort' ];

	public static function is_restore_command( string $command ): bool {
		return in_array( $command, self::NAMES, true );
	}

	/**
	 * @param array<mixed>         $payload
	 * @param array<string, mixed> $site    Site léger lu par CommandExecutor, hors du module : prefix, multisite, siteurl, home, wp_version, connector_dir.
	 * @return array<string, mixed>
	 * @throws RestoreRefused Refus à code stable (CommandExecutor le rend avec error_code et retry_after).
	 */
	public static function run( string $command, array $payload, array $site ): array {
		if ( BackupSwitch::secondary_site() || ( 'restore_abort' !== $command && ! RestoreSwitch::enabled() ) ) {
			throw new RestoreRefused( RestoreRefused::DISABLED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( 'restore_abort' !== $command && '' === ( $site['connector_dir'] ?? '' ) ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante : extension hors du dossier du site ou derrière un lien.
		}
		$now = time();

		return self::locked(
			static function () use ( $command, $payload, $site, $now ): array {
				$job = new SiteRestoreJob( new Sodium(), $site );

				return match ( $command ) {
					'restore_start' => $job->start( $payload, $now ),
					'restore_step'  => $job->step( $payload, $now ),
					default         => $job->abort( $payload, $now ),
				};
			},
			$now
		);
	}

	/**
	 * Échéances d'office (M1), à chaque battement : lecture seule tant que rien n'est échu, sous le verrou
	 * des tranches sinon. Verrou pris par une autre tranche : l'échéance sera revue au battement suivant.
	 */
	public static function expire_stale( int $now ): void {
		$loaded = RestoreState::load();
		if ( ! RestoreState::is_active( $loaded['state'] ) || ! RestoreState::expired( $loaded['state'], $now ) ) {
			return;
		}
		try {
			self::locked(
				static fn (): bool => SiteRestoreJob::expire_if_stale( $now ),
				$now
			);
		} catch ( RestoreRefused $refusal ) {
			if ( RestoreRefused::LOCK_UNAVAILABLE !== $refusal->reason_code() ) {
				throw $refusal;
			}
		}
	}

	/**
	 * Exécution sous le verrou des tranches ; un verrou pris (sauvegarde, mise à jour, autre tranche)
	 * devient `restore_lock_unavailable`, réessayable.
	 *
	 * @param callable(): mixed $operation
	 * @throws RestoreRefused
	 */
	private static function locked( callable $operation, int $now ): mixed {
		try {
			return BackupLock::for_slice( $operation, $now );
		} catch ( BackupRefused ) {
			throw new RestoreRefused( RestoreRefused::LOCK_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}
}
