<?php
/**
 * Refus des commandes `install_plugin_url` / `install_theme_url`, avec un code stable que la
 * plateforme lit (`error_code`, lettres minuscules et `_` seulement : elle rejette tout autre
 * caractère). Le message suit le format du connecteur : quoi, cause probable, action. Il ne porte
 * jamais l'URL (elle peut contenir un jeton signé), ni chemin du serveur, ni texte tiers non filtré.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

final class InstallRefused extends \RuntimeException {

	public const INVALID_REQUEST    = 'install_invalid_request';
	public const NOT_ALLOWED        = 'install_not_allowed';
	public const SOURCE_NOT_ALLOWED = 'install_source_not_allowed';
	public const DOWNLOAD_FAILED    = 'install_download_failed';
	public const TOO_LARGE          = 'install_too_large';
	public const HASH_MISMATCH      = 'install_hash_mismatch';
	public const ARCHIVE_INVALID    = 'install_archive_invalid';
	public const ALREADY_INSTALLED  = 'install_already_installed';
	public const FAILED             = 'install_failed';

	/** Tous les codes, dans l'ordre du document de conception (docs/install-from-url.md, § 2.4). */
	public const CODES = [
		self::INVALID_REQUEST,
		self::NOT_ALLOWED,
		self::SOURCE_NOT_ALLOWED,
		self::DOWNLOAD_FAILED,
		self::TOO_LARGE,
		self::HASH_MISMATCH,
		self::ARCHIVE_INVALID,
		self::ALREADY_INSTALLED,
		self::FAILED,
	];

	private string $reason_code;

	/**
	 * @param string $reason_code Un des codes ci-dessus.
	 * @param string $detail      Précision sûre (nom d'hôte, code HTTP, texte tiers déjà filtré) ;
	 *                            jamais d'URL.
	 * @throws \InvalidArgumentException Code inconnu : erreur de programmation.
	 */
	public function __construct( string $reason_code, string $detail = '' ) {
		if ( ! in_array( $reason_code, self::CODES, true ) ) {
			throw new \InvalidArgumentException( 'Code de refus d’installation inconnu : ' . esc_html( $reason_code ) );
		}
		$this->reason_code = $reason_code;
		$message           = self::message_for( $reason_code );
		if ( '' !== $detail ) {
			/* translators: %s: précision technique sûre (hôte, code HTTP, message filtré). */
			$message .= ' ' . sprintf( __( 'Détail : %s.', 'g2rd-connector' ), $detail );
		}
		parent::__construct( $message );
	}

	/**
	 * Refus `install_not_allowed` de l'interrupteur local, avec la phrase de sa cause : celle des
	 * droits de fichiers (DISALLOW_FILE_MODS, zip) serait fausse ici.
	 *
	 * @param string $cause Une cause InstallSwitch::OFF_*.
	 */
	public static function switched_off( string $cause ): self {
		$refused          = new self( self::NOT_ALLOWED );
		$refused->message = match ( $cause ) {
			InstallSwitch::OFF_SECONDARY_SITE => __( 'Installation refusée : ce site fait partie d’un réseau multisite sans en être le site principal. Rien n’a été téléchargé. Cause probable : une extension ou un thème installé sert à tout le réseau, seul le site principal accepte donc l’installation par adresse. Action : lancer l’installation sur le site principal du réseau, après accord du super-administrateur.', 'g2rd-connector' ),
			InstallSwitch::OFF_CONSTANT       => __( 'Installation refusée : l’installation d’extensions et de thèmes par adresse est bloquée sur ce site. Rien n’a été téléchargé. Cause probable : la constante G2RD_CONNECTOR_DISABLE_INSTALL_FROM_URL, posée dans wp-config.php par la personne qui gère l’hébergement. Action : lui demander de la retirer, ou installer l’extension depuis l’administration WordPress.', 'g2rd-connector' ),
			default                           => __( 'Installation refusée : l’installation d’extensions et de thèmes par adresse est désactivée sur ce site. Rien n’a été téléchargé. Cause probable : case « Installation par adresse » décochée dans les réglages du connecteur G2RD (désactivée par défaut). Action : un administrateur du site la coche puis enregistre (sur un réseau multisite, le super-administrateur, depuis le site principal), ou installe l’extension depuis l’administration WordPress.', 'g2rd-connector' ),
		};
		return $refused;
	}

	public function reason_code(): string {
		return $this->reason_code;
	}

	/**
	 * Issue d'une commande refusée, de la forme de CommandExecutor::run().
	 *
	 * @return array{status: string, error: string, error_code: string}
	 */
	public function outcome(): array {
		return [
			'status'     => 'failed',
			'error'      => $this->getMessage(),
			'error_code' => $this->reason_code,
		];
	}

	private static function message_for( string $code ): string {
		return match ( $code ) {
			self::INVALID_REQUEST    => __( 'Installation refusée : la demande est incomplète ou mal formée (adresse de l’archive, empreinte SHA-256 de 64 caractères hexadécimaux, taille maximale ou nom de dossier). Rien n’a été installé. Cause probable : plateforme incompatible avec cette version du connecteur. Action : vérifier l’adresse et l’empreinte saisies, puis mettre à jour le connecteur G2RD si le refus se répète.', 'g2rd-connector' ),
			self::NOT_ALLOWED        => __( 'Installation refusée : ce site n’accepte pas l’installation d’extensions ou de thèmes à distance. Rien n’a été installé. Cause probable : modifications de fichiers interdites dans wp-config.php (DISALLOW_FILE_MODS), extension PHP « zip » absente, ou dossier temporaire de WordPress non accessible en écriture. Action : faire vérifier ces réglages par l’hébergeur ou l’administrateur du site, ou installer l’extension depuis l’administration WordPress.', 'g2rd-connector' ),
			self::SOURCE_NOT_ALLOWED => __( 'Installation refusée : l’adresse de l’archive ne fait pas partie des sources autorisées. Rien n’a été téléchargé. Cause probable : adresse en http, avec identifiants ou port particulier, hôte absent de la liste de confiance, ou hôte qui pointe vers un réseau interne (y compris après une redirection). Action : utiliser une adresse https d’un hôte autorisé (GitHub par défaut), ou faire ajouter l’hôte à la liste de confiance.', 'g2rd-connector' ),
			self::DOWNLOAD_FAILED    => __( 'Installation refusée : l’archive n’a pas pu être téléchargée. Rien n’a été installé. Cause probable : serveur source injoignable depuis ce site, lien expiré ou introuvable, trop de redirections, ou délai de 90 secondes dépassé. Action : vérifier que l’adresse s’ouvre bien, puis réessayer.', 'g2rd-connector' ),
			self::TOO_LARGE          => __( 'Installation refusée : l’archive dépasse la taille maximale autorisée. Rien n’a été installé. Cause probable : mauvaise archive, ou extension plus volumineuse que la limite (64 Mo au plus). Action : vérifier l’archive, ou installer cette extension depuis l’administration WordPress.', 'g2rd-connector' ),
			self::HASH_MISMATCH      => __( 'Installation refusée : l’empreinte SHA-256 de l’archive téléchargée ne correspond pas à celle saisie. Rien n’a été installé, l’archive a été supprimée. Cause probable : empreinte mal copiée, archive remplacée par une autre version, ou fichier modifié en route. Action : recalculer l’empreinte de l’archive officielle de l’éditeur, puis réessayer.', 'g2rd-connector' ),
			self::ARCHIVE_INVALID    => __( 'Installation refusée : l’archive n’a pas la forme d’une extension ou d’un thème WordPress. Rien n’a été installé. Cause probable : archive illisible ou vide, plusieurs dossiers à la racine, chemins qui sortent du dossier, archive trop volumineuse une fois décompressée, ou dossier différent du nom attendu. Action : utiliser l’archive d’installation fournie par l’éditeur (un seul dossier à la racine).', 'g2rd-connector' ),
			self::ALREADY_INSTALLED  => __( 'Installation refusée : cette extension ou ce thème est déjà présent sur le site. Rien n’a été modifié. Cause probable : déjà installé, éventuellement désactivé. Action : utiliser la mise à jour depuis la plateforme plutôt qu’une nouvelle installation.', 'g2rd-connector' ),
			self::FAILED             => __( 'Installation échouée : WordPress n’a pas pu installer l’archive, pourtant vérifiée. Cause probable : l’archive n’est pas une extension ou un thème valide, ou les fichiers n’ont pas pu être copiés (droits, espace disque). Action : consulter le détail ci-dessous, puis essayer l’installation depuis l’administration WordPress.', 'g2rd-connector' ),
			default                  => throw new \InvalidArgumentException( 'Code de refus d’installation sans phrase : ' . esc_html( $code ) ),
		};
	}
}
