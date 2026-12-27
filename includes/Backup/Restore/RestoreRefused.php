<?php
/**
 * Refus à code stable des commandes restore_* (plan M4, R1-2 ; contrat
 * tests/fixtures/restore-commands-v1.json, partagé à l'octet avec la plateforme). Même forme
 * d'issue que Commands\BackupRefused (status, error, error_code, retry_after) : la plateforme les
 * lit avec le même code. Message : quoi, cause probable, action ; jamais d'URL, de clé, de chemin
 * ni de contenu.
 *
 * R1 (dormant) : aucune commande ne lève encore ces refus ; R2 et R3 les emploient.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

final class RestoreRefused extends \RuntimeException {

	public const DISABLED = 'restore_disabled';

	public const ALREADY_RUNNING = 'restore_already_running';

	public const UNKNOWN = 'restore_unknown';

	public const INVALID_PAYLOAD = 'restore_invalid_payload';

	public const ATTESTATION_INVALID = 'restore_attestation_invalid';

	public const ATTESTATION_EXPIRED = 'restore_attestation_expired';

	public const NOT_CLEAN = 'restore_not_clean';

	public const INDEX_INVALID = 'restore_index_invalid';

	public const INTEGRITY_FAILED = 'restore_integrity_failed';

	public const SEGMENT_MISSING = 'segment_missing';

	public const URL_REFUSED = 'restore_url_refused';

	public const STORAGE_UNAVAILABLE = 'restore_storage_unavailable';

	public const DISK_LOW = 'restore_disk_low';

	public const RETURN_POINT_IMPOSSIBLE = 'restore_return_point_impossible';

	public const SITE_MISMATCH = 'restore_site_mismatch';

	public const MULTISITE_UNSUPPORTED = 'restore_multisite_unsupported';

	public const PREFIX_MISMATCH = 'restore_prefix_mismatch';

	public const DUMP_REFUSED = 'restore_dump_refused';

	public const PAYLOAD_INVALID = 'restore_payload_invalid';

	public const STAGING_EXPIRED = 'restore_staging_expired';

	public const LOCK_UNAVAILABLE = 'restore_lock_unavailable';

	public const STORE_UNAVAILABLE = 'restore_store_unavailable';

	/** Paire de signature ou chiffrement au repos absent, secret éphémère indéchiffrable, erreur inattendue : définitif, sans nouvel essai. */
	public const INTERNAL_ERROR = 'restore_internal_error';

	public const DIR_UNAVAILABLE = 'restore_dir_unavailable';

	public const STEP_OUT_OF_ORDER = 'restore_step_out_of_order';

	// Ajoutés après la relecture de sécurité du plan ; R3 les emploie, déclarés ici une seule fois.

	public const PREFIX_AMBIGUOUS = 'restore_prefix_ambiguous';

	public const SWITCH_TOO_LONG = 'restore_switch_too_long';

	public const AUTHORIZATION_EXPIRED = 'restore_authorization_expired';

	public const DB_IMPORT_FAILED = 'restore_db_import_failed';

	public const REVERT_FAILED = 'restore_revert_failed';

	public const REVERT_NOT_LATEST = 'restore_revert_not_latest';

	public const SALTS_CHANGED = 'restore_salts_changed';

	/** Retour arrière manuel refusé par le contrôle à blanc, avant la garde (R3-6). */
	public const REVERT_CONFLICT = 'restore_revert_conflict';

	/** Raison d'un retour arrière d'office (R3-5), écrite au rapport ; jamais levée comme refus d'une commande. */
	public const SWITCH_INTERRUPTED = 'restore_switch_interrupted';

	/** Base de la sauvegarde au-delà de ce que la préparation sait lire en tranches (plafond de taille, R2-7 bis) ; définitif. */
	public const DB_TOO_LARGE = 'restore_db_too_large';

	/** Report scellé de la passe db absent, altéré, rejoué ou échangé (R2-7 bis) ; définitif, jamais de repli en clair. */
	public const DB_CARRY_INVALID = 'restore_db_carry_invalid';

	/** Tous les codes, dans l'ordre du plan. */
	public const CODES = [
		self::DISABLED,
		self::ALREADY_RUNNING,
		self::UNKNOWN,
		self::INVALID_PAYLOAD,
		self::ATTESTATION_INVALID,
		self::ATTESTATION_EXPIRED,
		self::NOT_CLEAN,
		self::INDEX_INVALID,
		self::INTEGRITY_FAILED,
		self::SEGMENT_MISSING,
		self::URL_REFUSED,
		self::STORAGE_UNAVAILABLE,
		self::DISK_LOW,
		self::RETURN_POINT_IMPOSSIBLE,
		self::SITE_MISMATCH,
		self::MULTISITE_UNSUPPORTED,
		self::PREFIX_MISMATCH,
		self::DUMP_REFUSED,
		self::PAYLOAD_INVALID,
		self::STAGING_EXPIRED,
		self::LOCK_UNAVAILABLE,
		self::STORE_UNAVAILABLE,
		self::INTERNAL_ERROR,
		self::DIR_UNAVAILABLE,
		self::STEP_OUT_OF_ORDER,
		self::PREFIX_AMBIGUOUS,
		self::SWITCH_TOO_LONG,
		self::AUTHORIZATION_EXPIRED,
		self::DB_IMPORT_FAILED,
		self::REVERT_FAILED,
		self::REVERT_NOT_LATEST,
		self::SALTS_CHANGED,
		self::REVERT_CONFLICT,
		self::SWITCH_INTERRUPTED,
		self::DB_TOO_LARGE,
		self::DB_CARRY_INVALID,
	];

	/**
	 * Codes passagers : la plateforme réessaie après ce délai (secondes). Valeurs du contrat
	 * (docs/backup-restore.md § 8, dépôt de la plateforme). Pas le plafond de 60 s des sauvegardes :
	 * Rest\CommandController transmet un `retry_after` de 1 à 3 600 s.
	 */
	private const DEFAULT_RETRY = [
		self::LOCK_UNAVAILABLE    => 30,
		self::STORE_UNAVAILABLE   => 60,
		self::STORAGE_UNAVAILABLE => 120,
	];

	private string $reason_code;

	private ?int $retry;

	/** @var array<string, mixed>|null */
	private ?array $report;

	/**
	 * @param string                    $reason_code Un des codes de CODES.
	 * @param array<string, mixed>|null $report      État courant (nombres et codes), pour `restore_step_out_of_order` seulement : la plateforme y lit où en est le site.
	 * @throws \InvalidArgumentException Code inconnu : erreur de programmation.
	 */
	public function __construct( string $reason_code, ?array $report = null ) {
		if ( ! in_array( $reason_code, self::CODES, true ) ) {
			throw new \InvalidArgumentException( 'Code de refus de restauration inconnu : ' . esc_html( $reason_code ) );
		}
		$this->reason_code = $reason_code;
		$this->retry       = self::DEFAULT_RETRY[ $reason_code ] ?? null;
		$this->report      = $report;
		parent::__construct( self::sentence( $reason_code ) );
	}

	public function reason_code(): string {
		return $this->reason_code;
	}

	public function retry_after(): ?int {
		return $this->retry;
	}

	/**
	 * Issue d'une commande refusée, de la forme de BackupRefused::outcome().
	 *
	 * @return array{status: string, error: string, error_code: string, retry_after?: int, detail?: array<string, mixed>}
	 */
	public function outcome(): array {
		$outcome = [
			'status'     => 'failed',
			'error'      => $this->getMessage(),
			'error_code' => $this->reason_code,
		];
		if ( null !== $this->retry ) {
			$outcome['retry_after'] = $this->retry;
		}
		if ( null !== $this->report ) {
			$outcome['detail'] = $this->report;
		}

		return $outcome;
	}

	/**
	 * Phrase d'un code (quoi, cause probable, action), traduisible : chaînes littérales pour
	 * l'extraction, d'où le match plutôt qu'une constante.
	 *
	 * @param string $code Code connu (contrôlé par le constructeur).
	 */
	private static function sentence( string $code ): string {
		return match ( $code ) {
			self::DISABLED                => __( 'La restauration est désactivée sur ce site. Cause probable : la case « Autoriser la restauration depuis G2RD WP Manager » n’est pas cochée, ou la constante d’arrêt est posée. Action : la cocher dans les réglages du connecteur si vous voulez restaurer.', 'g2rd-connector' ),
			self::ALREADY_RUNNING         => __( 'Une autre restauration est en cours sur ce site. Cause probable : une demande précédente n’est pas terminée. Action : la terminer ou l’abandonner avant d’en lancer une autre.', 'g2rd-connector' ),
			self::UNKNOWN                 => __( 'Cette restauration est inconnue du site. Cause probable : elle a été abandonnée ou terminée. Action : relancer une restauration depuis le manager.', 'g2rd-connector' ),
			self::INVALID_PAYLOAD         => __( 'La demande de restauration est mal formée. Cause probable : versions incompatibles du manager et du connecteur. Action : mettre à jour le connecteur.', 'g2rd-connector' ),
			self::ATTESTATION_INVALID     => __( 'L’attestation de restauration n’est pas valide. Cause probable : elle n’a pas été signée par le service de clés G2RD, ou elle vise un autre site ou une autre demande. Action : ne pas insister ; relancer la restauration et prévenir le support si cela se répète.', 'g2rd-connector' ),
			self::ATTESTATION_EXPIRED     => __( 'L’attestation de restauration a expiré. Cause probable : trop de temps entre l’approbation et la restauration. Action : relancer la restauration.', 'g2rd-connector' ),
			self::NOT_CLEAN               => __( 'Cette sauvegarde n’est pas attestée saine : elle ne sera pas restaurée. Cause probable : analyse absente, trop ancienne ou défavorable. Action : choisir une sauvegarde vérifiée saine.', 'g2rd-connector' ),
			self::INDEX_INVALID           => __( 'L’index de la sauvegarde ne correspond pas à ce qui a été approuvé. Cause probable : sauvegarde modifiée ou substituée. Action : choisir une autre sauvegarde et vérifier les accès au stockage.', 'g2rd-connector' ),
			self::INTEGRITY_FAILED        => __( 'Cette sauvegarde a été modifiée ou abîmée depuis son dépôt : elle ne sera pas restaurée. Cause probable : un fichier a été changé sur le stockage. Action : choisir une autre sauvegarde et vérifier les accès au stockage.', 'g2rd-connector' ),
			self::SEGMENT_MISSING         => __( 'Une partie de cette sauvegarde est introuvable sur le stockage. Cause probable : fichier effacé ou stockage injoignable. Action : vérifier le stockage ou choisir une autre sauvegarde.', 'g2rd-connector' ),
			self::URL_REFUSED             => __( 'L’adresse de téléchargement a été refusée par le site. Cause probable : adresse hors du stockage attendu, non chiffrée ou expirée. Action : aucune si le manager renvoie de nouvelles adresses ; sinon relancer l’étape depuis le manager (les segments déjà reçus sont gardés).', 'g2rd-connector' ),
			self::STORAGE_UNAVAILABLE     => __( 'Le stockage n’a pas répondu. Cause probable : panne passagère du réseau ou du fournisseur. Action : aucune, le manager réessaie.', 'g2rd-connector' ),
			self::DISK_LOW                => __( 'Il n’y a pas assez de place sur le serveur du site pour préparer la restauration et garder l’état actuel. Cause probable : hébergement presque plein. Action : libérer de la place, puis relancer.', 'g2rd-connector' ),
			self::RETURN_POINT_IMPOSSIBLE => __( 'Le site ne peut pas garder une copie de son état actuel avant de restaurer : la restauration est refusée. Cause probable : droits de la base de données ou des fichiers insuffisants (dont wp-content/mu-plugins), clés étrangères entre tables, lien symbolique ou second disque dans les dossiers du site. Action : vérifier les droits et l’organisation des dossiers avec l’hébergeur.', 'g2rd-connector' ),
			self::SITE_MISMATCH           => __( 'Cette sauvegarde vient d’une autre adresse que celle du site actuel. Cause probable : le site a changé de domaine depuis la sauvegarde. Action : la restauration vers un autre domaine n’est pas prise en charge ; choisir une sauvegarde faite à l’adresse actuelle.', 'g2rd-connector' ),
			self::MULTISITE_UNSUPPORTED   => __( 'La restauration d’un réseau multisite n’est pas prise en charge. Cause probable : site en réseau. Action : utiliser la sauvegarde de votre hébergeur.', 'g2rd-connector' ),
			self::PREFIX_MISMATCH         => __( 'Le préfixe des tables de la sauvegarde diffère de celui du site. Cause probable : base renommée depuis la sauvegarde. Action : choisir une sauvegarde faite avec le préfixe actuel.', 'g2rd-connector' ),
			self::DUMP_REFUSED            => __( 'La copie de la base contient une instruction inattendue : elle ne sera pas rejouée. Cause probable : sauvegarde modifiée, ou format plus récent que ce connecteur. Action : mettre à jour le connecteur, sinon choisir une autre sauvegarde.', 'g2rd-connector' ),
			self::PAYLOAD_INVALID         => __( 'Le contenu déchiffré de la sauvegarde est illisible. Cause probable : sauvegarde abîmée ou faite par une version plus récente du connecteur. Action : mettre à jour le connecteur, sinon choisir une autre sauvegarde.', 'g2rd-connector' ),
			self::STAGING_EXPIRED         => __( 'La préparation de la restauration a expiré sans confirmation. Cause probable : plus de 30 minutes sans réponse. Action : relancer la restauration.', 'g2rd-connector' ),
			self::LOCK_UNAVAILABLE        => __( 'Le site est occupé par une sauvegarde, une mise à jour ou une autre tranche. Cause probable : travail en cours. Action : aucune, le manager réessaie.', 'g2rd-connector' ),
			self::INTERNAL_ERROR          => __( 'La restauration a rencontré une erreur interne sur ce site et a été arrêtée. Cause probable : clé de signature ou chiffrement du site indisponible, clés de sécurité de WordPress (wp-config.php) changées pendant la restauration, ou extension installée hors du dossier du site ou derrière un lien. Action : vérifier la clé de signature du site, que ses clés de sécurité sont inchangées et que l’extension est dans le dossier du site sans lien, puis relancer une restauration depuis le manager.', 'g2rd-connector' ),
			self::STORE_UNAVAILABLE       => __( 'L’état de la restauration est illisible pour l’instant. Cause probable : base de données du site momentanément indisponible. Action : aucune, le manager réessaie.', 'g2rd-connector' ),
			self::DIR_UNAVAILABLE         => __( 'Le dossier de travail de la restauration est inutilisable. Cause probable : droits des fichiers, ou lien symbolique à sa place. Action : vérifier les droits de wp-content avec l’hébergeur.', 'g2rd-connector' ),
			self::STEP_OUT_OF_ORDER       => __( 'Cette étape de restauration arrive dans le désordre. Cause probable : requête ancienne rejouée. Action : aucune, l’état actuel est renvoyé au manager.', 'g2rd-connector' ),
			self::PREFIX_AMBIGUOUS        => __( 'La base du site contient aussi une autre installation WordPress dont le préfixe commence comme celui du site : la restauration est refusée pour ne pas la toucher. Cause probable : deux sites dans la même base (par exemple wp_ et wp_shop_). Action : séparer les deux installations dans deux bases avec l’hébergeur, puis refaire une sauvegarde.', 'g2rd-connector' ),
			self::SWITCH_TOO_LONG         => __( 'La bascule de ce site prendrait plus de temps que le serveur n’en accorde à une requête : la restauration est refusée avant toute écriture. Cause probable : très grand nombre de fichiers, ou serveur lent. Action : contacter le support G2RD ; utiliser la sauvegarde de l’hébergeur en cas d’urgence.', 'g2rd-connector' ),
			self::AUTHORIZATION_EXPIRED   => __( 'Cette restauration a été abandonnée d’office : le téléchargement et la préparation n’ont pas été terminés à temps. Cause probable : manager ou stockage injoignable pendant plus de 12 heures. Action : relancer la restauration depuis le manager.', 'g2rd-connector' ),
			self::DB_IMPORT_FAILED        => __( 'La copie de la base n’a pas pu être chargée dans les tables de préparation : le site n’a pas été modifié et revient à son état d’avant. Cause probable : droits de la base, place insuffisante sur le serveur de base de données, ou instruction refusée par MySQL. Action : vérifier les droits et la place avec l’hébergeur, puis relancer.', 'g2rd-connector' ),
			self::REVERT_FAILED           => __( 'Le site n’a pas pu revenir à son état d’avant ; rien n’a été effacé. Cause probable : droits des fichiers ou de la base. Action : contacter le support G2RD, qui dispose du point de retour ; en dernier recours, la sauvegarde de l’hébergeur.', 'g2rd-connector' ),
			self::REVERT_NOT_LATEST       => __( 'Seule la dernière restauration de ce site peut être défaite. Cause probable : une restauration plus récente a eu lieu depuis. Action : défaire d’abord la plus récente, ou contacter le support G2RD.', 'g2rd-connector' ),
			self::SALTS_CHANGED           => __( 'Les clés secrètes (sels) de wp-config.php ont changé depuis le début de cette restauration : elle est arrêtée sans rien déplacer. Cause probable : sels renouvelés à la main ou par une extension de sécurité. Action : remettre les sels d’avant si possible, puis contacter le support G2RD, qui dispose du point de retour.', 'g2rd-connector' ),
			self::REVERT_CONFLICT         => __( 'Le retour à l’état d’avant n’a pas été lancé : rien n’a été touché, le site reste tel qu’il est. Cause probable : le site a changé depuis la restauration d’une façon qui empêche de la défaire sans risque (fichier remplacé par un lien ou un dossier, table renommée, point de retour modifié, dossier non inscriptible). Action : contacter le support G2RD, qui dispose du point de retour.', 'g2rd-connector' ),
			self::SWITCH_INTERRUPTED      => __( 'La bascule du site a été interrompue en route : elle a été défaite d’office et le site est revenu à son état d’avant. Cause probable : requête coupée par le serveur (délai, mémoire) ou hébergeur redémarré. Action : aucune pour le site ; contacter le support G2RD avant de relancer la restauration.', 'g2rd-connector' ),
			self::DB_TOO_LARGE            => __( 'La base de données de cette sauvegarde est trop volumineuse pour être préparée sur ce site : elle ne sera pas restaurée et rien n’a été modifié. Cause probable : la copie de la base dépasse la taille maximale que le connecteur sait relire en plusieurs étapes (ou compte un segment ou un nombre de tables démesurés). Action : choisir une sauvegarde plus ancienne et plus petite, ou contacter le support G2RD ; en dernier recours, utiliser la sauvegarde de l’hébergeur.', 'g2rd-connector' ),
			self::DB_CARRY_INVALID        => __( 'La lecture de la base de cette sauvegarde ne peut pas reprendre là où elle s’était arrêtée : la restauration est arrêtée et rien n’a été modifié sur le site. Cause probable : le fichier de reprise de la restauration a été modifié, remplacé ou effacé, ou l’état de la restauration est revenu en arrière. Action : relancer la restauration depuis le manager ; si cela se répète, prévenir le support G2RD.', 'g2rd-connector' ),
			default                       => throw new \InvalidArgumentException( 'Code de refus de restauration sans message : ' . esc_html( $code ) ),
		};
	}
}
