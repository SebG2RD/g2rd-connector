<?php
/**
 * Bloc de premier niveau `restore` du relevé (plan M4, § 3.6). JAMAIS dans le bloc `backup`, que
 * la plateforme lit strictement (SiteBackupSnapshotApplier::KEYS) : une clé de plus y ferait
 * ignorer tout le bloc des sauvegardes. Aucun secret, aucun nom de fichier.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Snapshot;

use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Restore\RestoreSwitch;

final class RestoreBlock {

	/**
	 * @return array{contract: int, enabled: bool, disabled_by_constant: bool, phase: string, restore_id: string|null}
	 */
	public static function build(): array {
		try {
			$state = RestoreState::load()['state'];
		} catch ( \Throwable ) {
			$state = RestoreState::idle();
		}

		return [
			'contract'             => RestoreSwitch::CONTRACT,
			'enabled'              => RestoreSwitch::enabled(),
			'disabled_by_constant' => RestoreSwitch::disabled_by_constant(),
			'phase'                => (string) $state['phase'],
			'restore_id'           => is_string( $state['restore_id'] ?? null ) ? $state['restore_id'] : null,
		];
	}
}
