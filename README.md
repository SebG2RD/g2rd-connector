# G2RD Connector

> Plugin WordPress qui relie un site à la console centralisée **[G2RD WP Manager](https://wp-manager.g2rd.fr)**.

![WordPress ≥ 6.4](https://img.shields.io/badge/WordPress-%E2%89%A56.4-blue)
![PHP ≥ 8.1](https://img.shields.io/badge/PHP-%E2%89%A58.1-777BB4)
![License: GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-green)

## Ce que fait le plugin

| Capacité | Comment |
| --- | --- |
| **Inventaire WP** | Expose `GET /wp-json/g2rd/v1/snapshot` (Bearer auth) — version WP, plugins installés/actifs/à jour, thèmes, serveur. Consommé par le manager pour la page Site détaillé. |
| **Heartbeat** | WP-Cron horaire `POST {manager}/api/sites/{id}/heartbeat` — métriques légères (espace disque, utilisateurs, plugins actifs). |
| **Webhook events** | Push temps réel au manager : `user.login`, `user.login_failed`, `plugin.activated/deactivated`, `core.updated`, `core.auto_update`. `user.login_failed` part avec une attente plafonnée à 2 s (au lieu de 15), réponse non lue, 30 fois par minute au plus (`Events\LoginFailedThrottle`) ; au-delà, ni envoi ni écriture, pas d'événement récapitulatif. |
| **Commandes distantes** | `POST /wp-json/g2rd/v1/command` (Bearer auth) — `clear_cache`, `check_updates`, `update_core` déclenchables depuis le manager. Depuis la 1.15, les commandes longues peuvent aussi être exécutées en arrière-plan, après la réponse (`/command-runs`) : voir « Commandes en arrière-plan (1.15) ». |
| **Connexion directe** | `admin-ajax.php?action=g2rd_login&ticket=…` — ouvre l'administration sans mot de passe depuis le manager (ticket signé, 60 s, usage unique). Case « Autoriser la connexion directe depuis G2RD », cochée par défaut. |
| **Intégration thème** | Si le thème parent est [`g2rd-theme`](https://github.com/SebG2RD/g2rd-theme) ≥ v1.19 (thème enfant compris), le plugin s'enregistre comme **onglet « Manager G2RD » de la console du thème**, avec une page de secours hors du menu. Sinon, menu top-level autonome. Voir [Intégration au thème G2RD](#intégration-au-thème-g2rd). |

## Architecture

```text
g2rd-connector/
├── g2rd-connector.php          Plugin header + bootstrap
├── includes/
│   ├── autoload.php            PSR-4 minimaliste
│   ├── Plugin.php              Boot class (singleton)
│   ├── Settings.php            wp_options ‘g2rd_connector_settings’
│   ├── Rest/
│   │   ├── Auth.php            Permission callback Bearer SiteToken
│   │   ├── SnapshotController  /snapshot
│   │   ├── HealthController    /health (public)
│   │   ├── CommandController   /command
│   │   └── CommandRunsController   /command-runs (1.15)
│   ├── Outbound/
│   │   └── ManagerClient       enrollment, heartbeat, send_event
│   ├── Cron/
│   │   └── HeartbeatJob        hourly wp_schedule_event
│   ├── Events/
│   │   └── Listener            wp_login, activated_plugin, etc.
│   ├── DirectLogin/            connexion directe : point d'entrée, contrôles, snapshot
│   ├── CommandRuns/            commandes en arrière-plan : stockage, créneau, cycle de vie, exécution après la réponse
│   ├── Environment/            mesure de l'environnement (bloc environment du snapshot)
│   ├── PhpErrors/              relevé des erreurs PHP (1.16) : arrêt de PHP, filtre, tampon, journal, commande, blocs php_errors et php_logging
│   ├── Backup/                 sauvegardes chiffrées : bibliothèque (phase 2), lots 4-A (état, porte des mises à jour, parcours) et 4-B (contenu, segment, index), éteintes par défaut
│   │   ├── Crypto/             AES-256-GCM, HKDF, X25519 et Ed25519 (sodium ou sodium_compat), autotest
│   │   ├── Format/             format G2BK v1 : en-tête, HPKE, segments, index signé, certificat
│   │   ├── Keys/               clé de signature du site (créée à la demande) et clé de site reçue du service de clés
│   │   ├── Commands/           commandes backup_* : refus à code stable et délai (BackupRefused), exécution des tranches
│   │   ├── Snapshot/           bloc backup du /snapshot (clé publique de signature, état, dernière issue ; jamais de clé secrète ni de nom de fichier)
│   │   ├── State/              état de la sauvegarde (option du site principal, écritures conditionnelles)
│   │   ├── Gate/               porte des mises à jour, témoin « mise à jour en cours », verrou des tranches, second filet
│   │   ├── Files/              parcours reprenable de la racine du site (FileWalker)
│   │   ├── Payload/            charge utile des segments, format G2P1 : écrivain et lecteur stricts, chemins relatifs, DEFLATE borné
│   │   ├── Content/            contenu copié : dump SQL par lots bornés en octets, fichiers par morceaux de 1 Mio, journal du manifeste, état local des incrémentales
│   │   └── Run/                dossier de travail privé, découpage en parties, un segment entier par tranche (autotest après chaque segment), index signé et vérifié par le site
│   ├── Backup/Upload/          envoi d'une partie de sauvegarde vers une URL présignée ; non branché avant la phase 4
│   ├── Security/
│   │   ├── KeyDerivation       dérivation des clés du SiteToken (trois contextes)
│   │   ├── RequestSignature    signature des requêtes du manager
│   │   └── DirectLoginTicket   ticket de connexion directe (classe pure)
│   ├── Support/
│   │   └── MysqlLock           verrou GET_LOCK réutilisable
│   └── Admin/
│       └── Page                tab thème OU menu top-level
└── assets/admin/src/           React app (page admin)
```

## Installation

### Depuis GitHub Release

```bash
wp plugin install https://github.com/SebG2RD/g2rd-connector/releases/latest/download/g2rd-connector.zip --activate
```

### Depuis le source

```bash
git clone https://github.com/SebG2RD/g2rd-connector.git wp-content/plugins/g2rd-connector
cd wp-content/plugins/g2rd-connector
composer install --no-dev
npm ci && npm run build
wp plugin activate g2rd-connector
```

## Enrollment d'un site

1. **Côté manager** (https://wp-manager.g2rd.fr) : Sites → *Inviter un site* → copier le **token d'invitation**.
2. **Côté WordPress** : menu *G2RD Connector* (ou, avec le thème G2RD, onglet *Manager G2RD* de sa console : Apparence → Options G2RD jusqu'au thème 1.40, menu *G2RD* à partir de la 1.41).
3. Coller le token, cliquer **Enrôler le site**. Le plugin POST `/api/sites/enroll`, reçoit `{ site_id, site_token }` et persiste.
4. À partir de là : sync, heartbeat, events, commandes — tout transite via le SiteToken (révoquable à tout moment côté manager).

### Stockage du SiteToken (chiffrement au repos)

Le SiteToken est stocké chiffré dans la clé `site_token` de l'option `g2rd_connector_settings`.
Les clés sont dérivées des sels de `wp-config.php` (`AUTH_KEY`, `SECURE_AUTH_KEY`, `LOGGED_IN_KEY`,
`NONCE_KEY`) : un dump SQL seul ne suffit pas à le lire.

**Livraison en deux temps.** Cette version **lit** le format `v2` mais continue d'**écrire** le `v1`
de la 1.12.0-rc.4, tant que l'écriture `v2` n'est pas activée. Raison : le connecteur ne peut pas
être rétrogradé par le manager (il refuse de se restaurer lui-même, et la mise à jour GitHub ne
propose jamais une version plus basse). Si des sites étaient déjà passés en `v2`, une version de
retour arrière construite sur un code qui ne lit pas le `v2` les couperait tous du manager (Bearer
faux, 401/403), sans réparation possible à distance.

| Format | Écrit par | Algorithme |
| --- | --- | --- |
| `enc:v2:sb:` | versions après 1.12.0-rc.4, **écriture v2 activée** | libsodium secretbox (XSalsa20-Poly1305), authentifié |
| `enc:v2:gcm:` | idem, sans sodium | AES-256-GCM, authentifié |
| `enc:v1:` | 1.6.7 à 1.12.0-rc.4, **défaut actuel**, et repli sans sodium ni GCM | AES-256-CBC, **non authentifié** |
| sans préfixe | avant 1.6.7, ou hébergeur sans openssl | jeton en clair |

- **Écriture `v2`, dormante par défaut** : `define( 'G2RD_CONNECTOR_TOKEN_V2', true );` dans
  `wp-config.php`, ou le filtre `g2rd_connector_token_v2`. À n'activer sur le parc qu'une fois
  exclu tout retour à une version qui ne lit pas le `v2` (≤ 1.12.0-rc.4).
- **Vrai interrupteur** : retirer l'option ramène un jeton `v2` (ou un `v1` qui enveloppe un `v2`)
  au format `v1` à la première écriture des réglages (battement de cœur suivant), aller-retour
  vérifié ; une valeur illisible n'est jamais réécrite. Sans openssl, un `v2` n'est jamais remis
  en clair (il reste `v2`).
- **Règle de release : aucune version publiée ne doit retirer le lecteur `v2`** (`decode`,
  `decrypt_v2`, et le cas du `v1` qui enveloppe un `v2`). Le test
  `test_le_lecteur_v2_reste_actif_sans_l_option` le vérifie.
- Tous les formats restent lisibles. Une valeur `v2` altérée ne donne aucun jeton (jamais un jeton
  modifié) ; un préfixe `enc:` inconnu n'est jamais pris pour du clair.
- **Limite : seule une valeur `v2` est protégée contre l'altération.** Le `v1` et le clair restent
  acceptés par défaut pour la compatibilité. Un accès en écriture à la base permet donc encore de
  substituer une valeur de l'ancien format : la copie de secours ci-dessous (dont l'IV peut être
  altéré pour obtenir un jeton modifié), ou un jeton en clair choisi. Écriture `v2` activée, une
  telle valeur est signalée (`tokenState: legacy`), pas refusée.
- **Mode strict, dormant par défaut** : `define( 'G2RD_CONNECTOR_REQUIRE_AUTHENTICATED_TOKEN', true );`
  dans `wp-config.php` (hors base : la même personne ne peut pas le retirer), ou le filtre
  `g2rd_connector_require_authenticated_token`. Il refuse un `v1` seul ou un clair dès que le site
  écrit lui-même au format authentifié (écriture `v2` activée ; sinon il reste inactif) ; un `v1`
  qui enveloppe un `v2` reste accepté. Jeton refusé : `tokenState: refused`, avis d'erreur aux
  administrateurs, aucune migration (une valeur refusée n'est jamais « blanchie » en `v2`). À
  n'activer qu'une fois `tokenState: ok`, c'est-à-dire après la migration. Un jeton refusé ou
  illisible n'ouvre jamais la file des commandes : aucune signature n'est acceptée sans jeton.
- Écriture `v2` activée, migration vers `v2` à la **première écriture des réglages** (en pratique
  le battement de cœur suivant), jamais au démarrage : le retour arrière automatique de WordPress
  relit toujours la valeur. Au démarrage, un jeton historique en clair est seulement chiffré au
  format qu'écrivait la 1.12.0-rc.4 (`v1` ; laissé en clair sans openssl, comme alors).
  Aller-retour vérifié avant écriture ; la valeur `v1` est copiée dans l'option
  `g2rd_connector_site_token_v1` (sans autoload, jamais lue, retirée à la désinstallation ; aucune
  copie possible sans openssl). Un `v1` illisible n'est jamais écrasé.
- La copie de secours correspond **toujours au jeton courant** : régénérée à chaque nouvel
  enrôlement, vidée (jamais supprimée) par « Déconnecter du manager ». Un site jamais migré n'en a
  pas.
- États du jeton (`tokenState` dans les données de la page d'administration, `tokenStrict` pour le
  mode strict) : `none`, `ok` (dont le `v1` tant que l'écriture `v2` n'est pas activée), `legacy`
  (écriture `v2` activée, ancien format accepté : normal juste après la mise à jour, suspect s'il
  dure), `refused`, `unreadable` (valeur altérée, sels changés). Pour `refused` et `unreadable`,
  avis d'erreur aux administrateurs (cliquer sur « Déconnecter du manager », puis réenrôler avec
  une nouvelle invitation) ; la page autonome du connecteur affiche cet état à la place du bandeau
  vert « Site enrôlé ».
- Filtre `g2rd_connector_token_cipher` (`sb`, `gcm`, `v1`) : choisit l'algorithme d'écriture parmi
  ceux que permettent l'hébergeur et l'option (sans écriture `v2`, seul `v1`) ; `v1` sert de repli
  d'urgence et ramène aussi un `v2` au format `v1`. La lecture n'en dépend jamais.
- Rétrogradation **manuelle** vers 1.12.0-rc.4 ou avant après une migration `v2` : l'ancien code ne
  lit pas `v2` (site déconnecté). Mieux vaut d'abord retirer l'option `v2` et attendre un battement
  de cœur (le jeton repasse en `v1`). À défaut, remettre la copie : `wp option patch update
  g2rd_connector_settings site_token "$(wp option get g2rd_connector_site_token_v1)"` (la copie est
  celle du jeton courant ; vide après une déconnexion, absente sans openssl), ou remettre le
  connecteur à jour (la valeur réécrite par l'ancienne version est réparée à la lecture).
- Rien ne change sur le réseau : même Bearer, même clé de signature, aucun réenrôlement.

## Intégration au thème G2RD

Avec le thème G2RD, le connecteur se range dans la console d'options du thème, à côté des
autres extensions G2RD (groupe des extensions, onglet « Manager G2RD », icône `cloud`) ; sans
lui, il garde son propre menu « G2RD Connector ». Code : `includes/Admin/Page.php` (PHP),
`assets/admin/src/index.tsx` (montage), `assets/admin/src/ui.ts` (mode de dessin).

### Détection

Le choix se fait d'après le **thème parent** (`get_template()`), celui qui fournit la console, et
SA version (en-tête `Version` lu par `wp_get_theme( get_template() )`) : la version d'un thème
enfant n'a aucun rapport avec celle de la console (g2rd.fr : `g2rd-child` 1.0.0 sur
`g2rd-theme` 1.39.0).

| Thème parent | Résultat |
| --- | --- |
| `g2rd-theme` (ou son ancien dossier `g2rd`) ≥ 1.19.0, thème enfant ou non | Onglet de la console + page de secours hors du menu |
| `g2rd-theme` < 1.19.0, thème parent introuvable, ou autre thème | Menu de premier niveau « G2RD Connector » (formulaire PHP) |

Le filtre `g2rd_options_external_tabs` existe dans le thème depuis la 1.19.

### Onglet de la console

- **Déclaration (PHP)** : `Page::register_as_theme_tab()` ajoute au filtre
  `g2rd_options_external_tabs` l'onglet `connector` — libellé « Manager G2RD », description
  « Connexion au tableau de bord centralisé G2RD WP Manager. », icône `cloud` (un nom du jeu
  d'icônes de la console, pas une classe dashicons), conteneur `g2rd-connector-tab-root`, et
  `data` = les données de la page (`BootData::build()`, aucun secret : le jeton du site n'y
  figure pas). La console lit libellé, description et icône dans ce filtre.
- **Chargement** : le script et la feuille du panneau ne se chargent que sur la page de la console
  (`Page::is_theme_console_page()`) — `appearance_page_g2rd-options` pour les thèmes 1.19 à 1.40
  (Apparence → Options G2RD), `toplevel_page_<slug>` à partir de la 1.41 (menu de premier niveau
  « G2RD », slug lu dans `\G2RD\AdminConsole::MENU_SLUG`, `g2rd` à défaut ; l'ancienne adresse
  `?page=g2rd-options` y est redirigée). Rien sur les sous-pages `g2rd_page_…` ni ailleurs.
- **Montage (JS)** : au `DOMContentLoaded`, `index.tsx` appelle
  `window.G2RDOptions.registerTab()` avec les mêmes clé, libellé, description et icône que le
  filtre (`tests/Admin/PageTest.php` vérifie qu'ils restent identiques). `mount` rend toujours sa
  fonction de nettoyage : quitter l'onglet démonte la racine React (démontage remis à la tâche
  suivante, la console l'appelant pendant son propre rendu). Les réglages renvoyés par le serveur
  (enregistrement, enrôlement, déconnexion) sont gardés d'un montage à l'autre : revenir sur
  l'onglet affiche les derniers réglages enregistrés, pas ceux du chargement de la page.

### Page de secours

En mode onglet, la page autonome reste enregistrée **hors du menu**, joignable par
`wp-admin/admin.php?page=g2rd-connector`, au cas où la console ne montrerait pas l'onglet (thème
modifié, erreur JavaScript). Elle est rattachée à `options.php` (écran « Toutes les options »,
qui n'est pas un menu de premier niveau, donc sans entrée de menu) : un parent `null` ou vide la
cacherait aussi, mais avec des avertissements de dépréciation sous PHP 8.1+ (détail dans
`Page::FALLBACK_PARENT`). Elle affiche le même formulaire PHP que la page autonome (mêmes
libellés que le panneau, correctif des cases cochées sous WordPress 7) ; sa feuille se charge sur
son propre hook (`admin_page_g2rd-connector`), seule : elle ne monte pas le panneau React (pas de
conteneur `#g2rd-connector-root`), donc ni son script, ni React, ni ses données n'y sont chargés.
Il en va de même de la page autonome.

### Contrat attendu du thème

Documenté côté thème dans `docs/plugin-wordpress.md` du dépôt g2rd-theme.

- **`window.G2RDOptions.registerTab( { key, label, description, icon, mount } )`** : présent dès
  l'exécution du bundle de la console, avant le `DOMContentLoaded` où le connecteur l'appelle.
  Absent (console non chargée), le connecteur n'enregistre rien et ne lève aucune erreur.
- **`mount( container, data )`** : appelé quand l'onglet devient actif, `data` étant le tableau
  `data` du filtre PHP. Il **rend une fonction de nettoyage**, que la console appelle quand on
  quitte l'onglet (seulement si `mount` en rend une ; le connecteur la rend toujours).
- **`window.G2RDOptions.console.version`** : contrat d'interface posé par le thème 1.41.0 et plus
  (`\G2RD\AdminConsole::CONTRACT_VERSION`, aujourd'hui 2), lisible au moment où `mount` est
  appelé. Le panneau le lit au montage (`detectUiMode()`) :
  - **≥ 2 → mode console** : le panneau n'emploie que les classes du contrat et a l'allure des
    autres onglets ; la feuille du connecteur n'y ajoute que de la mise en page ;
  - **absent ou < 2 → mode autonome** (thème 1.19 à 1.40, comme g2rd.fr en 1.39.0) : même
    structure, classes `g2rd-connector-…` dessinées par
    `assets/admin/src/style.css` sous `.g2rd-connector-panel--autonome` (couleurs de
    l'administration WordPress, `--wp-admin-theme-color`, et gris neutres ; interrupteurs
    cliquables sur 44 px de haut).
- **Classes stables (contrat version 2)** employées par le panneau : `g2rd-section`,
  `g2rd-section__head`, `__title`, `__desc`, `__footnote` ; `g2rd-setting-list` >
  `g2rd-setting-row` (modificateur `is-on`, enfants `__icon`, `__main`, `__title`, `__desc`,
  `__control`) ; `g2rd-toggle` (interrupteur `FormToggle`) ; `g2rd-chip`, `g2rd-chip--muted` ;
  `g2rd-status`, `--ok`, `--warn`, `__dot` ; `g2rd-field__label`, `g2rd-field__input`,
  `g2rd-field__hint` ; `g2rd-notice-inline`. La liste est le type `UiPart` de `ui.ts` ;
  `tests/Admin/ConnectorPanelTest.php` vérifie qu'en mode console le panneau n'emploie qu'elles et
  qu'en mode autonome chacune est dessinée par la feuille.
- **Icône** : `cloud`. Le thème 1.39 en fait la classe `dashicons-cloud` ; à partir de la 1.41, la
  console la prend dans son jeu interne (toute autre valeur y devient l'icône `plug`).

Côté thème, `version` n'augmente que si une classe du contrat change de sens. Si une version 3
paraît, revoir `CONSOLE_CONTRACT_MIN` et `detectUiMode()` dans `ui.ts` : le panneau prend
aujourd'hui toute version ≥ 2 pour la version 2.

## Routes REST exposées

| Méthode | Path | Auth | Description |
| --- | --- | --- | --- |
| GET | `/wp-json/g2rd/v1/health` | none | Ping public |
| GET | `/wp-json/g2rd/v1/snapshot` | Bearer SiteToken (+ signature) | Inventaire complet |
| POST | `/wp-json/g2rd/v1/command` | Bearer SiteToken (+ signature) | Exécute commande |
| POST | `/wp-json/g2rd/v1/command-runs` | Bearer SiteToken + signature obligatoire | Accepte une commande longue, exécutée après la réponse (1.15, voir « Commandes en arrière-plan ») |
| GET | `/wp-json/g2rd/v1/command-runs/<numéro>` | Bearer SiteToken + signature obligatoire | État et résultat d'une commande en arrière-plan (1.15) |

Une commande en échec rend `{status: failed, error}`. Principe (1.18) : tout texte d'origine tierce
qui part au manager (exception de WordPress ou d'une extension, `WP_Error` d'un upgrader ou de
`download_url()`, message de PclZip ou de cURL, nom de la classe d'une exception imprévue) passe une
fois, et une seule, par `Commands\FilteredError::text()`, c'est-à-dire `PhpErrors\Redactor`, avant
tout échappement (« &#039; » ne serait plus lu comme une apostrophe) : chemins du serveur, e-mails,
IP, jetons et requêtes SQL retirés, 500 caractères au plus ; vide, il est remplacé par son code ou sa
classe, jamais par `[unreadable]`. L'explication du connecteur qui le suit est entière, jamais
refiltrée ni coupée : le message d'une `Commands\FilteredError` ou d'une `Rollback\RestoreException`
(texte tiers filtré à sa création) part tel quel. Champs concernés : `error` du filet de
`CommandExecutor::run()` et d'une commande en arrière-plan, `upgrade_error` des extensions et du
cœur, `detail` d'`update_core`, `error` de `snapshot_failed*`, d'`auto_rollback_failed` et des
échecs de `rollback_plugin`, `detail` de `recovery_failed`, `reason` des sondes de `health`, refus
`core_rollback_failed` (classe de l'exception), `stray_output` d'une commande (ce que du code tiers
ou une notice PHP écrit pendant qu'elle s'exécute).

### Origine des thèmes dans l'inventaire

- **`themes[].wporg`** : vrai seulement si wordpress.org connaît le thème, d'après sa dernière
  réponse rangée dans le transient `update_themes` (entrées `response` ou `no_update`), et
  seulement pour une entrée dont la fiche et le paquet sont sur wordpress.org ou l'un de ses
  sous-domaines — une entrée ajoutée par un updater tiers ne compte pas. Thème enfant, premium
  ou sur mesure : faux. Aucun appel réseau de plus. Le champ est omis quand ce transient n'a pas
  de réponse de wordpress.org (réseau coupé) : le manager garde alors son ancien calcul.

### Provenance des mises à jour dans l'inventaire (1.18)

- **`plugins[].update_source`** et **`themes[].update_source`** : `wporg` si l'entrée de mise à
  jour vue par l'inventaire (transient `update_plugins` ou `update_themes` après le rejeu de la
  capture des mises à jour tierces ; entrée `response` d'abord, sinon `no_update`) vient de
  wordpress.org — `id` en `w.org/`, ou fiche ou paquet sur wordpress.org ou l'un de ses
  sous-domaines, et aucune fiche ni aucun paquet ailleurs ; `vendor` si une entrée existe et n'en
  vient pas (updater de l'éditeur, en-tête `Update URI`, rejeu de la capture) ; `null` sans entrée.
  Aucun appel réseau. Code : `Updates\UpdateSource`, qui porte aussi la règle du champ `wporg` des
  thèmes.
- **`wporg` et `update_source` peuvent se contredire pour un thème** : `wporg` (1.14) regarde
  `response` et `no_update` ensemble, `update_source` prend `response` d'abord. Un thème premium
  annoncé par son éditeur dans `response`, avec un homonyme de wordpress.org dans `no_update`, a
  `wporg: true` et `update_source: "vendor"`. Le manager préfère `update_source` quand il est présent.

### Notes de version (1.18)

Commande signée `get_release_notes` (signature exigée quelle que soit la politique), par
`POST /wp-json/g2rd/v1/command` seulement : refusée par la file des commandes
(`release_notes_queue_unsupported`) et par la route en arrière-plan (`command_not_async`), absente
quand « Commandes à distance » est coupé (404 `rest_no_route`). Capacité `release_notes` dans
l'inventaire.

- Charge : `{"kind": "plugin", "file": "dossier/fichier.php"}` ou `{"kind": "theme",
  "stylesheet": "dossier"}`, cherchés parmi les extensions et thèmes installés.
- Provenance : celle de l'inventaire — transient lu tel quel, complété pour une entrée absente de
  `response` par la capture des mises à jour tierces (`PremiumUpdatesBridge::replay_entry()`,
  lecture seule). Pour un composant dont la provenance n'est pas `wporg`, wordpress.org n'est jamais
  interrogé quand aucun éditeur n'a répondu.
- Lecture : `plugins_api( 'plugin_information' )` ou `themes_api( 'theme_information' )` avec les
  sections, comme le lien « Afficher les détails de la version » ; l'éditeur répond par son propre
  filtre.
- Bornes (`ReleaseNotes\HttpLimits`) : 15 s pour l'ensemble des appels faits pendant la commande,
  redirections comprises (3 au plus par appel ; l'action `requests-requests.before_redirect` ramène
  chaque saut au temps qui reste ou, budget épuisé, le détourne vers une adresse non HTTP que
  Requests refuse, `nonhttp`, sans exception dans l'action ; horloge monotone, `hrtime()`), 8 Mio
  gardés par réponse (octets décompressés avec cURL, reçus avec `fsockopen` ; la suite du corps est
  lue et jetée), `reject_unsafe_urls`
  (adresses non publiques au sens de WordPress — privées, de bouclage, lien local… selon la version —,
  ports autres que 80, 443 et 8080 et hôtes non résolus refusés) ; `notes_html` à 256 Kio,
  coupé avant d'être rendu valide, jamais au milieu d'un caractère ni d'une balise (`truncated`) ;
  `homepage` en https, sans requête ni fragment, hôte en lettres, chiffres, tirets et points (ni
  hôte encodé, ni IPv6).
- Limites connues : un éditeur qui appelle cURL lui-même, ou un site dont le transport HTTP est
  `fsockopen` (délai par lecture, pas de délai total), échappe au budget ; la résolution DNS faite
  par `wp_http_validate_url()` n'est pas bornée ; un updater qui ne s'enregistre pas en REST
  (SEOPress PRO mesuré) ne répond pas : `release_notes_not_provided` ; la plupart des thèmes premium
  ne répondent pas à `themes_api()` (WordPress ouvre l'adresse `url` de leur entrée).
- Écritures : le code de la commande n'écrit rien (liste fermée des appels :
  `tests/ReleaseNotes/ReadOnlyTest.php`) ; WordPress (cache d'objets, transient `theme_roots`), le
  module de mise à jour du connecteur (cache de la dernière version GitHub, `Updater\GitHubUpdater`,
  quand la cible est le connecteur) et celui de l'éditeur peuvent rafraîchir leurs caches, comme
  sur l'écran des extensions.
- Réponse : `{"notes_html": "…", "truncated": false, "version": "6.8.11", "homepage": "https://…"}`
  (`version` et `homepage` peuvent être `null`) ; refus à code stable (`error_code`, HTTP 500) :
  `release_notes_invalid_request`, `release_notes_not_installed`, `release_notes_not_provided`,
  `release_notes_source_unavailable`.
- Contrat commun avec le manager : `tests/fixtures/release-notes-command-v1.json`, identique à
  l'octet à `backend/tests/fixtures/release-notes-command-v1.json` du manager.

### Retour arrière de WordPress (1.18)

`update_core` accepte les options de la mise à jour protégée des extensions (`snapshot: true`,
`keep_on_success`, `grace_seconds`) ; sans `snapshot`, rien ne change. Avec `snapshot` et
`Services::supported()` (`includes/Rollback/Core/ProtectedCoreUpdate.php`) : version installée, langue
du paquet (`$wp_local_package`, sinon `en_US`) et `db_version` notées ; contrôle de santé avant et
après ; si la mise à jour s'est arrêtée en cours de copie (codes que WordPress juge critiques pour son
propre retour arrière : `…do_rollback…`, `…__copy_dir…`, `disk_full`) ou si le site ne répond plus, et
si `db_version` n'a pas changé, réinstallation de la version d'avant retéléchargée sur wordpress.org ;
sinon rien, et `error_code: core_rollback_db_changed`. Même verrou que les extensions
(`UpdateTransaction`, `plugin_file` vide). Avec `keep_on_success` et une base inchangée, la version
d'avant, sa langue, `db_version` et l'échéance sont gardées dans l'option `g2rd_core_rollback` (non
autochargée) ; aucune copie de fichiers. Champs ajoutés au résultat : `protected`, `health`,
`rolled_back`, `rollback_reason` (`update_failed`, `health_check_failed`), `db_version_before`,
`db_version_after`, `restore_until`, `error_code` / `error`, `locale`, `upgrade_error` (exception
levée une fois les fichiers copiés : la mise à jour continue vers le contrôle de santé ; texte filtré
par `PhpErrors\Redactor`, 500 caractères au plus, suivi d'une phrase fixe) ; jamais `outcome`.
`grace_seconds` est ramené entre 0 et 365 jours. Sans rien à protéger (version de développement,
offre `latest`), chemin historique strict : une exception levée après la copie remonte comme sans
`snapshot`.

Rien sans la transaction : si `UpdateTransaction::step()` rend faux (transaction reprise après plus de
10 minutes sans signe de vie), ni mise à jour, ni mesure, ni réinstallation. Après un retour
(automatique ou demandé), la version retirée est bloquée pour les mises à jour automatiques de
WordPress (`AutoUpdateGuard`, clé `wordpress` de `g2rd_blocked_versions`, filtre `auto_update_core`),
**avant** la réinstallation : un processus arrêté entre la copie et le blocage la laisserait sinon
débloquée, et WordPress la réinstallerait au passage suivant du cron (dans la même requête, le verrou
`core_updater` de WordPress, encore tenu, fait échouer sa mise à jour automatique en `locked`). Le
blocage tombe dès qu'une version plus récente est proposée. Les mineures de WordPress étant le plus
souvent des correctifs de sécurité, le site reste d'ici là sur la version d'avant ; le manager le dit.

Commande signée `rollback_core` (`{expected_current, target}`), admise en arrière-plan : réinstalle
`target` si les informations gardées sont celles de cette mise à jour, si la version installée est
`expected_current` et si `db_version` n'a pas changé ; version écrite dans `wp-includes/version.php`
et `db_version` relues après le téléchargement, juste avant la copie (mêmes codes ; rien de copié, le
paquet est supprimé). Résultats à `outcome` : `rollback_success`, ou
`core_rollback_expired`, `core_rollback_version_changed`, `core_rollback_db_changed`,
`core_rollback_busy`, `core_rollback_wporg_unreachable`, `core_rollback_integrity`,
`core_rollback_failed`. Un refus rend `version_after` égal à `version_before` (version chargée au
début de la requête), sauf `core_rollback_version_changed` : la version écrite dans
`wp-includes/version.php`, quand elle est lisible. Capacité `core_rollback`, sous la condition de
`restore_points`.

Paquet (`CorePackage`) : `https://downloads.wordpress.org/release/[{locale}/]wordpress-{version}.zip`,
repli `en_US` quand `<paquet>.sha1` répond 404 ; SHA-1 publié comparé avant toute copie (WordPress ne
vérifie plus la signature des paquets du cœur depuis 6.6) ; empreintes de
`api.wordpress.org/core/checksums/1.0/` lues en https avant, comparées après (`wp-content` exclu).
Limites connues : proxy de Hostinger devant api.wordpress.org (refus sans changement s'il ne sert pas
les empreintes) ; les traductions et les thèmes ajoutés par une version majeure ne reviennent pas en
arrière ; une option par blog en multisite.

### Installation d'une extension ou d'un thème par URL + SHA-256

Commandes signées `install_plugin_url` et `install_theme_url`
(`{url, sha256, max_bytes?, slug?, activate?}`), admises en arrière-plan : téléchargent l'archive
ZIP (https, port 443, hôte de la liste de confiance revalidé à chaque redirection, adresses
résolues toutes publiques, 64 Mio et 90 s au plus) vers un fichier temporaire, comparent son
SHA-256 avant toute ouverture, contrôlent l'archive (un seul dossier racine, ni `..` ni chemin
absolu), puis l'installent avec `Plugin_Upgrader` / `Theme_Upgrader` sans écraser une extension
présente ; activation seulement si `activate` vaut `true`. Le fichier temporaire est toujours
supprimé. Refus à code stable (`install_invalid_request`, `install_not_allowed`,
`install_source_not_allowed`, `install_download_failed`, `install_too_large`,
`install_hash_mismatch`, `install_archive_invalid`, `install_already_installed`, `install_failed`).
Liste de confiance par défaut : `github.com`, `raw.githubusercontent.com`,
`objects.githubusercontent.com`, `release-assets.githubusercontent.com`, `codeload.github.com`
(filtre `g2rd_connector_install_source_hosts`). Capacité `install_from_url` si `ZipArchive` est
présent et que le site permet les modifications de fichiers. Conception, contrat et menaces :
[docs/install-from-url.md](docs/install-from-url.md).

### Signature des requêtes du manager

En plus du Bearer, le manager signe chaque requête (HMAC-SHA256, clé dérivée du SiteToken,
horodatage ±300 s, nonce anti-rejeu) : en-têtes `X-G2RD-Timestamp`, `X-G2RD-Nonce`,
`X-G2RD-Signature: v1=…`. C'est la **route REST** (`/g2rd/v1/command`) qui est signée, pas le
chemin de l'URL — un site en sous-dossier ou en permaliens simples (`?rest_route=`) reste valide.

Toutes les clés tirées du SiteToken passent par une seule formule, `Security\KeyDerivation` :
`HMAC-SHA256(clé = SiteToken, message = contexte)`, 32 octets, avec un contexte par usage pour
qu'une preuve faite pour l'un ne vaille jamais pour l'autre — `g2rd-sign-v1` (requêtes du manager
et file des commandes), `g2rd-login-v1` (tickets de connexion directe), `g2rd-backup-v1` (réservé
aux sauvegardes chiffrées, aucun appelant pour l'instant). Les clés sont identiques à l'octet à
celles d'avant ; vecteurs calculés indépendamment : `tests/fixtures/key-derivation-vectors.json`.

Politique, réglable dans la page d'administration (« Exiger des commandes signées ») :

- `report` (défaut) : la signature est vérifiée et son résultat remonté au manager (champ
  `signature_check`, en-tête `X-G2RD-Signature-Check`), mais une requête non signée reste acceptée ;
- `required` : toute requête non signée ou mal signée est refusée (401).

Les commandes `rollback_plugin`, `delete_restore_point`, `set_signature_policy`, `set_php_errors_capture`,
`backup_set_key`, `backup_start`, `backup_step`, `backup_abort`, `get_release_notes`, `rollback_core`,
`install_plugin_url` et `install_theme_url` exigent une signature valide quelle que soit la politique.

#### Registre anti-rejeu

Les nonces des signatures valides (route REST et file du cron) sont gardés dans l'option
`g2rd_connector_signature_state`, sans autoload, **tant qu'ils sont rejouables** : deux fenêtres de
±300 s plus une minute (660 s), comptées depuis leur arrivée. Le registre est borné par le temps,
jamais par le volume : aucun nonce encore vivant n'est évincé.

- Garde mémoire : 5 000 nonces vivants (environ 7,5 requêtes signées par seconde pendant 11 min).
  Au-delà, le nouveau nonce est **refusé** plutôt qu'un ancien évincé : code `nonce_store_full`,
  compté dans le diagnostic de signature. En politique `report`, la requête reste acceptée ; en
  `required` ou pour les commandes ci-dessus, elle est refusée (401
  `g2rd_connector_nonce_store_full`, ou `failed` par la file) avec un message explicite.
- La lecture-modification-écriture de l'option se fait sous verrou consultatif MySQL
  (`GET_LOCK`, nom propre à la base et à la table des options, 3 s au plus). Si l'hébergeur ne le
  permet pas, le connecteur fonctionne comme avant, sans verrou.

#### File des commandes (cron)

Le cron horaire tire aussi des commandes de la file du manager
(`GET /api/agent/sites/{site}/commands`), dès que les commandes à distance sont actives, **même
signe de vie coupé** (aucun signe de vie n'est alors envoyé ; voir « Charge sur le serveur »). Les
trois commandes ci-dessus y obéissent à la **même
règle** que par la route REST : sans enveloppe signée valide, elles ne sont pas exécutées, quelle que
soit la politique, et le site répond `failed` avec un code dans `result.code`
(`g2rd_connector_signature_missing`, `g2rd_connector_signature_invalid`,
`g2rd_connector_signature_replayed`, `g2rd_connector_clock_skew`, `g2rd_connector_signature_error`,
`g2rd_connector_nonce_store_full`, `g2rd_connector_token_unavailable`)
et un message explicite dans `error`.
L'échec est compté dans le diagnostic de signature (page d'administration, battement de cœur).

Jeton du site inutilisable (`tokenState` `unreadable` ou `refused`) : le jeton déchiffré vaut `''`,
et la clé dérivée de `''` est calculable par n'importe qui. Aucune signature n'est alors jamais
acceptée (`token_unavailable`, sans calcul de HMAC), ni par la file ni par `RequestSignature::verify()` :
les trois commandes ci-dessus sont refusées, avec un message qui demande de ré-enrôler le site. Les
commandes historiques gardent leur chemin (rapport seul).

Format d'une entrée signée — la preuve voyage dans l'entrée, puisque c'est le site qui tire :

```json
{ "id": 42,
  "signed": { "body": "{\"command\":\"rollback_plugin\",\"payload\":{…}}",
              "timestamp": "1789000000", "nonce": "<32 hex>", "signature": "v1=<64 hex>" } }
```

- même clé et même chaîne canonique v1 que la route REST, avec la méthode `PULL` (jamais une
  méthode HTTP) et la route `/api/agent/sites/{site}/commands/{commande}` : une preuve ne vaut que
  pour CE site et CETTE commande, et ne se rejoue pas d'un canal à l'autre ;
- `body` est la chaîne JSON brute signée ; c'est la seule source de la commande et de son payload
  (un `payload` en clair est ignoré pour ces commandes, un `kind` en clair qui la contredit fait
  refuser l'entrée) ;
- la signature doit être faite à la **remise** de la file, pas à la mise en file : la fenêtre est de
  ±300 s et le cron est horaire. Toutes les entrées d'un passage sont vérifiées au même instant,
  avant toute exécution ;
- pour qu'un connecteur plus ancien ignore l'entrée au lieu de l'exécuter, le manager omet `kind`
  et `payload` en clair (une entrée sans `kind` ni `signed` reste ignorée, comme avant).

Vecteurs de référence calculés indépendamment : `tests/fixtures/queue-signature-vectors.json`.

Les commandes historiques de la file (`clear_cache`, `check_updates`, `update_plugin`…), que le
manager publie aujourd'hui sans signature, suivent le chemin d'avant, inchangé, y compris en
politique `required` ; une enveloppe éventuelle n'y est vérifiée que pour rapport.

### Rollback des extensions (points de restauration)

Quand le manager envoie `update_plugin` avec `snapshot: true`, le plugin enchaîne, dans la même
requête : référence de santé (loopback accueil + `admin-ajax.php?action=g2rd_health`), zip du
dossier de l'extension dans `wp-content/g2rd-snapshots/`, mise à jour, contrôle de santé, et
**rollback automatique** si le site a régressé (HTTP ≥ 500, écran blanc, erreur fatale). Un site
dont le loopback est impossible donne « non vérifiable », jamais « cassé ».

- Les points portent un nom aléatoire et le dossier est protégé (`index.php`, `.htaccess`,
  `web.config`). Sous **nginx**, `.htaccess` est ignoré : ajoutez à la configuration du site
  `location ~* /wp-content/g2rd-snapshots/ { deny all; return 404; }`.
- Rétention : un point par extension, purgé après le délai de grâce fixé par le manager (72 h par
  défaut) ou immédiatement sur les plans sans délai ; budget disque global (300 Mo par défaut) ;
  un point retenu après un échec est supprimé au plus tard après 7 jours ; jamais plus de 3 points
  par extension. La purge est un cron WordPress local, deux fois par jour, elle fonctionne hors
  connexion au manager ; elle est reportée au passage suivant tant qu'une mise à jour protégée
  est en cours (son point et son zip ne sont jamais supprimés sous elle). Une mise à jour
  protégée dont la requête a été tuée (sans passer par le shutdown) est reprise par un contrôle
  ponctuel à part (`g2rd_connector_update_recovery_check`, reprise seule, sans purge), programmé
  11 minutes après son ouverture puis suivi tant qu'elle reste ouverte. La mise à jour rafraîchit
  sa transaction après chaque étape longue : aucune étape ne doit dépasser 10 minutes d'horloge,
  sans quoi un contrôle la prendrait pour morte et la reprendrait. Une requête encore vivante ne
  recrée pas une transaction fermée par un contrôle (relecture sans cache avant chaque
  rafraîchissement), sauf dans une fenêtre de quelques millisecondes avec un cache objet
  persistant. Une mise à jour morte n'est reprise qu'une fois : si sa transaction ne peut
  pas être retirée, le contrôle n'est pas reprogrammé (jamais à une date passée), l'extension
  n'est pas restaurée à nouveau, et la tentative est tracée dans l'option
  `g2rd_update_txn_recovery`.
- Une nouvelle mise à jour protégée reprend d'abord une transaction morte pas encore reprise
  (extension désactivée, fichiers à moitié remplacés), au lieu de l'écraser. La reprise réserve
  la transaction (étape `recovering`) avant de restaurer : un contrôle simultané ne restaure pas
  une seconde fois, et une mise à jour protégée demandée pendant ce temps est refusée avec le
  message déjà connu de la plateforme (« another protected update is still running on this
  site… retry in a few minutes »). La fermeture et le filet de shutdown ne touchent qu'à la
  transaction de leur processus ; une mise à jour dont la transaction a été reprise pendant une
  étape de plus de 10 minutes s'arrête avant de toucher à l'extension, avec une erreur explicite ;
  un contrôle de reprise perdu est reprogrammé juste avant que les fichiers changent.
- Une reprise menée par le cron arme le filet de shutdown et garde un contrôle en attente avant
  de restaurer : une reprise tuée en route est reprise environ 11 minutes plus tard, au lieu
  d'attendre la purge (jusqu'à 12 h). Juste avant que WordPress remplace les fichiers (filtre
  `upgrader_pre_install`, avant la désactivation de l'extension), la mise à jour protégée
  rafraîchit sa transaction ; si une reprise l'a prise pendant un téléchargement ou un
  rafraîchissement des transients de plus de 10 minutes, elle s'arrête là, avec une erreur
  explicite (« protected update stopped before replacing the plugin files… the plugin was not
  updated, retry in a few minutes ») : la nouvelle version n'est jamais copiée après que la
  reprise a remis l'ancienne, ni pendant qu'elle la restaure. Une mise à jour dont la transaction
  a été prise pendant le remplacement des fichiers s'arrête juste après, avec une erreur
  explicite : ni mesure de santé, ni seconde restauration en même temps que la reprise, ni
  résultat `updated` / `not_updated` (la reprise restaure l'ancienne version et consigne son
  propre résultat) ; si la mise à jour elle-même échoue après une telle prise, son erreur le dit
  (« its transaction was taken over by a recovery, which reports its own result »). Prise pendant
  le contrôle de santé, elle ne restaure pas sans sa transaction : erreur explicite, point gardé
  pour un rollback depuis la plateforme (limite connue : il faut une mesure de santé de plus de
  10 minutes). Une reprise qui meurt pendant la restauration n'est plus relancée sans fin : après
  3 reprises inachevées (la même erreur fatale rejouée à chaque fois), la suivante ne restaure
  plus, consigne `recovery_failed` avec un détail explicite et garde le point, au lieu de laisser
  l'extension désactivée sans résultat pour la plateforme. Si l'extension était active, elle
  n'est réactivée que si elle se charge sans erreur (sinon elle reste inactive) : ses fichiers
  sont alors les plus douteux (peut-être à moitié extraits), et `active_plugins` n'est jamais
  écrite de force, ce qui ferait tomber toutes les pages du site en « erreur critique ». Une mise
  à jour protégée arrêtée parce qu'une reprise a pris sa transaction ne réactive plus l'extension,
  ni pendant ni après cette reprise (c'est la reprise qui décide de la réactiver). Le
  rollback manuel (`rollback_plugin`) est refusé avec le même message
  (« another protected update is still running on this site… retry in a few minutes ») tant
  qu'une mise à jour protégée ou une reprise est en cours ; une transaction morte ne le bloque pas.
  Une reprise qui a dépassé sa réservation ne fait plus passer la suivante pour faite ; la
  transaction est relue même lue absente plus tôt dans la requête (cache `notoptions` de
  WordPress) ; la trace `g2rd_update_txn_recovery` est retirée avec sa transaction.
- Une restauration qui échoue (rollback automatique, reprise ou rollback manuel) ne force plus
  l'extension active : elle n'est réactivée que par le bac à sable d'activation de WordPress,
  jamais par une écriture directe d'`active_plugins` (son dossier peut être à moitié remplacé, ce
  qui mettrait tout le site en « erreur critique »), et si elle ne s'y charge pas elle reste
  inactive et l'erreur remontée à la plateforme le dit (« the plugin was left inactive… »).
- Un rollback automatique en échec laisse l'extension désactivée. La requête de la mise à jour
  l'avait chargée à son démarrage (elle était active) : le bac à sable d'activation ne la
  rechargerait pas, et activerait sans l'essayer ce que la restauration manquée a laissé sur le
  disque. Après une restauration qui échoue, une extension dont le fichier principal est déjà
  chargé par la requête n'est plus réactivée (rollback automatique, filet de shutdown de la
  requête de mise à jour, rollback manuel) : elle reste désactivée, et l'erreur remontée à la
  plateforme le dit, avec le même code d'erreur (« the plugin was left inactive: … which could
  not be checked because its code was already loaded earlier in this request… »). Une
  restauration ne désactive plus l'extension qu'une fois son dossier mis de côté : un refus
  d'avant (`version_drift`, intégrité) la laisse active et intacte au lieu de la désactiver.
  Exception pour le rollback manuel (ci-dessous) : quand le dossier d'avant la commande a été
  remis en place tel quel, l'extension est réactivée comme avant.
- Un rollback manuel (`rollback_plugin`, point local ou archive téléchargée) qui échoue une fois
  le dossier de l'extension mis de côté (disque plein pendant l'extraction, par exemple) rétablit
  l'état d'avant la commande : le restaurateur a remis en place, tel quel, le dossier qui
  tournait au démarrage, et l'extension, active avant, est réactivée. Elle restait désactivée :
  une boutique WooCommerce dont le rollback manquait restait éteinte alors qu'elle fonctionnait
  avant. L'erreur le dit, avec le même code (« the plugin was put back as it was before this
  rollback… retry the rollback from the platform »). Si cette réactivation échoue, l'erreur dit
  que les fichiers d'avant sont en place mais l'extension inactive (« …but reactivating it
  failed, so it is inactive; reactivate it from the Plugins screen of WordPress… »). Si ce
  dossier n'a pas pu être remis en place, rien ne change : l'extension n'est réactivée que si
  elle se charge, sinon elle reste désactivée et l'erreur le dit. Le rollback automatique et les reprises ne sont pas concernés :
  le dossier qu'ils remettent en place est la nouvelle version mesurée cassée, ou des fichiers à
  moitié copiés.
- Le rollback manuel depuis une archive téléchargée suit désormais exactement le chemin du point
  local : l'extension est désactivée pendant l'extraction (elle restait active pendant que ses
  fichiers étaient remplacés), un refus d'avant la mise de côté ne la touche pas, et un échec est
  traité comme ci-dessus (état d'avant rétabli, ou réactivation seulement si elle se charge, et
  l'erreur dit ce qu'est devenue l'extension).
- Un rollback manuel depuis un point local qui échoue garde son point : il est retenu
  (`hold_max_seconds`, 7 jours par défaut) au lieu de garder sa date d'expiration, et la purge ne
  le supprime plus ; il reste disponible pour réessayer.
- Une mise à jour protégée ne réactive jamais son extension après une reprise faite par un
  autre processus. Quand une étape dure plus de 10 minutes, la reprise du cron prend la
  transaction, restaure l'extension et décide seule de la réactiver. Si sa restauration a
  échoué et l'a laissée inactive (elle ne se charge pas), la requête de mise à jour, encore
  vivante, la forçait active une fois la reprise finie (réactivation nominale ou filet de
  shutdown) : « erreur critique » sur toutes les pages. La requête ne réactive plus l'extension
  que tant que la transaction est encore la sienne, ou après l'avoir fermée elle-même ; son
  filet ne réactive plus une extension qu'une reprise a laissée inactive.
- Toute mise à jour d'extension (`update_plugin`, avec ou sans point de restauration, le
  connecteur compris) : le filet de shutdown ne réactive l'extension que si la mise à jour de
  WordPress (`Plugin_Upgrader::upgrade()`) a rendu la main. Après une erreur fatale ou un délai
  dépassé en pleine copie, il la forçait active : le fichier principal, déjà chargé par la
  requête, n'était pas rechargé et `active_plugins` était écrite quand même, des fichiers à
  moitié copiés pouvant mettre tout le site en « erreur critique ». L'extension reste désormais
  désactivée, le connecteur lui-même compris (la plateforme le verra injoignable). Une exception
  levée pendant la mise à jour, après la désactivation par WordPress, la laisse aussi
  désactivée, et l'erreur le dit (« the plugin was left inactive: the update stopped while
  WordPress was replacing it… »). Une mise à jour qui rend une erreur (WordPress a remis les
  fichiers d'origine) ne change pas : l'extension est réactivée.
- Une fois la copie des fichiers terminée (filtre `upgrader_post_install` de WordPress, sans
  erreur, pour cette extension), la mise à jour compte comme ayant rendu la main. WordPress
  exécute encore `upgrader_process_complete` avant de rendre la main (téléchargement des
  traductions, crochets d'extensions, dont celui du connecteur) : une erreur fatale ou un délai
  dépassé à cet endroit laissait l'extension désactivée, le connecteur compris (site injoignable
  par la plateforme), alors que ses fichiers étaient complets. Le filet de shutdown la réactive
  désormais. Une exception levée à cet endroit la réactive tout de suite, et l'erreur dit que la
  nouvelle version était déjà installée (« WordPress had already installed the new version when
  this error occurred (its files are complete), so the plugin was reactivated… »), au lieu de
  « left inactive… files may be incomplete », faux dans ce cas.
- Une mise à jour protégée ne saute plus son contrôle de santé quand WordPress lève une
  exception une fois les nouveaux fichiers copiés. Elle s'arrêtait là, nouvelle version
  réactivée mais jamais vérifiée : une version qui cassait le site restait en place, toutes les
  pages en « erreur critique », sans rollback automatique. L'exception n'arrête plus la mise à
  jour protégée : elle continue comme après une copie réussie (réactivation, contrôle de santé,
  rollback automatique si le site est cassé), et son résultat (`updated`, `auto_rolled_back`…)
  porte l'erreur dans un nouveau champ `upgrade_error` (« …so the protected update did not stop
  on it and went on as after a successful copy… »). Si une reprise a pris sa transaction
  entre-temps, elle s'arrête comme toute mise à jour prise en route, et son erreur reprend
  celle-ci (« WordPress had also raised an error once the new version was installed… »). La
  mise à jour simple et celle du connecteur ne changent pas (ci-dessus).
- En multisite, le rollback automatique réactive une extension active pour tout le réseau…
  pour tout le réseau. Elle n'était réactivée que pour le site courant : l'état réseau était lu
  dans une clé que le résultat de la mise à jour ne contient jamais.
- Une reprise dont la restauration échoue garde son point de restauration : il est retenu
  (7 jours au plus, comme après un rollback automatique manqué) au lieu de garder sa date
  d'expiration, et la purge ne le supprime plus. Il reste disponible pour remettre l'ancienne
  version à la main. Une reprise dont la restauration réussit n'est plus consignée
  `recovery_failed` quand la rétention du point échoue ensuite.
- Tout résultat `recovery_failed` dit ce qu'est devenue l'extension : nouveau champ
  `reactivation` (`reactivated`, `left_inactive_load_error` : son chargement a levé une erreur,
  `left_inactive_already_loaded` : son code était déjà chargé dans la requête, impossible de
  vérifier, `left_inactive_invalid` : WordPress a refusé de l'activer, `left_inactive_as_before` :
  inactive avant la mise à jour). À l'abandon d'une reprise (3 reprises inachevées), le détail,
  consigné avant l'essai de réactivation (il disait seulement « reactivated only if it loads
  without error »), est complété après l'essai avec la cause exacte et l'action à mener. Une
  reprise manquée sur une extension inactive avant la mise à jour le dit aussi (« the plugin was
  inactive before the update and stays inactive… »). Après toute restauration manquée, une
  extension que le bac à sable d'activation a rallumée n'est plus signalée par l'erreur brute :
  l'erreur dit qu'elle a été réactivée, que ses fichiers ne sont peut-être pas ceux du point, et
  quoi faire (« the plugin was reactivated: it loads without error, but… »). Une extension que
  WordPress a refusé d'activer avant de la charger (fichier principal introuvable, en-tête
  illisible, exigences non remplies) n'est plus présentée comme ne se chargeant pas
  (« WordPress refused to activate it before loading it… »).
- Une commande referme tous les tampons de sortie qu'elle a ouverts, même après une exception.
  Une exception levée par `upgrader_process_complete` saute la fin de la skin silencieuse de
  WordPress, dont le tampon restait ouvert. La commande ne refermait qu'un niveau : elle prenait
  celui de la skin pour le sien et laissait le sien ouvert, vidé en fin de requête ; un texte
  écrit là par du code tiers pouvait précéder le JSON de la réponse. Tous les niveaux ouverts
  pendant la commande sont désormais refermés (jamais un niveau ouvert avant elle), et leur
  contenu remonte dans `stray_output`, dans l'ordre d'écriture.
- Après un rollback, la version retirée est bloquée pour les mises à jour automatiques de
  WordPress jusqu'à la version suivante.
- Le plugin ne se rollback jamais lui-même. La capacité `restore_points` n'est annoncée dans
  l'inventaire que si le système de fichiers est en accès direct et qu'une bibliothèque zip existe.
- Limite connue : WordPress peut envoyer son e-mail « erreur critique » avant le rollback
  automatique (au plus une fois par jour).

#### Repli wordpress.org et empreinte (`source_sha256`)

Si le point local a disparu, `rollback_plugin` peut retélécharger la version depuis `source_url`
(HTTPS, hôte `downloads.wordpress.org` seulement, filtre `g2rd_connector_restore_source_hosts`).
Deux empreintes distinctes, à ne jamais confondre :

- `expected_sha256` : empreinte du zip du **point local** ; elle ne sert qu'à cette branche, même
  quand elle arrive dans la même commande que `source_url`.
- `source_sha256` : empreinte attendue de l'**archive téléchargée** (64 caractères hexadécimaux,
  casse et espaces autour ignorés). Différente : `rollback_failed_integrity` avec `via: download`,
  avant toute écriture (extension ni déplacée ni désactivée, fichier temporaire supprimé). Mal
  formée : même refus, sans téléchargement.

Sans `source_sha256` (managers actuels), l'archive est installée comme avant, mais le résultat le
dit (`source_integrity: unverified`, `source_sha256_actual`) et le site garde une trace bornée dans
l'option `g2rd_connector_unverified_downloads` (sans autoload : compteur et dernier cas), exposée
dans les données de la page d'administration (`unverifiedDownloads`). L'action
`g2rd_connector_rollback_source_unverified` reçoit `( $file, $url, $sha256 )`. En succès vérifié :
`source_integrity: verified`. Un échec d'intégrité porte désormais `via` (`restore_point` ou
`download`).

### Connexion directe depuis G2RD WP Manager

Le bouton « Se connecter à WordPress » du manager ouvre un onglet sur
`/wp-admin/admin-ajax.php?action=g2rd_login&ticket=…`. Le ticket est fabriqué par le manager
au moment du clic (aucun appel du manager vers le site) :
`v1.<charge base64url>.<signature base64url>`, signature HMAC-SHA256 avec une clé dérivée du
SiteToken et du contexte `g2rd-login-v1` (distinct de celui des commandes), charge
`{s, u, e, n, a}` = site, compte WordPress, expiration (60 s), nonce, utilisateur du manager.

Contrôles, dans l'ordre : forme et signature (temps constant) ; site ; expiration (30 s de
tolérance d'horloge, 90 s d'avance au plus) ; usage unique (option `g2rd_login_used_<nonce>`,
purgée au-delà de 10 minutes par le cron local, deux fois par jour — la validation n'en dépend
pas : l'expiration est contrôlée avant l'usage unique) ; case « Autoriser la connexion directe
depuis G2RD » (absente = cochée) ; le compte existe et a toujours `manage_options`.

Si tout passe, la session est ouverte **sans déclencher `wp_login`** (une extension de double
authentification du site redemanderait un code ; la double authentification est exigée côté
manager), avec `no-cache` et `Referrer-Policy: no-referrer`, puis redirection vers le tableau de
bord. Le connecteur envoie l'événement `direct_login` (`user_login`, `wp_user_id`,
`manager_user_id`) après la réponse, si les événements sont activés. Sinon : page WordPress en
403 avec un message explicite. Le lien vers la page de connexion n'y figure que si le ticket est
authentique (signature valide : autre site, expiré, en avance, déjà utilisé, case décochée,
compte sans droits). Sans ticket, ou avec un ticket mal formé ou mal signé, aucun lien : sur un
site à connexion masquée (WPS Hide Login, Solid Security…), `wp_login_url()` rend l'adresse
cachée, qu'un visiteur anonyme ne doit pas pouvoir obtenir par ce point d'entrée.

Le snapshot remonte `site.login_url` (`wp_login_url()`, ce qui détecte une connexion déplacée),
`site.direct_login_enabled`, `site.admins` (50 administrateurs au plus : identifiant,
identifiant de connexion, e-mail, date de création) et la capacité `direct_login`. Les vecteurs
de test du ticket (`tests/fixtures/direct-login-ticket-vectors.json`) sont une copie exacte de
ceux du manager.

### Commandes en arrière-plan (1.15)

Le CDN de l'hébergeur renvoie une requête restée environ 60 s sans réponse : une longue mise à
jour passée par `/command` pouvait ainsi s'exécuter deux fois. La plateforme peut désormais
confier une commande longue au site sous un **numéro qu'elle a tiré** (`command_id`, 128 bits,
32 caractères hexadécimaux minuscules). Le site l'enregistre, répond « reçu » (202) en une à deux
secondes, termine la réponse (`litespeed_finish_request()`, à défaut `fastcgi_finish_request()`),
puis exécute la commande **dans le même processus**, par `CommandExecutor::run()` tel quel :
même contexte REST, mêmes filets qu'avec `/command`. La plateforme lit ensuite l'état et le
résultat par des requêtes signées courtes. Un renvoi du même numéro ne déclenche jamais une
seconde exécution.

Les deux routes sont enregistrées dans les mêmes conditions que `/command` (commandes à distance
permises), sous l'en-tête anti-cache de tout l'espace `g2rd/v1`. Commandes à distance décochées
dans la page d'administration : les deux routes disparaissent, lecture comprise (404
`rest_no_route`, comme `/command`) ; la plateforme ne doit pas en conclure qu'une exécution déjà
acceptée n'a pas eu lieu (celle qui tourne déjà n'est pas arrêtée : elle vit dans le processus
de son acceptation). La constante d'arrêt, elle, laisse la lecture possible (voir « Constantes
de `wp-config.php` »). Chaque refus porte un code
stable `g2rd_connector_<code>` et un message en français (quoi, cause probable, action) ; la
plateforme rédige ses propres phrases FR/EN à partir du code.

**Accès : jeton et signature, toujours.** Les deux routes exigent le SiteToken
(`Authorization: Bearer` ou `X-G2RD-Token`) **et** une signature v1 valide, quelle que soit la
politique du site (`report` ou `required`) : il n'existe aucun ancien appelant à ménager. Les
refus d'accès, par statut :

- jeton absent : 401 `g2rd_connector_missing_token` ;
- jeton faux : 403 `g2rd_connector_invalid_token` ;
- toute erreur de signature : 401 `g2rd_connector_<code>`, avec les codes de la file du cron
  (`signature_missing`, `signature_invalid`, `clock_skew`, `signature_replayed`,
  `nonce_store_full`, `token_unavailable`, `signature_error`), rejeu d'une lecture compris
  (`signature_replayed`) ; quand l'horloge est en cause (`clock_skew`), la réponse porte aussi
  `server_time`, l'heure du site en secondes Unix.

La signature lie la méthode, la route (numéro compris, pour la lecture) et le corps (numéro et
commande compris, pour l'acceptation) : une acceptation signée pour un numéro ne sert ni pour un
autre, ni pour une lecture. Seul écart : la copie à l'identique d'une acceptation (même nonce,
signature valide : le CDN qui rejoue un `POST`) passe l'authentification, mais ne reçoit que
l'état d'une commande déjà reçue sous ce numéro ; si le numéro est inconnu, elle reçoit 401
`g2rd_connector_signature_replayed`. Dans les deux cas, elle ne déclenche rien. La copie d'une
lecture est refusée (401).

**`POST /wp-json/g2rd/v1/command-runs` : acceptation.** Corps
`{"command_id": "<32 hex>", "command": "<commande>", "payload": {…}}`, 16 Ko au plus ; la charge
est celle de `/command` pour chaque commande.

- Commandes admises : `update_plugin`, `update_theme`, `update_core`, `update_translations`,
  `rollback_plugin`, `rollback_core`, `optimize_database`, `delete_spam_comments`, `delete_post_revisions`,
  `empty_trashed_posts`, `delete_expired_transients`, `install_plugin_url`, `install_theme_url`, et la
  sonde `async_probe` (ci-dessous).
- Commandes instantanées, refusées ici : elles restent sur `/command` (`clear_cache`,
  `check_updates`, `delete_restore_point`, `set_signature_policy`, `set_php_errors_capture`,
  `get_release_notes`).

| Situation à l'arrivée | Réponse | Exécution |
| --- | --- | --- |
| Numéro inconnu, site libre | 202 `{command_id, state: "accepted", accepted_at, poll_after_seconds: 2, served_at}` | une fois, après la réponse |
| Numéro inconnu, site occupé | 409 `g2rd_connector_site_busy` (`busy_with`, `busy_since`) ; rien n'est enregistré | non ; la plateforme réessaie plus tard, sous un nouveau numéro |
| Numéro connu, même corps, octet pour octet (empreinte SHA-256 du corps brut) | 200 : l'état et les dates, `duplicate: true`, jamais le résultat | non |
| Numéro connu, autre corps | 409 `g2rd_connector_command_id_conflict` | non |
| Copie d'une acceptation déjà reçue (même nonce) | 200 `duplicate` si le numéro est connu, 401 `g2rd_connector_signature_replayed` sinon | non |
| Constante d'arrêt posée, numéro inconnu | 503 `g2rd_connector_async_disabled` | non ; la plateforme repasse par `/command` |
| Corps de plus de 16 Ko | 413 `g2rd_connector_body_too_large`, avant que WordPress ne décode le JSON (filtre `rest_pre_dispatch`, priorité 5) | non |
| Numéro mal formé ; commande inconnue ou instantanée ; charge qui n'est pas un objet | 400 `g2rd_connector_invalid_command_id`, `g2rd_connector_command_not_async`, `g2rd_connector_invalid_payload` | non |
| Même numéro et même corps reçus au même instant par une autre requête (envoi simultané) | 200 `duplicate` dès que l'autre requête a enregistré le numéro (relu pendant 1,5 s au plus) | non par cette demande ; une seule exécution, celle de l'autre requête |
| Base de données qui refuse une lecture ou une écriture ; même numéro en cours de réception par une autre requête et toujours pas enregistré après 1,5 s ; requête d'acceptation morte avant l'enregistrement : 500 jusqu'à la reprise du créneau (600 s) | 500 `g2rd_connector_store_unavailable`, `g2rd_connector_acceptance_in_progress` | non par cette demande ; la plateforme vérifie le numéro |

Un numéro connu est traité avant la constante d'arrêt : le renvoi d'une commande déjà acceptée
reçoit son état, jamais 503. Sinon, la plateforme croirait la commande jamais partie et la
relancerait par `/command` : elle s'exécuterait deux fois.

Cas limite : la requête qui a pris le créneau meurt avant d'écrire l'enregistrement (processus
tué, erreur fatale). Rien ne paraîtra : jusqu'à ce que le créneau ait 600 s de silence, chaque
renvoi du même numéro occupe un processus PHP pendant l'attente (1,5 s) puis reçoit 500
`g2rd_connector_acceptance_in_progress`, et un autre numéro reçoit 409 `g2rd_connector_site_busy`.
La prise suivante reprend alors le créneau : le renvoi du même numéro reçoit 202, et la commande,
jamais enregistrée donc jamais exécutée, l'est une fois.

L'empreinte porte sur les octets bruts du corps, pas sur le JSON décodé : pour renvoyer un
numéro, la plateforme renvoie le corps envoyé la première fois, sans le réencoder. Un corps
réencodé autrement (ordre des clés, échappement de `/` ou des caractères non ASCII) reçoit 409
`g2rd_connector_command_id_conflict`, pas `duplicate`.

**`GET /wp-json/g2rd/v1/command-runs/<numéro>` : lecture.** Signée sur la route REST, numéro
compris, corps vide. Réponse 200
`{command_id, command, state, accepted_at, started_at, alive_at, finished_at, step?, outcome?, interruption?, served_at}`,
dates en ISO 8601 UTC :

- `step` : étape de la transaction d'une mise à jour protégée, quand il y en a une ;
- `outcome` : seulement pour `done` ou `failed`, de la forme de la réponse de `/command`
  (`{command, status, result, error, at, stray_output?}`, sans `signature_check`) ;
- `interruption` : `{reason, error, recovery}`, cause de l'interruption (`fatal_error`,
  `script_exit`, `no_sign_of_life`), message, et résultat de reprise de l'extension s'il existe ;
  gardé après un résultat tardif ;
- `served_at` : heure de la réponse, pour que la plateforme écarte une réponse figée par un cache.

Numéro inconnu : 404 `g2rd_connector_run_unknown`, distincte de la 404 `rest_no_route` que rend
un connecteur sans la route. Numéro mal formé : 400 `g2rd_connector_invalid_command_id` (motif
de route large, volontairement : jamais une `rest_no_route` prise à tort pour un connecteur trop
ancien). Base qui refuse la lecture : 500 `g2rd_connector_store_unavailable`, jamais
« inconnu ». La lecture ne fait qu'un ramassage léger (le numéro lu, puis l'exécution qui tient
le créneau) et une relecture : ni inventaire, ni requête sortante.

**États.**

| État | Sens | Suivant possible |
| --- | --- | --- |
| `accepted` | enregistrée, pas encore démarrée | `running`, `abandoned` |
| `running` | en cours ; `alive_at` rafraîchi à chaque étape connue | `done`, `failed`, `interrupted` |
| `done` | la commande a rendu un résultat (le 200 de `/command`) | — |
| `failed` | la commande a rendu une erreur (le 500 de `/command`) | — |
| `interrupted` | processus mort en route, ou muet plus de 10 min : le travail est peut-être partiel | `done`, `failed` (résultat tardif) |
| `abandoned` | acceptée mais jamais démarrée : rien n'a été modifié | — |

- **Signe de vie** : crochets du programme de mise à jour de WordPress (`upgrader_pre_download`,
  `upgrader_pre_install`, `upgrader_post_install`, `upgrader_process_complete`), chaque table
  optimisée (action `g2rd_connector_command_progress`), chaque étape de la transaction d'une
  mise à jour protégée (action `g2rd_connector_update_txn_progress`, enregistrée dans `step`).
  Une écriture toutes les 5 s au plus, une étape nouvelle sans attendre. Les écouteurs ne sont
  branchés que pendant une exécution, ne lèvent jamais et rendent la valeur des filtres
  inchangée.
- **Ramassage**, à chaque acceptation (200 exécutions non terminées examinées au plus) et à
  chaque lecture : `accepted` depuis plus de 120 s devient `abandoned` ; `running` sans signe de
  vie depuis plus de 600 s devient `interrupted` (`no_sign_of_life`). Écritures
  conditionnelles : une exécution est soit démarrée, soit abandonnée, jamais les deux. Une
  exécution déclarée interrompue qui était en réalité vivante (étape de plus de 10 minutes) écrit
  quand même son résultat à sa fin.
- **Dernier filet** : une erreur fatale, un délai PHP dépassé ou un `exit` d'une extension
  pendant la commande laissent d'abord passer les filets existants (reprise de la transaction,
  puis réactivation de l'extension). Un dernier filet passe après eux : il déclare l'exécution
  `interrupted` (`fatal_error`, avec le message, le fichier et la ligne de l'erreur, ou
  `script_exit`) et y joint le résultat de reprise consigné pour cette extension depuis le
  démarrage. Le travail lui-même ne passe jamais par une fonction d'arrêt.
- Le site ne relance jamais rien de lui-même : une commande abandonnée n'est relancée que par la
  plateforme, sous un nouveau numéro.

**Une exécution à la fois par site.** Le créneau `g2rd_cmdrun_slot` (JSON, non autochargé) dit
quelle exécution tourne, depuis quand, et son dernier signe de vie. Le site est occupé (409
`site_busy`) si une exécution vivante le tient, ou, pour `update_plugin` et `rollback_plugin`, si
une mise à jour protégée ou sa reprise par le cron est en cours (`busy_with` nul). Un créneau
resté 600 s sans signe de vie est repris. `UpdateTransaction` garde, inchangé, son rôle de verrou
des fichiers d'une extension.

Limite connue, en multisite : le créneau est propre à chaque site du réseau (table des options du
site), comme la transaction (`g2rd_update_txn`), alors que le cœur, les extensions, les thèmes et
les traductions sont des fichiers partagés par tout le réseau. Deux sites d'un même réseau suivis
séparément par la plateforme peuvent donc mettre à jour les mêmes fichiers en même temps
(`update_core` ou `update_theme` lancés sur chacun). Ce n'est pas une régression : la transaction
a la même portée. Un créneau valable pour tout le réseau (rangé dans les métadonnées du réseau)
n'est pas fait ; ce choix reste à trancher.

**Après la réponse.** Le filtre `rest_pre_serve_request` (priorité 1000 : les filtres qui posent
des en-têtes, dont `rest_send_cors_headers()`, passent avant) écrit lui-même le JSON de la
réponse 202, vide les tampons de sortie, appelle la fonction de fin, puis exécute la commande ;
`ignore_user_abort( true )` garde le processus en vie si le client ferme la connexion. Seule la
réponse 202 de cette exécution la démarre : si une autre extension l'a remplacée (pare-feu qui
rend 401 ou 403…), rien ne démarre : l'exécution reste acceptée, puis le ramassage la déclare
abandonnée passé 120 s, et rien n'a été modifié. Fonction de fin inopérante : la commande
s'exécute quand même, la réponse ne part qu'à la fin, et un renvoi du CDN reçoit `duplicate` :
plus lent, toujours une seule exécution. Hors de ces routes, les filtres `rest_pre_dispatch` et
`rest_pre_serve_request` rendent leur valeur sans rien lire et ne lèvent jamais.

**Capacité `async_commands`.** L'inventaire (`capabilities` de `/snapshot`) l'annonce quand trois
conditions sont réunies : commandes à distance permises, `litespeed_finish_request()` ou
`fastcgi_finish_request()` présente, constante d'arrêt absente. Sinon (Apache + mod_php par
exemple), la plateforme garde le mode actuel, `/command`, pour ce site : pas de repli par
WP-Cron. Les routes restent enregistrées sans fonction de fin, pour relire les exécutions passées
après un changement de serveur.

**Constantes de `wp-config.php`.**

- `define( 'G2RD_CONNECTOR_DISABLE_ASYNC_COMMANDS', true );` coupe l'exécution en arrière-plan
  sur ce site sans désinstaller le connecteur : la capacité disparaît à la synchronisation
  suivante, tout numéro neuf reçoit 503 `g2rd_connector_async_disabled` (rien n'est exécuté), et
  la plateforme repasse par `/command`. Un numéro déjà reçu reçoit toujours son état ; la lecture
  des exécutions reste possible.
- `define( 'G2RD_CONNECTOR_ASYNC_PROBE', true );` allume la sonde de diagnostic `async_probe`,
  éteinte sans elle (commande alors inconnue : 400 `g2rd_connector_command_not_async`). Elle
  n'est admise que par la route d'acceptation (ni `/command`, ni la file du cron), avec la charge
  `{"seconds": N}`, N de 10 à 600 par pas de 10 : elle attend par pas de 10 s en donnant signe de
  vie, ne touche à rien sur le site, et rend `{requested, slept, started_at, finished_at}`. Elle
  sert à prouver, sur l'hébergement réel, que le processus vit après la réponse au-delà des 60 s
  du CDN.

**Stockage, bornes, conservation.** Une option par exécution, `g2rd_cmdrun_<numéro>` (JSON, non
autochargée) : création par `INSERT IGNORE`, changement d'état par `UPDATE` conditionnel sur la
valeur relue, lectures en SQL direct (jamais servies par un cache d'objets persistant).
Enregistrement de 64 Ko au plus, mesurés sur le JSON que sert la lecture : au-delà, la sortie
parasite part d'abord, puis les entrées les plus volumineuses du résultat et du résultat de
reprise, marqués `result_truncated` ou `recovery_truncated` ; l'état, le statut et les dates
restent. Erreur et étape de 2 Ko, sortie parasite de 500 caractères. Une exécution terminée est
gardée **7 jours**, 200 enregistrements au plus (les exécutions terminées les plus anciennes
partent d'abord) ; une exécution non terminée n'est jamais purgée. Purge sur la tâche
biquotidienne des points de restauration (500 suppressions au plus) et à chaque acceptation (20
au plus). Tout est retiré à la désinstallation, créneau compris, sur chaque site d'un réseau
multisite.

**Données.** Le site n'envoie rien de lui-même : la plateforme lit. Le résultat (`outcome`) est
celui que `/command` rend déjà. La lecture y ajoute seulement l'état, les dates, l'étape d'une
mise à jour protégée et, après une interruption, sa cause (pour une erreur fatale de PHP : son
message, son fichier et sa ligne) et le résultat de reprise, déjà remonté par l'inventaire
(`pending_outcomes`). Les enregistrements ne sont lus que par la route signée : ni autochargés,
ni exposés dans l'inventaire ou la page d'administration. Ni le jeton, ni le nonce, ni le corps
ne sont écrits au journal PHP du site.

**Compatibilité.** `/command`, `CommandController`, la file tirée par le battement de cœur et le
comportement de `CommandExecutor` ne changent pas ; la politique de signature régit toujours
`/command`. Le code existant reçoit seulement deux actions de signe de vie
(`UpdateTransaction::step()` et `touch()`, puis chaque table de
`CommandExecutor::optimize_database()`), sans effet tant que personne ne les écoute. Rien ne
change pour un site tant que la plateforme n'active pas ce mode.

## Charge sur le serveur

Les sites clients partagent souvent un même serveur mutualisé : ce que le connecteur fait sur
chacun s'additionne.

- **Tâches planifiées réparties au hasard** : la découverte des mises à jour et la purge des
  points de restauration partent à une heure tirée au hasard dans leur intervalle de 12 h
  (`Cron\Phase`), au lieu d'un décalage fixe après le premier démarrage suivant la mise à jour du
  connecteur — WordPress gardant ensuite cette phase, tous les sites mis à jour ensemble les
  lançaient à la même minute (purge à :33, découverte à 02:05 et 14:05 UTC, mesuré le
  11/10/2026). Les tâches déjà planifiées sont re-phasées une seule fois (option autochargée
  `g2rd_connector_cron_phase`, retirée à la désinstallation) ; un retrait refusé par WordPress
  laisse la tâche à sa date, jamais en double. Le heartbeat horaire n'est pas re-phasé : planifié
  à l'enrôlement (premier battement une minute après), sa phase suit l'heure d'enrôlement de
  chaque site, et un battement déjà planifié garde sa date. Cette tâche horaire est branchée dès
  que le signe de vie **ou** les commandes à distance sont actifs : la file des commandes est
  relevée même signe de vie coupé, sans envoyer de signe de vie. Si elle a disparu (une
  désactivation du connecteur la retire, et ni la réactivation ni le démarrage ne la remettaient :
  plus de signe de vie ni de relevé de la file jusqu'à un nouvel enrôlement), elle est **réparée
  au démarrage** suivant d'un site enrôlé, à une minute tirée au hasard dans l'heure
  (`Cron\Phase`) : après une mise à jour du connecteur, les sites ne repartent pas tous à la même
  minute. Coût à chaque démarrage : une lecture du tableau des tâches planifiées, déjà en mémoire.
- **Mesure de l'environnement** (bloc `environment` du snapshot). Ce que le serveur permet
  (extensions natives, mode d'exécution de PHP, disponibilité d'`exec` — lue, jamais appelée —,
  limites de mémoire et de durée, espace disque) est lu à chaque snapshot, dans la requête web
  servie à la plateforme (le PHP en ligne de commande peut différer : chez Hostinger, `sodium` y
  manque), en quelques appels de fonction, sans parcours de fichiers ni requête SQL. L'espace
  disque est celui du volume vu par PHP : sur un hébergement mutualisé, le disque du serveur, pas
  le quota du compte. Les volumes (taille de `wp-content`, des médias, et de la base par
  `SHOW TABLE STATUS` sur le préfixe de l'installation) sont mesurés en tâche de fond, sur la
  tâche biquotidienne de la purge (`Environment\SizeReport`, aucune nouvelle tâche planifiée) ; le
  snapshot ne lit que leur cache, une lecture d'option :
  - **garde de 20 h** : aucune tentative moins de 20 h après la précédente, réussie ou non. La
    tâche passant toutes les 12 h, un passage sur deux mesure : le cache a 24 h en régime normal,
    davantage seulement si WP-Cron ne passe pas (un site dont WP-Cron ne passe jamais reste
    `pending`) ;
  - **bornes** : 5 s et 100 000 entrées (fichiers et liens) par défaut, un seul budget pour
    `wp-content` et les médias ; filtres `g2rd_connector_environment_scan_seconds` (ramené entre 1
    et 20 s) et `g2rd_connector_environment_scan_entries` (entre 1 000 et 500 000). Borne
    atteinte : `partial`, et les valeurs sont un minimum. Parcours en flux, métadonnées seules
    (contenu des fichiers jamais lu), liens symboliques **jamais suivis** (un lien vers le
    dossier d'un autre site du même compte n'est pas parcouru), racine du système de fichiers
    jamais parcourue ;
  - **verrou** `GET_LOCK` non bloquant de but `env` (`Support\MysqlLock`, nom haché, commun au
    réseau) : tenu ailleurs, l'autre processus mesure et celui-ci ne fait rien ; `GET_LOCK`
    indisponible (fonction refusée par l'hébergeur, cluster Galera), mesure sans verrou, sous la
    même garde de 20 h ;
  - **tentative ratée** (en pratique, `wp-content` impossible à ouvrir) : `failed`, avec les
    valeurs et la date de la dernière mesure réussie s'il y en a une. La tentative est notée avant
    de mesurer : une mesure tuée par le serveur (délai, mémoire) n'est pas relancée avant 20 h, et
    le snapshot la lit `failed` après 10 minutes sans résultat ;
  - **multisite** : une seule mesure pour le réseau (`wp-content` et la base sont communs) ; les
    médias sont ceux du site principal, qui contiennent `uploads/sites/N` des autres blogs.
    Limite : sur un réseau d'avant WordPress 3.5 (médias dans `wp-content/blogs.dir`), les médias
    des blogs secondaires sont comptés dans `wp_content_bytes`, pas dans `uploads_bytes` ;
  - option de réseau non autochargée `g2rd_connector_environment` (`{at, attempted_at, sizes}` :
    des totaux, un statut et des dates, aucun chemin ni nom de fichier), retirée à la
    désinstallation.
- **Inventaire allégé, mêmes données** (`GET /snapshot`). Chaque synchronisation vidait tout le
  cache objet du site (`wp_cache_flush()`), forçait trois appels à wordpress.org (cœur,
  extensions, thèmes, transients détruits d'abord) et relançait cinq requêtes de santé de la
  base, dont un `SHOW TABLE STATUS`. Désormais :
  - seul ce que l'inventaire relit est invalidé : liste des extensions (`plugins`/`plugins`),
    cache des thèmes (`wp_clean_themes_cache( false )`), options autochargées (`alloptions`,
    dont `active_plugins` et le thème actif) ;
  - un transient de mise à jour n'est gardé, sans appel, que s'il a été vérifié ET que
    wordpress.org y a réellement répondu il y a moins de 3 h
    (`PremiumUpdatesBridge::UPDATE_CHECK_MAX_AGE`), et qu'il couvre les extensions et thèmes
    installés (chacun présent dans `checked`, à la même version : une extension copiée ou mise à
    jour hors de WordPress le rend périmé, comme pour `wp_update_plugins()`). Le cœur doit en
    plus avoir été vérifié pour la version installée. Sinon (ou s'il manque), il est rafraîchi.
    `last_checked` seul ne suffit pas : WordPress l'écrit dans le transient existant AVANT
    d'appeler wordpress.org, et l'y laisse quand l'appel échoue — anciennes données sous une
    date toute neuve. Le connecteur note donc l'heure de chaque réponse 200 de api.wordpress.org
    aux trois vérifications (`Updates\WporgAnswers`, action `http_api_debug`, option de réseau
    non autochargée `g2rd_connector_wporg_answers`, une écriture par vérification réussie,
    retirée à la désinstallation), si son code est exactement l'entier 200 (comme
    `update.php`) et son corps du JSON qui porte les données de la
    vérification (`offers`, `plugins` ou `themes`) : après un 200 au corps HTML (page de défi
    d'un CDN), WordPress écrit un transient vide, qui ne doit pas passer pour frais. La
    réponse reste en attente en mémoire et n'est notée que si WordPress écrit ensuite, dans la
    même requête PHP, le transient qui la porte (filtre `pre_set_site_transient_{$transient}`
    puis action `set_site_transient_{$transient}`, ou réécriture identique) : un 200 que
    WordPress n'écrit pas (filtre `http_response` qui le transforme, appel d'update-check fait
    par une autre extension) ne compte pas, et l'écriture de `last_checked` d'avant l'appel ne
    note jamais rien. Une requête court-circuitée par un filtre `pre_http_request` compte aussi :
    sur les sites hébergés chez Hostinger, le mu-plugin `hostinger-auto-updates.php` refait
    chaque requête vers api.wordpress.org vers son proxy (wpapi.hostinger.io par défaut) et rend
    la réponse du proxy à WordPress sans action `http_api_debug` pour l'adresse d'origine — en
    1.14.0-rc.1, rien n'y était donc noté (pilote g2rd.fr, 16/10/2026). Le connecteur observe la
    valeur finale de `pre_http_request` (filtre branché en dernier, valeur rendue telle quelle),
    celle que WordPress utilise : quand l'adresse d'ORIGINE est exactement l'une des trois
    vérifications, elle compte comme la réponse, quel que soit l'hôte qui l'a servie, avec les
    mêmes règles (en attente jusqu'à l'écriture du transient qui la porte, une écriture par
    vérification réussie) ; la requête imbriquée vers le proxy n'est pas comptée. Sans
    réponse notée (connecteur tout juste mis à jour,
    wordpress.org ou son proxy injoignable), l'inventaire rafraîchit à chaque fois, comme avant. La commande
    `check_updates` (« Vérifier les MAJ ») force toujours. Contrepartie : une version publiée
    sur wordpress.org dans les 3 h qui précèdent une synchronisation, après la dernière
    vérification répondue, peut n'apparaître qu'à la synchronisation suivante, jusqu'à un
    intervalle de synchronisation (environ 7 h) plus tard qu'avant ; pire cas, environ 10 h
    après sa publication au lieu d'environ 7 h. « Vérifier les MAJ » force toujours le
    rafraîchissement. Les mises à jour des updaters tiers
    absents du contexte REST restent annoncées (rejeu de la capture). Une vérification du cœur
    en échec garde la dernière réponse connue au lieu d'un transient vide ;
  - `db_health` est calculé au plus une fois par jour (`Rest\DbHealth`, option non autochargée
    `g2rd_connector_db_health`, oubliée après chaque commande de nettoyage de la base, retirée à
    la désinstallation, sur chaque blog en multisite) ; `collected_at` donne la date de ce calcul.
    Un calcul dont une requête a échoué n'est pas gardé. **Plateforme : G2RD WP Manager 1.60.0
    ou plus récent** pour afficher la vraie date des compteurs : elle lit `collected_at` (date
    ISO 8601 bornée à maintenant, repli sur l'heure de la synchronisation). Une plateforme plus
    ancienne ignore ce champ et date les compteurs de l'heure de la synchronisation
    (« Mesuré il y a … ») : elle afficherait « mesuré il y a 2 minutes » pour des compteurs
    vieux de près de 24 h ;
  - l'OPcache n'est invalidé que pour les fichiers du connecteur : les versions des extensions
    et des thèmes sont lues dans les fichiers eux-mêmes (`get_file_data()`), que l'OPcache ne
    sert jamais.

  Les champs JSON sont inchangés.

## Sauvegardes chiffrées (éteintes par défaut)

`includes/Backup/` réalise les sauvegardes chiffrées de bout en bout : base et fichiers du site, chiffrés
sur le serveur avant d'en sortir (AES-256-GCM, une clé neuve par segment, scellée pour le service de clés de
G2RD), envoyés vers les URL de stockage que le manager fournit pour chaque sauvegarde. **Dormant par défaut** :
tant que la case « Sauvegardes chiffrées » des réglages est décochée, rien n'est créé, rien n'est envoyé, les
commandes `backup_*` sont refusées (`backup_disabled`) et le bloc `backup` du `/snapshot` reste au repos.
La porte des mises à jour est alors transparente (case décochée : aucune attente, aucun témoin écrit).

Le module compte `Backup/Keys/` (clé de signature du site, créée à la demande ; clé de site reçue du service de
clés), `Backup/State/` (état de la sauvegarde), `Backup/Gate/` (porte des mises à jour, témoin, verrou, second
filet), `Backup/Files/` (parcours reprenable), `Backup/Commands/` (commandes `backup_*`, refus à code stable) et
`Backup/Snapshot/` (bloc `backup` du `/snapshot` : clé publique de signature, état, issue de la dernière
sauvegarde ; jamais de clé secrète ni de nom de fichier). Seuls les fichiers de la liste fermée de
`tests/Backup/NoWiringTest.php` le citent hors de `includes/Backup/` (dont `uninstall.php`, qui retire à la
désinstallation les options `g2rd_backup_*` et les fichiers que le module a créés dans
`wp-content/g2rd-backups`, sans jamais toucher un fichier étranger). Données envoyées : voir
« External service » dans `readme.txt`.

Le lot 4-B ajoute le contenu d'un segment, toujours sans appelant hors de `includes/Backup/` :
`Backup/Payload/` (charge utile G2P1), `Backup/Content/` (dump de la base, archive des fichiers, journal du
manifeste, état local des incrémentales) et `Backup/Run/` (dossier de travail, découpage, producteur de
segment, finalisation de l'index). La clé de données d'un segment est tirée à neuf et n'est jamais écrite
ailleurs que scellée dans son en-tête ; le producteur ne reçoit que la clé publique du site. Mesures du lot
(débit, mémoire, dump de 100 000 lignes et de 300 lignes de 2 Mio sous 128 Mo) :
`docs/superpowers/mesures/2026-11-08-sauvegardes-module/`.

Multisite : une sauvegarde couvre toute l'installation (tables `base_prefix` de tous les blogs, fichiers
d'`ABSPATH`, clés et état rangés sur le site principal). Seul un super-administrateur, depuis le site
principal du réseau, peut donc les régler (`BackupSwitch::network_lock()`) : l'administrateur du site
principal, qui n'est pas propriétaire des autres blogs, ne les allume pas. Sur un site secondaire
(`BackupSwitch::secondary_site()`), même règle que la lecture du journal PHP partagé : les cases des
sauvegardes ne sont enregistrées ni par le panneau ni par la page de réglages PHP, elles s'affichent
décochées et désactivées avec une phrase qui dit quoi faire (`backup.lock`, `backup.lockMessage` dans
`BootData`), la capacité `encrypted_backup` n'est pas annoncée, les quatre commandes `backup_*` sont refusées
(`backup_disabled`) sans rien lire ni écrire, et le bloc `backup` du snapshot reste au repos (aucune
clé créée, ni état ni issue du réseau).

- `Backup/Crypto/` : les primitives. AES-256-GCM par OpenSSL (étiquette de 16 octets imposée),
  HKDF-SHA256, X25519 et Ed25519 par l'extension sodium ou, sans elle, par la copie de
  `sodium_compat` que livre WordPress (`wp-includes/sodium_compat`), choisie par
  `extension_loaded( 'sodium' )`. La vérification Ed25519 est stricte : ses cinq contrôles sont
  faits par le connecteur lui-même, avec le même code pour les deux moteurs. `SelfTest` est un
  autotest à valeurs connues.
- `Backup/Format/` : le format `G2BK v1`. En-tête de segment de 148 octets ; clé de données neuve
  pour chaque segment, scellée par HPKE (RFC 9180 : X25519, HKDF-SHA256, AES-256-GCM) vers la clé
  publique du site, jamais écrite ; écriture et lecture en flux, bloc par bloc (AES-256-GCM), sans
  jamais tenir le segment entier en mémoire ; index signé Ed25519 ; certificat de la clé de site.
  Les refus rendent des codes stables (`FormatError`) ; les phrases en français et en anglais
  viendront avec les commandes (phase 4).

Références, dans le dépôt de G2RD WP Manager : la spécification
(`docs/superpowers/specs/2026-10-04-sauvegardes-chiffrees-design.md`) et le format, qui fait foi à
l'octet (`docs/backup-format.md`). Les vecteurs partagés (`tests/fixtures/backup-format-vectors.json`)
sont une copie à l'octet de ceux de la plateforme. Seul son générateur Python indépendant
(`tools/backup-format-vectors/`) les produit : on les régénère par ce script, jamais à la main.

### Relevé de `sodium_compat`

Sans sodium natif, le connecteur calcule X25519 et Ed25519 avec la copie de `sodium_compat` que
livre WordPress, défauts compris. Les tests du groupe `sodium-compat` doivent donc tourner contre
cette copie-là. La dépendance de développement `paragonie/sodium_compat` est épinglée sur
**1.24.0**, la copie de WordPress 6.9.10 à 7.1.3 (tout le parc au 24/10/2026), et non sur la
dernière version publiée. L'avis PKSA-32g2-byr9-drtw qu'elle porte (contrôle du sous-groupe
principal inopérant, que le connecteur fait lui-même) est ignoré par `composer audit`
(`config.audit.ignore`) : en développement seulement, car `vendor/` n'est pas dans le ZIP.
`tests/Backup/Crypto/SodiumCompatCopieTest.php` échoue si la copie chargée n'est pas celle-là.

Dependabot ne prévient pas quand WordPress livre une autre copie au parc (1.24.1 ou plus, ou 2.x) :
il suit Packagist, pas WordPress. Il n'ignore plus que les montées majeures du paquet
(`.github/dependabot.yml`) : une PR de correctif (mineure, patch ou sécurité) fait échouer
`SodiumCompatCopieTest`. Elle rappelle ce relevé et ne se fusionne pas telle quelle. À chaque
nouvelle version majeure ou mineure de WordPress sur le parc :

1. relever les versions de WordPress des sites (lecture seule) ;
2. recalculer l'empreinte du `wp-includes/sodium_compat` du paquet officiel de WordPress (calcul
   décrit dans le docblock de `tests/Backup/Crypto/SodiumCompatCopieTest.php`) ;
3. si elle change, mettre à jour `EMPREINTE_PARC`, `EMPREINTES_CONNUES` et l'épinglage de
   `composer.json` ;
4. rejouer le groupe `sodium-compat` contre l'ancienne copie (variable `G2RD_SODIUM_COMPAT_COPIE`,
   commande donnée dans le même docblock).

La même règle est écrite dans le docblock de `SodiumCompatCopieTest`.

## Développement

```bash
composer install
composer run lint         # PHPCS WordPress Standards (+ sniffs Security, comme Plugin Check)
composer run analyse      # PHPStan level 6
composer run test         # PHPUnit + Brain Monkey (sans WordPress)
composer run ci           # les trois
npm ci && npm run start   # @wordpress/scripts en watch mode
```

Une version `X.Y.Z-rc.N` (commit `version: X.Y.Z-rc.N`) est publiée en **pré-release** : l'updater
des sites l'ignore, elle s'installe à la main sur les sites pilotes.

## License

GPL-2.0-or-later — voir [LICENSE](LICENSE).
