<?php

declare(strict_types=1);

namespace G2RD\Connector\Tests\Rest;

/**
 * L'inventaire n'est jamais servi figé par un cache (relecture de sécurité du 20/12/2026) : la
 * plateforme y lit les versions installées et la mise à jour protégée ouverte (`update_txn`) pour
 * trancher un constat. En plus du filtre anti-cache de tout l'espace `g2rd/v1`
 * (Plugin::prevent_rest_cache(), cf. CommandRunsNoCacheTest), la route pose les en-têtes
 * « pas de cache » de WordPress (Expires dans le passé, Cache-Control no-store, private), lus par
 * les CDN.
 */
final class SnapshotNoCacheTest extends SnapshotTestCase {

	public function test_l_inventaire_pose_les_en_tetes_sans_cache_de_wordpress(): void {
		$this->snapshot();

		self::assertSame( 1, $this->nocache_headers );
	}
}
