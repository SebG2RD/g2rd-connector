<?php
/**
 * Commandes restore_start, restore_step et restore_abort (plan M4, R2-9) : vraie sauvegarde chiffrée
 * fabriquée par SauvegardeFabriquee, attestation signée par un faux service de clés (seule clé
 * épinglée de l'essai), téléchargeur simulé qui copie un fichier local, faux $wpdb de BackupTestCase.
 * Le site de test n'est jamais touché.
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Tests\Backup\Restore;

use Brain\Monkey\Functions;
use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\Hpke;
use G2RD\Connector\Backup\Format\SegmentReader;
use G2RD\Connector\Backup\Keys\SigningKey;
use G2RD\Connector\Backup\Keys\SiteKeyStore;
use G2RD\Connector\Backup\Restore\DiskBudget;
use G2RD\Connector\Backup\Restore\RestoreAttestation;
use G2RD\Connector\Backup\Restore\RestoreExclusions;
use G2RD\Connector\Backup\Restore\RestoreRefused;
use G2RD\Connector\Backup\Restore\RestoreState;
use G2RD\Connector\Backup\Restore\SiteRestoreCommands;
use G2RD\Connector\Backup\Restore\SiteRestoreJob;
use G2RD\Connector\Backup\Restore\StageChecks;
use G2RD\Connector\Backup\Restore\Stager;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Backup\State\BackupState;
use G2RD\Connector\Settings;
use G2RD\Connector\Tests\Backup\BackupTestCase;
use G2RD\Connector\Tests\Backup\Restore\Support\SauvegardeFabriquee;
use G2RD\Connector\Tests\Backup\Support\DossierDeTravailTemporaire;

final class SiteRestoreJobTest extends BackupTestCase {

	use DossierDeTravailTemporaire;

	private const RID = '6f1c0e5a9b8d47e2a3c4b5d6e7f80912';

	private const BID = '8985695e536befd8b249c869f62ee42b';

	private const BID2 = '0123456789abcdef0123456789abcdef';

	private const TENANT = '4aee4529e217d9e1651b6e1e72592095';

	private const SITE_REF = 'a5249f70814246f98358a6f092664dcb';

	private const URL = 'https://a.test';

	private const NOW = 1798200000;

	private const CREATE = "CREATE TABLE `wp_options` (\n  `option_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n  `option_name` varchar(191) NOT NULL DEFAULT '',\n  `option_value` longtext NOT NULL,\n  PRIMARY KEY (`option_id`)\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

	private string $site = '';

	private string $source = '';

	/** @var array{public: string, secret: string} Clé de signature du site. */
	private array $signing;

	/** Paire Ed25519 du faux service de clés (sodium). */
	private string $service = '';

	/** @var list<array<string, mixed>> Appels du téléchargeur simulé. */
	private array $appels = [];

	/** @var array<string, array<string, mixed>> Sauvegardes fabriquées, par identifiant. */
	private array $fabriquees = [];

	protected function setUp(): void {
		parent::setUp();
		$this->preparer_dossier_de_travail();
		$base         = str_replace( '\\', '/', sys_get_temp_dir() ) . '/g2rd-rj-' . bin2hex( random_bytes( 4 ) );
		$this->site   = $base . '/site';
		$this->source = $base . '/source';
		mkdir( $this->site . '/wp-content', 0777, true );
		mkdir( $this->source, 0777, true );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'add_option' )->alias(
			function ( string $nom, $valeur ): bool {
				$this->options[ $nom ] = $valeur;
				return true;
			}
		);
		$sodium = new Sodium();
		( new SigningKey( $sodium ) )->ensure( self::NOW );
		$this->signing                         = (array) ( new SigningKey( $sodium ) )->pair();
		$this->options[ SiteKeyStore::OPTION ] = [
			'tenant_ref'     => self::TENANT,
			'site_ref'       => self::SITE_REF,
			'version'        => 1,
			'public_key'     => str_repeat( '11', 32 ),
			'certificate'    => str_repeat( '22', 64 ),
			'service_key_id' => str_repeat( '33', 8 ),
			'received_at'    => self::NOW - 100,
		];
		$this->service                         = sodium_crypto_sign_keypair();
		$this->appels                          = [];
		$this->fabriquees                      = [];
	}

	protected function tearDown(): void {
		$this->retirer_arbre( dirname( $this->site ) );
		$this->retirer_dossier_de_travail();
		parent::tearDown();
	}

	private function retirer_arbre( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( array_diff( (array) scandir( $dir ), [ '.', '..' ] ) as $nom ) {
			$chemin = $dir . '/' . $nom;
			is_dir( $chemin ) && ! is_link( $chemin ) ? $this->retirer_arbre( $chemin ) : @unlink( $chemin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/** @return array<string, mixed> */
	private function site_leger( array $over = [] ): array {
		return $over + [
			'prefix'        => 'wp_',
			'multisite'     => false,
			'siteurl'       => self::URL,
			'home'          => self::URL,
			'wp_version'    => '6.8',
			'connector_dir' => 'wp-content/plugins/g2rd-connector',
		];
	}

	private function job( ?\Closure $free = null, bool $vrai_telechargeur = false, array $site_over = [] ): SiteRestoreJob {
		$telecharger = $vrai_telechargeur ? null : function ( string $url, array $origin, string $file, int $bytes, string $sha256, int $timeout ): void {
			$this->appels[] = compact( 'url', 'origin', 'bytes', 'sha256' );
			copy( $this->source . '/' . basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), $file );
		};
		$stager      = function ( string $dir ): Stager {
			$rules  = new RestoreExclusions( 'wp-content/plugins/g2rd-connector', null );
			$site   = [
				'prefix'             => 'wp_',
				'multisite'          => false,
				'siteurl'            => self::URL,
				'home'               => self::URL,
				'wp_version'         => '6.8',
				'php_version'        => PHP_VERSION,
				'abspath'            => $this->site,
				'content_dir'        => $this->site . '/wp-content',
				'private_dir'        => WorkDir::private_dir(),
				'live_tables'        => [],
				'live_foreign_keys'  => false,
				'grants_ok'          => true,
				'tag'                => substr( self::RID, 0, 12 ),
				'return_tags'        => [],
				'max_execution_time' => 30,
				'walk_excluded'      => [],
			];
			$checks = new StageChecks( $site, $dir, $rules, static fn ( string $p ) => stat( $p ), static fn (): bool => false, static fn (): float => 1.0, static fn (): float => 1000000.0 );

			return new Stager( new SegmentReader( new Hpke( new Sodium() ) ), $rules, $dir, new DiskBudget( $dir, static fn (): ?int => PHP_INT_MAX >> 2 ), $checks );
		};

		return new SiteRestoreJob( new Sodium(), $this->site_leger( $site_over ), $telecharger, [ sodium_crypto_sign_publickey( $this->service ) ], $stager, $free ?? static fn (): ?int => PHP_INT_MAX >> 2 );
	}

	/** @return array<string, mixed> */
	private function demande( array $backups = [ [ 'backup_id' => self::BID, 'type' => 'full' ] ], string $id = self::RID ): array {
		return [
			'restore_id' => $id,
			'scope'      => 'both',
			'backups'    => $backups,
		];
	}

	/** @return array<string, mixed> */
	private function etat(): array {
		return RestoreState::load()['state'];
	}

	private function secret_de( int $position ): string {
		return (string) hex2bin( Settings::decrypt_token( (string) $this->etat()['backups'][ $position ]['ephemeral']['secret_enc'] ) );
	}

	/**
	 * Fabrique la sauvegarde d'une position de l'état, rescellée vers la clé éphémère gardée par le site.
	 *
	 * @param array<string, mixed> $spec
	 * @return array<string, mixed>
	 */
	private function fabriquer( int $position, array $spec = [] ): array {
		$id = (string) $this->etat()['backups'][ $position ]['backup_id'];
		$b  = SauvegardeFabriquee::build(
			$this->source,
			$spec + [
				'backup_id'      => $id,
				'secret'         => $this->secret_de( $position ),
				'site_ref'       => self::SITE_REF,
				'signing_key_id' => BackupIndex::signing_key_id( $this->signing['public'] ),
				'tables'         => [
					'wp_options' => [
						'create'  => self::CREATE,
						'columns' => [ 'option_id', 'option_name', 'option_value' ],
						'rows'    => [ [ '1', 'siteurl', self::URL ], [ '2', 'home', self::URL ] ],
					],
				],
				'files'          => [ 'wp-content/uploads/a.txt' => 'contenu A' ],
				'dirs'           => [ 'wp-content', 'wp-content/uploads' ],
			]
		);
		$this->fabriquees[ $id ] = $b;

		return $b;
	}

	/**
	 * Pas `authorize` : ce que la plateforme enverrait après approbation et attestation du service de clés.
	 *
	 * @param array<string, mixed> $over Champs d'attestation à changer (signés tels quels).
	 * @return array<string, mixed>
	 */
	private function autoriser_charge( int $step, array $over = [], ?int $extra_resealed = null ): array {
		$entries = [];
		foreach ( (array) $this->etat()['backups'] as $backup ) {
			$b      = $this->fabriquees[ $backup['backup_id'] ];
			$index  = (string) file_get_contents( $this->source . '/index-' . $b['backup_id'] . '.bin' );
			$fields = BackupIndex::parse( $index );
			$att    = $over + [
				'v'                    => 1,
				'approval_id'          => str_repeat( 'a', 32 ),
				'tenant_ref'           => self::TENANT,
				'site_ref'             => self::SITE_REF,
				'backup_id'            => $b['backup_id'],
				'site_key_version'     => 1,
				'segments'             => count( $fields['segments'] ),
				'index_sha256'         => hash( 'sha256', $index ),
				'signing_public_key'   => bin2hex( $this->signing['public'] ),
				'ephemeral_public_key' => $backup['ephemeral']['public'],
				'analysis'             => 'clean',
				'signatures_date'      => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 3600 ),
				'verifier_key_id'      => str_repeat( 'b', 16 ),
				'read_host'            => 's3.fr-par.scw.cloud',
				'read_port'            => 443,
				'read_bucket'          => 'g2rd-backups-test',
				'issued_at'            => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW - 60 ),
				'expires_at'           => gmdate( 'Y-m-d\TH:i:s\Z', self::NOW + 3600 ),
			];
			// Ordre des clés du contrat, quel que soit l'ordre des surcharges.
			$ordre  = [ 'v', 'approval_id', 'tenant_ref', 'site_ref', 'backup_id', 'site_key_version', 'segments', 'index_sha256', 'signing_public_key', 'ephemeral_public_key', 'analysis', 'signatures_date', 'verifier_key_id', 'read_host', 'read_port', 'read_bucket', 'issued_at', 'expires_at' ];
			$att    = array_replace( array_flip( $ordre ), $att );
			$bytes  = (string) json_encode( $att, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$sealed = [];
			foreach ( $b['resealed'] as $n => $r ) {
				$sealed[] = [
					'segment_index' => $n,
					'enc'           => bin2hex( $r['enc'] ),
					'sealed_dek'    => bin2hex( $r['sealed_dek'] ),
				];
			}
			if ( null !== $extra_resealed ) {
				$sealed[] = [
					'segment_index' => $extra_resealed,
					'enc'           => str_repeat( '77', 32 ),
					'sealed_dek'    => str_repeat( '88', 48 ),
				];
			}
			$entries[] = [
				'backup_id'             => $b['backup_id'],
				'attestation'           => bin2hex( $bytes ),
				'attestation_signature' => bin2hex( sodium_crypto_sign_detached( RestoreAttestation::DOMAIN . $bytes, sodium_crypto_sign_secretkey( $this->service ) ) ),
				'index'                 => bin2hex( $index ),
				'index_signature'       => bin2hex( BackupIndex::sign( $index, $this->signing['secret'], new Sodium() ) ),
				'resealed'              => $sealed,
			];
		}

		return [
			'restore_id' => self::RID,
			'step'       => $step,
			'action'     => 'authorize',
			'authorize'  => $entries,
		];
	}

	/** @return array<string, mixed> */
	private function fetch_charge( int $step ): array {
		$urls = [];
		foreach ( (array) $this->etat()['segments'] as $id => $list ) {
			foreach ( array_keys( (array) $list ) as $n ) {
				$urls[] = [
					'backup_id' => (string) $id,
					'segment'   => $n,
					'url'       => 'https://s3.fr-par.scw.cloud/g2rd-backups-test/seg-' . $id . '-' . $n . '.g2bk',
				];
			}
		}

		return [
			'restore_id' => self::RID,
			'step'       => $step,
			'action'     => 'fetch',
			'urls'       => array_slice( $urls, 0, 4 ),
		];
	}

	/** @return array<string, mixed> */
	private function stage_charge( int $step ): array {
		return [
			'restore_id' => self::RID,
			'step'       => $step,
			'action'     => 'stage',
		];
	}

	/** Démarre, fabrique et autorise : l'état est `authorized`. */
	private function autorise( SiteRestoreJob $job ): void {
		$job->start( $this->demande(), self::NOW );
		$this->fabriquer( 0 );
		$job->step( $this->autoriser_charge( 1 ), self::NOW );
	}

	/** @param callable(): mixed $appel */
	private function assert_refus( string $code, callable $appel, string $contexte = '' ): void {
		try {
			$appel();
			self::fail( 'Refus attendu : ' . $code . ' ' . $contexte );
		} catch ( RestoreRefused $e ) {
			self::assertSame( $code, $e->reason_code(), $contexte );
		}
	}

	private function dossier(): string {
		return WorkDir::private_dir() . '/restore/' . self::RID;
	}

	/** SHA-256 de l'arbre du site de l'essai et des tables du faux $wpdb, hors états de restauration et de sauvegarde. */
	private function empreinte_du_site(): string {
		$tables = $this->wpdb->tables;
		unset( $tables['wp_options'][ RestoreState::OPTION ], $tables['wp_options'][ BackupState::OPTION ] );
		$tables = array_filter( $tables );
		$fichiers = [];
		$it       = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->site, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$fichiers[ $f->getPathname() ] = $f->isFile() ? hash_file( 'sha256', $f->getPathname() ) : '';
		}
		ksort( $fichiers );

		return hash( 'sha256', (string) json_encode( [ $tables, $fichiers ] ) );
	}

	public function test_parcours_complet_jusqu_a_staged_sans_toucher_au_site(): void {
		$avant = $this->empreinte_du_site();
		$job   = $this->job();
		$start = $job->start( $this->demande(), self::NOW );
		self::assertSame( 'keyed', $start['phase'] );
		$this->fabriquer( 0 );
		self::assertSame( 'authorized', $job->step( $this->autoriser_charge( 1 ), self::NOW )['phase'] );
		$rapport = $job->step( $this->fetch_charge( 2 ), self::NOW );
		self::assertSame( 'fetching', $rapport['phase'] );
		self::assertSame( [], $rapport['needed'] );
		$fin = $job->step( $this->stage_charge( 3 ), self::NOW );
		self::assertSame( 'staged', $fin['phase'] );
		self::assertSame( self::NOW + 1800, $fin['staged']['staged_until'] );
		self::assertSame( $avant, $this->empreinte_du_site(), 'le site n\'a pas bougé' );
		self::assertStringNotContainsString( 'https://', (string) json_encode( $fin ) );
		self::assertLessThan( 16384, strlen( (string) json_encode( $fin ) ) );
		self::assertSame( hash_file( 'sha256', $this->dossier() . '/staged.jsonl' ), $this->etat()['staged_sha256'] );
	}

	public function test_meme_pas_deux_fois_rend_l_etat_sans_refaire(): void {
		$job = $this->job();
		$this->autorise( $job );
		$job->step( $this->fetch_charge( 2 ), self::NOW );
		$appels = count( $this->appels );
		$rejeu  = $job->step( $this->fetch_charge( 2 ), self::NOW );
		self::assertSame( 'fetching', $rejeu['phase'] );
		self::assertCount( $appels, $this->appels, 'aucun nouveau téléchargement' );
	}

	public function test_pas_dans_le_desordre_rend_l_etat_courant(): void {
		$job = $this->job();
		$this->autorise( $job );
		try {
			$job->step( $this->stage_charge( 2 ), self::NOW );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::STEP_OUT_OF_ORDER, $e->reason_code() );
			self::assertSame( 'authorized', $e->outcome()['detail']['phase'] );
		}
		$this->assert_refus( RestoreRefused::STEP_OUT_OF_ORDER, fn () => $job->step( $this->fetch_charge( 5 ), self::NOW ) );
		self::assertSame( 'authorized', $this->etat()['phase'], 'l\'état n\'a pas changé' );
	}

	public function test_meme_restore_id_rend_les_memes_cles(): void {
		$job = $this->job();
		$a   = $job->start( $this->demande(), self::NOW );
		$b   = $job->start( $this->demande(), self::NOW + 5 );
		self::assertSame( $a['ephemerals'], $b['ephemerals'] );
		self::assertCount( 1, $a['ephemerals'] );
	}

	public function test_autre_restore_id_pendant_une_restauration(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		$this->assert_refus( RestoreRefused::ALREADY_RUNNING, fn () => $job->start( $this->demande( id: str_repeat( 'c', 32 ) ), self::NOW ) );
	}

	public function test_sauvegarde_en_cours(): void {
		$this->put_state(
			[
				'phase'     => BackupState::DB,
				'backup_id' => str_repeat( 'd', 32 ),
			]
		);
		$job = $this->job();
		try {
			$job->start( $this->demande(), self::NOW );
			self::fail( 'Refus attendu' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::LOCK_UNAVAILABLE, $e->reason_code() );
			self::assertNotNull( $e->retry_after() );
		}
		self::assertSame( 'idle', $this->etat()['phase'], 'rien d\'écrit' );
		self::assertDirectoryDoesNotExist( $this->dossier() );
	}

	public function test_charge_mal_formee(): void {
		$job    = $this->job();
		$charges = [
			[],
			[ 'restore_id' => 'x' ] + $this->demande(),
			[ 'scope' => 'rien' ] + $this->demande(),
			$this->demande( [] ),
			$this->demande( [ [ 'backup_id' => self::BID, 'type' => 'incremental' ] ] ),
			$this->demande( [ [ 'backup_id' => self::BID, 'type' => 'full' ], [ 'backup_id' => self::BID, 'type' => 'incremental' ] ] ),
		];
		foreach ( $charges as $position => $charge ) {
			$this->assert_refus( RestoreRefused::INVALID_PAYLOAD, fn () => $job->start( $charge, self::NOW ), (string) $position );
		}
		self::assertSame( 'idle', $this->etat()['phase'] );
	}

	public function test_multisite_refuse(): void {
		$job = new SiteRestoreJob( new Sodium(), $this->site_leger( [ 'multisite' => true ] ) );
		$this->assert_refus( RestoreRefused::MULTISITE_UNSUPPORTED, fn () => $job->start( $this->demande(), self::NOW ) );
	}

	public function test_attestation_d_un_autre_site_echoue_et_efface_tout(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		$this->fabriquer( 0 );
		$this->assert_refus( RestoreRefused::ATTESTATION_INVALID, fn () => $job->step( $this->autoriser_charge( 1, [ 'site_ref' => str_repeat( '0', 32 ) ] ), self::NOW ) );
		$etat = $this->etat();
		self::assertSame( 'failed', $etat['phase'] );
		self::assertNull( $etat['backups'][0]['ephemeral']['secret_enc'], 'secret effacé' );
		self::assertSame( 'restore_attestation_invalid', $etat['last']['code'] );
		self::assertDirectoryDoesNotExist( $this->dossier() );
	}

	public function test_base_trop_volumineuse_refusee_des_l_index_signe_sans_rien_ecrire(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		$b      = $this->fabriquer( 0 );
		$chemin = $this->source . '/index-' . $b['backup_id'] . '.bin';
		$champs = BackupIndex::parse( (string) file_get_contents( $chemin ) );
		self::assertSame( 'db', $champs['segments'][0]['kind'] );
		$champs['segments'][0]['bytes'] = Stager::MAX_DB_SEGMENT_BYTES + 1; // l'index (signé par la charge de l'essai) annonce un segment `db` démesuré.
		file_put_contents( $chemin, BackupIndex::encode( $champs ) );

		$this->assert_refus( RestoreRefused::DB_TOO_LARGE, fn () => $job->step( $this->autoriser_charge( 1 ), self::NOW ) );

		$etat = $this->etat();
		self::assertSame( 'failed', $etat['phase'] );
		self::assertSame( 'restore_db_too_large', $etat['last']['code'] );
		self::assertNull( $etat['backups'][0]['ephemeral']['secret_enc'], 'secret effacé' );
		self::assertDirectoryDoesNotExist( $this->dossier(), 'rien n\'a été écrit : ni index, ni segment' );
	}

	public function test_attestation_non_clean(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		$this->fabriquer( 0 );
		$this->assert_refus( RestoreRefused::NOT_CLEAN, fn () => $job->step( $this->autoriser_charge( 1, [ 'analysis' => 'infected' ] ), self::NOW ) );
		self::assertSame( 'failed', $this->etat()['phase'] );
	}

	public function test_ordre_complete_incrementale_inverse(): void {
		$job = $this->job();
		$job->start( $this->demande( [ [ 'backup_id' => self::BID, 'type' => 'full' ], [ 'backup_id' => self::BID2, 'type' => 'incremental' ] ] ), self::NOW );
		$this->fabriquer( 0, [ 'type' => 'incremental', 'parent' => self::BID2, 'unchanged' => [] ] );
		$this->fabriquer( 1 );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $job->step( $this->autoriser_charge( 1 ), self::NOW ) );
		self::assertSame( 'failed', $this->etat()['phase'] );
	}

	public function test_chaine_complete_puis_incrementale_autorisee(): void {
		$job = $this->job();
		$job->start( $this->demande( [ [ 'backup_id' => self::BID, 'type' => 'full' ], [ 'backup_id' => self::BID2, 'type' => 'incremental' ] ] ), self::NOW );
		$this->fabriquer( 0 );
		$this->fabriquer(
			1,
			[
				'type'      => 'incremental',
				'parent'    => self::BID,
				'files'     => [ 'wp-content/uploads/b.txt' => 'B' ],
				'unchanged' => [ 'wp-content/uploads/a.txt' => 'contenu A' ],
			]
		);
		$rapport = $job->step( $this->autoriser_charge( 1 ), self::NOW );
		self::assertSame( 'authorized', $rapport['phase'] );
		self::assertGreaterThan( 2, $rapport['progress']['segments_total'] );
	}

	public function test_cle_rescellee_en_trop(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		$b = $this->fabriquer( 0 );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $job->step( $this->autoriser_charge( 1, [], count( $b['resealed'] ) ), self::NOW ) );
	}

	public function test_abandon_efface_tout_et_rejoue_sans_effet(): void {
		$job = $this->job();
		$this->autorise( $job );
		self::assertDirectoryExists( $this->dossier() );
		$a = $job->abort( [ 'restore_id' => self::RID ], self::NOW );
		self::assertTrue( $a['aborted'] );
		$etat = $this->etat();
		self::assertSame( 'aborted', $etat['phase'] );
		self::assertNull( $etat['backups'][0]['ephemeral']['secret_enc'] );
		self::assertSame( [ 'restore_id' => self::RID, 'outcome' => 'aborted', 'code' => null, 'at' => self::NOW ], $etat['last'] );
		self::assertDirectoryDoesNotExist( $this->dossier() );
		self::assertSame( $a, $job->abort( [ 'restore_id' => self::RID ], self::NOW + 9 ), 'rejeu sans effet' );
		$this->assert_refus( RestoreRefused::UNKNOWN, fn () => $job->abort( [ 'restore_id' => str_repeat( 'e', 32 ) ], self::NOW ) );
	}

	public function test_abandon_apres_changement_des_sels_efface_le_dossier_de_l_etat_et_le_sel_d_avant(): void {
		$job = $this->job();
		$this->autorise( $job );
		$ancien = $this->dossier();
		file_put_contents( $ancien . '/manifest-' . self::BID . '.jsonl', "{}\n" );
		self::assertDirectoryExists( $ancien );
		Functions\when( 'wp_salt' )->justReturn( 'autres-sels-de-test' );

		$job->abort( [ 'restore_id' => self::RID ], self::NOW );

		self::assertDirectoryDoesNotExist( $ancien, 'copie en clair retirée malgré les nouveaux sels' );
	}

	public function test_nettoyage_d_un_ancien_dossier_prive_retire_aussi_les_copies_de_restauration(): void {
		$job = $this->job();
		$this->autorise( $job );
		$ancien = $this->dossier();
		file_put_contents( $ancien . '/manifest-' . self::BID . '.jsonl', "{}\n" );
		Functions\when( 'wp_salt' )->justReturn( 'autres-sels-de-test' );

		WorkDir::ensure(); // sweep_stale : l'ancien dossier privé est vidé.

		self::assertDirectoryDoesNotExist( $ancien );
	}

	public function test_paire_de_signature_absente_refus_definitif_distinct(): void {
		unset( $this->options[ SigningKey::OPTION ] );
		try {
			$this->job()->start( $this->demande(), self::NOW );
			self::fail( 'Un refus était attendu.' );
		} catch ( RestoreRefused $e ) {
			self::assertSame( RestoreRefused::INTERNAL_ERROR, $e->reason_code() );
			self::assertNull( $e->retry_after() );
			self::assertStringContainsString( 'Action', $e->getMessage() );
		}
	}

	public function test_extension_hors_du_site_ou_derriere_un_lien_refuse_le_depart(): void {
		$this->settings( [ 'restore_enabled' => true, 'backup_enabled' => true ] );
		$this->assert_refus( RestoreRefused::INTERNAL_ERROR, fn () => SiteRestoreCommands::run( 'restore_start', $this->demande(), $this->site_leger( [ 'connector_dir' => '' ] ) ) );
		self::assertSame( 'idle', $this->etat()['phase'] );
		$this->assert_refus( RestoreRefused::UNKNOWN, fn () => SiteRestoreCommands::run( 'restore_abort', [ 'restore_id' => self::RID ], $this->site_leger( [ 'connector_dir' => '' ] ) ) );
	}

	public function test_extension_perdue_en_cours_de_route_clot_la_restauration(): void {
		$this->settings( [ 'restore_enabled' => true, 'backup_enabled' => true ] );
		$this->job()->start( $this->demande(), self::NOW );
		$this->fabriquer( 0 );
		$charge = $this->autoriser_charge( 1 );
		$this->assert_refus( RestoreRefused::INTERNAL_ERROR, fn () => $this->job( null, false, [ 'connector_dir' => '' ] )->step( $charge, self::NOW ) );
		$etat = $this->etat();
		self::assertSame( 'failed', $etat['phase'] );
		self::assertSame( 'restore_internal_error', $etat['last']['code'] );
		self::assertDirectoryDoesNotExist( $this->dossier() );
	}

	public function test_case_decochee_refuse_start_mais_pas_abort(): void {
		$this->settings( [ 'restore_enabled' => false ] );
		$this->assert_refus( RestoreRefused::DISABLED, fn () => SiteRestoreCommands::run( 'restore_start', $this->demande(), $this->site_leger() ) );
		self::assertSame( 'idle', $this->etat()['phase'] );
		$this->assert_refus( RestoreRefused::UNKNOWN, fn () => $this->job()->abort( [ 'restore_id' => self::RID ], self::NOW ) );
	}

	public function test_autorisation_expiree_abandonnee_d_office(): void {
		$job = $this->job();
		$this->autorise( $job );
		$apres = self::NOW + RestoreState::AUTHORIZED_TTL;
		$this->assert_refus( RestoreRefused::AUTHORIZATION_EXPIRED, fn () => $job->step( $this->fetch_charge( 2 ), $apres ) );
		$etat = $this->etat();
		self::assertSame( 'aborted', $etat['phase'] );
		self::assertSame( 'restore_authorization_expired', $etat['last']['code'] );
		self::assertNull( $etat['backups'][0]['ephemeral']['secret_enc'] );
		self::assertDirectoryDoesNotExist( $this->dossier() );
	}

	public function test_confirmation_expiree_abandonnee_d_office(): void {
		$job = $this->job();
		$this->autorise( $job );
		$job->step( $this->fetch_charge( 2 ), self::NOW );
		self::assertSame( 'staged', $job->step( $this->stage_charge( 3 ), self::NOW )['phase'] );
		self::assertFalse( SiteRestoreJob::expire_if_stale( self::NOW + 1799 ) );
		self::assertTrue( SiteRestoreJob::expire_if_stale( self::NOW + 1800 ) );
		self::assertSame( 'restore_staging_expired', $this->etat()['last']['code'] );
		self::assertDirectoryDoesNotExist( $this->dossier() );
	}

	public function test_battement_abandonne_une_restauration_oubliee(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		self::assertFalse( SiteRestoreJob::expire_if_stale( self::NOW + RestoreState::KEYED_TTL - 1 ) );
		self::assertSame( 'keyed', $this->etat()['phase'] );
		self::assertTrue( SiteRestoreJob::expire_if_stale( self::NOW + RestoreState::KEYED_TTL ) );
		self::assertSame( 'aborted', $this->etat()['phase'] );
		self::assertFalse( SiteRestoreJob::expire_if_stale( self::NOW + 99999 ), 'rien à abandonner ensuite' );
	}

	public function test_url_d_un_autre_hote_refusee_meme_si_la_charge_le_dit(): void {
		// Téléchargeur réel : seule l'origine attestée (s3.fr-par.scw.cloud) est admise, quoi que dise la charge.
		$job = new SiteRestoreJob( new Sodium(), $this->site_leger(), null, [ sodium_crypto_sign_publickey( $this->service ) ] );
		$this->autorise( $job );
		$charge                    = $this->fetch_charge( 2 );
		$charge['urls'][0]['url']  = 'https://evil.example/g2rd-backups-test/seg.g2bk?X-Amz-Signature=aa';
		$charge['urls'][0]['host'] = 'evil.example';
		$this->assert_refus( RestoreRefused::URL_REFUSED, fn () => $job->step( $charge, self::NOW ) );
		self::assertSame( 'authorized', $this->etat()['phase'], 'une adresse refusée ne clôt pas la restauration' );
		self::assertDirectoryExists( $this->dossier() );
		self::assertSame( [], $this->appels );
		// Le manager renvoie de bonnes adresses pour le même pas : la restauration continue.
		$suite = $this->job()->step( $this->fetch_charge( 2 ), self::NOW );
		self::assertSame( 'fetching', $suite['phase'] );
	}

	public function test_place_insuffisante_au_premier_fetch(): void {
		$job = $this->job( static fn (): ?int => 1000 );
		$this->autorise( $job );
		$this->assert_refus( RestoreRefused::DISK_LOW, fn () => $job->step( $this->fetch_charge( 2 ), self::NOW ) );
		self::assertSame( [], $this->appels, 'rien de téléchargé' );
		self::assertSame( 'failed', $this->etat()['phase'] );
	}

	public function test_place_non_mesuree_se_dit(): void {
		$job = $this->job( static fn (): ?int => null );
		$this->autorise( $job );
		$rapport = $job->step( $this->fetch_charge( 2 ), self::NOW );
		self::assertContains( 'disk_unverified', $rapport['warnings'] );
	}

	public function test_index_change_sur_le_disque_entre_deux_tranches(): void {
		$job = $this->job();
		$this->autorise( $job );
		file_put_contents( $this->dossier() . '/index-' . self::BID . '.bin', 'autre chose' );
		$this->assert_refus( RestoreRefused::INDEX_INVALID, fn () => $job->step( $this->fetch_charge( 2 ), self::NOW ) );
		self::assertSame( [], $this->appels );
	}

	public function test_dossier_de_l_etat_different_du_dossier_recalcule(): void {
		$job = $this->job();
		$this->autorise( $job );
		Functions\when( 'wp_salt' )->justReturn( 'autres-sels' );
		$this->assert_refus( RestoreRefused::SALTS_CHANGED, fn () => $job->step( $this->fetch_charge( 2 ), self::NOW ) );
		self::assertSame( [], $this->appels );
		self::assertSame( 'failed', $this->etat()['phase'] );
	}

	public function test_signature_de_la_cle_ephemere_verifiable(): void {
		$start = $this->job()->start( $this->demande(), self::NOW );
		$e     = $start['ephemerals'][0];
		$msg   = "g2rd-keys/restore-ephemeral-v2\x00" . hex2bin( self::BID ) . pack( 'J', $e['issued_at'] ) . hex2bin( $e['public_key'] );
		self::assertSame( self::NOW, $e['issued_at'] );
		self::assertTrue( ( new Sodium() )->ed25519_verify( (string) hex2bin( $e['signature'] ), $msg, $this->signing['public'] ) );
		self::assertSame( $e['public_key'], bin2hex( ( new Sodium() )->x25519_base( $this->secret_de( 0 ) ) ), 'la clé publique est celle du secret gardé' );
	}

	public function test_message_de_la_cle_ephemere_du_vecteur_partage(): void {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/backup-restore-vectors.json' ), true, 16, JSON_THROW_ON_ERROR )['ephemeral_message'];
		$m = "g2rd-keys/restore-ephemeral-v2\x00" . hex2bin( $v['backup_id'] ) . pack( 'J', $v['issued_at'] ) . hex2bin( $v['public_key'] );
		self::assertSame( $v['message_hex'], bin2hex( $m ) );
	}

	public function test_le_secret_n_est_jamais_garde_en_clair(): void {
		$job = $this->job();
		$job->start( $this->demande(), self::NOW );
		self::assertStringNotContainsString( bin2hex( $this->secret_de( 0 ) ), (string) json_encode( $this->wpdb->tables ) );
	}
}
