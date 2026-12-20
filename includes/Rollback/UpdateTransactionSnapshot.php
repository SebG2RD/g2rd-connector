<?php
/**
 * Bloc `update_txn` de l'inventaire (1.19.0) : la mise à jour protégée ouverte sur ce site, s'il
 * y en a une, telle que la plateforme doit la connaître pour ne pas trancher trop tôt le constat
 * d'une commande reçue deux fois ou restée sans réponse (plan « Campagnes : délai d'inactivité et
 * doublons », lot E, côté manager).
 *
 * Ce qui part : le fichier de l'extension, l'étape, l'âge de la dernière étape et de l'ouverture
 * (en secondes, mesurés par l'horloge du site : aucune comparaison d'horloges entre le site et la
 * plateforme), et deux drapeaux calculés ici : `live` (UpdateTransaction::is_live()) et `recovered`
 * (une reprise a déjà été faite, UpdateTransaction::recovery_already_attempted()). Jamais
 * l'identifiant interne, le jeton de reprise ni le contexte (version de départ, état d'activation).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Rollback;

final class UpdateTransactionSnapshot {

	/** Capacité annoncée par /snapshot : le manager lit la capacité, jamais un numéro de version. */
	public const CAPABILITY = 'update_txn';

	/** Bornes des chaînes envoyées (colonne du fichier d'extension côté manager : 255). */
	private const FILE_MAX_LENGTH = 255;
	private const STEP_MAX_LENGTH = 32;

	/**
	 * @return array{plugin_file: string, step: string, age_seconds: int, open_seconds: int, live: bool, recovered: bool}|null
	 */
	public static function describe( int $now ): ?array {
		$txn = UpdateTransaction::peek();
		if ( null === $txn ) {
			return null;
		}

		return [
			'plugin_file'  => substr( (string) $txn['plugin_file'], 0, self::FILE_MAX_LENGTH ),
			'step'         => substr( (string) $txn['step'], 0, self::STEP_MAX_LENGTH ),
			'age_seconds'  => max( 0, $now - (int) ( $txn['updated_at'] ?? 0 ) ),
			'open_seconds' => max( 0, $now - (int) ( $txn['started_at'] ?? 0 ) ),
			'live'         => UpdateTransaction::is_live( $txn, $now ),
			'recovered'    => UpdateTransaction::recovery_already_attempted( $txn ),
		];
	}
}
