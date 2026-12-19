/**
 * Panneau du connecteur G2RD : connexion au manager, échanges avec le manager,
 * sécurité des commandes, diagnostic.
 *
 * Monté comme onglet « Manager G2RD » de la console d'options du thème G2RD
 * (index.tsx). Deux dessins, choisis au montage (ui.ts) : natif dans la console
 * (classes du contrat du thème, à partir de la 1.41) ou autonome (classes
 * « g2rd-connector-… » de style.css, consoles plus anciennes). Mêmes éléments et
 * même structure dans les deux cas.
 *
 * Les actions save / enroll / unenroll appellent les endpoints REST d'admin
 * locale (namespace g2rd/v1/admin), gardés par capability + nonce. La réponse
 * de chaque endpoint est le payload boot frais : on rafraîchit l'état local
 * sans recharger la page.
 */

import { useEffect, useRef, useState } from '@wordpress/element';
import { Button, FormToggle } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import type { ConnectorBootData } from './index';
import {
	ENROLL_FAILURES,
	SILENCE_ACTIONS,
	SILENCE_CAUSES,
	connectionStatus,
	elapsed,
	enrollFailureKind,
} from './connection';
import { Icon } from './icons';
import type { IconName } from './icons';
import { classesFor, detectUiMode } from './ui';

interface Props {
	data: ConnectorBootData;
	/**
	 * Reçoit les données fraîches renvoyées par le serveur après chaque action
	 * réussie (enregistrement, enrôlement, déconnexion), et après un enrôlement
	 * échoué dont le serveur a déjà enregistré l'adresse et les interrupteurs,
	 * même si le panneau a été démonté entre-temps : l'onglet de la console du
	 * thème les garde pour son prochain montage (cf. index.tsx).
	 */
	onDataChange?: ( fresh: ConnectorBootData ) => void;
}

type Cx = ReturnType< typeof classesFor >;
type Busy = null | 'save' | 'enroll' | 'unenroll' | 'test';
/**
 * Zone où s'affiche le résultat d'une action : « haut », sous les boutons de
 * « Connexion au manager » ; « bas », sous le rappel des modifications non
 * enregistrées (fin de « Sécurité des commandes »), quand l'enregistrement a été
 * lancé de là : le résultat reste à côté du bouton utilisé.
 */
type Place = 'haut' | 'bas';
type ActionNotice = {
	status: 'success' | 'error';
	message: string;
	place: Place;
} | null;

/**
 * Les boutons restent focalisables pendant une action (aria-disabled au lieu de
 * l'attribut disabled natif) : sans cela, le focus clavier retombe sur la page
 * après chaque « Enregistrer » ou « Tester la connexion ».
 *
 * Prop « __experimentalIsFocusable » et non « accessibleWhenDisabled » : celle-ci
 * n'existe qu'à partir de `@wordpress/components` 28.3.0, donc de WordPress 6.7
 * (WordPress 6.6, minimum du panneau, livre la 28.0.3, qui l'aurait passée telle
 * quelle au DOM). Les versions suivantes traduisent toujours l'ancienne prop en
 * accessibleWhenDisabled, sans avertissement.
 */
const FOCUSABLE_WHEN_DISABLED = { __experimentalIsFocusable: true } as const;

/**
 * Réglages envoyés au serveur à l'enregistrement et à l'enrôlement.
 *
 * @param d État du panneau.
 */
function settingsPayload( d: ConnectorBootData ) {
	return {
		manager_url: d.managerUrl,
		heartbeat_enabled: d.heartbeatEnabled,
		events_enabled: d.eventsEnabled,
		remote_commands_enabled: d.remoteCommandsEnabled,
		force_ipv4_to_manager: d.forceIpv4ToManager,
		allow_direct_login: d.allowDirectLogin,
		backup_enabled: d.backupEnabled,
		force_ipv4_to_storage: d.forceIpv4ToStorage,
		install_from_url_enabled: d.installFromUrlEnabled,
		php_errors_enabled: d.phpErrorsEnabled,
		signature_required: d.signatureRequired,
	};
}

/**
 * Phrase d'aide de la case « IPv4 vers le stockage des sauvegardes », même règle que la page de
 * secours : ce que fait le réglage, puis comment l'arrêter ; verrou du réseau (interrupteur grisé),
 * la phrase du verrou à la place de la manière de l'arrêter, impossible alors.
 *
 * @param d État du panneau.
 */
function ipv4StorageDescription( d: ConnectorBootData ): string {
	const base =
		'À activer si l’hébergeur bloque l’IPv6 sortante du serveur : l’envoi des sauvegardes vers le stockage passe alors par l’IPv4. Ne concerne que cet envoi.';
	if ( d.backup.lock !== null ) {
		return d.backup.lockMessage
			? `${ base } ${ d.backup.lockMessage }`
			: base;
	}
	return `${ base } Pour l’arrêter, coupez l’interrupteur puis enregistrez.`;
}

/**
 * Phrase d'aide de la case « Sauvegardes chiffrées », une seule à la fois, même règle que la
 * page de secours : constante d'arrêt (case grisée et décochée, même phrase), verrou du
 * réseau, case cochée (avec l'empreinte à comparer au service de clés et la manière de les
 * arrêter), case décochée.
 *
 * @param d État du panneau.
 */
function backupDescription( d: ConnectorBootData ): string {
	if ( d.backup.disabledByConstant ) {
		return 'Aucune sauvegarde ne part de ce site ; réglage bloqué. Cause probable : la constante G2RD_CONNECTOR_DISABLE_BACKUP, posée par la personne qui gère l’hébergement. Action : la retirer de wp-config.php ; les sauvegardes reprendront si elles étaient activées.';
	}
	if ( d.backup.lockMessage ) {
		return d.backup.lockMessage;
	}
	if ( d.backupEnabled ) {
		return `G2RD WP Manager peut sauvegarder ce site : base et fichiers sont chiffrés avant de quitter le serveur. Empreinte de la clé de signature du site, à comparer à celle de la page d’approbation du service de clés G2RD : ${ d.backup.fingerprint ?? 'créée à l’enregistrement' }. Pour les arrêter, coupez l’interrupteur puis enregistrez.`;
	}
	return 'Désactivées : aucune sauvegarde ne part de ce site, et les mises à jour se déroulent exactement comme avant.';
}

/**
 * Phrase d'aide de la case « Installation par adresse », même règle que la page de secours :
 * verrou (constante d'arrêt, site secondaire d'un réseau ; phrase du serveur), sinon ce que fait
 * le réglage et comment l'arrêter, ou son état éteint.
 *
 * @param d État du panneau.
 */
function installFromUrlDescription( d: ConnectorBootData ): string {
	if ( d.installFromUrlLock !== null ) {
		return d.installFromUrlLock;
	}
	if ( d.installFromUrlEnabled ) {
		return 'G2RD WP Manager peut installer sur ce site une extension ou un thème absent de wordpress.org, depuis l’adresse d’une archive ZIP (GitHub par défaut) et son empreinte SHA-256, par une commande signée. Sur un réseau multisite, seul le super-administrateur du réseau devrait l’activer : une extension installée sert à tout le réseau. Pour l’arrêter, coupez l’interrupteur puis enregistrez.';
	}
	return 'Désactivée : aucune extension ni aucun thème ne peut être installé sur ce site depuis une adresse. Sur un réseau multisite, seul le super-administrateur du réseau devrait l’activer.';
}

/**
 * Un réglage du panneau diffère-t-il de sa valeur enregistrée sur le serveur ?
 * Mêmes onze réglages que ceux qu'envoie « Enregistrer » (settingsPayload).
 *
 * @param current État du panneau.
 * @param stored  Derniers réglages connus du serveur.
 */
function hasPendingChanges(
	current: ConnectorBootData,
	stored: ConnectorBootData
): boolean {
	const now = settingsPayload( current );
	const before = settingsPayload( stored );
	return ( Object.keys( now ) as Array< keyof typeof now > ).some(
		( key ) => now[ key ] !== before[ key ]
	);
}

/**
 * Jeton stocké mais inutilisable (BootData::tokenState) : le site reste
 * « enrôlé », mais ne parle plus au manager. Texte identique à celui de l'avis
 * PHP (Page::token_problem : quoi, cause probable, action), apostrophes
 * typographiques mises à part ; tests/Admin/ConnectorPanelTest.php compare les
 * deux.
 */
const TOKEN_PROBLEMS: Record< string, string > = {
	unreadable:
		'Le jeton de connexion au manager G2RD ne peut pas être lu : il a été modifié dans la base de données, ou les clés de sécurité de wp-config.php (AUTH_KEY, SECURE_AUTH_KEY, LOGGED_IN_KEY, NONCE_KEY) ont changé. Le site ne communique plus avec le manager. Si les clés ont changé, restaurez celles d’origine. Sinon : Sur la page du connecteur G2RD, cliquez sur « Déconnecter du manager », puis enrôlez le site avec une nouvelle invitation générée depuis sa fiche dans le manager.',
	refused:
		'Le jeton de connexion au manager G2RD est stocké dans un ancien format non protégé contre la modification (ou en clair), que ce site refuse : la constante G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN est activée dans wp-config.php. Cause probable : la valeur a été remplacée dans la base de données, ou le jeton n’avait pas encore été converti au nouveau format. Le site ne communique plus avec le manager. Sur la page du connecteur G2RD, cliquez sur « Déconnecter du manager », puis enrôlez le site avec une nouvelle invitation générée depuis sa fiche dans le manager.',
};

/**
 * Dernier échec de vérification de signature (SignatureState::stats), en phrase
 * claire. Une clé par code de RequestSignature et QueueSignature :
 * tests/Admin/ConnectorPanelTest.php vérifie qu'aucun ne manque.
 */
const SIGNATURE_FAILURES: Record< string, string > = {
	signature_invalid:
		'Signature invalide : la requête n’a pas été signée avec le jeton de ce site, ou elle a été modifiée en chemin. Si cela se répète, déconnectez puis réenrôlez le site avec une nouvelle invitation, ou contactez le support G2RD.',
	signature_replayed:
		'Requête signée reçue une seconde fois (rejeu). Cause fréquente : un CDN qui renvoie une requête restée longtemps sans réponse. Le double a été refusé si « Exiger des commandes signées » était activé (ou s’il s’agissait d’une restauration) ; sinon il a pu être exécuté une seconde fois. Un cas isolé ne demande rien ; si cela se répète, contactez le support G2RD.',
	clock_skew:
		'Horloge décalée : la requête était datée de plus de 5 minutes d’écart avec l’heure du site. Faites vérifier l’heure du serveur par l’hébergeur.',
	nonce_store_full:
		'Trop de requêtes signées en quelques minutes : le registre anti-rejeu du site était plein. Si cela se répète, contactez le support G2RD.',
	token_unavailable:
		'Jeton de connexion illisible ou refusé sur ce site : la signature ne pouvait pas être vérifiée. Déconnectez le site du manager, puis enrôlez-le avec une nouvelle invitation.',
	signature_missing:
		'Commande reçue sans signature alors qu’elle en exige une. Cause probable : manager antérieur aux commandes signées, ou réponse altérée en chemin. Si vous hébergez vous-même le manager, mettez-le à jour ; sinon, contactez le support G2RD.',
	signature_error:
		'Erreur inattendue pendant la vérification de la signature. Si cela se répète, contactez le support G2RD.',
};

const DATE_FORMAT = new Intl.DateTimeFormat( 'fr-FR', {
	dateStyle: 'medium',
	timeStyle: 'short',
} );

/**
 * Date lisible : chaîne ISO 8601, ou nombre de secondes Unix. null si absente ;
 * la valeur brute si elle est illisible (plutôt qu'une date fausse).
 *
 * @param value Date à afficher.
 */
function formatDate( value: string | number | null ): string | null {
	if ( null === value || '' === value ) {
		return null;
	}
	const date = new Date( 'number' === typeof value ? value * 1000 : value );
	return Number.isNaN( date.getTime() )
		? String( value )
		: DATE_FORMAT.format( date );
}

/**
 * « 1 thème », « 3 thèmes », « 0 thème » (singulier jusqu'à 1, en français).
 *
 * @param count Nombre.
 * @param one   Mot au singulier.
 * @param many  Mot au pluriel.
 */
function plural( count: number, one: string, many: string ): string {
	return `${ count.toLocaleString( 'fr-FR' ) } ${ count > 1 ? many : one }`;
}

/**
 * Message d'une erreur d'apiFetch (objet { code, message } du serveur, ou
 * erreur réseau), sans jamais rendre de texte vide.
 *
 * @param error Valeur rejetée.
 */
function errorDetail( error: unknown ): string {
	const message = ( error as { message?: unknown } | null )?.message;
	return 'string' === typeof message && '' !== message.trim()
		? message.trim()
		: 'aucune réponse exploitable du serveur';
}

/**
 * Réglages tels qu'enregistrés, joints par le serveur à un échec (enrôlement
 * refusé après l'enregistrement de l'adresse et des interrupteurs, cf.
 * Rest\AdminController::handle_enroll) ; null si l'erreur n'en porte pas,
 * notamment quand WordPress a refusé la demande avant tout enregistrement.
 *
 * @param error Valeur rejetée.
 */
function savedDataOf( error: unknown ): ConnectorBootData | null {
	const boot = ( error as { data?: { boot?: unknown } | null } | null )?.data
		?.boot;
	return boot && 'object' === typeof boot
		? ( boot as ConnectorBootData )
		: null;
}

export function ConnectorPanel( { data, onDataChange }: Props ): JSX.Element {
	const [ mode ] = useState( detectUiMode );
	const cx = classesFor( mode );
	const [ state, setState ] = useState( data );
	// Derniers réglages connus du serveur (chargement, puis chaque réponse) : la
	// pastille d'état en dépend, pas d'un interrupteur modifié mais pas encore
	// enregistré.
	const [ saved, setSaved ] = useState( data );
	const [ token, setToken ] = useState( '' );
	const [ busy, setBusy ] = useState< Busy >( null );
	const [ notice, setNotice ] = useState< ActionNotice >( null );
	// Heure de comparaison de la pastille d'état, recalculée toutes les minutes
	// sans requête réseau : un écran resté ouvert des heures passe de
	// « Connecté » à « Pas de signe de vie depuis … » dès que le silence dépasse
	// SILENCE_MS, sans attendre un rechargement.
	const [ now, setNow ] = useState( Date.now );
	useEffect( () => {
		const timer = window.setInterval( () => setNow( Date.now() ), 60000 );
		return () => window.clearInterval( timer );
	}, [] );

	// Bouton qui a lancé la dernière action, et zone de son résultat : le focus
	// clavier y revient quand le bouton « Masquer le message » disparaît, ou
	// passe au titre de la section si le bouton lui-même a disparu.
	const trigger = useRef< HTMLElement | null >( null );
	const triggerPlace = useRef< Place >( 'haut' );
	const connectionTitle = useRef< HTMLHeadingElement >( null );
	const securityTitle = useRef< HTMLHeadingElement >( null );
	const titleOf = ( place: Place ): HTMLHeadingElement | null =>
		( 'bas' === place ? securityTitle : connectionTitle ).current;
	// Document du panneau (lu par une référence, pas par la variable globale).
	const ownerDocument = (): Document | null =>
		connectionTitle.current?.ownerDocument ?? null;

	/**
	 * Retient le bouton qui lance une action, et la zone de son résultat.
	 *
	 * @param place Zone du résultat.
	 */
	const rememberTrigger = ( place: Place ): void => {
		const active = ownerDocument()?.activeElement;
		trigger.current = active instanceof HTMLElement ? active : null;
		triggerPlace.current = place;
	};

	// Fin d'une action : si le bouton qui l'a lancée a disparu (« Enrôler le
	// site » après l'enrôlement, second « Enregistrer » une fois tout enregistré)
	// et que le focus est retombé sur la page, il passe au titre de la section du
	// résultat, que la zone annoncée (aria-live) lit ensuite.
	useEffect( () => {
		const launcher = trigger.current;
		const doc = ownerDocument();
		const active = doc?.activeElement ?? null;
		if (
			null === busy &&
			null !== launcher &&
			! launcher.isConnected &&
			( null === active || doc?.body === active )
		) {
			titleOf( triggerPlace.current )?.focus();
		}
	}, [ busy ] );

	/**
	 * Masque le message : le focus revient au bouton qui avait lancé l'action
	 * s'il est toujours là, sinon au titre de la section du message, au lieu de
	 * retomber sur la page avec le bouton « Masquer le message ».
	 */
	const hideNotice = (): void => {
		const launcher = trigger.current;
		const place = notice?.place ?? 'haut';
		setNotice( null );
		( null !== launcher && launcher.isConnected
			? launcher
			: titleOf( place )
		)?.focus();
	};

	const update = ( patch: Partial< ConnectorBootData > ): void =>
		setState( ( current ) => ( { ...current, ...patch } ) );

	/**
	 * Données fraîches du serveur : état du panneau, réglages enregistrés et
	 * copie de l'onglet sont mis à jour ensemble.
	 *
	 * @param fresh Données renvoyées par le serveur.
	 */
	const accept = ( fresh: ConnectorBootData ): void => {
		setState( fresh );
		setSaved( fresh );
		onDataChange?.( fresh );
	};

	/**
	 * Action qui renvoie les données fraîches du serveur. En cas d'échec, les
	 * réglages que le serveur a malgré tout enregistrés (joints à l'erreur) sont
	 * repris de la même façon.
	 *
	 * @param kind    Action en cours (boutons désactivés pendant ce temps).
	 * @param place   Zone du résultat.
	 * @param request Appel REST.
	 * @param success Message de réussite, d'après les données fraîches.
	 * @param failure Message d'échec, d'après le détail et l'erreur rejetée.
	 */
	const run = async (
		kind: Exclude< Busy, null >,
		place: Place,
		request: () => Promise< ConnectorBootData >,
		success: ( fresh: ConnectorBootData ) => string,
		failure: ( detail: string, error: unknown ) => string
	): Promise< void > => {
		rememberTrigger( place );
		setBusy( kind );
		setNotice( null );
		try {
			const fresh = await request();
			accept( fresh );
			setNotice( {
				status: 'success',
				message: success( fresh ),
				place,
			} );
		} catch ( e ) {
			const kept = savedDataOf( e );
			if ( null !== kept ) {
				accept( kept );
			}
			setNotice( {
				status: 'error',
				message: failure( errorDetail( e ), e ),
				place,
			} );
		} finally {
			setBusy( null );
		}
	};

	/**
	 * Enregistre les réglages.
	 *
	 * @param place Zone du résultat : celle du bouton utilisé.
	 */
	const save = ( place: Place ): Promise< void > =>
		run(
			'save',
			place,
			() =>
				apiFetch< ConnectorBootData >( {
					path: 'g2rd/v1/admin/save',
					method: 'POST',
					data: settingsPayload( state ),
				} ),
			() => 'Réglages enregistrés.',
			( detail ) =>
				`Les réglages n’ont pas été enregistrés (${ detail }). Vérifiez l’adresse du manager (adresse complète, avec https://) ; si votre session WordPress a expiré, rechargez la page, puis réessayez.`
		);

	const enroll = (): Promise< void > =>
		run(
			'enroll',
			'haut',
			async () => {
				const fresh = await apiFetch< ConnectorBootData >( {
					path: 'g2rd/v1/admin/enroll',
					method: 'POST',
					data: {
						...settingsPayload( state ),
						invitation_token: token.trim(),
					},
				} );
				setToken( '' );
				return fresh;
			},
			( fresh ) =>
				`Site enrôlé : il est le site n° ${ fresh.siteId } du manager.`,
			( detail, error ) =>
				`Le site n’a pas été enrôlé (${ detail }). ${
					ENROLL_FAILURES[ enrollFailureKind( error ) ]
				}`
		);

	const unenroll = async (): Promise< void > => {
		// eslint-disable-next-line no-alert
		const confirmed = window.confirm(
			'Déconnecter ce site du manager ? Le manager ne pourra plus le suivre ni lui envoyer de commandes, jusqu’à un nouvel enrôlement avec une nouvelle invitation.'
		);
		if ( ! confirmed ) {
			return;
		}
		await run(
			'unenroll',
			'haut',
			() =>
				apiFetch< ConnectorBootData >( {
					path: 'g2rd/v1/admin/unenroll',
					method: 'POST',
				} ),
			() => 'Site déconnecté du manager.',
			( detail ) =>
				`Le site n’a pas été déconnecté (${ detail }). Si votre session WordPress a expiré, rechargez la page, puis réessayez.`
		);
	};

	// Sonde le point de contrôle public du connecteur sur ce site, celui
	// qu'interroge le manager. Ne touche à aucun réglage.
	const testHealth = async (): Promise< void > => {
		rememberTrigger( 'haut' );
		setBusy( 'test' );
		setNotice( null );
		try {
			const resp = await apiFetch< { connector_version: string } >( {
				path: 'g2rd/v1/health',
			} );
			setNotice( {
				status: 'success',
				message: `Le connecteur répond sur ce site (version ${ resp.connector_version }). Ce test part de votre navigateur : il ne vérifie pas que le manager, lui, joint le site.`,
				place: 'haut',
			} );
		} catch ( e ) {
			setNotice( {
				status: 'error',
				message: `Le connecteur ne répond pas sur ce site (${ errorDetail(
					e
				) }). Cause probable : API REST de WordPress désactivée ou bloquée par une extension de sécurité ou le pare-feu de l’hébergeur. Vérifiez que l’adresse ${
					state.restUrl
				}health s’ouvre dans votre navigateur.`,
				place: 'haut',
			} );
		} finally {
			setBusy( null );
		}
	};

	const anyBusy = busy !== null;
	// Interrupteur ou adresse modifiés mais pas encore enregistrés : la ligne
	// passe tout de suite en « is-on », comme un réglage actif ; le rappel en fin
	// de réglages le signale, avec un second bouton « Enregistrer ».
	const pending = hasPendingChanges( state, saved );
	const tokenProblem = state.enrolled
		? ( TOKEN_PROBLEMS[ state.tokenState ] ?? null )
		: null;
	const lastHeartbeat = formatDate( state.lastHeartbeatAt );
	const status = connectionStatus(
		{
			enrolled: saved.enrolled,
			tokenBroken: null !== tokenProblem,
			heartbeatEnabled: saved.heartbeatEnabled,
			lastHeartbeatAt: saved.lastHeartbeatAt,
			enrolledAt: saved.enrolledAt,
		},
		now
	);
	// Signe de vie actif mais aucun échange réussi depuis plus de deux heures :
	// pastille et explication (constat, puis causes probables et actions, chacune
	// dans son paragraphe).
	let silence: { label: string; text: string } | null = null;
	if ( 'silent' === status.kind ) {
		silence =
			null === status.since
				? {
						label: 'Aucun signe de vie enregistré',
						text: 'Aucun échange réussi avec le manager n’est enregistré sur ce site, alors que le signe de vie part toutes les heures.',
					}
				: {
						label: `Pas de signe de vie depuis ${ elapsed(
							status.since,
							now
						) }`,
						text: `Aucun échange réussi avec le manager depuis le ${ DATE_FORMAT.format(
							status.since
						) }, alors que le signe de vie part toutes les heures.`,
					};
	}
	const failures = state.signatureFailures;
	const lastFailure = formatDate( failures.last_failed_at );
	const capture = state.lastUpdatesCapture;
	const points = state.restorePoints;
	const pointsSummary =
		( points.count > 0
			? `${ plural( points.count, 'point', 'points' ) } (${ (
					points.total_bytes / 1048576
				).toLocaleString( 'fr-FR', { maximumFractionDigits: 1 } ) } Mo)`
			: 'aucun' ) +
		( points.dir_writable
			? ' — dossier inscriptible.'
			: ' — dossier non inscriptible : la restauration des extensions est indisponible sur ce site.' );

	return (
		<div
			className={ `g2rd-connector-panel g2rd-connector-panel--${ mode }` }
		>
			<section
				className={ cx( 'section' ) }
				aria-labelledby="g2rd-connector-titre-connexion"
			>
				<div className={ cx( 'section__head' ) }>
					<div>
						<h3
							className={ cx( 'section__title' ) }
							id="g2rd-connector-titre-connexion"
							ref={ connectionTitle }
							tabIndex={ -1 }
						>
							Connexion au manager
						</h3>
						<p className={ cx( 'section__desc' ) }>
							Lie ce site WordPress au tableau de bord centralisé
							G2RD WP Manager.
						</p>
					</div>
					{ /* État prouvé par le dernier échange réussi (connection.ts),
					     jamais par la seule présence du jeton. */ }
					{ 'not-enrolled' === status.kind && (
						<Status cx={ cx } tone="neutral">
							Pas encore enrôlé
						</Status>
					) }
					{ 'interrupted' === status.kind && (
						<Status cx={ cx } tone="warn">
							Connexion interrompue
						</Status>
					) }
					{ 'connected' === status.kind && (
						<Status cx={ cx } tone="ok">
							Connecté
						</Status>
					) }
					{ 'heartbeat-off' === status.kind && (
						<Status cx={ cx } tone="neutral">
							Enrôlé
						</Status>
					) }
					{ null !== silence && (
						<Status cx={ cx } tone="warn">
							{ silence.label }
						</Status>
					) }
				</div>

				<div className="g2rd-connector-stack">
					{ null !== tokenProblem && (
						<div
							className={ `notice notice-warning inline ${ cx(
								'notice-inline'
							) }` }
						>
							<p>
								<strong>Connexion interrompue.</strong>{ ' ' }
								{ tokenProblem }
							</p>
						</div>
					) }

					{ null !== silence && (
						<div
							className={ `notice notice-warning inline ${ cx(
								'notice-inline'
							) }` }
						>
							<p>
								<strong>Pas de signe de vie.</strong>{ ' ' }
								{ silence.text }
							</p>
							<p>{ SILENCE_CAUSES }</p>
							<p>{ SILENCE_ACTIONS }</p>
						</div>
					) }

					{ state.enrolled && (
						<dl className="g2rd-connector-facts">
							<Fact cx={ cx } label="Site">
								<span className={ cx( 'chip', 'chip--muted' ) }>
									n° { state.siteId }
								</span>
							</Fact>
							<Fact cx={ cx } label="Dernier signe de vie">
								{ `${ lastHeartbeat ?? 'aucun pour l’instant' }${
									saved.heartbeatEnabled
										? ''
										: ' — signe de vie horaire désactivé'
								}` }
							</Fact>
						</dl>
					) }

					<div className="g2rd-connector-fields">
						<TextField
							cx={ cx }
							id="g2rd-connector-manager-url"
							type="url"
							label="Adresse du manager"
							hint="Adresse de votre tableau de bord G2RD WP Manager, par exemple https://wp-manager.g2rd.fr."
							value={ state.managerUrl }
							onChange={ ( managerUrl ) =>
								update( { managerUrl } )
							}
							disabled={ anyBusy }
						/>
						{ ! state.enrolled && (
							<TextField
								cx={ cx }
								id="g2rd-connector-invitation"
								type="text"
								label="Jeton d’invitation"
								hint="Généré dans le manager : fiche du site, « Inviter ce site à se connecter ». Valable 15 minutes."
								value={ token }
								onChange={ setToken }
								disabled={ anyBusy }
							/>
						) }
					</div>

					<div className="g2rd-connector-actions">
						<Button
							variant="secondary"
							onClick={ testHealth }
							isBusy={ busy === 'test' }
							disabled={ anyBusy }
							{ ...FOCUSABLE_WHEN_DISABLED }
						>
							Tester la connexion
						</Button>
						{ ! state.enrolled && (
							<Button
								variant="primary"
								onClick={ enroll }
								isBusy={ busy === 'enroll' }
								disabled={ anyBusy || '' === token.trim() }
								{ ...FOCUSABLE_WHEN_DISABLED }
							>
								Enrôler le site
							</Button>
						) }
						{ state.enrolled && (
							<Button
								variant="tertiary"
								isDestructive
								onClick={ unenroll }
								isBusy={ busy === 'unenroll' }
								disabled={ anyBusy }
								{ ...FOCUSABLE_WHEN_DISABLED }
							>
								Déconnecter du manager
							</Button>
						) }
						<Button
							variant={ state.enrolled ? 'primary' : 'secondary' }
							onClick={ () => save( 'haut' ) }
							isBusy={ busy === 'save' }
							disabled={ anyBusy }
							{ ...FOCUSABLE_WHEN_DISABLED }
						>
							Enregistrer
						</Button>
					</div>

					{ /* Résultat de la dernière action (enregistrement, enrôlement,
					     déconnexion, test), sous les boutons qui la lancent. */ }
					<MessageZone
						cx={ cx }
						notice={ notice }
						place="haut"
						onHide={ hideNotice }
					/>
				</div>
			</section>

			<section
				className={ cx( 'section' ) }
				aria-labelledby="g2rd-connector-titre-echanges"
			>
				<div className={ cx( 'section__head' ) }>
					<div>
						<h3
							className={ cx( 'section__title' ) }
							id="g2rd-connector-titre-echanges"
						>
							Échanges avec le manager
						</h3>
						<p className={ cx( 'section__desc' ) }>
							Ce que ce site envoie au manager, et ce qu’il
							l’autorise à faire.
						</p>
					</div>
				</div>
				<div className={ cx( 'setting-list' ) }>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-heartbeat"
						icon="pulse"
						title="Signe de vie horaire"
						description="Toutes les heures, le site envoie au manager ses versions (WordPress, PHP, connecteur), l’espace disque libre, le nombre d’extensions actives et d’utilisateurs, et relève les commandes en attente si les commandes à distance sont autorisées."
						checked={ state.heartbeatEnabled }
						onChange={ ( heartbeatEnabled ) =>
							update( { heartbeatEnabled } )
						}
						disabled={ anyBusy }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-events"
						icon="bolt"
						title="Événements en temps réel"
						description="Prévient le manager dès qu’ils se produisent : connexions réussies ou échouées, extensions activées ou désactivées, mises à jour installées."
						checked={ state.eventsEnabled }
						onChange={ ( eventsEnabled ) =>
							update( { eventsEnabled } )
						}
						disabled={ anyBusy }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-commands"
						icon="terminal"
						title="Commandes à distance"
						description="Autorise le manager à lancer des opérations sur ce site : mises à jour, restaurations d’extensions, vidage du cache, nettoyage de la base de données, lecture des notes de version d’une mise à jour (le site interroge alors le serveur de l’éditeur ou wordpress.org). Celles qu’il met en file sont relevées avec le signe de vie horaire."
						checked={ state.remoteCommandsEnabled }
						onChange={ ( remoteCommandsEnabled ) =>
							update( { remoteCommandsEnabled } )
						}
						disabled={ anyBusy }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-ipv4"
						icon="globe"
						title="IPv4 vers le manager"
						description="À activer si l’hébergeur bloque l’IPv6 sortante du serveur : signes de vie, événements et enrôlement passent alors par l’IPv4. Ne concerne que les appels vers le manager."
						checked={ state.forceIpv4ToManager }
						onChange={ ( forceIpv4ToManager ) =>
							update( { forceIpv4ToManager } )
						}
						disabled={ anyBusy }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-direct-login"
						icon="login"
						title="Connexion directe depuis G2RD"
						description={
							state.allowDirectLogin
								? 'G2RD WP Manager peut ouvrir l’administration de ce site sans mot de passe, avec le compte administrateur choisi dans la fiche du site (lien à usage unique valable une minute, réservé aux comptes protégés par double authentification).'
								: 'Désactivée : le bouton du manager ouvre la page de connexion habituelle du site.'
						}
						checked={ state.allowDirectLogin }
						onChange={ ( allowDirectLogin ) =>
							update( { allowDirectLogin } )
						}
						disabled={ anyBusy }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-backup"
						icon="shield"
						title="Sauvegardes chiffrées"
						description={ backupDescription( state ) }
						checked={
							state.backupEnabled &&
							! state.backup.disabledByConstant
						}
						onChange={ ( backupEnabled ) =>
							update( { backupEnabled } )
						}
						disabled={
							anyBusy ||
							state.backup.disabledByConstant ||
							state.backup.lock !== null
						}
						lockedNote={
							state.backup.disabledByConstant
								? 'Bloqué par wp-config.php'
								: undefined
						}
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-ipv4-storage"
						icon="globe"
						title="IPv4 vers le stockage des sauvegardes"
						description={ ipv4StorageDescription( state ) }
						checked={ state.forceIpv4ToStorage }
						onChange={ ( forceIpv4ToStorage ) =>
							update( { forceIpv4ToStorage } )
						}
						disabled={ anyBusy || state.backup.lock !== null }
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-install-from-url"
						icon="shield"
						title="Installation par adresse"
						description={ installFromUrlDescription( state ) }
						checked={
							state.installFromUrlEnabled &&
							state.installFromUrlLock === null
						}
						onChange={ ( installFromUrlEnabled ) =>
							update( { installFromUrlEnabled } )
						}
						disabled={
							anyBusy || state.installFromUrlLock !== null
						}
					/>
					<SettingRow
						cx={ cx }
						id="g2rd-connector-php-errors"
						icon="alert"
						title="Relevé des erreurs PHP"
						description={
							state.phpErrorsEnabled
								? 'Les erreurs fatales de PHP de ce site sont gardées 7 jours au plus et transmises au manager avec l’inventaire. Le message est filtré sur le site avant tout envoi : chemins du serveur, adresses e-mail, adresses IP, mots de passe et jetons sont retirés. Pour l’arrêter, coupez l’interrupteur puis enregistrez ; le manager peut aussi l’activer ou la couper.'
								: 'Désactivé : aucune erreur PHP n’est relevée ni transmise. Le manager peut aussi l’activer ou le couper.'
						}
						checked={ state.phpErrorsEnabled }
						onChange={ ( phpErrorsEnabled ) =>
							update( { phpErrorsEnabled } )
						}
						disabled={ anyBusy }
					/>
				</div>
			</section>

			<section
				className={ cx( 'section' ) }
				aria-labelledby="g2rd-connector-titre-securite"
			>
				<div className={ cx( 'section__head' ) }>
					<div>
						<h3
							className={ cx( 'section__title' ) }
							id="g2rd-connector-titre-securite"
							ref={ securityTitle }
							tabIndex={ -1 }
						>
							Sécurité des commandes
						</h3>
						<p className={ cx( 'section__desc' ) }>
							Vérification de la signature des requêtes envoyées
							par le manager.
						</p>
					</div>
				</div>
				<div className="g2rd-connector-stack">
					<div className={ cx( 'setting-list' ) }>
						<SettingRow
							cx={ cx }
							id="g2rd-connector-signature"
							icon="shield"
							title="Exiger des commandes signées"
							description={
								state.signatureRequired
									? 'Toute requête du manager non signée ou mal signée est refusée. À désactiver si le manager cesse de signer et que le site devient injoignable.'
									: `La signature est vérifiée et signalée au manager, mais une requête non signée reste acceptée.${
											failures.failed_count > 0
												? ' Des échecs de vérification ont été constatés : n’activez pas avant d’en avoir trouvé la cause.'
												: ''
										}`
							}
							checked={ state.signatureRequired }
							onChange={ ( signatureRequired ) =>
								update( { signatureRequired } )
							}
							disabled={ anyBusy }
						/>
					</div>
					<dl className="g2rd-connector-facts">
						<Fact cx={ cx } label="Échecs de vérification">
							{ failures.failed_count > 0
								? plural(
										failures.failed_count,
										'échec',
										'échecs'
									)
								: 'aucun' }
						</Fact>
						{ failures.failed_count > 0 && (
							<Fact cx={ cx } label="Dernier échec">
								{ lastFailure ?? 'date inconnue' }
							</Fact>
						) }
					</dl>
					{ failures.failed_count > 0 &&
						null !== failures.last_code && (
							<p className={ cx( 'section__footnote' ) }>
								{ SIGNATURE_FAILURES[ failures.last_code ] ??
									`Code technique du dernier échec : ${ failures.last_code }.` }
							</p>
						) }

					{ /* Rappel, sous le dernier réglage, des modifications pas encore
					     enregistrées (le bouton « Enregistrer » de « Connexion au
					     manager » est loin au-dessus, et quitter l'onglet les perd),
					     avec un second bouton « Enregistrer ». La zone reste dans la
					     page même vide : les lecteurs d'écran annoncent le rappel. */ }
					<div className="g2rd-connector-message">
						<div
							className="g2rd-connector-message__text"
							aria-live="polite"
						>
							{ pending && (
								<Status cx={ cx } tone="warn">
									Modifications non enregistrées
								</Status>
							) }
						</div>
						{ pending && (
							<Button
								variant="primary"
								onClick={ () => save( 'bas' ) }
								isBusy={ busy === 'save' }
								disabled={ anyBusy }
								{ ...FOCUSABLE_WHEN_DISABLED }
							>
								Enregistrer
							</Button>
						) }
					</div>
					<MessageZone
						cx={ cx }
						notice={ notice }
						place="bas"
						onHide={ hideNotice }
					/>
				</div>
			</section>

			<section
				className={ cx( 'section' ) }
				aria-labelledby="g2rd-connector-titre-diagnostic"
			>
				<div className={ cx( 'section__head' ) }>
					<div>
						<h3
							className={ cx( 'section__title' ) }
							id="g2rd-connector-titre-diagnostic"
						>
							Diagnostic
						</h3>
						<p className={ cx( 'section__desc' ) }>
							État du connecteur sur ce site, pour le support.
						</p>
					</div>
				</div>
				<dl className="g2rd-connector-facts">
					<Fact cx={ cx } label="Version du connecteur">
						<span className={ cx( 'chip', 'chip--muted' ) }>
							{ state.connectorVersion }
						</span>
					</Fact>
					<Fact cx={ cx } label="Points de restauration">
						{ pointsSummary }
					</Fact>
					<Fact
						cx={ cx }
						label="Dernière capture des mises à jour tierces"
					>
						{ null === capture
							? 'jamais. Ouvrez Extensions ou Tableau de bord → Mises à jour pour l’amorcer.'
							: `${ formatDate( capture.capturedAt ) } — ${ plural(
									capture.plugins,
									'extension',
									'extensions'
								) }, ${ plural( capture.themes, 'thème', 'thèmes' ) }.` }
					</Fact>
				</dl>
			</section>
		</div>
	);
}

/**
 * Zone du résultat d'une action, annoncée aux lecteurs d'écran (aria-live). Elle
 * reste dans la page même vide, pour que ce qui y apparaît soit annoncé ; elle
 * n'affiche le message que s'il lui revient (notice.place).
 *
 * @param props        Propriétés.
 * @param props.cx     Fabrique de classes du mode.
 * @param props.notice Dernier résultat, ou null.
 * @param props.place  Zone affichée ici.
 * @param props.onHide Masque le message (et replace le focus).
 */
function MessageZone( {
	cx,
	notice,
	place,
	onHide,
}: {
	cx: Cx;
	notice: ActionNotice;
	place: Place;
	onHide: () => void;
} ): JSX.Element {
	const shown = null !== notice && place === notice.place ? notice : null;
	return (
		<div className="g2rd-connector-message">
			<div className="g2rd-connector-message__text" aria-live="polite">
				{ null !== shown && (
					<div
						className={ `notice notice-${
							shown.status
						} inline ${ cx( 'notice-inline' ) }` }
					>
						<p>{ shown.message }</p>
					</div>
				) }
			</div>
			{ null !== shown && (
				<Button variant="tertiary" onClick={ onHide }>
					Masquer le message
				</Button>
			) }
		</div>
	);
}

interface SettingRowProps {
	cx: Cx;
	id: string;
	icon: IconName;
	title: string;
	description: string;
	checked: boolean;
	onChange: ( checked: boolean ) => void;
	disabled: boolean;
	/** Mention visible quand la configuration du site bloque le réglage. */
	lockedNote?: string;
}

/**
 * Ligne de réglage : icône, titre et description à gauche, interrupteur à
 * droite. Le titre est le libellé de l'interrupteur (cliquable), la description
 * lui est rattachée pour les lecteurs d'écran. Quand le réglage est bloqué par
 * la configuration du site (« lockedNote »), la ligne est grisée, une mention
 * visible avec un cadenas est posée sous la description, et l'interrupteur la
 * cite aussi dans « aria-describedby » : l'état bloqué se voit et s'entend, et
 * ne se confond pas avec un interrupteur simplement éteint.
 *
 * @param props Propriétés de la ligne.
 */
function SettingRow( props: SettingRowProps ): JSX.Element {
	const {
		cx,
		id,
		icon,
		title,
		description,
		checked,
		onChange,
		disabled,
		lockedNote,
	} = props;
	return (
		<div
			className={ `${ cx( 'setting-row' ) }${ checked ? ' is-on' : '' }${
				lockedNote ? ' is-locked' : ''
			}` }
		>
			<span className={ cx( 'setting-row__icon' ) }>
				<Icon name={ icon } />
			</span>
			<div className={ cx( 'setting-row__main' ) }>
				<label className={ cx( 'setting-row__title' ) } htmlFor={ id }>
					{ title }
				</label>
				<p
					className={ cx( 'setting-row__desc' ) }
					id={ `${ id }-desc` }
				>
					{ description }
				</p>
				{ lockedNote && (
					<p className="g2rd-connector-setting-lock">
						<span
							className={ cx( 'chip', 'chip--muted' ) }
							id={ `${ id }-lock` }
						>
							<Icon name="lock" />
							{ lockedNote }
						</span>
					</p>
				) }
			</div>
			<div className={ cx( 'setting-row__control' ) }>
				<FormToggle
					className={ cx( 'toggle' ) }
					id={ id }
					checked={ checked }
					disabled={ disabled }
					onChange={ ( event: { target: HTMLInputElement } ) =>
						onChange( event.target.checked )
					}
					aria-describedby={
						lockedNote
							? `${ id }-desc ${ id }-lock`
							: `${ id }-desc`
					}
				/>
			</div>
		</div>
	);
}

interface TextFieldProps {
	cx: Cx;
	id: string;
	type: 'url' | 'text';
	label: string;
	hint: string;
	value: string;
	onChange: ( value: string ) => void;
	disabled: boolean;
}

/**
 * Champ en creux : libellé, champ, aide rattachée au champ.
 *
 * @param props Propriétés du champ.
 */
function TextField( props: TextFieldProps ): JSX.Element {
	const { cx, id, type, label, hint, value, onChange, disabled } = props;
	return (
		<div>
			<label className={ cx( 'field__label' ) } htmlFor={ id }>
				{ label }
			</label>
			<input
				className={ cx( 'field__input' ) }
				id={ id }
				type={ type }
				value={ value }
				onChange={ ( event ) => onChange( event.target.value ) }
				disabled={ disabled }
				autoComplete="off"
				spellCheck={ false }
				aria-describedby={ `${ id }-hint` }
			/>
			<p className={ cx( 'field__hint' ) } id={ `${ id }-hint` }>
				{ hint }
			</p>
		</div>
	);
}

/**
 * Fait affiché (terme et valeur) d'une liste de description.
 *
 * @param props          Propriétés.
 * @param props.cx       Fabrique de classes du mode.
 * @param props.label    Terme.
 * @param props.children Valeur.
 */
function Fact( {
	cx,
	label,
	children,
}: {
	cx: Cx;
	label: string;
	children: JSX.Element | string;
} ): JSX.Element {
	return (
		<div>
			<dt className={ cx( 'field__label' ) }>{ label }</dt>
			<dd>{ children }</dd>
		</div>
	);
}

/**
 * Pastille d'état : point coloré et texte. Le texte porte l'état (le point est
 * décoratif) ; « neutral » sans couleur, « ok » vert, « warn » orangé.
 *
 * @param props          Propriétés.
 * @param props.cx       Fabrique de classes du mode.
 * @param props.tone     Ton de la pastille.
 * @param props.children Texte de l'état.
 */
function Status( {
	cx,
	tone,
	children,
}: {
	cx: Cx;
	tone: 'neutral' | 'ok' | 'warn';
	children: string;
} ): JSX.Element {
	const ok = 'ok' === tone;
	const warn = 'warn' === tone;
	return (
		<span
			className={ cx(
				'status',
				ok && 'status--ok',
				warn && 'status--warn'
			) }
		>
			<span className={ cx( 'status__dot' ) } aria-hidden="true" />
			{ children }
		</span>
	);
}
