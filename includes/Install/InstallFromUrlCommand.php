<?php
/**
 * Commandes `install_plugin_url` et `install_theme_url` : installation d'une extension ou d'un
 * thème premium depuis l'URL d'une archive ZIP et son empreinte SHA-256 (docs/install-from-url.md).
 *
 * Ordre : interrupteur local (InstallSwitch), charge utile validée, site qui permet
 * l'installation, téléchargement borné vers un fichier temporaire du dossier temporaire de
 * WordPress, empreinte puis archive vérifiées, installation du fichier local. Le fichier
 * temporaire est supprimé dans tous les cas : par l'installeur dès la sortie de l'upgrader (avant
 * l'activation), par un `finally`, et à la fin du processus si un crochet d'activation l'arrête.
 *
 * Signature toujours exigée (CommandExecutor::SIGNED_ONLY). Aucun utilisateur WordPress n'est
 * connecté pendant une commande signée : le droit d'installer est celui du site,
 * wp_is_file_mod_allowed() (faux avec DISALLOW_FILE_MODS, comme les capacités install_plugins et
 * install_themes de tous les utilisateurs).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Install;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- InstallRefused construit son message (phrases traduites fixes, détails échappés par l’appelant).

final class InstallFromUrlCommand {

	/** Nom de la capacité dans l'inventaire (`capabilities` de `/snapshot`). */
	public const CAPABILITY = 'install_from_url';

	/** Commandes et type installé. */
	public const COMMANDS = [
		'install_plugin_url' => InstallRequest::TYPE_PLUGIN,
		'install_theme_url'  => InstallRequest::TYPE_THEME,
	];

	/** Contexte passé à wp_is_file_mod_allowed() (filtre `file_mod_allowed`). */
	private const FILE_MOD_CONTEXT = 'g2rd_install_from_url';

	/**
	 * @param \Closure(InstallRequest, string): int $download    Télécharge l'archive dans le fichier donné ; rend sa taille.
	 * @param \Closure(): bool                      $site_allows Le site permet-il l'installation ?
	 */
	public function __construct(
		private readonly \Closure $download,
		private readonly PackageVerifier $verifier,
		private readonly PackageInstaller $installer,
		private readonly \Closure $site_allows,
	) {}

	public static function for_site(): self {
		return new self(
			static fn ( InstallRequest $request, string $destination ): int => ( new BoundedDownloader( SourcePolicy::for_request( $request ) ) )
				->download( $request->url, $destination, $request->max_bytes ),
			new PackageVerifier(),
			new PackageInstaller(),
			static fn (): bool => self::available(),
		);
	}

	/**
	 * Vrai si l'installation par URL est allumée sur ce site (InstallSwitch : case cochée, ni
	 * constante d'arrêt, ni site secondaire d'un réseau) et peut y fonctionner : ZipArchive
	 * (contrôle de l'archive) et modifications de fichiers permises.
	 *
	 * @param (\Closure(): bool)|null $file_mods_allowed Tests ; wp_is_file_mod_allowed() sinon
	 *                                                  (absente hors WordPress : jamais annoncée).
	 */
	public static function available( ?\Closure $file_mods_allowed = null ): bool {
		$file_mods_allowed ??= static fn (): bool => function_exists( 'wp_is_file_mod_allowed' ) && wp_is_file_mod_allowed( self::FILE_MOD_CONTEXT );
		return class_exists( \ZipArchive::class ) && null === InstallSwitch::off_reason() && $file_mods_allowed();
	}

	/**
	 * @param string               $command Une clé de COMMANDS.
	 * @param array<string, mixed> $payload Charge utile reçue.
	 * @return array<string, mixed> Résultat (docs/install-from-url.md, § 2.3).
	 * @throws InstallRefused Refus à code stable.
	 */
	public function run( string $command, array $payload ): array {
		// Revérifié ici, pas seulement par la capacité : une plateforme qui se fie à un inventaire
		// ancien n'ouvre rien.
		$off = InstallSwitch::off_reason();
		if ( null !== $off ) {
			throw InstallRefused::switched_off( $off );
		}
		$request = InstallRequest::from_payload( self::COMMANDS[ $command ] ?? '', $payload );
		if ( ! ( $this->site_allows )() ) {
			throw new InstallRefused( InstallRefused::NOT_ALLOWED );
		}

		// wp_tempnam() est dans un fichier d'administration, absent d'une requête REST.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$tmp = wp_tempnam( 'g2rd-install' );
		if ( '' === $tmp ) {
			throw new InstallRefused( InstallRefused::NOT_ALLOWED );
		}
		// Un crochet d'activation qui appelle exit (ou une erreur fatale) saute le finally.
		register_shutdown_function(
			static function () use ( $tmp ): void {
				if ( is_file( $tmp ) ) {
					wp_delete_file( $tmp );
				}
			}
		);
		try {
			$bytes  = ( $this->download )( $request, $tmp );
			$root   = $this->verifier->verify( $tmp, $request->sha256, $request->slug );
			$result = $this->installer->install( $request, $tmp, $root );
		} finally {
			if ( is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
		}

		return $result + [
			'sha256' => $request->sha256,
			'bytes'  => $bytes,
		];
	}
}
