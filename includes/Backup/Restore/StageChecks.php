<?php
/**
 * Comparaisons de la préparation à blanc (plan M4, R2-7, § 7.2 de la conception) : ce que la sauvegarde
 * dit du site face à ce que le site est. Un refus lève, un avertissement s'ajoute à `stage['warnings']`.
 * Le rapport ne porte que des nombres et des codes : aucun chemin, aucun nom de table.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Files\FileWalker;
use G2RD\Connector\Support\PathRules;

/**
 * Site actuel, lu hors du module (WordPress, base, disque).
 *
 * @phpstan-type Site array{prefix: string, multisite: bool, siteurl: string, home: string, wp_version: string, php_version: string, abspath: string, content_dir: string, private_dir: string, live_tables: list<string>, live_foreign_keys: bool, grants_ok: bool, tag: string, return_tags: list<string>, max_execution_time: int, walk_excluded: list<string>}
 */
final class StageChecks {

	/** Entrées du site parcourues entre deux vérifications de l'heure. */
	private const WALK_SLICE = 256;

	/**
	 * @param Site                                           $site
	 * @param \Closure( string ): (array<string, int>|false) $stat        stat() ; simulé dans les essais (I3, même disque).
	 * @param \Closure( string ): bool                       $has_siteurl Lecture préparée de PrefixGuard (I2).
	 * @param \Closure( string ): float                      $rename_us   Coût d'un renommage dans le dossier (SwitchEstimate::measure_rename_us).
	 * @param \Closure(): float                              $hash_rate   Octets hachés par milliseconde (SwitchEstimate::measure_hash_bytes_per_ms).
	 */
	public function __construct(
		private readonly array $site,
		private readonly string $dir,
		private readonly RestoreExclusions $rules,
		private readonly \Closure $stat,
		private readonly \Closure $has_siteurl,
		private readonly \Closure $rename_us,
		private readonly \Closure $hash_rate
	) {
	}

	/**
	 * Tête d'un manifeste : le préfixe et le multisite sont ceux du site (refus sinon).
	 *
	 * @param array<string, mixed> $head
	 * @throws RestoreRefused PREFIX_MISMATCH, MULTISITE_UNSUPPORTED.
	 */
	public function head( array $head ): void {
		if ( true === $head['multisite'] || $this->site['multisite'] ) {
			throw new RestoreRefused( RestoreRefused::MULTISITE_UNSUPPORTED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( $head['table_prefix'] !== $this->site['prefix'] ) {
			throw new RestoreRefused( RestoreRefused::PREFIX_MISMATCH ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Dernière étape : comparaisons, décompte du site vivant (repris d'une tranche à l'autre), estimation de la bascule.
	 *
	 * @param list<array{backup_id: string}>                                        $backups
	 * @param array<string, mixed>                                                  $stage
	 * @param array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>} $tree
	 * @param bool                                                                  $with_files Vrai si la chaîne porte des fichiers ; faux (portée `db`) : le site vivant n'est pas parcouru, aucun fichier n'est compté ajouté, changé ni supprimé.
	 * @return array<string, mixed>
	 * @throws RestoreRefused
	 */
	public function run( array $backups, array $stage, array $tree, int $deadline, bool $with_files = true ): array {
		$last = $backups[ count( $backups ) - 1 ]['backup_id'];
		$walk = $stage['walk'] ?? null;
		if ( null === $walk ) {
			$manifest = RestoreManifest::read( $this->dir . '/manifest-' . $last . '.jsonl', $last );
			$this->compare( $manifest, $stage['dump'][ $last ] ?? null );
			$stage['warnings'] = $this->warnings( $manifest['head'], $stage );
			$stage['table_count'] = count( $manifest['tables'] );
			$walk              = [
				'after' => null,
				'seen' => 0,
				'changed' => 0,
				'deleted' => 0,
				'ms' => 0,
				'done' => ! $with_files, // portée `db` : sans fichier restauré, rien dans le site vivant ne peut être « supprimé ».
			];
		}
		if ( ! $walk['done'] ) {
			$walk = $this->walk( $tree['tree'], array_flip( $tree['unreadable_paths'] ), $walk, $deadline );
		}
		$stage['walk'] = $walk;
		if ( ! $walk['done'] ) {
			return $stage;
		}

		if ( ! $with_files ) {
			$tree['tree'] = []; // portée `db` : aucun fichier restauré à compter.
		}

		return $this->finish( $stage, $tree, $walk );
	}

	/**
	 * `siteurl` et `home` du dump contre ceux du site : absents ou différents, la restauration est refusée.
	 *
	 * @param array<string, string> $urls Valeurs lues dans la table d'options du dump.
	 * @throws RestoreRefused SITE_MISMATCH.
	 */
	public function compare_urls( array $urls ): void {
		if ( ( $urls['siteurl'] ?? null ) !== $this->site['siteurl'] || ( $urls['home'] ?? null ) !== $this->site['home'] ) {
			throw new RestoreRefused( RestoreRefused::SITE_MISMATCH ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Refus d'une différence entre la sauvegarde et le site.
	 *
	 * @param array{head: array<string, mixed>, tables: array<string, array{rows: int, create_sha256: string}>, files: array<string, array<string, mixed>>} $manifest
	 * @param array<string, mixed>|null $dump Ce que la lecture du dump a relevé, null sans table.
	 * @throws RestoreRefused
	 */
	private function compare( array $manifest, ?array $dump ): void {
		$site = $this->site;
		if ( ( [] === $manifest['tables'] ) !== ( null === $dump ) ) { // le dump lu et les tables du manifeste doivent aller ensemble.
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( null !== $dump ) {
			if ( true === $dump['foreign_keys'] ) {
				throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
		if ( PrefixGuard::ambiguous( $site['live_tables'], $site['prefix'], $this->has_siteurl ) ) {
			throw new RestoreRefused( RestoreRefused::PREFIX_AMBIGUOUS ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( $site['live_foreign_keys'] || ! $site['grants_ok'] || ReturnPoint::foreign_tagged( $site['live_tables'], $site['tag'], [] ) || in_array( $site['tag'], $site['return_tags'], true ) ) {
			throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$this->roots();
		$this->guard();
		// Noms des tables (64 caractères) et table d'une autre installation : refusés avant toute écriture.
		ReturnPoint::table_plan( $site['live_tables'], array_map( 'strval', array_keys( $manifest['tables'] ) ), $site['prefix'], $site['tag'], $this->has_siteurl );
	}

	/**
	 * Liens et disque (I3) : aucune racine n'est un lien ni ne passe par un lien, et toutes sont sur le même disque.
	 *
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE.
	 */
	private function roots(): void {
		$disk = null;
		foreach ( [ $this->site['abspath'], $this->site['content_dir'], $this->site['private_dir'], $this->dir ] as $root ) {
			$real = realpath( $root );
			$norm = rtrim( str_replace( '\\', '/', $root ), '/' );
			if ( false === $real || 0 !== strcasecmp( rtrim( str_replace( '\\', '/', $real ), '/' ), $norm ) ) {
				throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$stat = ( $this->stat )( $root );
			if ( false === $stat || ( null !== $disk && $stat['dev'] !== $disk ) ) {
				throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$disk = $stat['dev'];
		}
		if ( PathRules::crosses_link( $this->site['abspath'], 'wp-content' ) && $this->site['content_dir'] === $this->site['abspath'] . '/wp-content' ) {
			throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Garde de bascule (B1) : `mu-plugins/` peut être écrit, n'est pas un lien, et la garde n'y est pas déjà.
	 *
	 * @throws RestoreRefused RETURN_POINT_IMPOSSIBLE.
	 */
	private function guard(): void {
		$content = $this->site['content_dir'];
		$mu      = $content . '/mu-plugins';
		$guard   = $this->site['abspath'] . '/' . RestoreExclusions::GUARD_FILE;
		$usable  = file_exists( $mu )
			? is_dir( $mu ) && ! PathRules::crosses_link( $content, 'mu-plugins' ) && is_writable( $mu ) // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- test de droits, aucune écriture.
			: is_dir( $content ) && is_writable( $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- test de droits, aucune écriture.
		if ( ! $usable || file_exists( $guard ) || is_link( $guard ) ) {
			throw new RestoreRefused( RestoreRefused::RETURN_POINT_IMPOSSIBLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Avertissements (codes seuls).
	 *
	 * @param array<string, mixed> $head
	 * @param array<string, mixed> $stage
	 * @return list<string>
	 */
	private function warnings( array $head, array $stage ): array {
		$out = [];
		if ( $head['wp_version'] !== $this->site['wp_version'] ) {
			$out[] = 'wp_version_differs';
		}
		if ( version_compare( $this->site['php_version'], (string) $head['php'], '<' ) ) {
			$out[] = 'php_version_older';
		}
		if ( true === $head['wp_config_outside_root'] ) {
			$out[] = 'wp_config_not_restored';
		}
		if ( true === $head['wp_content_outside_root'] ) {
			$out[] = 'wp_content_outside_root';
		}
		if ( false === ( $stage['disk_checked'] ?? null ) ) {
			$out[] = 'disk_unverified';
		}
		$out[] = 'inodes_unverified'; // aucune mesure possible en PHP.

		return $out;
	}

	/**
	 * Parcours du site vivant, en lecture seule, repris au curseur : fichiers changés ou supprimés par rapport à l'arbre final.
	 *
	 * @param array<string, array<string, mixed>>                                                         $tree
	 * @param array<string, int>                                                                          $kept_live Chemins illisibles à la sauvegarde : le fichier vivant reste, il n'est ni supprimé ni changé.
	 * @param array{after: string|null, seen: int, changed: int, deleted: int, ms: int, done: bool}       $walk
	 * @return array{after: string|null, seen: int, changed: int, deleted: int, ms: int, done: bool}
	 */
	private function walk( array $tree, array $kept_live, array $walk, int $deadline ): array {
		$start  = hrtime( true );
		$walker = new FileWalker( $this->site['abspath'], $this->site['walk_excluded'] );
		$count  = 0;
		foreach ( $walker->walk( $walk['after'] ) as $entry ) {
			$walk['after'] = $entry['path'];
			if ( 'file' !== $entry['type'] || RestoreExclusions::RESTORE !== $this->rules->verdict( $entry['path'] ) ) {
				continue;
			}
			if ( isset( $kept_live[ $entry['path'] ] ) || $this->under_kept_directory( $kept_live, $entry['path'] ) ) {
				continue;
			}
			$kept = $tree[ $entry['path'] ] ?? null;
			if ( null === $kept || 'file' !== $kept['kind'] ) {
				++$walk['deleted'];
			} else {
				++$walk['seen'];
				if ( $kept['size'] !== $entry['size'] || $kept['mtime'] !== $entry['mtime'] ) {
					++$walk['changed'];
				}
			}
			if ( 0 === ++$count % self::WALK_SLICE && time() >= $deadline ) {
				$walk['ms'] += (int) ( ( hrtime( true ) - $start ) / 1000000 );
				return $walk;
			}
		}
		$walk['ms']  += (int) ( ( hrtime( true ) - $start ) / 1000000 );
		$walk['done'] = true;

		return $walk;
	}

	/**
	 * Le chemin est-il dans un dossier illisible à la sauvegarde ? Son contenu vivant reste, comme le dossier (revue 2, constat 2).
	 *
	 * @param array<string, int> $kept_live Chemins illisibles à la sauvegarde.
	 */
	private function under_kept_directory( array $kept_live, string $path ): bool {
		foreach ( array_keys( $kept_live ) as $kept ) {
			if ( str_starts_with( $path, $kept . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Estimation de la bascule face au budget, puis rapport : des nombres et des codes.
	 *
	 * @param array<string, mixed>                                                   $stage
	 * @param array{tree: array<string, array<string, mixed>>, unreadable_kept: int, unreadable_paths: list<string>} $tree
	 * @param array{after: string|null, seen: int, changed: int, deleted: int, ms: int, done: bool} $walk
	 * @return array<string, mixed>
	 * @throws RestoreRefused SWITCH_TOO_LONG.
	 */
	private function finish( array $stage, array $tree, array $walk ): array {
		$files = 0;
		$bytes = 0;
		foreach ( $tree['tree'] as $path => $entry ) {
			// Comme le parcours du site : le connecteur, wp-config.php et les dossiers de travail ne sont jamais restaurés, donc jamais « ajoutés ».
			if ( 'file' === $entry['kind'] && RestoreExclusions::RESTORE === $this->rules->verdict( (string) $path ) ) {
				++$files;
				$bytes += $entry['size'];
			}
		}
		$tables   = (int) $stage['table_count'];
		$estimate = SwitchEstimate::estimate_ms( $files + $walk['changed'] + $walk['deleted'], $tables, ( $this->rename_us )( $this->dir ), $bytes, ( $this->hash_rate )(), $walk['ms'] );
		if ( $estimate > SwitchEstimate::budget_ms( $this->site['max_execution_time'] ) ) {
			throw new RestoreRefused( RestoreRefused::SWITCH_TOO_LONG ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$counts          = (array) $stage['counts'];
		$stage['report'] = [
			'files_added'        => max( 0, $files - $walk['seen'] ),
			'files_changed'      => $walk['changed'],
			'files_deleted'      => $walk['deleted'],
			'files_staged'       => (int) ( $counts['files_staged'] ?? 0 ),
			'dirs_staged'        => (int) ( $counts['dirs_staged'] ?? 0 ),
			'tables'             => $tables,
			'excluded'           => (int) ( $counts['excluded'] ?? 0 ),
			'links_not_restored' => (int) ( $counts['links_not_restored'] ?? 0 ),
			'unreadable_kept'    => $tree['unreadable_kept'],
			'switch_estimate_ms' => $estimate,
			'warnings'           => $stage['warnings'],
		];
		$stage['done'] = true;

		return $stage;
	}
}
