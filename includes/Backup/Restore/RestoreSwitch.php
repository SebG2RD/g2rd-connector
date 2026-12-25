<?php
/**
 * Case « Autoriser la restauration depuis G2RD WP Manager » (R-D9) : décochée par défaut, distincte
 * de celle des sauvegardes (un site peut sauvegarder sans accepter qu'on l'écrase). Constante
 * d'arrêt G2RD_CONNECTOR_DISABLE_RESTORE dans wp-config.php ; jamais sur un site secondaire.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\BackupSwitch;
use G2RD\Connector\Backup\Crypto\Aead;
use G2RD\Connector\Settings;

final class RestoreSwitch {

	public const DISABLE_CONSTANT = 'G2RD_CONNECTOR_DISABLE_RESTORE';

	public const CAPABILITY = 'encrypted_restore';

	/** Marqueur explicite (M5, D-M4-12) : 1 = préparation à blanc seulement (R2) ; R3 le passe à 2. */
	public const CONTRACT = 1;

	public static function disabled_by_constant(): bool {
		return defined( self::DISABLE_CONSTANT ) && (bool) constant( self::DISABLE_CONSTANT );
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'restore_enabled' ) && ! self::disabled_by_constant() && ! BackupSwitch::secondary_site();
	}

	public static function capability_available(): bool {
		return self::enabled() && (bool) Settings::get( 'remote_commands_enabled' ) && Aead::available();
	}
}
