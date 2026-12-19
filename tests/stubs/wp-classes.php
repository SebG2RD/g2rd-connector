<?php
/**
 * Doublures minimales des classes WordPress utilisées par le code testé.
 * Volontairement réduites à ce que les tests exercent : ce ne sont pas des
 * réimplémentations de WordPress.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

// phpcs:disable

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @param mixed $data */
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		/** @return mixed */
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		/** @var array<string, string> */
		private array $headers = [];
		/** @var array<string, mixed> */
		private array $params = [];
		/**
		 * Paramètres tirés de la route par le motif de son enregistrement.
		 *
		 * @var array<string, mixed>
		 */
		private array $url_params = [];
		/**
		 * Paramètres de l'adresse (`?…`).
		 *
		 * @var array<string, mixed>
		 */
		private array $query_params = [];
		private string $body        = '';

		public function __construct( private string $method = 'GET', private string $route = '' ) {}

		public function set_header( string $name, string $value ): void {
			$this->headers[ self::canonical( $name ) ] = $value;
		}

		public function get_header( string $name ): ?string {
			return $this->headers[ self::canonical( $name ) ] ?? null;
		}

		public function set_body( string $body ): void {
			$this->body = $body;
		}

		public function get_body(): string {
			return $this->body;
		}

		/** @param mixed $value */
		public function set_param( string $key, $value ): void {
			$this->params[ $key ] = $value;
		}

		/**
		 * Comme WordPress, les paramètres de l'adresse (set_param()) passent avant ceux de la
		 * route (WP_REST_Request::get_parameter_order() : GET, puis URL).
		 *
		 * @return mixed
		 */
		public function get_param( string $key ) {
			return $this->params[ $key ] ?? $this->url_params[ $key ] ?? null;
		}

		/**
		 * Paramètres de l'adresse (`?…`), que WordPress tire de $_GET
		 * (WP_REST_Server::serve_request()).
		 *
		 * @param array<string, mixed> $params
		 */
		public function set_query_params( array $params ): void {
			$this->query_params = $params;
		}

		/** @return array<string, mixed> */
		public function get_query_params(): array {
			return $this->query_params;
		}

		/** @param array<string, mixed> $params */
		public function set_url_params( array $params ): void {
			$this->url_params = $params;
		}

		/** @return array<string, mixed> */
		public function get_url_params(): array {
			return $this->url_params;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		/** Même canonicalisation que WordPress : minuscules, tirets → underscores. */
		private static function canonical( string $name ): string {
			return str_replace( '-', '_', strtolower( $name ) );
		}
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	/** Doublure : les méthodes HTTP des routes, rien d'autre. */
	class WP_REST_Server {
		public const READABLE  = 'GET';
		public const CREATABLE = 'POST';
	}
}

if ( ! class_exists( 'WP_User' ) ) {
	/** Doublure : seules les propriétés lues par le connecteur. */
	class WP_User {
		/** @var int */
		public $ID = 0;
		/** @var string */
		public $user_login = '';
		/** @var string */
		public $user_email = '';
		/** @var string */
		public $user_registered = '';
		/** @var list<string> */
		public $roles = [];
	}
}

if ( ! class_exists( 'WP_HTTP_Response' ) ) {
	/**
	 * Doublure : les données et le statut de la réponse, rien d'autre. Classe mère de
	 * WP_REST_Response, comme dans WordPress (le filtre `rest_pre_serve_request` reçoit
	 * un WP_HTTP_Response).
	 */
	class WP_HTTP_Response {
		/** @param mixed $data */
		public function __construct( private $data = null, private int $status = 200 ) {}

		/** @return mixed */
		public function get_data() {
			return $this->data;
		}

		public function get_status(): int {
			return $this->status;
		}
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/** Doublure : celle de WP_HTTP_Response, sa classe mère dans WordPress. */
	class WP_REST_Response extends WP_HTTP_Response {}
}

if ( ! class_exists( 'WP_Theme' ) ) {
	/**
	 * Doublure : en-têtes du style.css, dossier et thème parent (vide : aucun),
	 * fixés par le test.
	 */
	class WP_Theme {
		/** @param array<string, string> $headers */
		public function __construct( private string $stylesheet, private array $headers = [], private bool $exists = true, private string $dir = '', private string $template = '' ) {}

		/** @return string|false */
		public function get( string $header ) {
			return $this->headers[ $header ] ?? false;
		}

		public function get_stylesheet(): string {
			return $this->stylesheet;
		}

		/** Dossier du thème parent ; celui du thème lui-même s'il n'a pas de parent, comme WordPress. */
		public function get_template(): string {
			return '' !== $this->template ? $this->template : $this->stylesheet;
		}

		public function exists(): bool {
			return $this->exists;
		}

		public function get_stylesheet_directory(): string {
			return $this->dir;
		}

		/** @var WP_Error|false Erreur du thème (parent manquant…) : fixée par le test. */
		public $errors = false;

		/** Thème autorisé sur le site (multisite) : fixé par le test. */
		public bool $allowed = true;

		/** @return WP_Error|false */
		public function errors() {
			return $this->errors;
		}

		public function is_allowed(): bool {
			return $this->allowed;
		}
	}
}

if ( ! class_exists( 'Automatic_Upgrader_Skin' ) ) {
	class Automatic_Upgrader_Skin {}
}

if ( ! class_exists( 'WP_Upgrader' ) ) {
	/** Doublure : le verrou seul, une option comme dans WordPress (`{nom}.lock`). */
	class WP_Upgrader {
		public static function release_lock( string $lock_name ): bool {
			return delete_option( $lock_name . '.lock' );
		}
	}
}

if ( ! class_exists( 'Core_Upgrader' ) ) {
	/**
	 * Doublure : enregistre chaque offre reçue et ses options ; le résultat de upgrade() est fixé
	 * par le test (un par appel, dans l'ordre, sinon `$next_result`) ; `$on_upgrade` simule ce que
	 * update_core() écrit sur le disque.
	 */
	class Core_Upgrader {
		/** @var mixed Résultat par défaut : la version installée, comme WordPress. */
		public static $next_result = '7.1.5';
		/** @var list<mixed> Résultats des appels successifs, consommés dans l'ordre. */
		public static array $results = [];
		/** @var callable|null Reçoit l'offre ; écrit les fichiers « installés ». */
		public static $on_upgrade = null;
		/** @var list<array{offer: object, args: array<string, mixed>}> */
		public static array $calls = [];

		public function __construct( public object $skin ) {}

		/**
		 * @param object               $current
		 * @param array<string, mixed> $args
		 * @return mixed
		 */
		public function upgrade( $current, $args = [] ) {
			self::$calls[] = [
				'offer' => $current,
				'args'  => $args,
			];
			if ( null !== self::$on_upgrade ) {
				( self::$on_upgrade )( $current );
			}
			return [] !== self::$results ? array_shift( self::$results ) : self::$next_result;
		}

		public static function reset(): void {
			self::$next_result = '7.1.5';
			self::$results     = [];
			self::$on_upgrade  = null;
			self::$calls       = [];
		}
	}
}

if ( ! class_exists( 'Plugin_Upgrader' ) ) {
	/**
	 * Doublure : le résultat de upgrade() est fixé par le test ; des callables
	 * permettent de simuler le téléchargement (sa durée) et l'effet de bord réel
	 * (remplacement des fichiers du plugin). Entre les deux, comme
	 * WP_Upgrader::install_package(), le filtre `upgrader_pre_install` : une WP_Error
	 * arrête la mise à jour avant tout changement des fichiers.
	 */
	class Plugin_Upgrader {
		/** @var mixed */
		public static $next_result = true;
		/** @var callable|null Téléchargement et décompression : avant le filtre `upgrader_pre_install`. */
		public static $on_download = null;
		/** @var callable|null Remplacement des fichiers : après le filtre, s'il n'a pas rendu de WP_Error. */
		public static $on_upgrade = null;
		/**
		 * @var callable|null Crochets de `upgrader_process_complete` (traductions, extensions) :
		 *                    après la copie et le filtre `upgrader_post_install`, encore dans
		 *                    upgrade(), comme WP_Upgrader::run().
		 */
		public static $on_complete = null;
		/**
		 * @var mixed Retour de upgrade() quand le filtre rend une WP_Error. Null : la
		 *            WP_Error elle-même. WordPress ne garde le résultat d'install_package()
		 *            qu'après une installation réussie : selon la version, upgrade() peut
		 *            rendre autre chose (tableau vide).
		 */
		public static $result_on_pre_install_error = null;
		/** @var list<string> */
		public static array $upgraded = [];

		public function __construct( public object $skin ) {}

		/** @return mixed */
		public function upgrade( string $file ) {
			self::$upgraded[] = $file;
			if ( null !== self::$on_download ) {
				( self::$on_download )( $file );
			}
			$hook_extra  = [
				'plugin' => $file,
				'type'   => 'plugin',
				'action' => 'update',
			];
			$pre_install = apply_filters( 'upgrader_pre_install', true, $hook_extra );
			if ( $pre_install instanceof WP_Error ) {
				return self::$result_on_pre_install_error ?? $pre_install;
			}
			if ( null !== self::$on_upgrade ) {
				( self::$on_upgrade )( $file );
			}
			if ( self::$next_result instanceof WP_Error ) {
				// Copie en échec : install_package() rend l'erreur sans passer par `upgrader_post_install`.
				return self::$next_result;
			}
			// Copie terminée : WP_Upgrader::install_package() applique ce filtre, puis
			// run() déclenche `upgrader_process_complete`, même si le filtre a rendu une erreur.
			$post_install = apply_filters( 'upgrader_post_install', true, $hook_extra, [] );
			if ( null !== self::$on_complete ) {
				( self::$on_complete )( $file );
			}
			return $post_install instanceof WP_Error ? $post_install : self::$next_result;
		}

		public static function reset(): void {
			self::$next_result                 = true;
			self::$on_download                 = null;
			self::$on_upgrade                  = null;
			self::$on_complete                 = null;
			self::$result_on_pre_install_error = null;
			self::$upgraded                    = [];
		}
	}
}

if ( ! class_exists( 'Theme_Upgrader' ) ) {
	/** Doublure : upgrade() rend `$next_result` (true, ou la WP_Error d'un échec). */
	class Theme_Upgrader {
		/** @var mixed */
		public static $next_result = true;

		public function __construct( public object $skin ) {}

		/** @return mixed */
		public function upgrade( string $stylesheet ) {
			unset( $stylesheet );
			return self::$next_result;
		}

		/**
		 * Crochet que Theme_Upgrader::install() ajoute à `upgrader_post_install` (téléchargement d'un
		 * parent manquant) ; ici sans effet.
		 *
		 * @param mixed $install_result
		 * @param mixed $hook_extra
		 * @param mixed $child_result
		 * @return mixed
		 */
		public function check_parent_theme_filter( $install_result, $hook_extra, $child_result ) {
			unset( $hook_extra, $child_result );
			return $install_result;
		}
	}
}

if ( ! class_exists( 'PclZip' ) ) {
	/**
	 * Doublure : create() échoue et errorInfo() rend `$error`, comme PclZip sur un hébergement sans
	 * l'extension zip (cf. Snapshotter, construit sans ZipArchive). Jamais utilisée quand ZipArchive l'est.
	 */
	class PclZip {
		public static string $error = '';

		public function __construct( public string $zipname ) {}

		/** @param mixed ...$options */
		public function create( ...$options ): int {
			unset( $options );
			return 0;
		}

		public function errorInfo( bool $full = false ): string {
			unset( $full );
			return self::$error;
		}
	}
}
if ( ! defined( 'PCLZIP_OPT_REMOVE_PATH' ) ) {
	define( 'PCLZIP_OPT_REMOVE_PATH', 77003 );
}
