<?php
/**
 * Interrupteur local de l'installation par URL (docs/install-from-url.md, § 2.1), sur le modèle de
 * Backup\BackupSwitch, sans en dépendre : réglage `install_from_url_enabled` (faux par défaut,
 * case des réglages du connecteur) et constante d'arrêt `G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL` (wp-config.php), lus
 * à chaque appel. Lu par la capacité annoncée ET de nouveau par la commande : un inventaire ancien
 * n'ouvre rien.
 *
 * Multisite : une extension ou un thème installé sert à tout le réseau. Un site secondaire ne
 * l'accepte jamais, case cochée ou non ; sur le site principal, seul le super-administrateur du
 * réseau devrait cocher la case (documenté, non verrouillé ici).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

use G2RD\Connector\Settings;

final class InstallSwitch {

	public const SETTING = 'install_from_url_enabled';

	public const DISABLE_CONSTANT = 'G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL';

	/** Causes d'extinction, de la plus forte à la plus faible. */
	public const OFF_SECONDARY_SITE = 'secondary_site';
	public const OFF_CONSTANT       = 'constant';
	public const OFF_SETTING        = 'setting';

	public static function disabled_by_constant(): bool {
		return defined( self::DISABLE_CONSTANT ) && (bool) constant( self::DISABLE_CONSTANT );
	}

	/**
	 * Pourquoi l'installation par URL est éteinte ici ; null si elle est allumée. Case allumée veut
	 * dire `true` strictement.
	 */
	public static function off_reason(): ?string {
		// Même règle que Backup\BackupSwitch::secondary_site(), sans dépendre du module des
		// sauvegardes (liste fermée de tests/Backup/NoWiringTest).
		if ( function_exists( 'is_multisite' ) && function_exists( 'is_main_site' ) && true === is_multisite() && true !== is_main_site() ) {
			return self::OFF_SECONDARY_SITE;
		}
		if ( self::disabled_by_constant() ) {
			return self::OFF_CONSTANT;
		}
		return true === Settings::get( self::SETTING ) ? null : self::OFF_SETTING;
	}

	/**
	 * Réseau multisite et utilisateur qui n'est pas super-administrateur : il ne règle pas la case
	 * (même règle que Backup\BackupSwitch::network_lock()). Sans effet sur l'extinction : la valeur
	 * enregistrée par un super-administrateur reste appliquée.
	 */
	private static function needs_super_admin(): bool {
		return function_exists( 'is_multisite' ) && true === is_multisite() && ! ( function_exists( 'is_super_admin' ) && true === is_super_admin() );
	}

	/**
	 * Phrase qui remplace l'aide de la case quand elle ne peut pas être changée ici (quoi, cause,
	 * action) ; null si elle est réglable.
	 */
	public static function lock_message(): ?string {
		return match ( self::off_reason() ) {
			self::OFF_SECONDARY_SITE => __( 'Sur un réseau multisite, l’installation par adresse ne s’accepte que sur le site principal : une extension ou un thème installé sert à tout le réseau, ce réglage n’a donc pas d’effet sur ce site. Action : demandez au super-administrateur du réseau de la régler depuis le site principal.', 'g2rd-connector' ),
			self::OFF_CONSTANT       => __( 'Aucune installation par adresse n’est acceptée sur ce site ; réglage bloqué. Cause probable : la constante G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL, posée par la personne qui gère l’hébergement. Action : la retirer de wp-config.php ; l’installation reprendra si elle était activée.', 'g2rd-connector' ),
			default                  => self::needs_super_admin() ? __( 'Sur un réseau multisite, seul un super-administrateur peut régler l’installation par adresse : une extension ou un thème installé sert à tout le réseau. Action : demandez au super-administrateur du réseau de la régler depuis le site principal.', 'g2rd-connector' ) : null,
		};
	}

	/**
	 * Retire la case d'un lot de réglages quand elle est verrouillée : la valeur enregistrée est
	 * gardée. Même règle pour le panneau React et le formulaire PHP.
	 *
	 * @param array<string, mixed> $settings Réglages à enregistrer.
	 * @return array<string, mixed>
	 */
	public static function without_locked_setting( array $settings ): array {
		if ( array_key_exists( self::SETTING, $settings ) && null !== self::lock_message() ) {
			unset( $settings[ self::SETTING ] );
		}
		return $settings;
	}
}
