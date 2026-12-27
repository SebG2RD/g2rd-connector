<?php
/**
 * Restauration côté site, de `restore_start` à la préparation à blanc (plan M4, R2-9) : clés
 * éphémères signées, autorisation par l'attestation du service de clés, téléchargement des segments,
 * préparation (Stager). Rien n'est écrit dans le site : seulement l'état (`g2rd_restore_state`) et le
 * dossier de la restauration, dans le dossier privé. R2 s'arrête à `staged` ; la bascule est R3.
 *
 * Une méthode publique par commande, appelées sous le verrou des tranches (SiteRestoreCommands). Chaque
 * pas est idempotent : le pas déjà fait rend l'état courant sans rien refaire, un pas dans le désordre
 * est refusé avec l'état courant. Un refus durable pendant un pas (sauf charge mal formée, qui ne change
 * rien) clôt la restauration en `failed` : secret effacé, dossier retiré. Un refus réessayable laisse
 * l'état tel quel. L'index et les clés rescellées ne viennent jamais de la charge d'un pas : seulement
 * de l'index signé, relu du disque et recoupé avec l'empreinte attestée à chaque tranche (M8, M9).
 *
 * @package G2RD\Connector
 */

declare(strict_types=1);

namespace G2RD\Connector\Backup\Restore;

use G2RD\Connector\Backup\Crypto\Sodium;
use G2RD\Connector\Backup\Format\BackupIndex;
use G2RD\Connector\Backup\Format\FormatError;
use G2RD\Connector\Backup\Keys\PinnedServiceKeys;
use G2RD\Connector\Backup\Keys\SigningKey;
use G2RD\Connector\Backup\Keys\SiteKeyStore;
use G2RD\Connector\Backup\Run\BackupJob;
use G2RD\Connector\Backup\Run\WorkDir;
use G2RD\Connector\Backup\State\BackupState;
use G2RD\Connector\Settings;
use G2RD\Connector\Support\ArrayShape;

/**
 * @phpstan-type State array<string, mixed>
 */
final class SiteRestoreJob {

	/** Adresses de téléchargement par pas, au plus (contrat). */
	public const MAX_URLS = 4;

	/** Durée de la confirmation (M1) : de `staged` à l'abandon d'office. */
	public const STAGED_TTL = 1800;

	/** Segments listés dans `needed`, au plus : le rapport reste sous 16 Kio, la plateforme relit à chaque pas. */
	private const MAX_NEEDED = 64;

	private const SCOPES = [ 'both', 'db', 'files' ];

	private const ACTIONS = [ 'authorize', 'fetch', 'stage' ];

	/** Message signé de la clé éphémère : même domaine que `restoreEphemeralMessage` du service de clés. */
	private const EPHEMERAL_DOMAIN = "g2rd-keys/restore-ephemeral-v2\x00";

	private const MAX_ATTESTATION_BYTES = RestoreAttestation::MAX_BYTES;

	private const SIGNATURE_BYTES = 64;

	private const ENC_BYTES = 32;

	private const SEALED_DEK_BYTES = 48;

	/** Délai d'un téléchargement quand la tranche n'en laisse plus (le téléchargeur borne de 5 à 120 s). */
	private const MIN_DOWNLOAD_SECONDS = 5;

	/** @var \Closure( string, array{host: string, port: int, bucket: string}, string, int, string, int ): void */
	private \Closure $download;

	/** @var list<string> */
	private array $service_keys;

	/** @var \Closure( string, array<string, mixed>, string ): Stager */
	private \Closure $stager;

	/** @var \Closure( string ): ?int */
	private \Closure $free;

	/**
	 * @param array<string, mixed>     $site         Site actuel, lu hors du module (CommandExecutor).
	 * @param \Closure|null            $download     Téléchargeur d'un segment ; SegmentDownloader par défaut.
	 * @param list<string>|null        $service_keys Clés du service de clés, 32 octets bruts ; PinnedServiceKeys::all() par défaut.
	 * @param \Closure|null            $stager       Fabrique du Stager ; LiveSite::stager() par défaut.
	 * @param \Closure|null            $free         Octets libres d'un dossier ; RestoreDir::free_bytes() par défaut.
	 */
	public function __construct(
		private readonly Sodium $sodium,
		private readonly array $site,
		?\Closure $download = null,
		?array $service_keys = null,
		?\Closure $stager = null,
		?\Closure $free = null
	) {
		$this->download     = $download ?? static function ( string $url, array $origin, string $file, int $bytes, string $sha256, int $timeout ): void {
			( new SegmentDownloader( (bool) Settings::get( 'force_ipv4_to_storage' ), function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) )->download( $url, $origin, $file, $bytes, $sha256, $timeout );
		};
		$this->service_keys = $service_keys ?? PinnedServiceKeys::all();
		$this->stager       = $stager ?? static fn ( string $dir, array $site, string $restore_id ): Stager => LiveSite::stager( $dir, $site, $restore_id );
		$this->free         = $free ?? static fn ( string $dir ): ?int => RestoreDir::free_bytes( $dir );
	}

	/**
	 * Abandonne d'office une restauration dont l'échéance est passée (M1) : avant `applying` seulement,
	 * jamais depuis une phase d'application. Rend vrai si elle en a abandonné une. Lecture seule tant
	 * que rien n'est échu (appelée à chaque battement).
	 */
	public static function expire_if_stale( int $now ): bool {
		$loaded = self::load();
		$state  = $loaded['state'];
		if ( ! RestoreState::is_active( $state ) || ! RestoreState::expired( $state, $now ) ) {
			return false;
		}
		$code = RestoreState::STAGED === $state['phase'] ? RestoreRefused::STAGING_EXPIRED : RestoreRefused::AUTHORIZATION_EXPIRED;
		self::close( $loaded['raw'], $state, RestoreState::ABORTED, $code, $now );

		return true;
	}

	/**
	 * @param array<mixed> $payload `restore_id`, `scope`, `backups`.
	 * @return array<string, mixed> `restore_id`, `phase`, `ephemerals`.
	 * @throws RestoreRefused Voir le contrat.
	 */
	public function start( array $payload, int $now ): array {
		self::expire_if_stale( $now );
		if ( true === ( $this->site['multisite'] ?? false ) ) {
			throw new RestoreRefused( RestoreRefused::MULTISITE_UNSUPPORTED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$request = self::parse_start( $payload );
		$loaded  = self::load();
		$state   = $loaded['state'];
		if ( RestoreState::is_active( $state ) ) {
			if ( ( $state['restore_id'] ?? null ) === $request['restore_id'] ) {
				return $this->started( $state );
			}
			throw new RestoreRefused( RestoreRefused::ALREADY_RUNNING ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( self::backup_running() ) {
			throw new RestoreRefused( RestoreRefused::LOCK_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$pair = ( new SigningKey( $this->sodium ) )->pair();
		if ( null === $pair ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$backups = [];
		try {
			foreach ( $request['backups'] as $backup ) {
				$backups[] = $this->new_key( $backup, $pair['secret'], $now );
			}
		} catch ( FormatError ) {
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$dir = RestoreDir::for( $request['restore_id'] );
		$new = [
			'v'                => 1,
			'rev'              => is_int( $state['rev'] ?? null ) ? $state['rev'] : 0,
			'phase'            => RestoreState::KEYED,
			'restore_id'       => $request['restore_id'],
			'scope'            => $request['scope'],
			'step'             => 0,
			'dir'              => $dir,
			'rp_dir'           => $dir . '/rp',
			'backups'          => $backups,
			'read_origin'      => null,
			'authorized_until' => null,
			'segments'         => [],
			'stage'            => [],
			'bytes_done'       => 0,
			'warnings'         => [],
			'staged'           => null,
			'staged_sha256'    => null,
			'staged_until'     => null,
			'started_at'       => $now,
			'last'             => null,
		];
		$raw = RestoreState::save( $loaded['raw'], $new );
		if ( null === $raw ) {
			RestoreDir::remove( $request['restore_id'] );
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return $this->started( RestoreState::decode( $raw ) );
	}

	/**
	 * @param array<mixed> $payload `restore_id`, `step`, `action` et la charge de l'action.
	 * @return array<string, mixed> Rapport.
	 * @throws RestoreRefused Voir le contrat.
	 */
	public function step( array $payload, int $now ): array {
		self::expire_if_stale( $now );
		$id     = self::hex( $payload['restore_id'] ?? null, 32 );
		$step   = $payload['step'] ?? null;
		$action = $payload['action'] ?? null;
		if ( null === $id || ! is_int( $step ) || $step < 1 || ! in_array( $action, self::ACTIONS, true ) ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$loaded = self::load();
		$state  = $loaded['state'];
		if ( ( $state['restore_id'] ?? null ) !== $id ) {
			throw new RestoreRefused( RestoreRefused::UNKNOWN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( ! RestoreState::is_active( $state ) ) {
			// Abandonnée d'office ou en échec : la commande rend le code de l'issue, sinon la demande est inconnue.
			$code = $state['last']['code'] ?? null;
			throw new RestoreRefused( is_string( $code ) && in_array( $code, RestoreRefused::CODES, true ) ? $code : RestoreRefused::UNKNOWN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$last = (int) $state['step'];
		if ( $step === $last ) {
			return $this->report( $state, 0 );
		}
		if ( $step !== $last + 1 || ! $this->action_fits( $state, (string) $action ) ) {
			throw new RestoreRefused( RestoreRefused::STEP_OUT_OF_ORDER, $this->report( $state, 0 ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$started = (int) ( hrtime( true ) / 1000000 );
		try {
			if ( '' === ( $this->site['connector_dir'] ?? '' ) ) {
				throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante : extension hors du site ; la restauration est close (revue 3, B).
			}
			$this->assert_dir( $state );
			$state          = match ( $action ) {
				'authorize' => $this->authorize( $loaded['raw'], $state, $payload, $step, $now ),
				'fetch'     => $this->fetch( $loaded['raw'], $state, $payload, $step ),
				default     => $this->stage( $loaded['raw'], $state, $step, $now ),
			};
		} catch ( FormatError ) {
			// Moteur de chiffrement indisponible : une panne n'est ni une signature fausse ni un échec durable.
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		} catch ( RestoreRefused $refusal ) {
			// URL_REFUSED (adresse expirée, 403) ne clôt pas : les segments déjà reçus restent, le manager renvoie de nouvelles adresses pour le même pas (revue 2, constat 5).
			if ( null === $refusal->retry_after() && ! in_array( $refusal->reason_code(), [ RestoreRefused::INVALID_PAYLOAD, RestoreRefused::URL_REFUSED ], true ) ) {
				$again = self::load();
				self::close( $again['raw'], $again['state'], RestoreState::FAILED, $refusal->reason_code(), $now );
			}
			throw $refusal;
		}

		return $this->report( $state, (int) ( hrtime( true ) / 1000000 ) - $started );
	}

	/**
	 * @param array<mixed> $payload `restore_id`.
	 * @return array{restore_id: string, aborted: bool, reason: string|null}
	 * @throws RestoreRefused INVALID_PAYLOAD, UNKNOWN.
	 */
	public function abort( array $payload, int $now ): array {
		self::expire_if_stale( $now );
		$id = self::hex( $payload['restore_id'] ?? null, 32 );
		if ( null === $id ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$loaded = self::load();
		$state  = $loaded['state'];
		if ( ( $state['restore_id'] ?? null ) !== $id ) {
			throw new RestoreRefused( RestoreRefused::UNKNOWN ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( RestoreState::is_active( $state ) ) {
			self::close( $loaded['raw'], $state, RestoreState::ABORTED, null, $now );
			$state = self::load()['state'];
		}
		$code = $state['last']['code'] ?? null;

		return [
			'restore_id' => $id,
			'aborted'    => RestoreState::ABORTED === $state['phase'],
			'reason'     => is_string( $code ) ? $code : null,
		];
	}

	/**
	 * Charge de `restore_start`, lue strictement : une ou deux sauvegardes, la complète d'abord.
	 *
	 * @param array<mixed> $payload
	 * @return array{restore_id: string, scope: string, backups: list<array{backup_id: string, type: string}>}
	 * @throws RestoreRefused INVALID_PAYLOAD.
	 */
	private static function parse_start( array $payload ): array {
		$id      = self::hex( $payload['restore_id'] ?? null, 32 );
		$scope   = $payload['scope'] ?? null;
		$listed  = $payload['backups'] ?? null;
		$backups = [];
		if ( null === $id || ! in_array( $scope, self::SCOPES, true ) || ! is_array( $listed ) || ! ArrayShape::is_list( $listed ) || count( $listed ) < 1 || count( $listed ) > 2 ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		foreach ( $listed as $position => $entry ) {
			$backup_id = is_array( $entry ) ? self::hex( $entry['backup_id'] ?? null, 32 ) : null;
			$type      = is_array( $entry ) ? ( $entry['type'] ?? null ) : null;
			if ( null === $backup_id || ( 0 === $position ? 'full' : 'incremental' ) !== $type || in_array( $backup_id, array_column( $backups, 'backup_id' ), true ) ) {
				throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$backups[] = [
				'backup_id' => $backup_id,
				'type'      => $type,
			];
		}

		return [
			'restore_id' => $id,
			'scope'      => (string) $scope,
			'backups'    => $backups,
		];
	}

	/**
	 * Clé X25519 neuve d'une sauvegarde, signée par la clé de signature du site. Le secret n'est gardé
	 * que chiffré ; sans chiffrement au repos disponible, rien n'est gardé et la demande est refusée.
	 *
	 * @param array{backup_id: string, type: string} $backup
	 * @return array<string, mixed>
	 * @throws RestoreRefused STORE_UNAVAILABLE.
	 * @throws FormatError Moteur indisponible.
	 */
	private function new_key( array $backup, string $signing_secret, int $now ): array {
		$secret = random_bytes( 32 );
		$public = $this->sodium->x25519_base( $secret );
		$hex    = bin2hex( $secret );
		$sealed = Settings::encrypt_token( $hex );
		$this->sodium->wipe( $hex );
		$this->sodium->wipe( $secret );
		if ( ! str_starts_with( $sealed, 'enc:' ) ) {
			throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$message = self::EPHEMERAL_DOMAIN . (string) hex2bin( $backup['backup_id'] ) . pack( 'J', $now ) . $public;

		return [
			'backup_id'    => $backup['backup_id'],
			'type'         => $backup['type'],
			'index_sha256' => null,
			'resealed'     => [],
			'ephemeral'    => [
				'public'     => bin2hex( $public ),
				'signature'  => bin2hex( $this->sodium->ed25519_sign( $message, $signing_secret ) ),
				'issued_at'  => $now,
				'secret_enc' => $sealed,
			],
		];
	}

	/**
	 * @param State $state
	 * @return array<string, mixed>
	 */
	private function started( array $state ): array {
		$ephemerals = [];
		foreach ( (array) $state['backups'] as $backup ) {
			$ephemerals[] = [
				'backup_id'  => $backup['backup_id'],
				'public_key' => $backup['ephemeral']['public'],
				'issued_at'  => $backup['ephemeral']['issued_at'],
				'signature'  => $backup['ephemeral']['signature'],
			];
		}

		return [
			'restore_id' => $state['restore_id'],
			'phase'      => $state['phase'],
			'ephemerals' => $ephemerals,
		];
	}

	/**
	 * L'action convient-elle à la phase ? `stage` seulement une fois tous les segments téléchargés.
	 *
	 * @param State $state
	 */
	private function action_fits( array $state, string $action ): bool {
		return match ( $action ) {
			'authorize' => RestoreState::KEYED === $state['phase'],
			'fetch'     => in_array( $state['phase'], [ RestoreState::AUTHORIZED, RestoreState::FETCHING ], true ),
			default     => RestoreState::FETCHING === $state['phase'] && [] === self::pending( $state ),
		};
	}

	/**
	 * Dossier de l'état = dossier recalculé des sels actuels, sans rien créer (I5).
	 *
	 * @param State $state
	 * @throws RestoreRefused SALTS_CHANGED.
	 */
	private function assert_dir( array $state ): void {
		$expected = WorkDir::private_dir() . '/restore/' . $state['restore_id'];
		if ( ( $state['dir'] ?? null ) !== $expected || ( $state['rp_dir'] ?? null ) !== $expected . '/rp' ) {
			throw new RestoreRefused( RestoreRefused::SALTS_CHANGED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Pas `authorize` : attestation et index signé de chaque sauvegarde, une clé rescellée par segment.
	 *
	 * @param State        $state
	 * @param array<mixed> $payload
	 * @return State
	 * @throws RestoreRefused
	 * @throws FormatError
	 */
	private function authorize( ?string $raw, array $state, array $payload, int $step, int $now ): array {
		$key     = SiteKeyStore::current();
		$entries = $payload['authorize'] ?? null;
		$backups = (array) $state['backups'];
		if ( null === $key ) {
			throw new RestoreRefused( RestoreRefused::ATTESTATION_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		if ( ! is_array( $entries ) || ! ArrayShape::is_list( $entries ) || count( $entries ) !== count( $backups ) ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$origin   = null;
		$segments = [];
		$written  = [];
		foreach ( $backups as $position => $backup ) {
			$entry = $entries[ $position ];
			if ( ! is_array( $entry ) || ( $entry['backup_id'] ?? null ) !== $backup['backup_id'] ) {
				throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$bytes = self::decoded( $entry['attestation'] ?? null, 1, self::MAX_ATTESTATION_BYTES );
			$index = self::decoded( $entry['index'] ?? null, 1, BackupIndex::MAX_BYTES );
			$sigs  = [ self::decoded( $entry['attestation_signature'] ?? null, self::SIGNATURE_BYTES, self::SIGNATURE_BYTES ), self::decoded( $entry['index_signature'] ?? null, self::SIGNATURE_BYTES, self::SIGNATURE_BYTES ) ];
			if ( null === $bytes || null === $index || in_array( null, $sigs, true ) ) {
				throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$checked = RestoreAttestation::verify(
				$bytes,
				(string) $sigs[0],
				$this->service_keys,
				[
					'tenant_ref'           => $key['tenant_ref'],
					'site_ref'             => $key['site_ref'],
					'backup_id'            => $backup['backup_id'],
					'ephemeral_public_key' => $backup['ephemeral']['public'],
				],
				$index,
				(string) $sigs[1],
				$this->sodium,
				$now
			);
			$fields = $checked['index'];
			$this->assert_chain( $fields, $backup, $position > 0 ? (string) $backups[ $position - 1 ]['backup_id'] : null, (string) $state['scope'] );
			Stager::assert_db_size( $fields ); // plafond de taille sur l'index signé (R2-7 bis) : refusé avant tout téléchargement.
			$resealed = self::resealed( $entry['resealed'] ?? null, count( $fields['segments'] ) );
			$site     = [
				'host'   => $checked['attestation']['read_host'],
				'port'   => $checked['attestation']['read_port'],
				'bucket' => $checked['attestation']['read_bucket'],
			];
			if ( null !== $origin && $origin !== $site ) {
				throw new RestoreRefused( RestoreRefused::ATTESTATION_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$origin                          = $site;
			$backups[ $position ]['index_sha256'] = $checked['attestation']['index_sha256'];
			$backups[ $position ]['resealed']     = $resealed;
			$segments[ $backup['backup_id'] ]     = array_fill( 0, count( $fields['segments'] ), 'pending' );
			$written[ $backup['backup_id'] ]      = [ $index, (string) $sigs[1] ];
		}
		// Rien n'est écrit tant que toutes les sauvegardes ne sont pas acceptées.
		foreach ( $written as $backup_id => [ $index_bytes, $signature ] ) {
			if ( ! WorkDir::replace_private( $state['dir'] . '/index-' . $backup_id . '.bin', $index_bytes ) || ! WorkDir::replace_private( $state['dir'] . '/index-' . $backup_id . '.sig', $signature ) ) {
				throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}
		$state['backups']          = $backups;
		$state['segments']         = $segments;
		$state['read_origin']      = $origin;
		$state['authorized_until'] = $now + RestoreState::AUTHORIZED_TTL;
		$state['phase']            = RestoreState::AUTHORIZED;
		$state['step']             = $step;

		return $this->persist( $raw, $state );
	}

	/**
	 * Ordre de la chaîne et nature de la sauvegarde, lus dans l'index signé.
	 *
	 * @param array<string, mixed> $index
	 * @param array<string, mixed> $backup
	 * @throws RestoreRefused INDEX_INVALID.
	 */
	private function assert_chain( array $index, array $backup, ?string $parent_id, string $scope ): void {
		$kinds = array_unique( array_column( $index['segments'], 'kind' ) );
		$has   = [
			'db'    => in_array( 'db', $kinds, true ),
			'files' => in_array( 'files', $kinds, true ),
		];
		$found = $has['db'] && $has['files'] ? 'both' : ( $has['db'] ? 'db' : 'files' );
		if ( $index['type'] !== $backup['type'] || ( $index['parent_backup_id'] ?? null ) !== $parent_id || $found !== $scope ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Une clé rescellée par segment de l'index, `segment_index` de 0 à n − 1 : une clé en trop ou en moins est refusée (M8).
	 *
	 * @param mixed $listed
	 * @return array<int, array{enc: string, sealed_dek: string}> En hexadécimal.
	 * @throws RestoreRefused INDEX_INVALID.
	 */
	private static function resealed( mixed $listed, int $count ): array {
		if ( ! is_array( $listed ) || ! ArrayShape::is_list( $listed ) || count( $listed ) !== $count ) {
			throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$out = [];
		foreach ( $listed as $item ) {
			$n   = is_array( $item ) ? ( $item['segment_index'] ?? null ) : null;
			$enc = is_array( $item ) ? self::hex( $item['enc'] ?? null, self::ENC_BYTES * 2 ) : null;
			$dek = is_array( $item ) ? self::hex( $item['sealed_dek'] ?? null, self::SEALED_DEK_BYTES * 2 ) : null;
			if ( ! is_int( $n ) || $n < 0 || $n >= $count || isset( $out[ $n ] ) || null === $enc || null === $dek ) {
				throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$out[ $n ] = [
				'enc'        => $enc,
				'sealed_dek' => $dek,
			];
		}
		ksort( $out );

		return $out;
	}

	/**
	 * Pas `fetch` : jusqu'à quatre adresses de lecture, téléchargées avec la taille et l'empreinte de l'index.
	 *
	 * @param State        $state
	 * @param array<mixed> $payload
	 * @return State
	 * @throws RestoreRefused
	 */
	private function fetch( ?string $raw, array $state, array $payload, int $step ): array {
		$urls = $payload['urls'] ?? null;
		if ( ! is_array( $urls ) || ! ArrayShape::is_list( $urls ) || [] === $urls || count( $urls ) > self::MAX_URLS ) {
			throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
		$indexes = $this->read_indexes( $state );
		$todo    = [];
		foreach ( $urls as $item ) {
			$backup_id = is_array( $item ) ? self::hex( $item['backup_id'] ?? null, 32 ) : null;
			$segment   = is_array( $item ) ? ( $item['segment'] ?? null ) : null;
			$url       = is_array( $item ) ? ( $item['url'] ?? null ) : null;
			if ( null === $backup_id || ! is_int( $segment ) || ! is_string( $url ) || ! isset( $state['segments'][ $backup_id ][ $segment ] ) ) {
				throw new RestoreRefused( RestoreRefused::INVALID_PAYLOAD ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			$todo[] = [ $backup_id, $segment, $url ];
		}
		if ( RestoreState::AUTHORIZED === $state['phase'] ) {
			// I1 : la place de tous les segments, mesurée avant le premier téléchargement ; une mesure absente se dit.
			$disk = new DiskBudget( (string) $state['dir'], $this->free );
			if ( ! $disk->require( self::total_bytes( $indexes ) ) ) {
				$state['warnings'] = array_values( array_unique( array_merge( (array) $state['warnings'], [ 'disk_unverified' ] ) ) );
			}
		}
		$deadline = time() + self::slice_seconds();
		$loaded   = 0;
		foreach ( $todo as [ $backup_id, $segment, $url ] ) {
			if ( 'fetched' === $state['segments'][ $backup_id ][ $segment ] ) {
				continue;
			}
			if ( $loaded > 0 && time() >= $deadline ) {
				break; // le reste de la liste reste dans `needed` : la plateforme le renverra.
			}
			$entry = self::segment_of( $indexes[ $backup_id ], $segment );
			// Origine ATTESTÉE (M2) ; taille et empreinte de l'INDEX, jamais de la charge.
			( $this->download )( $url, (array) $state['read_origin'], $state['dir'] . '/seg-' . $backup_id . '-' . $segment . '.g2bk', $entry['bytes'], $entry['sha256'], max( self::MIN_DOWNLOAD_SECONDS, $deadline - time() ) );
			$state['segments'][ $backup_id ][ $segment ] = 'fetched';
			$state['bytes_done']                          = (int) $state['bytes_done'] + $entry['bytes'];
			$state['phase']                               = RestoreState::FETCHING;
			$state['step']                                = $step;
			$raw                                          = $this->persist_raw( $raw, $state );
			$state                                        = RestoreState::decode( $raw ); // rev à jour : la prochaine écriture diffère de celle-ci.
			++$loaded;
		}
		$state['phase'] = RestoreState::FETCHING;
		$state['step']  = $step;

		return $this->persist( $raw, $state );
	}

	/**
	 * Pas `stage` : une tranche de préparation ; la phase passe à `staged` quand le Stager a fini.
	 *
	 * @param State $state
	 * @return State
	 * @throws RestoreRefused
	 */
	private function stage( ?string $raw, array $state, int $step, int $now ): array {
		$this->read_indexes( $state );
		$backups = [];
		$secret  = '';
		try {
			foreach ( (array) $state['backups'] as $backup ) {
				$resealed = [];
				foreach ( (array) $backup['resealed'] as $n => $item ) {
					$resealed[ (int) $n ] = [
						'enc'        => (string) hex2bin( $item['enc'] ),
						'sealed_dek' => (string) hex2bin( $item['sealed_dek'] ),
					];
				}
				$hex    = Settings::decrypt_token( (string) $backup['ephemeral']['secret_enc'] );
				$secret = hex2bin( $hex );
				$this->sodium->wipe( $hex );
				if ( false === $secret || 32 !== strlen( $secret ) ) {
					throw new RestoreRefused( RestoreRefused::INTERNAL_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
				}
				$backups[] = [
					'backup_id'    => $backup['backup_id'],
					'index_sha256' => $backup['index_sha256'],
					'resealed'     => $resealed,
					'secret'       => $secret,
				];
			}
			$stager = ( $this->stager )( (string) $state['dir'], $this->site, (string) $state['restore_id'] );
			$stage = $stager->advance( $backups, (array) $state['stage'], time() + self::slice_seconds() );
		} finally {
			// Secrets éphémères en clair (octets et chaîne hexadécimale) effacés dès la tranche finie, refus compris ; le try couvre aussi le déchiffrement (revues 2 et 3).
			foreach ( array_keys( $backups ) as $i ) {
				$this->sodium->wipe( $backups[ $i ]['secret'] );
			}
			if ( is_string( $secret ) ) {
				$this->sodium->wipe( $secret );
			}
		}
		$state['step'] = $step;
		if ( true !== ( $stage['done'] ?? false ) ) {
			$state['stage'] = $stage;

			return $this->persist( $raw, $state );
		}
		$report                  = (array) ( $stage['report'] ?? [] );
		$state['stage']          = [];
		$state['staged']         = $report + [ 'staged_bytes' => (int) ( $stage['staged_bytes'] ?? 0 ) ];
		$state['warnings']       = array_values( array_unique( array_merge( (array) $state['warnings'], (array) ( $report['warnings'] ?? [] ) ) ) );
		$state['staged_until']   = $now + self::STAGED_TTL;
		$state['staged_sha256']  = self::staged_hash( (string) $state['dir'] );
		$state['phase']          = RestoreState::STAGED;

		return $this->persist( $raw, $state );
	}

	/** Empreinte de la liste des fichiers préparés (B1, I3) : relue en R3 avant toute écriture dans le site. */
	private static function staged_hash( string $dir ): string {
		$hash = is_file( $dir . '/staged.jsonl' ) ? hash_file( 'sha256', $dir . '/staged.jsonl' ) : hash( 'sha256', '' );
		if ( false === $hash ) {
			throw new RestoreRefused( RestoreRefused::DIR_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return $hash;
	}

	/**
	 * Index de chaque sauvegarde, relus du disque et comparés à l'empreinte attestée (M9).
	 *
	 * @param State $state
	 * @return array<string, array<string, mixed>>
	 * @throws RestoreRefused INDEX_INVALID.
	 */
	private function read_indexes( array $state ): array {
		$out = [];
		foreach ( (array) $state['backups'] as $backup ) {
			$bytes = WorkDir::read_private( $state['dir'] . '/index-' . $backup['backup_id'] . '.bin' );
			if ( null === $bytes || ! is_string( $backup['index_sha256'] ) || ! hash_equals( $backup['index_sha256'], hash( 'sha256', $bytes ) ) ) {
				throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
			try {
				$out[ $backup['backup_id'] ] = BackupIndex::parse( $bytes );
			} catch ( FormatError ) {
				throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
			}
		}

		return $out;
	}

	/**
	 * @param array<string, array<string, mixed>> $indexes
	 */
	private static function total_bytes( array $indexes ): int {
		$total = 0;
		foreach ( $indexes as $index ) {
			$total += (int) array_sum( array_column( $index['segments'], 'bytes' ) );
		}

		return $total;
	}

	/**
	 * @param array<string, mixed> $index
	 * @return array{bytes: int, sha256: string}
	 * @throws RestoreRefused INDEX_INVALID.
	 */
	private static function segment_of( array $index, int $n ): array {
		foreach ( $index['segments'] as $segment ) {
			if ( $segment['index'] === $n ) {
				return [
					'bytes'  => $segment['bytes'],
					'sha256' => $segment['sha256'],
				];
			}
		}
		throw new RestoreRefused( RestoreRefused::INDEX_INVALID ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
	}

	/**
	 * Segments pas encore téléchargés, dans l'ordre des sauvegardes puis des numéros.
	 *
	 * @param State $state
	 * @return list<array{backup_id: string, segment: int}>
	 */
	private static function pending( array $state ): array {
		$out = [];
		foreach ( (array) $state['segments'] as $backup_id => $list ) {
			foreach ( (array) $list as $n => $status ) {
				if ( 'fetched' !== $status ) {
					$out[] = [
						'backup_id' => (string) $backup_id,
						'segment'   => (int) $n,
					];
				}
			}
		}

		return $out;
	}

	/**
	 * Rapport du contrat : des nombres et des codes, jamais d'adresse, de chemin ni de clé.
	 *
	 * @param State $state
	 * @return array<string, mixed>
	 */
	private function report( array $state, int $slice_ms ): array {
		$total   = 0;
		$done    = 0;
		foreach ( (array) ( $state['segments'] ?? [] ) as $list ) {
			foreach ( (array) $list as $status ) {
				++$total;
				$done += 'fetched' === $status ? 1 : 0;
			}
		}
		$waiting = in_array( $state['phase'], [ RestoreState::AUTHORIZED, RestoreState::FETCHING ], true );
		$staged  = null;
		if ( RestoreState::STAGED === $state['phase'] && is_array( $state['staged'] ?? null ) ) {
			$report = $state['staged'];
			$staged = [
				'files_added'        => (int) ( $report['files_added'] ?? 0 ),
				'files_changed'      => (int) ( $report['files_changed'] ?? 0 ),
				'files_deleted'      => (int) ( $report['files_deleted'] ?? 0 ),
				'tables'             => (int) ( $report['tables'] ?? 0 ),
				'staged_until'       => $state['staged_until'],
				'disk_needed_bytes'  => (int) ( $report['staged_bytes'] ?? 0 ),
				'return_point'       => true,
				'switch_estimate_ms' => (int) ( $report['switch_estimate_ms'] ?? 0 ),
			];
		}
		$counts = (array) ( $state['staged'] ?? [] );

		return [
			'restore_id' => $state['restore_id'],
			'phase'      => $state['phase'],
			'step'       => (int) ( $state['step'] ?? 0 ),
			'needed'     => $waiting ? array_slice( self::pending( $state ), 0, self::MAX_NEEDED ) : [],
			'progress'   => [
				'segments_done'  => $done,
				'segments_total' => $total,
				'bytes_done'     => (int) ( $state['bytes_done'] ?? 0 ),
				'files_staged'   => (int) ( $counts['files_staged'] ?? 0 ),
				'tables_seen'    => (int) ( $counts['tables'] ?? 0 ),
			],
			'staged'     => $staged,
			'warnings'   => array_values( (array) ( $state['warnings'] ?? [] ) ),
			'slice_ms'   => $slice_ms,
		];
	}

	/**
	 * Écrit l'état et le rend relu ; une écriture refusée (autre processus ou base) est réessayable.
	 *
	 * @param State $state
	 * @return State
	 * @throws RestoreRefused STORE_UNAVAILABLE.
	 */
	private function persist( ?string $raw, array $state ): array {
		return RestoreState::decode( $this->persist_raw( $raw, $state ) );
	}

	/**
	 * @param State $state
	 * @throws RestoreRefused STORE_UNAVAILABLE.
	 */
	private function persist_raw( ?string $raw, array $state ): string {
		$written = RestoreState::save( $raw, $state );
		if ( null === $written ) {
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return $written;
	}

	/**
	 * Clôture : dossier retiré, secrets et clés rescellées effacés, issue gardée sans secret. Appelée par
	 * l'abandon, l'échec durable et l'échéance d'office ; une écriture perdue est retentée une fois.
	 *
	 * @param State $state
	 */
	private static function close( ?string $raw, array $state, string $phase, ?string $code, int $now ): void {
		$id = is_string( $state['restore_id'] ?? null ) ? $state['restore_id'] : null;
		if ( is_string( $state['dir'] ?? null ) ) {
			RestoreDir::remove_at( $state['dir'] ); // le dossier de l'état : il survit à un changement de sels.
		}
		if ( null !== $id ) {
			RestoreDir::remove( $id );
		}
		$backups = [];
		foreach ( (array) ( $state['backups'] ?? [] ) as $backup ) {
			unset( $backup['resealed'] );
			$backup['ephemeral']['secret_enc'] = null;
			$backups[]                          = $backup;
		}
		$closed = [
			'v'          => 1,
			'rev'        => is_int( $state['rev'] ?? null ) ? $state['rev'] : 0,
			'phase'      => $phase,
			'restore_id' => $id,
			'scope'      => $state['scope'] ?? null,
			'step'       => $state['step'] ?? 0,
			'backups'    => $backups,
			'last'       => [
				'restore_id' => $id,
				'outcome'    => RestoreState::FAILED === $phase ? 'failed' : 'aborted',
				'code'       => $code,
				'at'         => $now,
			],
		];
		if ( null === RestoreState::save( $raw, $closed ) ) {
			$retry = self::load();
			if ( ( $retry['state']['restore_id'] ?? null ) === $id && RestoreState::is_active( $retry['state'] ) ) {
				RestoreState::save( $retry['raw'], $closed + [ 'rev' => $retry['state']['rev'] ?? 0 ] );
			}
		}
	}

	/**
	 * @return array{raw: string|null, state: State}
	 * @throws RestoreRefused STORE_UNAVAILABLE.
	 */
	private static function load(): array {
		try {
			return RestoreState::load();
		} catch ( \Throwable ) {
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}
	}

	/**
	 * Une sauvegarde est en cours : jamais deux grosses opérations en même temps. Un état illisible ne passe pas pour « au repos ».
	 *
	 * @throws RestoreRefused STORE_UNAVAILABLE.
	 */
	private static function backup_running(): bool {
		try {
			$backup = BackupState::load()['state'];
		} catch ( \Throwable ) {
			throw new RestoreRefused( RestoreRefused::STORE_UNAVAILABLE ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- phrase constante.
		}

		return BackupState::is_active( $backup ) && BackupState::ABORT !== $backup['phase'];
	}

	private static function slice_seconds(): int {
		$value = apply_filters( 'g2rd_connector_backup_slice_seconds', BackupJob::DEFAULT_SLICE_SECONDS );

		return is_int( $value ) && $value >= 5 && $value <= 50 ? $value : BackupJob::DEFAULT_SLICE_SECONDS;
	}

	/** Hexadécimal minuscule d'exactement $length caractères, sinon null. */
	private static function hex( mixed $value, int $length ): ?string {
		return is_string( $value ) && 1 === preg_match( '/\A[0-9a-f]{' . $length . '}\z/', $value ) ? $value : null;
	}

	/** Octets d'un hexadécimal minuscule de $min à $max octets, sinon null. */
	private static function decoded( mixed $value, int $min, int $max ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) < $min * 2 || strlen( $value ) > $max * 2 || 1 !== preg_match( '/\A(?:[0-9a-f]{2})+\z/', $value ) ) {
			return null;
		}
		$bytes = hex2bin( $value );

		return false === $bytes ? null : $bytes;
	}
}
