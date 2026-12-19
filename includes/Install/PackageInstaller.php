<?php
/**
 * Installation du paquet LOCAL déjà vérifié avec les classes natives de WordPress
 * (Plugin_Upgrader / Theme_Upgrader, skin silencieuse, sans écrasement), puis activation si la
 * plateforme l'a demandée. Jamais l'URL distante : WordPress reçoit le chemin du fichier vérifié
 * (WP_Upgrader::download_package() rend tel quel un fichier local, et ne le supprime pas).
 *
 * Refus avant tout appel à WordPress si le dossier existe déjà : une installation n'est pas une
 * mise à jour. Le paquet local est supprimé dès que l'upgrader rend la main, avant l'activation :
 * un crochet d'activation qui appelle exit ne le laisse pas derrière lui.
 *
 * Thème enfant dont le parent manque : Theme_Upgrader téléchargerait le parent depuis
 * wordpress.org (check_parent_theme_filter), hors empreinte et hors liste d'hôtes. Ce crochet est
 * retiré pendant l'installation ; le thème est installé sans parent, jamais activé
 * (`theme_not_activated`).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

use Automatic_Upgrader_Skin;
use G2RD\Connector\Commands\CommandExecutor;
use G2RD\Connector\Commands\FilteredError;
use Plugin_Upgrader;
use Theme_Upgrader;

final class PackageInstaller {

	/** Activation d'un thème demandée, mais il n'est pas devenu le thème actif. */
	public const THEME_NOT_ACTIVATED = 'theme_not_activated';

	/** Thème devenu le thème actif. */
	public const THEME_ACTIVATED = 'activated';

	/** @var \Closure(string, string): mixed */
	private \Closure $upgrade;

	/**
	 * @param string|null                            $plugins_root Racine des extensions (WP_PLUGIN_DIR par défaut).
	 * @param string|null                            $themes_root  Racine des thèmes (get_theme_root() par défaut, lue à l'installation).
	 * @param (\Closure(string, string): mixed)|null $upgrade      fn( type, paquet local ) : true, WP_Error, false ou null (tests).
	 */
	public function __construct(
		private readonly ?string $plugins_root = null,
		private readonly ?string $themes_root = null,
		?\Closure $upgrade = null,
	) {
		$this->upgrade = $upgrade ?? static fn ( string $type, string $zip ) => self::run_upgrader( $type, $zip );
	}

	/**
	 * @param string $zip  Paquet local vérifié (PackageVerifier).
	 * @param string $root Dossier racine de l'archive : nom du dossier installé.
	 * @return array<string, mixed> Résultat de la commande (docs/install-from-url.md, § 2.3).
	 * @throws InstallRefused ALREADY_INSTALLED ou FAILED.
	 */
	public function install( InstallRequest $request, string $zip, string $root ): array {
		$is_theme = InstallRequest::TYPE_THEME === $request->type;
		$parent   = $is_theme ? ( $this->themes_root ?? get_theme_root() ) : ( $this->plugins_root ?? WP_PLUGIN_DIR );
		if ( file_exists( $parent . '/' . $root ) ) {
			throw new InstallRefused( InstallRefused::ALREADY_INSTALLED, esc_html( $root ) );
		}

		$result = ( $this->upgrade )( $request->type, $zip );
		if ( is_file( $zip ) ) {
			wp_delete_file( $zip );
		}
		if ( is_wp_error( $result ) ) {
			throw new InstallRefused( InstallRefused::FAILED, esc_html( FilteredError::of_wp_error( $result ) ) );
		}
		if ( true !== $result ) {
			throw new InstallRefused( InstallRefused::FAILED );
		}

		return $is_theme ? $this->theme_result( $request, $root ) : $this->plugin_result( $request, $root );
	}

	/**
	 * @return array<string, mixed>
	 * @throws InstallRefused FAILED Aucun fichier principal d'extension dans le dossier installé.
	 */
	private function plugin_result( InstallRequest $request, string $root ): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_clean_plugins_cache( false );
		$plugins = get_plugins( '/' . $root );
		$main    = array_key_first( $plugins );
		if ( null === $main ) {
			throw new InstallRefused( InstallRefused::FAILED );
		}
		$file = $root . '/' . $main;
		// Première activation : crochets d'activation exécutés (non silencieuse), dans le bac à sable
		// de WordPress (jamais d'activation forcée d'une extension qui ne se charge pas).
		$activation = $request->activate ? CommandExecutor::attempt_activation( $file, false, false ) : null;

		return [
			'type'               => InstallRequest::TYPE_PLUGIN,
			'slug'               => $root,
			'file'               => $file,
			'version_after'      => (string) ( $plugins[ $main ]['Version'] ?? '' ),
			'activate_requested' => $request->activate,
			'activated'          => CommandExecutor::ACTIVATION_ACTIVE === $activation,
			'activation'         => $activation,
		];
	}

	/**
	 * Activation d'un thème = changement du thème du site, fait seulement sur demande explicite.
	 *
	 * @return array<string, mixed>
	 */
	private function theme_result( InstallRequest $request, string $root ): array {
		wp_clean_themes_cache( false );
		$theme      = wp_get_theme( $root );
		$activation = null;
		if ( $request->activate ) {
			// Jamais un thème cassé (parent manquant, style.css illisible) ni interdit sur ce site
			// (multisite) : switch_theme() ne le vérifie pas, et le site afficherait une page vide.
			if ( $theme->exists() && false === $theme->errors() && $theme->is_allowed() ) {
				switch_theme( $root );
			}
			$activation = get_stylesheet() === $root ? self::THEME_ACTIVATED : self::THEME_NOT_ACTIVATED;
		}

		return [
			'type'               => InstallRequest::TYPE_THEME,
			'slug'               => $root,
			'stylesheet'         => $root,
			'version_after'      => (string) $theme->get( 'Version' ),
			'activate_requested' => $request->activate,
			'activated'          => self::THEME_ACTIVATED === $activation,
			'activation'         => $activation,
		];
	}

	/**
	 * Crochet `upgrader_post_install` (priorité 9) qui retire check_parent_theme_filter (priorité
	 * 10) : Theme_Upgrader::install() l'ajoute lui-même, un retrait avant l'appel serait sans effet.
	 *
	 * @param object $upgrader Theme_Upgrader en cours.
	 * @return \Closure(mixed): mixed
	 */
	public static function without_parent_download( object $upgrader ): \Closure {
		return static function ( $response ) use ( $upgrader ) {
			remove_filter( 'upgrader_post_install', [ $upgrader, 'check_parent_theme_filter' ], 10 );
			return $response;
		};
	}

	/**
	 * Installation par WordPress, fichiers d'administration chargés.
	 *
	 * @return mixed true, WP_Error, false ou null (Plugin_Upgrader::install(), Theme_Upgrader::install()).
	 */
	private static function run_upgrader( string $type, string $zip ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		$skin     = new Automatic_Upgrader_Skin();
		$is_theme = InstallRequest::TYPE_THEME === $type;
		$upgrader = $is_theme ? new Theme_Upgrader( $skin ) : new Plugin_Upgrader( $skin );
		$no_parent = self::without_parent_download( $upgrader );
		if ( $is_theme ) {
			add_filter( 'upgrader_post_install', $no_parent, 9 );
		}
		try {
			// `clear_update_cache` à faux, comme partout dans le connecteur : vider le transient des
			// mises à jour emporterait les entrées des updaters tiers que ce contexte ne sait pas
			// reconstruire.
			return $upgrader->install(
				$zip,
				[
					'overwrite_package'  => false,
					'clear_update_cache' => false,
				]
			);
		} finally {
			remove_filter( 'upgrader_post_install', $no_parent, 9 );
		}
	}
}
