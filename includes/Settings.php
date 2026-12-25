<?php
/**
 * Gestion centralisée des options du plugin (URL manager, token site, statut).
 *
 * Toutes les valeurs sont stockées dans une seule clé wp_options
 * (`g2rd_connector_settings`) pour faciliter export/import et purge.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector;

final class Settings {

	public const OPTION_KEY = 'g2rd_connector_settings';

	/**
	 * Copie au format v1 du site_token COURANT, créée à sa migration au format v2 (K4,
	 * seulement si l'écriture v2 est activée, cf. TOKEN_V2_CONSTANT).
	 * Jamais lue par le plugin, non autochargée : elle permet de remettre en service
	 * un site dont le connecteur aurait été rétrogradé à la main vers une version
	 * ≤ 1.12.0-rc.4, qui ne sait lire que le format v1. Une fois créée, elle suit le
	 * jeton : régénérée à chaque enrôlement, vidée (jamais supprimée) à la déconnexion.
	 */
	public const TOKEN_BACKUP_OPTION = 'g2rd_connector_site_token_v1';

	/**
	 * Constante de wp-config.php (donc hors base) qui active le mode strict : le jeton
	 * stocké au format v1 seul ou en clair est refusé dès qu'un algorithme authentifié
	 * sert à l'écriture. Dormant par défaut (cf. strict_token_storage).
	 */
	public const STRICT_CONSTANT = 'G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN';

	/**
	 * Constante de wp-config.php qui active l'ÉCRITURE du format v2 (et la migration
	 * v1 → v2). Dormante par défaut : tant qu'une version publiée pourrait encore
	 * revenir à un code qui ne lit pas le v2 (≤ 1.12.0-rc.4), le site continue
	 * d'écrire le format v1. La LECTURE du v2 ne dépend jamais de cette option ; la
	 * retirer ramène un jeton v2 au format v1 à la première écriture des réglages
	 * (cf. token_v2_enabled, migrate_token_format).
	 */
	public const TOKEN_V2_CONSTANT = 'G2RD_CONNECTOR_TOKEN_V2';

	/** Préfixe du format v1 : AES-256-CBC, sans authentification (1.6.7 à 1.12.0-rc.4). */
	private const PREFIX_V1 = 'enc:v1:';

	/** Préfixe du format v2 : chiffrement authentifié, algorithme écrit dans la valeur. */
	private const PREFIX_V2 = 'enc:v2:';

	/** Données associées (GCM) et étiquette de dérivation des clés du format v2. */
	private const V2_AAD = 'g2rd-connector|site_token|v2';

	/** Ordre de préférence des algorithmes d'écriture (le plus sûr d'abord). */
	private const CIPHER_PREFERENCE = [ 'sb', 'gcm', 'v1' ];

	private const SB_NONCE_BYTES  = 24;
	private const GCM_NONCE_BYTES = 12;
	private const TAG_BYTES       = 16;

	/**
	 * Jetons déjà déchiffrés pendant la requête, indexés par la valeur stockée.
	 * `authenticated` : le contenu a passé un contrôle d'intégrité (v2, ou v1 qui
	 * enveloppe un v2).
	 *
	 * @var array<string, array{plain: string, authenticated: bool}>
	 */
	private static array $plain_cache = [];

	/**
	 * Fonctions sodium appelées (extension native, ou celles que définit sodium_compat).
	 * Indirection réservée aux tests, qui simulent un hébergeur sans l'extension ;
	 * jamais modifiée en production.
	 *
	 * @var array{box: string, open: string}
	 */
	private static array $sodium = [
		'box'  => 'sodium_crypto_secretbox',
		'open' => 'sodium_crypto_secretbox_open',
	];

	/**
	 * Schéma + valeurs par défaut.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return [
			'manager_url'             => 'https://wp-manager.g2rd.fr',
			'site_id'                 => null,        // attribué après enrollment
			'site_token'              => '',          // Bearer présenté par le manager
			'enrolled_at'             => null,        // ISO8601
			'last_heartbeat_at'       => null,        // ISO8601
			'heartbeat_enabled'       => true,
			'events_enabled'          => true,
			'remote_commands_enabled' => true,
			// Forcer l'IPv4 pour les appels sortants VERS LE MANAGER uniquement. Le
			// 2026-09-25, le CDN de l'hébergeur refusait l'IPv6 sortante du serveur
			// (403) : battements de cœur, événements et enrôlement mouraient en route
			// alors que le site répondait à ses visiteurs. Dormant par défaut.
			'force_ipv4_to_manager'   => false,
			// Connexion directe depuis G2RD WP Manager (1.13) : un ticket signé à usage
			// unique, présenté à admin-ajax.php?action=g2rd_login, ouvre l'administration
			// sans mot de passe. Cochée par défaut (décision du 27/09) : un site venu d'une
			// version antérieure, sans la clé en base, en hérite aussi. Décochée, le
			// manager ouvre la page de connexion habituelle.
			'allow_direct_login'      => true,
			// `report` : signature vérifiée, échec remonté, requête acceptée.
			// `required` : toute requête non signée ou mal signée est refusée.
			'signature_policy'        => 'report',
			// Relevé des erreurs PHP (1.16) : erreurs fatales gardées 7 jours et remises au manager
			// avec l'inventaire. Désactivé par défaut ; activé site par site par la commande signée
			// `set_php_errors_capture` ou par la case « Relevé des erreurs PHP ».
			'php_errors_enabled'      => false,
			// Lecture de la fin du journal PHP (1.16), seulement avec le relevé et seulement pour
			// un journal rangé dans WordPress (cf. PhpErrors\LogTail). Désactivée par défaut.
			'php_errors_log_tail'     => false,
			// Sauvegardes chiffrées (phase 4) : décochée par défaut ; seul le site l'allume (case des
			// réglages du connecteur). Décochée, les mises à jour se déroulent exactement comme avant.
			'backup_enabled'          => false,
			// IPv4 forcée vers l'hôte de stockage des sauvegardes (incident IPv6 du 25/09), pour la
			// seule durée de l'envoi d'une partie. Dormant par défaut.
			'force_ipv4_to_storage'   => false,
			// Restauration d'un site depuis G2RD WP Manager (plan M4, R-D9) : décochée par défaut, case distincte de celle des sauvegardes.
			'restore_enabled'         => false,
			// Installation d'une extension ou d'un thème par URL + SHA-256 : décochée par défaut ; seul
			// le site l'allume (case des réglages du connecteur, cf. Install\InstallSwitch).
			'install_from_url_enabled' => false,
		];
	}

	/**
	 * Sanitize callback pour register_setting() : nettoie chaque champ selon
	 * son type avant stockage. Les cles non soumises conservent leur valeur
	 * courante (merge sur self::all()).
	 *
	 * @param mixed $value Valeur brute soumise via l'API Settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return self::all();
		}

		$clean = [];
		if ( isset( $value['manager_url'] ) ) {
			$clean['manager_url'] = esc_url_raw( (string) $value['manager_url'] );
		}
		if ( array_key_exists( 'site_id', $value ) ) {
			$clean['site_id'] = ( null === $value['site_id'] || '' === $value['site_id'] )
				? null
				: absint( $value['site_id'] );
		}
		foreach ( [ 'site_token', 'enrolled_at', 'last_heartbeat_at' ] as $text_key ) {
			if ( isset( $value[ $text_key ] ) ) {
				$clean[ $text_key ] = sanitize_text_field( (string) $value[ $text_key ] );
			}
		}
		// Toute case à cocher déclarée dans defaults() doit figurer ici : une clé absente
		// est jetée à chaque enregistrement (défaut de la 1.12.0-rc.3 sur l'option IPv4).
		foreach ( [ 'heartbeat_enabled', 'events_enabled', 'remote_commands_enabled', 'force_ipv4_to_manager', 'allow_direct_login', 'php_errors_enabled', 'php_errors_log_tail', 'backup_enabled', 'force_ipv4_to_storage', 'restore_enabled', 'install_from_url_enabled' ] as $flag ) {
			if ( isset( $value[ $flag ] ) ) {
				$clean[ $flag ] = (bool) $value[ $flag ];
			}
		}
		if ( isset( $value['signature_policy'] ) ) {
			// Toute valeur inconnue retombe sur la politique la plus permissive : une
			// saisie erronée ne doit jamais pouvoir couper le site du manager.
			$clean['signature_policy'] = 'required' === $value['signature_policy'] ? 'required' : 'report';
		}

		return self::align_php_errors( array_replace_recursive( self::all(), $clean ) );
	}

	/**
	 * Lecture du journal sans relevé : jamais (même règle que PhpErrors\CaptureCommand).
	 *
	 * Appliquée aux réglages complets, après fusion avec ceux de la base : une valeur partielle
	 * qui ne porte que `php_errors_log_tail`, relevé coupé, ne l'active pas, et une lecture du
	 * journal restée active en base sans le relevé est coupée à l'écriture suivante. Relevé actif
	 * veut dire `true` strictement, comme pour FatalCatcher, LogTail et SnapshotBlock.
	 *
	 * @param array<string, mixed> $settings
	 * @return array<string, mixed>
	 */
	private static function align_php_errors( array $settings ): array {
		if ( true !== ( $settings['php_errors_enabled'] ?? false ) ) {
			$settings['php_errors_log_tail'] = false;
		}

		return $settings;
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION_KEY, [] );
		if ( ! is_array( $stored ) ) {
			$stored = [];
		}
		return array_replace_recursive( self::defaults(), $stored );
	}

	public static function get( string $key ): mixed {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/**
	 * @param array<string, mixed> $partial
	 */
	public static function update( array $partial ): void {
		// Le site_token est chiffré au repos (cf encrypt_token) : on intercepte
		// toute écriture d'un token EN CLAIR (enrollment) pour ne jamais le
		// persister tel quel en base. Les autres champs passent inchangés.
		$new_token = null;
		if ( array_key_exists( 'site_token', $partial ) ) {
			$new_token             = (string) $partial['site_token'];
			$partial['site_token'] = '' === $new_token ? '' : self::encrypt_token( $new_token );
		} else {
			// K4 : le jeton est remis au format d'écriture courant à la première écriture
			// des réglages, jamais au démarrage (v1/clair → v2 si l'option v2 est active,
			// v2 → v1 sinon).
			$migrated = self::migrate_token_format();
			if ( null !== $migrated ) {
				$partial['site_token'] = $migrated;
			}
		}
		self::persist( $partial );
		if ( null !== $new_token ) {
			self::align_v1_backup( $new_token );
		}
	}

	/**
	 * Écrit les réglages AUTOCHARGÉS : ils sont lus à chaque page (démarrage du
	 * plugin), et une option non autochargée coûte une requête SQL par page vue.
	 * Taille sous 2 Ko sérialisée, même dans le pire cas réaliste (cf.
	 * tests/SettingsAutoloadTest). La copie de secours du jeton
	 * (TOKEN_BACKUP_OPTION), jamais lue, reste non autochargée.
	 *
	 * @param array<string, mixed> $partial
	 */
	private static function persist( array $partial ): void {
		$current = self::all();
		// Hors de l'administration, register_setting() n'est pas posé et sanitize() ne passe pas
		// (API REST, commandes) : la règle du relevé est donc aussi appliquée ici.
		$merged = self::align_php_errors( array_replace_recursive( $current, $partial ) );
		update_option( self::OPTION_KEY, $merged, true );
	}

	public static function ensure_defaults(): void {
		if ( get_option( self::OPTION_KEY, null ) === null ) {
			update_option( self::OPTION_KEY, self::defaults(), true );
		}
	}

	/**
	 * Passe en autoload les réglages d'une installation existante (écrits sans
	 * autoload jusqu'à la 1.13.0-rc.1). Appelée à chaque démarrage, mais n'agit
	 * qu'une fois : ensuite l'option figure parmi les options autochargées, déjà en
	 * mémoire, et l'appel se résume à un isset().
	 *
	 * update_option() ne suffirait pas : à valeur identique, WordPress n'écrit rien,
	 * pas même le drapeau d'autoload. wp_set_option_autoload() (WordPress 6.4, la
	 * version minimale du plugin) ne change que ce drapeau, jamais la valeur. Un
	 * refus de la base renvoie faux : nouvel essai au démarrage suivant.
	 *
	 * @return bool Vrai si la migration a été faite pendant cet appel.
	 */
	public static function maybe_autoload(): bool {
		$autoloaded = wp_load_alloptions();
		if ( isset( $autoloaded[ self::OPTION_KEY ] ) ) {
			return false;
		}
		if ( ! function_exists( 'wp_set_option_autoload' ) || null === get_option( self::OPTION_KEY, null ) ) {
			return false;
		}

		return true === wp_set_option_autoload( self::OPTION_KEY, true );
	}

	public static function is_enrolled(): bool {
		return ! empty( self::get( 'site_token' ) ) && ! empty( self::get( 'site_id' ) );
	}

	public static function token_matches( string $candidate ): bool {
		$stored = self::site_token();
		if ( '' === $stored ) {
			return false;
		}
		return hash_equals( $stored, $candidate );
	}

	/**
	 * Renvoie le site_token EN CLAIR (déchiffré). À utiliser pour la comparaison
	 * d'auth entrante (token_matches) et le Bearer sortant vers le manager.
	 */
	public static function site_token(): string {
		return self::decrypt_token( (string) self::get( 'site_token' ) );
	}

	/**
	 * État du site_token stocké :
	 *  - `none` : aucun jeton (site non enrôlé) ;
	 *  - `ok` : jeton lisible et protégé contre l'altération (format v2, ou v1 qui
	 *    enveloppe un v2), ou dans le format que le site écrit lui-même (v1, ou clair
	 *    sans openssl) tant que l'écriture v2 n'est pas activée (TOKEN_V2_CONSTANT) ;
	 *  - `legacy` : écriture v2 activée, mais jeton lisible dans un ancien format non
	 *    authentifié (v1 seul, ou clair). Accepté pour la
	 *    compatibilité ; normal juste après la mise à jour (la migration suit au
	 *    prochain battement de cœur), suspect s'il dure : quelqu'un qui peut écrire en
	 *    base a pu substituer une valeur de l'ancien format. Diagnostic seulement ;
	 *  - `refused` : ancien format refusé par le mode strict (cf. strict_token_storage) ;
	 *  - `unreadable` : valeur chiffrée qui ne se déchiffre pas (altérée en base, ou
	 *    clés de sécurité de wp-config.php changées).
	 * Dans les deux derniers cas le site ne peut plus parler au manager ;
	 * l'administrateur en est averti (cf. Admin\Page::render_token_notice).
	 */
	public static function token_state(): string {
		$stored = (string) self::get( 'site_token' );
		if ( '' === $stored ) {
			return 'none';
		}
		$decoded = self::decode( $stored );
		if ( '' === $decoded['plain'] ) {
			return 'unreadable';
		}
		if ( $decoded['authenticated'] ) {
			return 'ok';
		}
		if ( self::strict_token_storage() ) {
			return 'refused';
		}
		// Un ancien format n'est suspect que si le site écrit lui-même au format
		// authentifié (option v2 active). Sinon c'est le format qu'il écrit : `ok`.
		$cipher = self::write_cipher();
		return 'sb' === $cipher || 'gcm' === $cipher ? 'legacy' : 'ok';
	}

	/**
	 * Mode strict, dormant par défaut : refuse le jeton stocké au format v1 seul ou en
	 * clair, que quelqu'un ayant un accès en écriture à la base pourrait substituer à
	 * la valeur v2. Activé par la constante G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN
	 * (wp-config.php, hors base : elle ne peut pas être retirée par la même personne)
	 * ou par le filtre `g2rd_connector_require_authenticated_token`. Inactif tant que
	 * le site n'écrit pas lui-même au format authentifié (écriture v2 non activée, ni
	 * sodium ni GCM, ou filtre `g2rd_connector_token_cipher` ramené à `v1`) : il
	 * couperait sinon le site sur ses propres écritures. Un v1 qui enveloppe un v2 reste accepté : son contenu est
	 * authentifié.
	 */
	public static function strict_token_storage(): bool {
		$wanted = defined( self::STRICT_CONSTANT ) && (bool) constant( self::STRICT_CONSTANT );
		/**
		 * Active (true) ou non le refus des anciens formats non authentifiés du jeton.
		 *
		 * @param bool $wanted Valeur de la constante G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN.
		 */
		if ( ! (bool) apply_filters( 'g2rd_connector_require_authenticated_token', $wanted ) ) {
			return false;
		}
		$cipher = self::write_cipher();
		return 'sb' === $cipher || 'gcm' === $cipher;
	}

	/**
	 * Écriture du format v2 activée ? Dormante par défaut (livraison en deux temps) :
	 * cette version LIT le v2 mais continue d'ÉCRIRE le v1 que lit la 1.12.0-rc.4.
	 * Sans cela, une version de retour arrière construite sur un code qui ne lit pas
	 * le v2 couperait du manager tous les sites déjà migrés, sans moyen de les
	 * rattraper par le manager. Activée par la constante G2RD_CONNECTOR_TOKEN_V2
	 * (wp-config.php) ou le filtre `g2rd_connector_token_v2`. La retirer est un vrai
	 * interrupteur : le jeton v2 repasse au format v1 à la première écriture des
	 * réglages (cf. migrate_token_format).
	 */
	public static function token_v2_enabled(): bool {
		$wanted = defined( self::TOKEN_V2_CONSTANT ) && (bool) constant( self::TOKEN_V2_CONSTANT );
		/**
		 * Active (true) ou non l'écriture du site_token au format v2 (authentifié).
		 *
		 * @param bool $wanted Valeur de la constante G2RD_CONNECTOR_TOKEN_V2.
		 */
		return (bool) apply_filters( 'g2rd_connector_token_v2', $wanted );
	}

	/**
	 * Migration unique : chiffre un site_token legacy encore stocké en clair
	 * (installations antérieures au chiffrement au repos). Appelée au boot.
	 *
	 * Le clair est chiffré au format qu'écrivait la 1.12.0-rc.4, v1 (et laissé en clair
	 * sans openssl, comme alors) : un retour automatique à la version précédente le
	 * relit sans peine. Le passage au format v2 n'a PAS lieu ici mais à la première
	 * écriture des réglages (cf. update) : le contrôle de bouclage de WordPress après
	 * une mise à jour automatique n'écrit donc jamais un format que l'ancienne version
	 * ne sait pas lire.
	 *
	 * Toute valeur `enc:` (v1, v2 ou format inconnu) est laissée intacte : la prendre
	 * pour du clair la rechiffrerait, et le jeton deviendrait la chaîne `enc:…`
	 * elle-même (site déconnecté). Un clair refusé par le mode strict n'est pas
	 * chiffré non plus : ce serait le blanchir.
	 */
	public static function maybe_migrate_token(): void {
		$stored = (string) self::get( 'site_token' );
		if ( '' === $stored || str_starts_with( $stored, 'enc:' ) || '' === self::decrypt_token( $stored ) ) {
			return;
		}
		$v1 = self::encrypt_v1( $stored );
		if ( null === $v1 || ! hash_equals( $stored, self::decrypt_v1( $v1 ) ) ) {
			return;
		}
		self::persist( [ 'site_token' => $v1 ] );
	}

	/**
	 * Matériau de clé : les sels WordPress, définis dans wp-config.php donc HORS base
	 * de données. Un dump SQL seul ne permet pas de déchiffrer le token — il faut
	 * aussi wp-config.php.
	 */
	private static function key_material(): string {
		$material = '';
		foreach ( [ 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY' ] as $const ) {
			if ( defined( $const ) ) {
				$material .= (string) constant( $const );
			}
		}
		if ( '' === $material ) {
			$material = 'g2rd-connector-fallback-key-material';
		}
		return $material;
	}

	/**
	 * Clé du format v1 (32 octets). Dérivation inchangée depuis la 1.6.7 : les jetons
	 * déjà stockés doivent rester lisibles.
	 */
	private static function enc_key(): string {
		return hash( 'sha256', 'g2rd-connector|' . self::key_material(), true );
	}

	/**
	 * Clé du format v2 (32 octets), propre à chaque algorithme et indépendante de la
	 * clé v1. Même matériau (les sels) : aucun nouveau secret à gérer.
	 */
	private static function v2_key( string $cipher ): string {
		return hash_hmac( 'sha256', self::V2_AAD . '|' . $cipher, self::key_material(), true );
	}

	/**
	 * Chiffre le site_token pour stockage au repos.
	 *
	 * Par défaut, format v1, celui de la 1.12.0-rc.4 : l'écriture du v2 est dormante
	 * (cf. token_v2_enabled). Ce qui suit vaut quand elle est activée, ou quand
	 * l'appelant impose `sb` ou `gcm`.
	 *
	 * Format v2 (K4), authentifié : `enc:v2:<alg>:` + base64( nonce ‖ chiffré ‖ tag ),
	 * avec `<alg>` = `sb` (sodium secretbox, XSalsa20-Poly1305) ou `gcm`
	 * (AES-256-GCM). L'algorithme est écrit dans la valeur : la lecture ne dépend
	 * jamais de ce qui était disponible à l'écriture. Chaque valeur v2 est relue
	 * avant d'être rendue ; en cas d'échec on passe à l'algorithme suivant, jusqu'au
	 * format v1 (AES-256-CBC), puis au clair si l'hébergeur n'a ni sodium ni openssl
	 * (l'enrollment reste fonctionnel, comme avant).
	 *
	 * @param string      $plain  Jeton en clair.
	 * @param string|null $cipher `sb`, `gcm` ou `v1` pour imposer le premier essai
	 *                            (usage interne et tests) ; null, ou toute valeur
	 *                            inconnue, = choix automatique (jamais du clair par
	 *                            erreur).
	 */
	public static function encrypt_token( string $plain, ?string $cipher = null ): string {
		if ( '' === $plain ) {
			return $plain;
		}
		if ( null === $cipher || ! in_array( $cipher, self::CIPHER_PREFERENCE, true ) ) {
			$cipher = self::write_cipher();
		}
		$rank = null === $cipher ? false : array_search( $cipher, self::CIPHER_PREFERENCE, true );
		if ( false === $rank ) {
			return $plain;
		}
		$available = self::available_ciphers();
		foreach ( array_slice( self::CIPHER_PREFERENCE, (int) $rank ) as $candidate ) {
			if ( ! in_array( $candidate, $available, true ) ) {
				continue;
			}
			$stored = 'v1' === $candidate ? self::encrypt_v1( $plain ) : self::encrypt_v2( $plain, $candidate );
			if ( null === $stored ) {
				continue;
			}
			$check = 'v1' === $candidate ? self::decrypt_v1( $stored ) : self::decrypt_v2( $stored );
			if ( hash_equals( $plain, $check ) ) {
				return $stored;
			}
		}
		return $plain;
	}

	/**
	 * Déchiffre un site_token stocké.
	 *
	 *  - `enc:v2:` : déchiffrement authentifié ; une valeur v2 altérée donne '' (jamais
	 *    des octets modifiés) ;
	 *  - `enc:v1:` : AES-256-CBC, chemin historique inchangé. Si le clair obtenu est
	 *    lui-même une valeur v2 — ce que produit un connecteur ≤ 1.12.0-rc.4 réinstallé
	 *    à la main par-dessus un jeton déjà migré —, il est déchiffré à son tour (un
	 *    seul niveau) ;
	 *  - valeur vide ou sans préfixe `enc:` : jeton legacy EN CLAIR (installations
	 *    antérieures à la 1.6.7, hébergeurs sans openssl), rendu tel quel ;
	 *  - tout autre préfixe `enc:` : '' (jamais pris pour du clair).
	 *
	 * LIMITE : seule une valeur v2 est protégée contre l'altération. Le v1 seul et le
	 * clair restent acceptés pour la compatibilité ; un accès en écriture à la base
	 * permet donc encore de substituer une valeur de l'ancien format (y compris la
	 * copie de secours TOKEN_BACKUP_OPTION, ou un clair choisi). token_state() la
	 * signale (`legacy`) ; le mode strict, dormant par défaut, la refuse (cf.
	 * strict_token_storage).
	 *
	 * Résultat mémorisé pour la requête : sodium_compat, en PHP pur, ne doit pas être
	 * rejoué à chaque appel.
	 */
	public static function decrypt_token( string $stored ): string {
		$decoded = self::decode( $stored );
		if ( '' !== $decoded['plain'] && ! $decoded['authenticated'] && self::strict_token_storage() ) {
			return '';
		}
		return $decoded['plain'];
	}

	/**
	 * Déchiffrement sans politique : le jeton, et si son contenu est authentifié.
	 *
	 * @return array{plain: string, authenticated: bool}
	 */
	private static function decode( string $stored ): array {
		if ( '' === $stored || ! str_starts_with( $stored, 'enc:' ) ) {
			return [
				'plain'         => $stored,
				'authenticated' => false,
			];
		}
		if ( isset( self::$plain_cache[ $stored ] ) ) {
			return self::$plain_cache[ $stored ];
		}
		$authenticated = false;
		if ( str_starts_with( $stored, self::PREFIX_V2 ) ) {
			$plain         = self::decrypt_v2( $stored );
			$authenticated = '' !== $plain;
		} elseif ( str_starts_with( $stored, self::PREFIX_V1 ) ) {
			$plain = self::decrypt_v1( $stored );
			if ( str_starts_with( $plain, self::PREFIX_V2 ) ) {
				$plain         = self::decrypt_v2( $plain );
				$authenticated = '' !== $plain;
			}
		} else {
			$plain = '';
		}
		if ( count( self::$plain_cache ) >= 8 ) {
			self::$plain_cache = [];
		}
		self::$plain_cache[ $stored ] = [
			'plain'         => $plain,
			'authenticated' => $authenticated,
		];
		return self::$plain_cache[ $stored ];
	}

	/**
	 * Remet le jeton stocké au format d'écriture courant, à la première écriture des
	 * réglages (en pratique, le battement de cœur que le manager vient d'accepter) :
	 *  - écriture v2 (option active) : v1 ou clair → v2 (cf. migrate_to_v2) ;
	 *  - écriture v1 (défaut) : v2, ou v1 qui enveloppe un v2 → v1 simple, que relit
	 *    une version ≤ 1.12.0-rc.4 (cf. revert_to_v1). C'est l'interrupteur de retour.
	 * Sans openssl (ni v1 ni GCM), rien n'est réécrit : un v2 n'est jamais remis en
	 * clair.
	 *
	 * Renvoie la nouvelle valeur, ou null pour laisser la valeur stockée intacte.
	 */
	private static function migrate_token_format(): ?string {
		$cipher = self::write_cipher();
		if ( 'v1' === $cipher ) {
			return self::revert_to_v1( (string) self::get( 'site_token' ) );
		}
		if ( 'sb' === $cipher || 'gcm' === $cipher ) {
			return self::migrate_to_v2( $cipher );
		}
		return null;
	}

	/**
	 * Retour au format v1 d'un jeton dont le contenu est authentifié (v2, ou v1 qui
	 * enveloppe un v2). Rien d'autre n'est touché : un v1 simple ou un clair est déjà
	 * dans le format attendu, et une valeur illisible n'est jamais réécrite. Aller-retour
	 * vérifié avant de rendre la nouvelle valeur.
	 */
	private static function revert_to_v1( string $stored ): ?string {
		if ( ! str_starts_with( $stored, 'enc:' ) ) {
			return null;
		}
		$decoded = self::decode( $stored );
		$plain   = $decoded['plain'];
		if ( ! $decoded['authenticated'] || '' === $plain || str_starts_with( $plain, 'enc:' ) ) {
			return null;
		}
		$v1 = self::encrypt_v1( $plain );
		if ( null === $v1 || ! hash_equals( $plain, self::decrypt_v1( $v1 ) ) ) {
			return null;
		}
		return $v1;
	}

	/**
	 * Passage au format v2 (option active), depuis le v1 ou depuis le clair. Renvoie
	 * null pour laisser la valeur stockée intacte à l'octet près : rien à migrer, jeton
	 * illisible ou refusé par le mode strict (jamais blanchi), aller-retour v2 raté, ou
	 * copie de secours impossible à écrire. Un jeton n'est jamais perdu.
	 *
	 * Sans openssl (clair historique d'un hébergeur qui n'a que sodium), aucune copie
	 * v1 n'est possible : la migration a lieu sans elle.
	 *
	 * @param string $cipher `sb` ou `gcm`.
	 */
	private static function migrate_to_v2( string $cipher ): ?string {
		$stored = (string) self::get( 'site_token' );
		$is_v1  = str_starts_with( $stored, self::PREFIX_V1 );
		if ( ! $is_v1 && ( '' === $stored || str_starts_with( $stored, 'enc:' ) ) ) {
			return null;
		}
		$plain = self::decrypt_token( $stored );
		if ( '' === $plain || str_starts_with( $plain, 'enc:' ) ) {
			return null;
		}
		$migrated = self::encrypt_token( $plain, $cipher );
		if ( ! str_starts_with( $migrated, self::PREFIX_V2 ) || ! hash_equals( $plain, self::decrypt_v2( $migrated ) ) ) {
			return null;
		}
		if ( ( $is_v1 || function_exists( 'openssl_encrypt' ) ) && ! self::save_v1_backup( $is_v1 ? $stored : '', $plain ) ) {
			return null;
		}
		return $migrated;
	}

	/**
	 * Aligne la copie de secours sur un jeton écrit explicitement (enrôlement, ou ''
	 * à la déconnexion). Sans cela, la procédure de rétrogradation remettrait un
	 * jeton périmé, et l'ancien jeton resterait en base après une déconnexion. Une
	 * copie jamais créée (site jamais migré) n'est pas créée ici ; elle n'est jamais
	 * supprimée, seulement vidée.
	 */
	private static function align_v1_backup( string $token ): void {
		$existing = get_option( self::TOKEN_BACKUP_OPTION, false );
		if ( false === $existing ) {
			return;
		}
		$copy = '' === $token ? null : self::encrypt_v1( $token );
		if ( null === $copy || ! hash_equals( $token, self::decrypt_v1( $copy ) ) ) {
			$copy = '';
		}
		if ( $existing !== $copy ) {
			update_option( self::TOKEN_BACKUP_OPTION, $copy, false );
		}
	}

	/**
	 * Conserve une valeur v1 du jeton dans TOKEN_BACKUP_OPTION (non autochargée) avant
	 * la migration : la valeur d'origine si elle se déchiffre directement en jeton,
	 * sinon un v1 neuf du même jeton — toujours lisible par un ancien connecteur.
	 * Une copie déjà présente pour le même jeton est gardée telle quelle.
	 *
	 * @param string $stored Valeur v1 d'origine, ou '' (clair) pour en créer une neuve.
	 * @param string $plain  Jeton en clair.
	 */
	private static function save_v1_backup( string $stored, string $plain ): bool {
		$backup = '' !== $stored && hash_equals( $plain, self::decrypt_v1( $stored ) ) ? $stored : self::encrypt_v1( $plain );
		if ( null === $backup ) {
			return false;
		}
		$existing = get_option( self::TOKEN_BACKUP_OPTION, '' );
		if ( is_string( $existing ) && str_starts_with( $existing, self::PREFIX_V1 ) && hash_equals( $plain, self::decrypt_v1( $existing ) ) ) {
			return true;
		}
		update_option( self::TOKEN_BACKUP_OPTION, $backup, false );
		return get_option( self::TOKEN_BACKUP_OPTION, '' ) === $backup;
	}

	/**
	 * Algorithme d'écriture.
	 *
	 * Par défaut (écriture v2 non activée, cf. token_v2_enabled) : `v1`, le format
	 * qu'écrivait la 1.12.0-rc.4, ou null sans openssl (le jeton reste en clair, comme
	 * alors). Écriture v2 activée : le premier disponible dans l'ordre de préférence,
	 * sauf choix contraire du filtre `g2rd_connector_token_cipher`.
	 */
	private static function write_cipher(): ?string {
		$available = self::available_ciphers();
		if ( ! self::token_v2_enabled() ) {
			$available = array_values( array_intersect( $available, [ 'v1' ] ) );
		}
		if ( [] === $available ) {
			return null;
		}
		/**
		 * Filtre l'algorithme de chiffrement au repos du site_token, parmi ceux que
		 * permet l'hébergeur et l'option v2 : `sb` (sodium), `gcm` (AES-256-GCM) ou
		 * `v1` (AES-256-CBC, ancien format non authentifié : repli d'urgence qui
		 * ramène aussi un jeton v2 au format v1). Sans l'option v2, seul `v1` est
		 * possible. Une valeur inconnue ou indisponible est ignorée. La lecture n'en
		 * dépend jamais.
		 *
		 * @param string $cipher Algorithme choisi automatiquement.
		 */
		$wanted = apply_filters( 'g2rd_connector_token_cipher', $available[0] );
		return is_string( $wanted ) && in_array( $wanted, $available, true ) ? $wanted : $available[0];
	}

	/**
	 * Algorithmes utilisables sur cet hébergeur, dans l'ordre de préférence.
	 *
	 * @return list<string>
	 */
	private static function available_ciphers(): array {
		$available = [];
		if ( self::sodium_available() ) {
			$available[] = 'sb';
		}
		if ( self::gcm_available() ) {
			$available[] = 'gcm';
		}
		if ( function_exists( 'openssl_encrypt' ) ) {
			$available[] = 'v1';
		}
		return $available;
	}

	/**
	 * Sodium natif, sinon la bibliothèque sodium_compat livrée avec WordPress (que
	 * WordPress charge déjà lui-même quand l'extension manque).
	 */
	private static function sodium_available(): bool {
		if ( ! function_exists( self::$sodium['open'] ) && defined( 'WPINC' ) ) {
			$compat = ABSPATH . WPINC . '/sodium_compat/autoload.php';
			if ( is_readable( $compat ) ) {
				require_once $compat;
			}
		}
		return function_exists( self::$sodium['box'] ) && function_exists( self::$sodium['open'] );
	}

	private static function gcm_available(): bool {
		static $available = null;
		if ( null === $available ) {
			$available = function_exists( 'openssl_encrypt' )
				&& function_exists( 'openssl_get_cipher_methods' )
				&& in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
		}
		return $available;
	}

	/**
	 * Format v1 (AES-256-CBC + IV aléatoire, préfixe `enc:v1:`), sans authentification.
	 * Conservé pour les hébergeurs sans sodium ni GCM et pour la copie de secours.
	 */
	private static function encrypt_v1( string $plain ): ?string {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return null;
		}
		$iv     = random_bytes( 16 );
		$cipher = openssl_encrypt( $plain, 'aes-256-cbc', self::enc_key(), OPENSSL_RAW_DATA, $iv );
		if ( false === $cipher ) {
			return null;
		}
		return self::PREFIX_V1 . base64_encode( $iv . $cipher );
	}

	private static function decrypt_v1( string $stored ): string {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX_V1 ) ), true );
		if ( false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}
		$iv     = substr( $raw, 0, 16 );
		$cipher = substr( $raw, 16 );
		$plain  = openssl_decrypt( $cipher, 'aes-256-cbc', self::enc_key(), OPENSSL_RAW_DATA, $iv );
		return is_string( $plain ) ? $plain : '';
	}

	private static function encrypt_v2( string $plain, string $cipher ): ?string {
		try {
			if ( 'sb' === $cipher ) {
				$nonce = random_bytes( self::SB_NONCE_BYTES );
				$box   = ( self::$sodium['box'] )( $plain, $nonce, self::v2_key( 'sb' ) );
				return self::PREFIX_V2 . 'sb:' . base64_encode( $nonce . $box );
			}
			if ( 'gcm' === $cipher ) {
				$nonce = random_bytes( self::GCM_NONCE_BYTES );
				$tag   = '';
				$box   = openssl_encrypt( $plain, 'aes-256-gcm', self::v2_key( 'gcm' ), OPENSSL_RAW_DATA, $nonce, $tag, self::V2_AAD, self::TAG_BYTES );
				if ( false === $box || self::TAG_BYTES !== strlen( $tag ) ) {
					return null;
				}
				return self::PREFIX_V2 . 'gcm:' . base64_encode( $nonce . $box . $tag );
			}
		} catch ( \Throwable $e ) {
			return null;
		}
		return null;
	}

	private static function decrypt_v2( string $stored ): string {
		$rest = substr( $stored, strlen( self::PREFIX_V2 ) );
		$sep  = strpos( $rest, ':' );
		if ( false === $sep ) {
			return '';
		}
		$cipher = substr( $rest, 0, $sep );
		$raw    = base64_decode( substr( $rest, $sep + 1 ), true );
		if ( false === $raw ) {
			return '';
		}
		try {
			if ( 'sb' === $cipher ) {
				if ( strlen( $raw ) <= self::SB_NONCE_BYTES + self::TAG_BYTES || ! self::sodium_available() ) {
					return '';
				}
				$plain = ( self::$sodium['open'] )(
					substr( $raw, self::SB_NONCE_BYTES ),
					substr( $raw, 0, self::SB_NONCE_BYTES ),
					self::v2_key( 'sb' )
				);
				return is_string( $plain ) ? $plain : '';
			}
			if ( 'gcm' === $cipher ) {
				if ( strlen( $raw ) <= self::GCM_NONCE_BYTES + self::TAG_BYTES || ! function_exists( 'openssl_decrypt' ) ) {
					return '';
				}
				$plain = openssl_decrypt(
					substr( $raw, self::GCM_NONCE_BYTES, -self::TAG_BYTES ),
					'aes-256-gcm',
					self::v2_key( 'gcm' ),
					OPENSSL_RAW_DATA,
					substr( $raw, 0, self::GCM_NONCE_BYTES ),
					substr( $raw, -self::TAG_BYTES ),
					self::V2_AAD
				);
				return is_string( $plain ) ? $plain : '';
			}
		} catch ( \Throwable $e ) {
			return '';
		}
		return '';
	}
}
