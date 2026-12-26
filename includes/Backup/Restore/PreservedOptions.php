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
	 * Préfixe comparé sans tenir compte de la casse ASCII, comme sql_condition() avec la collation
	 * d'option_name et comme son index unique (décision du 24/12/2026) : `G2RD_x` est préservé.
	 * Limite : une collation qui assimile aussi des lettres accentuées (`ĝ2rd_`) en garderait un peu
	 * plus côté SQL ; aucune option du connecteur ne prend cette forme.
	 *
	 * @param string $option_name Nom de l'option.
	 */
	public static function preserved( string $option_name ): bool {
		return 0 === strncasecmp( $option_name, self::PREFIX, strlen( self::PREFIX ) );
	}

	/**
	 * Condition SQL sur `option_name`, le souligné échappé par `!` (sinon `_` vaudrait n'importe quel
	 * caractère), sans antislash : NO_BACKSLASH_ESCAPES ne le laisserait rien échapper. Texte constant, sans valeur venue du site ; dans
	 * $wpdb->prepare(), doubler « % ».
	 *
	 * Sa casse suit la collation d'option_name (en général insensible à la casse, comme l'index
	 * unique), donc preserved() : une ligne `G2RD_…` du dump est écartée et ne heurte jamais la ligne
	 * vivante `g2rd_…`.
	 */
	public static function sql_condition(): string {
		return "option_name LIKE 'g2rd!_%' ESCAPE '!'";
	}
}
