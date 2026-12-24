<?php
/**
 * Options gardées telles quelles pendant l'import d'une base restaurée (plan M4, D-M4-4) : toute
 * ligne dont le nom commence par `g2rd_` est reprise de la table VIVANTE, et toute ligne `g2rd_`
 * du dump est écartée. Règle par préfixe, pas par liste : jeton du site, politique et registre des
 * signatures, état des sauvegardes et de la restauration, points de restauration, ligne de la
 * commande en cours (`g2rd_cmdrun_*`), tickets de connexion. Une option ajoutée plus tard est
 * couverte sans y penser (PreservedOptionsTest dérive le relevé des constantes du code).
 *
 * Limite écrite : les transients du connecteur (`_transient_g2rd_…`) ne sont pas préservés ; ils
 * suivent la base restaurée (fenêtre des échecs de connexion, jeton de santé d'un retour arrière).
 *
 * R1 (dormant) : aucun appelant hors des essais ; R3 l'emploie à l'import et à la bascule.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

final class PreservedOptions {

	public const PREFIX = 'g2rd_';

	/**
	 * @param string $option_name Nom de l'option (sensible à la casse, comme sql_condition()).
	 */
	public static function preserved( string $option_name ): bool {
		return str_starts_with( $option_name, self::PREFIX );
	}

	/**
	 * Condition SQL sur `option_name`, équivalente à preserved() : « _ » échappé par « ! » (sinon il
	 * vaudrait n'importe quel caractère ; « ! » plutôt que « \ » pour ne pas dépendre de
	 * NO_BACKSLASH_ESCAPES), et comparaison binaire (option_name est souvent en collation insensible
	 * à la casse : `G2RD_x` d'une autre extension serait sinon gardé). Texte constant, sans valeur
	 * venue du site ; dans $wpdb->prepare(), doubler « % ».
	 */
	public static function sql_condition(): string {
		return "option_name LIKE CAST('g2rd!_%' AS BINARY) ESCAPE '!'";
	}
}
