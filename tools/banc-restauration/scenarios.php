<?php
// phpcs:disable -- outil de banc local (voir banc.php).

namespace G2RD\Connector\Banc;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Payload\PayloadStream;
use G2RD\Connector\Backup\Restore\DumpStatements;
use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Tests\Backup\Restore\Support\SauvegardeFabriquee;

require_once G2RD_CONNECTOR_DIR . 'tests/Backup/Restore/Support/SauvegardeFabriquee.php';

/** Site témoin du banc : quelques articles, un arbre de fichiers varié, rien de réel. */
function semer_le_site( int $nb_fichiers = 400 ): void {
	$racine = WP_CONTENT_DIR . '/uploads/banc';
	// Repart d'un arbre connu : le scénario 2 modifie le site vivant, un second passage ne doit pas en hériter.
	foreach ( [ $racine, WP_CONTENT_DIR . '/uploads/banc-incr' ] as $dossier_banc ) {
		if ( ! is_dir( $dossier_banc ) ) {
			continue;
		}
		$parcours = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dossier_banc, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $parcours as $element ) {
			$element->isDir() ? rmdir( $element->getPathname() ) : unlink( $element->getPathname() );
		}
		rmdir( $dossier_banc );
	}
	delete_option( 'banc_option_incr' );
	for ( $i = 0; $i < $nb_fichiers; $i++ ) {
		$dossier = $racine . '/' . sprintf( '%02d', $i % 20 );
		wp_mkdir_p( $dossier );
		file_put_contents( $dossier . '/f' . $i . '.bin', random_bytes( 512 + ( $i * 37 ) % 40000 ) );
	}
	for ( $i = 0; $i < 60; $i++ ) {
		if ( null === get_page_by_path( 'banc-' . $i, OBJECT, 'post' ) ) {
			wp_insert_post( [ 'post_title' => 'Article du banc ' . $i, 'post_name' => 'banc-' . $i, 'post_content' => str_repeat( 'Texte du banc, sans rien de réel. ', 40 ), 'post_status' => 'publish' ] );
		}
	}
}

/** Gros fichiers incompressibles (segments de 64 Mio) : $mo Mo en fichiers de 8 Mo. */
function semer_de_gros_fichiers( int $mo ): void {
	wp_mkdir_p( WP_CONTENT_DIR . '/uploads/banc-gros' );
	for ( $i = 0; $i < intdiv( $mo, 8 ); $i++ ) {
		$f = WP_CONTENT_DIR . '/uploads/banc-gros/g' . $i . '.bin';
		if ( ! is_file( $f ) ) {
			file_put_contents( $f, random_bytes( 8 * 1048576 ) );
		}
	}
}

/**
 * Gros contenu de base : une table de lignes d'environ 1 Ko jusqu'à $mo Mo, plus des lignes de plusieurs Mio
 * (jusqu'à $max_ligne_mo) pour que les INSERT du dump soient gros.
 */
function semer_une_grosse_base( int $mo, int $max_ligne_mo = 6 ): void {
	global $wpdb;
	$wpdb->query( "SET SESSION max_allowed_packet = 134217728" );
	$t = $wpdb->prefix . 'banc_gros';
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$t}` (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, a VARCHAR(190) NOT NULL, b TEXT NOT NULL, c INT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
	if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$t}`" ) ) {
		$wpdb->query( "INSERT INTO `{$t}` (a,b,c) SELECT MD5(RAND()), REPEAT(MD5(RAND()), 28), FLOOR(RAND()*1000000) FROM (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10) x1, (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10) x2, (SELECT 1 UNION SELECT 2 UNION SELECT 3 UNION SELECT 4 UNION SELECT 5 UNION SELECT 6 UNION SELECT 7 UNION SELECT 8 UNION SELECT 9 UNION SELECT 10) x3" );
	}
	$taille = static fn (): float => (float) $wpdb->get_var( "SELECT (data_length + index_length)/1048576 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = '{$t}'" );
	while ( $taille() < $mo ) {
		$wpdb->query( "INSERT INTO `{$t}` (a,b,c) SELECT MD5(RAND()), REPEAT(MD5(RAND()), 28), FLOOR(RAND()*1000000) FROM `{$t}` LIMIT 400000" );
	}
	$l = $wpdb->prefix . 'banc_lignes';
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$l}` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, v LONGTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4" );
	if ( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$l}`" ) ) {
		foreach ( [ 1, 2, 4, $max_ligne_mo ] as $m ) {
			$wpdb->query( "INSERT INTO `{$l}` (v) VALUES (REPEAT('é\\'\"\\\\ ligne du banc ;\n', {$m} * 1048576 DIV 22))" );
		}
	}
}

/** Index et segments d'une sauvegarde fabriquée (SauvegardeFabriquee) posés dans le stockage et inscrits côté plateforme. */
function fabriquer_une_sauvegarde( Plateforme $p, array $spec ): array {
	global $wpdb;
	$sodium = new Sodium();
	$cle    = Cles::signature_fabriquee( $sodium );
	$dir    = sys_get_temp_dir() . '/banc-fab-' . bin2hex( random_bytes( 4 ) );
	mkdir( $dir, 0700 );
	$f   = SauvegardeFabriquee::build( $dir, $spec + [ 'site_secret' => Cles::site_secret(), 'prefix' => $wpdb->base_prefix, 'site_ref' => Cles::site_ref(), 'signing_key_id' => BackupIndex::signing_key_id( $cle['public'] ) ] );
	$id  = $f['backup_id'];
	$idx = (string) file_get_contents( $dir . '/index-' . $id . '.bin' );
	$base = 't/' . Cles::tenant() . '/' . Cles::site_ref() . '/' . $id;
	$segments = [];
	foreach ( $f['segments'] as $n => $nom ) {
		$octets = (string) file_get_contents( $dir . '/' . $nom );
		$p->s3()->call( 'PUT', $base . '/seg-' . sprintf( '%04d', $n ) . '.g2bk', [], $octets );
		$segments[ $n ] = [ 'key' => $base . '/seg-' . sprintf( '%04d', $n ) . '.g2bk', 'bytes' => strlen( $octets ), 'sha256' => hash( 'sha256', $octets ) ];
	}
	$b = [ 'id' => $id, 'type' => 'full', 'parent' => null, 'scope' => 'both', 'base' => $base, 'segments' => $segments, 'index_bytes' => bin2hex( $idx ), 'index_sig' => bin2hex( BackupIndex::sign( $idx, $cle['secret'], $sodium ) ), 'signing_public' => bin2hex( $cle['public'] ), 'fabriquee' => true ];
	$p->sauvegardes[ $id ] = $b;
	$p->memoriser();
	array_map( 'unlink', glob( $dir . '/*' ) ?: [] );
	rmdir( $dir );

	return $b;
}

/** Aucune restauration active : relance propre entre deux scénarios. */
function nettoyer_la_restauration(): void {
	$etat = RestoreState::load()['state'];
	if ( RestoreState::is_active( $etat ) && is_string( $etat['restore_id'] ?? null ) ) {
		Plateforme::commande( 'restore_abort', [ 'restore_id' => $etat['restore_id'] ] );
	}
}

/** Dossier de la restauration retiré, secret éphémère effacé, phase « aborted » (état relu après un abandon). */
function constat_apres_abandon( string $rid ): array {
	global $wpdb;
	$etat = RestoreState::load()['state'];
	$dir  = WorkDir::private_dir() . '/restore/' . $rid;
	$brut = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", RestoreState::OPTION ) );
	$secrets = array_map( static fn ( $b ) => $b['ephemeral']['secret_enc'] ?? null, (array) ( $etat['backups'] ?? [] ) );

	return [
		'phase'            => $etat['phase'] ?? '?',
		'dossier_retire'   => ! file_exists( $dir ),
		'secrets_nuls'     => [] === array_filter( $secrets, static fn ( $s ) => null !== $s && '' !== $s ),
		'aucun_secret_chiffre_dans_l_option' => ! str_contains( $brut, 'enc:' ),
		'cles_rescellees_absentes' => [] === array_filter( (array) ( $etat['backups'] ?? [] ), static fn ( $b ) => ! empty( $b['resealed'] ) ),
	];
}

function code_du_resultat( array $r ): string {
	return $r['refus_code'] ?? ( 'staged' === ( $r['rapport']['phase'] ?? '' ) ? 'staged' : 'phase:' . ( $r['rapport']['phase'] ?? '?' ) . ' etape:' . $r['etape'] );
}

/** Un scénario négatif : le code attendu, rien en clair, restauration close. */
function negatif( string $id, string $titre, string $attendu, array $r, int $d, array $plus = [] ): array {
	nettoyer_la_restauration();
	$rid   = $r['restore_id'];
	$dir   = WorkDir::private_dir() . '/restore/' . $rid;
	$clair = file_exists( $dir . '/staged.jsonl' ) || ( is_dir( $dir . '/f' ) && count( glob( $dir . '/f/*' ) ?: [] ) > 0 );
	$obtenu = code_du_resultat( $r ) . ( $clair ? ' (CLAIR PRÉSENT)' : ', aucun clair sur le disque' );

	return Rapport::ligne( $id, $titre, $attendu . ', rien en clair', $obtenu, ( $r['refus_code'] ?? null ) === $attendu && ! $clair, ms() - $d, $plus );
}

function scenarios( Plateforme $p, string $quel ): void {
	global $wpdb;
	$ids = 'tous' === $quel ? range( 1, 11 ) : array_map( 'intval', explode( ',', $quel ) );
	nettoyer_la_restauration();
	$A = null;
	$D = null;
	$D2 = null;
	$base = static function () use ( &$A, $p ) {
		return $A ??= $p->sauvegarder( 'full' );
	};
	$db = static function () use ( &$D, $p ) {
		return $D ??= $p->sauvegarder( 'full', null, 'db' );
	};

	// 1. Complète puis restauration jusqu'à staged, empreinte identique avant et après.
	if ( in_array( 1, $ids, true ) ) {
		$avant = Empreinte::calculer();
		$d     = ms();
		$A     = $p->sauvegarder( 'full' );
		$r     = $p->restaurer( [ $A ] );
		$apres = Empreinte::calculer();
		// Contrôle de sensibilité : un fichier de plus change bien l'empreinte (elle n'est pas aveugle).
		file_put_contents( WP_CONTENT_DIR . '/uploads/banc-controle.txt', 'x' );
		$sensible = Empreinte::calculer()['fichiers'] !== $apres['fichiers'];
		unlink( WP_CONTENT_DIR . '/uploads/banc-controle.txt' );
		$ok    = 'staged' === ( $r['rapport']['phase'] ?? '' ) && null === ( $r['refus_code'] ?? null ) && $avant === $apres && $sensible;
		Rapport::ligne( 'S1', 'Sauvegarde complète réelle (backup_*, MinIO) puis restauration jusqu’à staged', 'phase staged ; empreinte fichiers et tables identique avant et après', code_du_resultat( $r ) . ' ; empreinte ' . ( $avant === $apres ? 'identique' : 'DIFFÉRENTE' ), $ok, ms() - $d, [ 'sauvegarde_ms' => $A['duree_ms'], 'segments' => count( $A['segments'] ), 'rapport_staged' => $r['rapport']['staged'] ?? null, 'avant' => $avant, 'apres' => $apres, 'empreinte_sensible_a_un_fichier_de_plus' => $sensible, 'exclusions' => Empreinte::exclusions(), 'stage_ms' => $r['stage_ms'], 'avertissements' => $r['rapport']['warnings'] ?? [] ] );
		nettoyer_la_restauration();
	}

	// 2. Même chose avec une incrémentale (le site change entre les deux).
	if ( in_array( 2, $ids, true ) ) {
		$A = $base();
		wp_mkdir_p( WP_CONTENT_DIR . '/uploads/banc-incr' );
		file_put_contents( WP_CONTENT_DIR . '/uploads/banc-incr/nouveau.txt', 'ajouté après la complète' );
		file_put_contents( WP_CONTENT_DIR . '/uploads/banc/00/f0.bin', random_bytes( 9000 ) );
		@unlink( WP_CONTENT_DIR . '/uploads/banc/01/f1.bin' );
		update_option( 'banc_option_incr', 'valeur après la complète' );
		$d  = ms();
		$I  = $p->sauvegarder( 'incremental', $A['id'] );
		// Restauration n° 1 : le site vivant est celui de l'incrémentale (rien ne diverge).
		$av0 = Empreinte::calculer();
		$r0  = $p->restaurer( [ $A, $I ] );
		$ap0 = Empreinte::calculer();
		$s0  = $r0['rapport']['staged'] ?? [];
		nettoyer_la_restauration();
		// Restauration n° 2 : le site diverge APRÈS l'incrémentale (un fichier modifié, un fichier vivant en plus, un fichier supprimé).
		file_put_contents( WP_CONTENT_DIR . '/uploads/banc/02/f2.bin', random_bytes( 7000 ) );
		file_put_contents( WP_CONTENT_DIR . '/uploads/banc-incr/apres.txt', 'seulement sur le site vivant' );
		unlink( WP_CONTENT_DIR . '/uploads/banc/03/f3.bin' );
		$av1 = Empreinte::calculer();
		$r1  = $p->restaurer( [ $A, $I ] );
		$ap1 = Empreinte::calculer();
		$s1  = $r1['rapport']['staged'] ?? [];
		$ok  = 'staged' === ( $r0['rapport']['phase'] ?? '' ) && 'staged' === ( $r1['rapport']['phase'] ?? '' ) && $av0 === $ap0 && $av1 === $ap1 && $av0 !== $av1
			&& 0 === ( $s0['files_changed'] ?? -1 ) && 0 === ( $s0['files_deleted'] ?? -1 )
			&& 1 === ( $s1['files_changed'] ?? -1 ) && 1 === ( $s1['files_deleted'] ?? -1 ) && ( $s1['files_added'] ?? -1 ) === ( $s0['files_added'] ?? -2 ) + 1;
		Rapport::ligne( 'S2', 'Complète + incrémentale réelles, restauration de la chaîne jusqu’à staged (site identique, puis site divergé)', 'staged deux fois ; empreinte identique avant et après chacune ; site divergé : +1 modifié, +1 en trop (deleted), +1 manquant (added) face au site identique', 'identique : ' . json_encode( $s0 ) . ' ; divergé : ' . json_encode( $s1 ) . ' ; empreintes ' . ( $av0 === $ap0 && $av1 === $ap1 ? 'inchangées' : 'MODIFIÉES' ), $ok, ms() - $d, [ 'incrementale_ms' => $I['duree_ms'], 'segments_incrementale' => count( $I['segments'] ), 'stage_ms' => [ $r0['stage_ms'], $r1['stage_ms'] ], 'note' => 'files_added de base (site identique) = fichiers de l’arbre sauvegardé absents du parcours du site vivant (dossier du connecteur et wp-config.php, exclus de la restauration) : voir compte rendu, écart de rapport' ] );
		nettoyer_la_restauration();
	}

	// 3. Objet remplacé dans le stockage (autre contenu, même clé), sans version épinglée.
	if ( in_array( 3, $ids, true ) ) {
		$B   = $p->sauvegarder( 'full', null, 'db' );
		$seg = $B['segments'][0];
		$p->s3()->call( 'PUT', $seg['key'], [], random_bytes( (int) $seg['bytes'] ) );
		$d   = ms();
		$r   = $p->restaurer( [ $B ], 'stage', [ 'scope' => 'db', 'url' => static fn ( $url, $b, $n ) => $p->s3()->presign( 'GET', $b['segments'][ $n ]['key'] ) ] );
		negatif( 'S3', 'Objet remplacé dans MinIO (même clé, autre contenu, même taille)', 'restore_integrity_failed', $r, $d );
	}

	// 4. Ancien objet servi sous la version d'un autre, avec le témoin : la version d'origine, épinglée, passe.
	if ( in_array( 4, $ids, true ) ) {
		$B1  = $p->sauvegarder( 'full', null, 'db' );
		$B2  = $p->sauvegarder( 'full', null, 'db' );
		$vieux = $p->s3()->call( 'GET', $B1['segments'][0]['key'], [ 'versionId' => $B1['segments'][0]['version_id'] ] )['body'];
		$put   = $p->s3()->call( 'PUT', $B2['segments'][0]['key'], [], $vieux );
		$autre = $put['headers']['x-amz-version-id'] ?? '';
		$d     = ms();
		$r     = $p->restaurer( [ $B2 ], 'stage', [ 'scope' => 'db', 'url' => static fn ( $url, $b, $n ) => $p->s3()->presign( 'GET', $b['segments'][ $n ]['key'], [ 'versionId' => $autre ] ) ] );
		$ligne = negatif( 'S4', 'Ancien objet (autre sauvegarde) servi sous une version posée par-dessus la bonne', 'restore_integrity_failed', $r, $d, [ 'version_servie' => $autre, 'version_attendue' => $B2['segments'][0]['version_id'] ] );
		$d     = ms();
		$t     = $p->restaurer( [ $B2 ], 'stage', [ 'scope' => 'db' ] ); // témoin : la version d'origine, épinglée dans l'URL.
		Rapport::ligne( 'S4t', 'Témoin de S4 : la version d’origine, épinglée par versionId, passe', 'staged', code_du_resultat( $t ), 'staged' === code_du_resultat( $t ), ms() - $d );
		nettoyer_la_restauration();
	}

	// 5. Index d'une autre sauvegarde du même site (signé, valide, mais pas celui de la demande).
	if ( in_array( 5, $ids, true ) ) {
		$A = $base();
		$D = $db();
		$d = ms();
		$autre_index = (string) hex2bin( $D['index_bytes'] );
		$r = $p->restaurer( [ $A ], 'stage', [ 'index' => [ $A['id'] => [ $autre_index, (string) hex2bin( $D['index_sig'] ) ] ], 'attestation' => [ $A['id'] => [ 'index_sha256' => hash( 'sha256', $autre_index ), 'segments' => count( BackupIndex::parse( $autre_index )['segments'] ) ] ] ] );
		negatif( 'S5', 'Index d’une autre sauvegarde du même site (index et signature valides)', 'restore_index_invalid', $r, $d );
	}

	// 6. Attestation d'un autre site (signée par la clé de test).
	if ( in_array( 6, $ids, true ) ) {
		$A = $base();
		$d = ms();
		$r = $p->restaurer( [ $A ], 'stage', [ 'attestation' => [ $A['id'] => [ 'site_ref' => substr( hash( 'sha256', 'autre-site-du-banc' ), 0, 32 ) ] ] ] );
		negatif( 'S6', 'Attestation d’un autre site (site_ref différent)', 'restore_attestation_invalid', $r, $d );
	}

	// 7. Attestation « infected », signée par la clé de test.
	if ( in_array( 7, $ids, true ) ) {
		$A = $base();
		$d = ms();
		$r = $p->restaurer( [ $A ], 'stage', [ 'attestation' => [ $A['id'] => [ 'analysis' => 'infected' ] ] ] );
		negatif( 'S7', 'Attestation « infected » (signée par la clé de service de test)', 'restore_not_clean', $r, $d );
	}

	// 8. URL vers un autre hôte : refusée, aucune requête partie (journaux de l'autre hôte ET du stockage).
	if ( in_array( 8, $ids, true ) ) {
		$A     = $base();
		$avant = null;
		$d     = ms();
		// Fenêtre de mesure : de l'instant où la plateforme remet les adresses au connecteur à son refus (les lectures d'en-têtes de la plateforme, avant, ne comptent pas).
		$r     = $p->restaurer(
			[ $A ],
			'fetch',
			[
				'url' => static function ( $url, $b, $n ) use ( $p, &$avant ) {
					$avant ??= [ 'autre' => lignes_du_journal( 'autre' ), 'devant' => lignes_du_journal( 'devant' ) ];
					$seg = $b['segments'][ $n ];
					return $p->s3()->presign( 'GET', $seg['key'], isset( $seg['version_id'] ) ? [ 'versionId' => $seg['version_id'] ] : [], 900, 'autre.banc.test' );
				},
			]
		);
		$apres = [ 'autre' => lignes_du_journal( 'autre' ), 'devant' => lignes_du_journal( 'devant' ) ];
		$etat  = RestoreState::load()['state'];
		$ok    = 'restore_url_refused' === ( $r['refus_code'] ?? '' ) && $avant === $apres;
		Rapport::ligne( 'S8', 'URL vers un autre hôte (autre.banc.test)', 'restore_url_refused ; aucune requête partie (zéro nouvelle ligne chez l’autre hôte et chez le stockage)', code_du_resultat( $r ) . ' ; lignes de journal avant ' . json_encode( $avant ) . ' après ' . json_encode( $apres ) . ' ; phase après refus : ' . ( $etat['phase'] ?? '?' ), $ok, ms() - $d, [ 'note' => 'URL_REFUSED ne clôt pas la restauration (retentable, bornée par l’échéance d’autorisation de 12 h)' ] );
		nettoyer_la_restauration();
	}

	// 9. Dump fabriqué avec un DELETE ajouté (SauvegardeFabriquee, rescellée vers la clé éphémère).
	if ( in_array( 9, $ids, true ) ) {
		$pre = $wpdb->base_prefix;
		$F   = fabriquer_une_sauvegarde(
			$p,
			[
				'tables'        => [ $pre . 'banc_fab' => [ 'create' => 'CREATE TABLE `' . $pre . 'banc_fab` (`id` int NOT NULL, `v` varchar(20) DEFAULT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', 'columns' => [ 'id', 'v' ], 'rows' => [ [ '1', 'a' ] ] ] ],
				'raw_dump_tail' => 'DELETE FROM `' . $pre . "options`;\n",
				'files'         => [ 'wp-content/uploads/banc-fab.txt' => 'fabriqué' ],
			]
		);
		$d = ms();
		$r = $p->restaurer( [ $F ] );
		negatif( 'S9', 'Dump fabriqué avec un DELETE ajouté avant chiffrement (index signé, clés rescellées)', 'restore_dump_refused', $r, $d );
	}

	// 10. Abandon à chaque phase.
	if ( in_array( 10, $ids, true ) ) {
		$A = $base();
		$D = $db();
		foreach ( [ 'keyed' => [ 'start', [] ], 'authorized' => [ 'authorize', [] ], 'fetching' => [ 'fetch', [ 'max_urls' => 1, 'apres_fetch' => static fn () => true ] ], 'staged' => [ 'stage', [] ] ] as $phase => [ $jusqua, $opts ] ) {
			$d   = ms();
			$r   = $p->restaurer( [ 'staged' === $phase ? $D : $A ], $jusqua, $opts + ( 'staged' === $phase ? [ 'scope' => 'db' ] : [] ) );
			$vu  = $r['rapport']['phase'] ?? '?';
			$dir = WorkDir::private_dir() . '/restore/' . $r['restore_id'];
			$avant_dossier = is_dir( $dir );
			$secret_avant = str_contains( (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", RestoreState::OPTION ) ), 'enc:' );
			[ $res, $code ] = Plateforme::commande( 'restore_abort', [ 'restore_id' => $r['restore_id'] ] );
			$c   = constat_apres_abandon( $r['restore_id'] );
			$ok  = $vu === $phase && $avant_dossier && $secret_avant && 'aborted' === $c['phase'] && $c['dossier_retire'] && $c['secrets_nuls'] && $c['aucun_secret_chiffre_dans_l_option'] && $c['cles_rescellees_absentes'] && true === ( $res['aborted'] ?? false );
			Rapport::ligne( 'S10-' . $phase, 'restore_abort pendant la phase « ' . $phase . ' »', 'phase atteinte puis aborted ; dossier retiré ; secret éphémère nul', 'phase atteinte ' . $vu . ' (dossier existait : ' . ( $avant_dossier ? 'oui' : 'non' ) . ' ; secret chiffré dans l’option avant : ' . ( $secret_avant ? 'oui' : 'non' ) . ') ; ' . json_encode( $c ) . ( null !== $code ? ' ; refus ' . $code : '' ), $ok, ms() - $d );
		}
		// En cours de préparation : tranche de 5 s, abandon dès que le stage rend la main sans avoir fini (si la tranche suffit, le cas n'est pas atteint : dit tel quel).
		add_filter( 'g2rd_connector_backup_slice_seconds', static fn () => 5 );
		$d = ms();
		$r = $p->restaurer( [ $A ], 'stage', [ 'apres_stage' => static fn ( $pas, $rap ) => 'staged' !== ( $rap['phase'] ?? '' ) ] );
		$vu = $r['rapport']['phase'] ?? '?';
		if ( 'staged' === $vu ) {
			Rapport::ligne( 'S10-staging', 'restore_abort en cours de préparation (tranche de 5 s)', 'abandon avant la fin du stage', 'NON ATTEINT : la préparation a tenu dans une tranche de 5 s (' . $r['stage_ms'] . ' ms) ; cas à rejouer sur un site plus gros', true, ms() - $d, [ 'non_mesure' => true ] );
		} else {
			[ $res ] = Plateforme::commande( 'restore_abort', [ 'restore_id' => $r['restore_id'] ] );
			$c = constat_apres_abandon( $r['restore_id'] );
			Rapport::ligne( 'S10-staging', 'restore_abort en cours de préparation (tranche de 5 s)', 'phase fetching puis aborted ; dossier retiré ; secret nul', 'phase avant abandon ' . $vu . ' ; ' . json_encode( $c ), 'aborted' === $c['phase'] && $c['dossier_retire'] && $c['secrets_nuls'], ms() - $d );
		}
		nettoyer_la_restauration();
	}

	// 11. Même pas envoyé deux fois, puis rejoué après 60 s : aucun double effet.
	if ( in_array( 11, $ids, true ) ) {
		$D   = $db();
		$d   = ms();
		$r   = $p->restaurer( [ $D ], 'authorize', [ 'scope' => 'db' ] );
		$rid = $r['restore_id'];
		$enteteS = static fn () => RestoreState::load()['state'];
		$resume  = static function ( array $s ): string {
			return hash( 'sha256', (string) json_encode( [ $s['phase'] ?? null, $s['step'] ?? null, $s['segments'] ?? null, $s['bytes_done'] ?? null, $s['staged_sha256'] ?? null, $s['stage'] ?? null ] ) );
		};
		$lignes = [];
		// Pas 1 (authorize) rejoué : même rapport, état inchangé.
		$etat1  = $resume( $enteteS() );
		$rev1   = (int) ( $enteteS()['rev'] ?? 0 );
		[ $rej1 ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => 1, 'action' => 'authorize', 'authorize' => [] ] );
		$lignes[] = [ 'pas 1 rejoué de suite', $resume( $enteteS() ) === $etat1 && (int) $enteteS()['rev'] === $rev1 && 'authorized' === ( $rej1['phase'] ?? '' ) ];
		// Pas 2 (fetch, tous les segments) puis rejeu immédiat et à 61 s : aucun second téléchargement.
		$urls = [];
		foreach ( $D['segments'] as $n => $seg ) {
			$urls[] = [ 'backup_id' => $D['id'], 'segment' => $n, 'url' => $p->s3()->presign( 'GET', $seg['key'], isset( $seg['version_id'] ) ? [ 'versionId' => $seg['version_id'] ] : [] ) ];
		}
		$pas_fetch = 2;
		[ , $refus_fetch ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch, 'action' => 'fetch', 'urls' => $urls ] );
		$etat2 = $resume( $enteteS() );
		$rev2  = (int) $enteteS()['rev'];
		$j2    = lignes_du_journal( 'devant' );
		[ $rej2 ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch, 'action' => 'fetch', 'urls' => $urls ] );
		$lignes[] = [ 'pas de téléchargement (2) rejoué de suite', null === $refus_fetch && $resume( $enteteS() ) === $etat2 && lignes_du_journal( 'devant' ) === $j2 && (int) $enteteS()['rev'] === $rev2 ];
		sleep( 61 );
		[ $rej3 ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch, 'action' => 'fetch', 'urls' => $urls ] );
		$lignes[] = [ 'pas de téléchargement (2) rejoué après 61 s', $resume( $enteteS() ) === $etat2 && lignes_du_journal( 'devant' ) === $j2 && (int) $enteteS()['rev'] === $rev2 ];
		// Un numéro plus ancien : refusé comme hors ordre, sans effet.
		[ , $code_ancien ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => 1, 'action' => 'authorize', 'authorize' => [] ] );
		$lignes[]  = [ 'ancien numéro de pas (1) : restore_step_out_of_order, sans effet', 'restore_step_out_of_order' === $code_ancien && $resume( $enteteS() ) === $etat2 ];
		// Pas stage, rejoué.
		[ $s3 ]   = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch + 1, 'action' => 'stage' ] );
		$etat3    = $resume( $enteteS() );
		$rev3     = (int) $enteteS()['rev'];
		[ $rej4 ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch + 1, 'action' => 'stage' ] );
		$lignes[] = [ 'pas stage rejoué de suite', $resume( $enteteS() ) === $etat3 && (int) $enteteS()['rev'] === $rev3 && 'staged' === ( $rej4['phase'] ?? '' ) ];
		sleep( 61 );
		[ $rej5 ] = Plateforme::commande( 'restore_step', [ 'restore_id' => $rid, 'step' => $pas_fetch + 1, 'action' => 'stage' ] );
		$lignes[] = [ 'pas stage rejoué après 61 s', $resume( $enteteS() ) === $etat3 && (int) $enteteS()['rev'] === $rev3 && 'staged' === ( $rej5['phase'] ?? '' ) ];
		$ok       = [] === array_filter( $lignes, static fn ( $l ) => ! $l[1] );
		Rapport::ligne( 'S11', 'Même pas envoyé deux fois, puis rejoué après 61 s (comme le CDN)', 'aucun double effet : état et révision inchangés, aucune nouvelle requête vers le stockage', implode( ' ; ', array_map( static fn ( $l ) => $l[0] . ' : ' . ( $l[1] ? 'ok' : 'ÉCART' ), $lignes ) ), $ok, ms() - $d, [ 'non_couvert' => 'la couche de rejeu de SIGNATURE de la route REST (nonce, fenêtre de 300 s) n’est pas exercée : le banc appelle SiteRestoreCommands::run() sans signer de requête HTTP ; l’idempotence par numéro de pas est la garantie mesurée ici' ] );
		nettoyer_la_restauration();
	}
}

/** Mesures du scénario 12 réalisables sans le site réel. */
function mesurer_une_restauration( Plateforme $p, string $backup_id, string $etiquette ): void {
	$b  = $p->sauvegardes[ $backup_id ];
	nettoyer_la_restauration(); // Reste éventuel d'un essai interrompu.
	$d  = ms();
	$r  = $p->restaurer( [ $b ], 'stage', [ 'scope' => $b['scope'] ] );
	$segs = array_filter( $b['segments'], static fn ( $s ) => 'files' === ( $s['kind'] ?? '' ) );
	$taille_db = array_sum( array_map( static fn ( $s ) => 'db' === ( $s['kind'] ?? '' ) ? (int) $s['bytes'] : 0, $b['segments'] ) );
	$ok = 'staged' === ( $r['rapport']['phase'] ?? '' );
	Rapport::ligne(
		'S12-' . $etiquette,
		'Mesure : préparation (stage) d’une sauvegarde ' . $b['scope'],
		'staged, sans dépasser 128 Mo de mémoire',
		code_du_resultat( $r ) . ' ; stage ' . $r['stage_ms'] . ' ms en ' . count( $r['slices'] ) . ' appel(s) ; téléchargement ' . $r['fetch_ms'] . ' ms ; pic mémoire ' . round( $r['pic'] / 1048576, 1 ) . ' Mo',
		$ok && $r['pic'] <= 134217728,
		ms() - $d,
		[ 'segments_fichiers' => count( $segs ), 'octets_fichiers_chiffres' => array_sum( array_column( $segs, 'bytes' ) ), 'octets_db_chiffres' => $taille_db, 'appels_stage_ms' => $r['slices'], 'stage_ms_par_segment_fichiers' => count( $segs ) > 0 ? round( $r['stage_ms'] / count( $segs ) ) : null, 'tranche_reglee_s' => 20, 'rapport' => $r['rapport']['staged'] ?? null, 'sauvegarde_ms' => $b['duree_ms'] ?? null, 'sauvegarde_pic_mo' => isset( $b['pic_octets'] ) ? round( $b['pic_octets'] / 1048576, 1 ) : null ]
	);
	nettoyer_la_restauration();
}

/** Plus gros INSERT du dump d'une sauvegarde : relu avec la clé du site de test, passé dans DumpStatements. */
function plus_gros_insert( Plateforme $p, string $backup_id ): void {
	$b      = $p->sauvegardes[ $backup_id ];
	$sodium = new Sodium();
	$lecteur = new SegmentReader( new Hpke( $sodium ) );
	$max    = 0;
	$nombre = 0;
	$total  = 0;
	// Découpe indépendante de celle du connecteur (DumpStatements exige le manifeste et refuserait un DROP sans lui) :
	// fin d'instruction = « ;\n » hors chaîne et hors identifiant, comme DumpStatements::next_end.
	$etat = [ 'quote' => false, 'ident' => false, 'escape' => false, 'longueur' => 0, 'debut' => '' ];
	$dump = new class( $max, $nombre, $total, $etat ) {
		public function __construct( private int &$max, private int &$nombre, private int &$total, private array &$e ) {}

		public function push( string $octets ): void {
			$e = &$this->e;
			$n = strlen( $octets );
			$i = 0;
			while ( $i < $n ) {
				if ( ! $e['escape'] && ! $e['quote'] && ! $e['ident'] ) {
					$saut = strcspn( $octets, "'`;", $i );
				} elseif ( $e['quote'] && ! $e['escape'] ) {
					$saut = strcspn( $octets, "'\\", $i );
				} elseif ( $e['ident'] ) {
					$saut = strcspn( $octets, '`', $i );
				} else {
					$saut = 0;
				}
				if ( $saut > 0 ) {
					$this->ajouter( substr( $octets, $i, $saut ) );
					$i += $saut;
					continue;
				}
				$c = $octets[ $i ];
				$this->ajouter( $c );
				++$i;
				if ( $e['escape'] ) {
					$e['escape'] = false;
				} elseif ( $e['quote'] ) {
					if ( '\\' === $c ) {
						$e['escape'] = true;
					} elseif ( "'" === $c ) {
						$e['quote'] = false;
					}
				} elseif ( $e['ident'] ) {
					$e['ident'] = '`' !== $c;
				} elseif ( "'" === $c ) {
					$e['quote'] = true;
				} elseif ( '`' === $c ) {
					$e['ident'] = true;
				} elseif ( ';' === $c ) {
					$e['fin_possible'] = true;
				}
			}
		}

		private function ajouter( string $morceau ): void {
			$e = &$this->e;
			// Un « \n » juste après un « ; » hors chaîne clôt l'instruction (le « ; » compte dans la longueur, pas le « \n »).
			if ( ! empty( $e['fin_possible'] ) && '' !== $morceau ) {
				$e['fin_possible'] = false;
				if ( "\n" === $morceau[0] ) {
					$this->clore();
					$morceau = substr( $morceau, 1 );
					if ( '' === $morceau ) {
						return;
					}
				}
			}
			if ( $e['longueur'] < 6 ) {
				$e['debut'] .= substr( $morceau, 0, 6 - $e['longueur'] );
			}
			$e['longueur'] += strlen( $morceau );
		}

		private function clore(): void {
			$e = &$this->e;
			if ( str_starts_with( $e['debut'], 'INSERT' ) ) {
				$this->max = max( $this->max, $e['longueur'] );
				++$this->nombre;
				$this->total += $e['longueur'];
			}
			$e['longueur'] = 0;
			$e['debut']    = '';
		}
	};
	$d = ms();
	foreach ( $b['segments'] as $n => $seg ) {
		if ( 'db' !== $seg['kind'] ) {
			continue;
		}
		$tmp = tempnam( sys_get_temp_dir(), 'banc' );
		file_put_contents( $tmp, $p->s3()->call( 'GET', $seg['key'], isset( $seg['version_id'] ) ? [ 'versionId' => $seg['version_id'] ] : [] )['body'] );
		$in     = fopen( $tmp, 'rb' );
		$stream = new PayloadStream( static function ( array $record ) use ( $dump ): void {
			if ( 'sql' === $record['type'] ) {
				$dump->push( $record['data'] );
			}
		} );
		$lecteur->decrypt( $in, Cles::site_secret(), static fn ( string $clair ) => $stream->push( $clair ) );
		$stream->finish();
		fclose( $in );
		unlink( $tmp );
	}
	Rapport::ligne( 'S12-insert', 'Mesure : plus gros INSERT du dump', 'connu (borne du connecteur : 64 Mio par instruction, lots de 8 Mio)', 'plus gros INSERT ' . round( $max / 1048576, 2 ) . ' Mio sur ' . $nombre . ' INSERT (' . round( $total / 1048576, 1 ) . ' Mio d’INSERT)', true, ms() - $d, [ 'max_octets' => $max, 'nombre_insert' => $nombre ] );
}

/** pcre.backtrack_limit : la passe db avec la limite réduite à 1000 et JIT coupé ; un refus ou un écart = la limite compte. */
function essai_pcre( Plateforme $p, string $backup_id ): void {
	$b = $p->sauvegardes[ $backup_id ];
	ini_set( 'pcre.backtrack_limit', '1000' );
	ini_set( 'pcre.jit', '0' );
	$d = ms();
	$r = $p->restaurer( [ $b ], 'stage', [ 'scope' => $b['scope'] ] );
	ini_set( 'pcre.backtrack_limit', '1000000' );
	ini_set( 'pcre.jit', '1' );
	Rapport::ligne( 'S12-pcre', 'Mesure : pcre.backtrack_limit (réduite à 1000, JIT coupé : 1/1000 de la valeur par défaut)', 'limite par défaut (1 000 000) non atteinte : même issue avec 1/1000 de marge', code_du_resultat( $r ), 'staged' === ( $r['rapport']['phase'] ?? '' ), ms() - $d, [ 'preg_last_error_msg' => preg_last_error_msg() ] );
	nettoyer_la_restauration();
}

$commande = $args[0] ?? 'aide';
$p        = new Plateforme();
switch ( $commande ) {
	case 'init':
		$p->initialiser();
		echo "Banc initialisé : bucket versionné, clé de service de test écrite, sauvegardes et restauration cochées. Relancer ensuite « cles ».\n";
		break;
	case 'cles':
		echo json_encode( $p->poser_la_cle() ) . "\n";
		break;
	case 'donnees':
		semer_le_site( (int) ( $args[1] ?? 400 ) );
		echo 'Site témoin semé : ' . json_encode( Empreinte::calculer() ) . "\n";
		break;
	case 'gros-fichiers':
		semer_de_gros_fichiers( (int) ( $args[1] ?? 320 ) );
		echo "Gros fichiers semés.\n";
		break;
	case 'gros-db':
		semer_une_grosse_base( (int) ( $args[1] ?? 200 ), (int) ( $args[2] ?? 6 ) );
		echo "Grosse base semée.\n";
		break;
	case 'empreinte':
		echo json_encode( Empreinte::calculer() ) . "\n";
		break;
	case 'scenarios':
		scenarios( $p, $args[1] ?? 'tous' );
		break;
	case 'sauvegarder':
		$b = $p->sauvegarder( 'full', null, $args[1] ?? 'both' );
		echo 'Sauvegarde ' . $b['id'] . ' (' . ( $args[1] ?? 'both' ) . ') : ' . count( $b['segments'] ) . ' segments, ' . $b['duree_ms'] . ' ms, pic ' . round( $b['pic_octets'] / 1048576, 1 ) . " Mo\n";
		break;
	case 'mesurer':
		mesurer_une_restauration( $p, $args[1], $args[2] ?? 'mesure' );
		break;
	case 'insert':
		plus_gros_insert( $p, $args[1] );
		break;
	case 'pcre':
		essai_pcre( $p, $args[1] );
		break;
	default:
		echo "Commandes : init | cles | donnees [n] | gros-fichiers [Mo] | gros-db [Mo] [ligne_Mo] | empreinte | scenarios [n,n|tous] | sauvegarder [both|db|files] | mesurer <id> [étiquette] | insert <id> | pcre <id>\n";
}
