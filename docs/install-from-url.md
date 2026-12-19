# Installation d'une extension ou d'un thème par URL + SHA-256

Statut : conception du 19/12/2026, implémentée dans la branche `ajout/install-url`
(connecteur 1.19.0 envisagé, version non encore décidée).

## 1. Besoin

La plateforme (G2RD WP Manager) sait déjà demander l'installation d'une extension ou d'un
thème premium (absent de wordpress.org) à partir de l'URL d'une archive ZIP et de son
empreinte SHA-256. Côté plateforme, la fonction est livrée éteinte
(`INSTALL_FROM_URL_ENABLED=0`) en attendant le connecteur. Ce document décrit la partie
connecteur : les commandes `install_plugin_url` et `install_theme_url`.

## 2. Contrat de la commande

### 2.1 Transport et garde-fous

- Route `POST /wp-json/g2rd/v1/command` (comme `update_plugin`), jeton Bearer du site.
- Les deux commandes sont dans `CommandExecutor::SIGNED_ONLY` : une signature valide et jamais
  vue (anti-rejeu) est exigée quelle que soit la politique du site, par la route comme par la
  file du battement de cœur. Une requête non signée est refusée avant toute exécution.
- Elles sont aussi admises par la route en arrière-plan (`AsyncCommands::ADMITTED`), comme
  `update_plugin` : ce sont des commandes longues. La plateforme d'aujourd'hui les envoie par
  `/command` en synchrone.
- **Droits** (décision du 19/12/2026) : aucun utilisateur WordPress n'est connecté pendant une
  commande signée. Le droit d'installer est donc celui du **site**, `wp_is_file_mod_allowed()`
  (contexte `g2rd_install_from_url`, filtre `file_mod_allowed`) : il tient lieu des capacités
  `install_plugins` / `install_themes`, qui sont refusées à tous les utilisateurs dans les mêmes
  cas (`DISALLOW_FILE_MODS`). L'autorisation de la personne est contrôlée par la plateforme, qui
  signe la commande.
- **Porte des mises à jour** (décision du 19/12/2026) : les deux commandes sont dans la liste
  fermée `Backup\Gate\UpdateGate::COMMANDS`, avec `update_plugin` et les autres commandes qui
  changent le code. Une installation est traitée exactement comme une mise à jour vis-à-vis des
  sauvegardes, par les deux routes (`CommandExecutor::run()` et `CommandRunsController::accept()`) :
  - sauvegardes éteintes et aucune en cours : porte transparente (une lecture, rien d'autre) ;
  - copie de sauvegarde en cours (base ou fichiers) : elle est interrompue
    (`interrupted_by_update`) et l'installation passe ;
  - tranche de sauvegarde en train de tourner (verrou tenu, aucune mise à jour au témoin) : refus
    réessayable `backup_slice_running` avec `retry_after`, rien n'est téléchargé (§ 2.4).

  La porte ne **déclenche pas** de sauvegarde : elle fait céder une sauvegarde en cours, comme pour
  une mise à jour. Elle s'ouvre **avant le téléchargement** : le verrou est tenu pendant tout le
  téléchargement, et une copie en cours est interrompue même si l'installation est ensuite refusée
  (mauvaise empreinte, archive invalide…).

### 2.2 Charge utile (envoyée par `RemoteCommandClient::installPayload()`)

| Clé | Type | Obligatoire | Règle côté connecteur |
| --- | --- | --- | --- |
| `url` | chaîne | oui | `https` seulement, 2 048 caractères au plus, pas d'identifiants, port 443 ou absent, hôte non IP et non local, hôte dans la liste du connecteur (§ 3) |
| `sha256` | chaîne | oui | 64 caractères hexadécimaux (casse ignorée) |
| `max_bytes` | entier | non | ≥ 1 ; plafonné à 64 Mio (`InstallRequest::MAX_BYTES_CAP`) ; absent = le plafond |
| `slug` | chaîne | non | `[A-Za-z0-9][A-Za-z0-9._-]{0,99}` ; s'il est donné, le dossier racine de l'archive doit lui être égal |
| `activate` | booléen | non | `true` seulement active ; toute autre valeur = ne pas activer |
| `trusted_hosts` | liste de chaînes | non | **non envoyée aujourd'hui**. Si elle arrive, elle ne peut que restreindre la liste du connecteur (intersection), jamais l'élargir |

Le type (extension ou thème) vient du nom de la commande.

### 2.3 Réponse en cas de succès (`status: done`, HTTP 200)

```json
{
  "type": "plugin",
  "slug": "mon-extension",
  "file": "mon-extension/mon-extension.php",
  "version_after": "2.4.0",
  "sha256": "…64 hex…",
  "bytes": 1234567,
  "activate_requested": true,
  "activated": true,
  "activation": "reactivated"
}
```

Pour un thème, `stylesheet` remplace `file`. La plateforme lit `version_after`.
Une activation demandée qui échoue **ne fait pas échouer** la commande : l'installation a
eu lieu, et un nouvel essai tomberait sur « déjà installé ». `activated` vaut alors `false`
et `activation` donne la cause (`left_inactive_load_error`, `left_inactive_invalid`,
`theme_not_activated`).

### 2.4 Refus (`status: failed`, HTTP 500, `error` + `error_code`)

Chaque refus a un code stable (lettres minuscules et `_` seulement : la plateforme rejette
tout autre caractère, chiffres compris) et un message français « quoi, cause probable,
action », sans URL, jeton, chemin ni texte tiers non filtré.

| `error_code` | Quand | Rien n'est installé |
| --- | --- | --- |
| `install_invalid_request` | charge utile mal formée (URL, empreinte, taille, slug) | oui |
| `install_not_allowed` | modifications de fichiers interdites sur le site (`DISALLOW_FILE_MODS`), extension PHP `zip` absente | oui |
| `install_source_not_allowed` | schéma, identifiants, port, IP littérale, hôte hors liste, hôte résolu vers une adresse non publique, redirection vers une telle cible | oui |
| `install_download_failed` | erreur réseau, délai dépassé, réponse non 200, trop de redirections, hôte introuvable | oui |
| `install_too_large` | taille annoncée ou reçue supérieure à la limite | oui |
| `install_hash_mismatch` | SHA-256 du fichier reçu différent de l'empreinte attendue | oui |
| `install_archive_invalid` | archive illisible, vide, chemin absolu ou `..` (dans `__MACOSX/` aussi), plusieurs dossiers racine, fichier à la racine (`.DS_Store` compris), trop d'entrées ou trop volumineuse décompressée, dossier racine différent du `slug` | oui |
| `install_already_installed` | le dossier existe déjà (extension ou thème installé) : utiliser la mise à jour | oui |
| `install_failed` | WordPress a refusé ou raté l'installation (archive qui n'est pas une extension/un thème, copie en échec) | WordPress nettoie sa copie |
| `backup_slice_running` (+ `retry_after`) | porte des mises à jour : une tranche de sauvegarde tourne (§ 2.1). Code commun aux mises à jour (contrat `backup-refusal-v1.json`) ; HTTP 409 sur la route en arrière-plan | oui (rien téléchargé) |

À vérifier côté plateforme (non traité ici) : qu'elle réessaie `backup_slice_running` après
`retry_after` pour une installation comme pour une mise à jour.

### 2.5 Capacité annoncée

`install_from_url` dans `capabilities` de `/snapshot`, seulement si l'implémentation peut
fonctionner sur ce site : `ZipArchive` disponible et modifications de fichiers permises
(`wp_is_file_mod_allowed()`).

## 3. Liste des hôtes de confiance

La plateforme valide l'URL initiale contre `TRUSTED_INSTALL_HOSTS` mais **ne transmet pas sa
liste**. Le connecteur a donc la sienne, appliquée à l'URL initiale **et à chaque
redirection** (comparaison exacte, casse ignorée) :

`github.com`, `raw.githubusercontent.com`, `objects.githubusercontent.com`,
`release-assets.githubusercontent.com`, `codeload.github.com`.

Les deux derniers sont absents de la liste par défaut de la plateforme, mais nécessaires :
vérifié le 19/12/2026, un fichier joint à une release GitHub redirige vers
`release-assets.githubusercontent.com`, une archive de dépôt vers `codeload.github.com`.
Un site peut ajuster la liste par le filtre `g2rd_connector_install_source_hosts`
(même modèle que `g2rd_connector_restore_source_hosts`).

## 4. Déroulé

0. Porte des mises à jour (`UpdateGate`, § 2.1), avant tout le reste.
1. `InstallRequest::from_payload()` valide la charge utile (refus `install_invalid_request`).
2. `InstallFromUrlCommand` vérifie que le site permet l'installation (`install_not_allowed`).
3. `BoundedDownloader` télécharge vers un fichier temporaire créé par `wp_tempnam()` (dossier
   temporaire de WordPress) :
   - avant chaque requête, `SourcePolicy` valide l'URL et résout l'hôte (A et AAAA) : toute
     adresse non publique (privée, boucle locale, lien local dont 169.254.169.254, réservée,
     partagée 100.64/10) fait refuser ;
   - `wp_safe_remote_get()` avec `reject_unsafe_urls`, `redirection => 0`, `stream`,
     `decompress => false`, `limit_response_size = limite + 1` ; délai total de 90 s partagé
     entre les sauts (la plateforme attend 120 s en synchrone, installation comprise) ;
   - redirection (301, 302, 303, 307, 308) suivie à la main, 3 au plus, cible revalidée par les
     mêmes règles ;
   - `Content-Length` supérieur à la limite, ou fichier de plus de `limite` octets : refus.
     WordPress tronque à `limit_response_size` sans erreur : c'est l'octet de plus qui révèle
     le dépassement.
4. `PackageVerifier` compare le SHA-256 du fichier (`hash_equals`) **avant toute
   ouverture de l'archive**, puis contrôle l'archive : entrées confinées dans un seul dossier
   racine, ni chemin absolu, ni `..`, ni octet nul, 20 000 entrées et 512 Mio décompressés au
   plus, dossier racine conforme au `slug` demandé. Les entrées dont le nom brut commence par
   `__MACOSX/` (ajoutées par le Finder de macOS) sont ignorées pour le dossier racine, comme
   WordPress qui ne les extrait pas (même préfixe exact, casse comprise) ; elles passent tous les
   autres contrôles et comptent dans les limites. Un `.DS_Store` **dans** le dossier racine
   passe ; à la racine de l'archive il est refusé, car WordPress ne l'ignore pas : il verrait
   deux entrées et n'installerait pas le dossier.
5. `PackageInstaller` refuse si le dossier racine existe déjà, puis installe avec
   `Plugin_Upgrader::install()` / `Theme_Upgrader::install()` sur le **fichier local
   vérifié** (jamais l'URL distante), skin silencieuse, sans écrasement, sans vider le
   transient des mises à jour. Activation seulement si demandée : extension par
   `CommandExecutor::attempt_activation()` en mode **non silencieux** (première activation :
   ses crochets créent tables et options ; bac à sable de WordPress, jamais d'activation
   forcée), thème par `switch_theme()` seulement s'il existe, sans erreur (parent présent) et
   autorisé sur le site (multisite) ; sinon `theme_not_activated`.
6. Le fichier temporaire est supprimé dans un `finally` : succès, refus ou exception.

## 5. Menaces et parades

| Menace | Parade |
| --- | --- |
| Commande forgée ou rejouée | `SIGNED_ONLY` : signature HMAC + nonce anti-rejeu exigés ; jeton Bearer |
| Plateforme compromise qui vise un hôte quelconque | Liste d'hôtes propre au connecteur, revalidée à chaque saut. C'est une parade anti-SSRF, **pas une preuve de confiance** : n'importe quel dépôt GitHub y passe, et l'empreinte arrive par la même requête signée. La confiance dans le contenu repose sur la plateforme et sur la personne qui a saisi l'URL et l'empreinte |
| SSRF vers le réseau interne ou les métadonnées du nuage | Pas d'IP littérale ni d'hôte local ; résolution DNS A + AAAA et refus de toute adresse non publique ; `reject_unsafe_urls` en second rideau ; port 443 seul |
| Redirection vers une cible interdite | `redirection => 0` et suivi manuel avec revalidation complète |
| Archive modifiée en route ou chez l'hébergeur | SHA-256 comparé en temps constant avant toute extraction |
| Remplissage du disque, téléchargement sans fin | Limite stricte (64 Mio au plus), troncature par le transport, délai total 90 s |
| Archive piégée (zip slip) | Entrées confinées, un seul dossier racine, pas de `..` ni de chemin absolu ; WordPress extrait lui-même dans son dossier de travail |
| Bombe de décompression | 20 000 entrées et 512 Mio décompressés au plus (tailles déclarées par l'archive) |
| Écrasement d'une extension existante | Refus `install_already_installed`, et `overwrite_package => false` |
| Fuite de secrets (URL signée, jeton) | Ni l'URL ni ses paramètres dans les messages ni les journaux ; texte tiers filtré par `FilteredError` |
| Fichier temporaire oublié | Suppression dans un `finally` |
| Sauvegarde en cours pendant l'installation | Porte des mises à jour (`UpdateGate::COMMANDS`, § 2.1) : la copie en cours cède, une tranche en cours fait refuser `backup_slice_running` ; second filet `UpdateWatcher` (filtre `upgrader_pre_download`) |
| Activation qui casse la réponse | Activation seulement si demandée, dans le bac à sable de WordPress ; risque accepté, voir « Risques restants » |

### Risques restants (non traités)

- **Thème enfant dont le parent manque** : `Theme_Upgrader::install()` télécharge alors le parent
  depuis wordpress.org (`check_parent_theme_filter`), hors de l'empreinte SHA-256 et de la liste
  d'hôtes du connecteur. Source wordpress.org, celle de toutes les mises à jour ; le connecteur ne
  le bloque pas.
- **Système de fichiers non direct** : la capacité est annoncée, mais sans identifiants FTP dans
  `wp-config.php` l'upgrader échoue (`install_failed`), comme une mise à jour.
- **Activation non silencieuse** (gardée, décision du 19/12/2026) : à la première activation,
  les crochets de l'extension doivent tourner (création de tables et d'options), d'où le mode non
  silencieux. Un crochet qui appelle `exit` ou `die` pendant l'activation couperait la réponse :
  l'installation est faite, la plateforme ne reçoit pas le compte rendu. L'état d'activation dépend
  du crochet : `activate_plugin()` enregistre l'extension comme active **après**
  `activate_{extension}` (sortie là : extension inactive) et **avant** `activated_plugin` (sortie
  là : extension active). Le prochain inventaire fait foi ; un nouvel essai tomberait sur
  `install_already_installed`. La façon dont la plateforme rapporte une réponse coupée n'est pas
  vérifiée ici.

- **Réassociation DNS** entre la résolution du connecteur et celle de cURL (IPv6 comprise) :
  réduite par la liste d'hôtes (il faudrait contrôler le DNS d'un hôte GitHub) et par
  `reject_unsafe_urls`, pas éliminée (pas d'épinglage d'adresse).
- **Filtres tiers** sur `http_request_args`, `http_request_host_is_external` ou
  `pre_http_request` qui assoupliraient les protections de WordPress : le contrôle DNS du
  connecteur reste, pas `reject_unsafe_urls`.
- **Tailles déclarées** d'une archive mensongère : WordPress décompresse quand même ; la
  limite de 64 Mio compressés borne le risque.
- **Rejeu par le CDN** d'une requête de plus de ~60 s : la signature à usage unique fait
  refuser le doublon (`signature_replayed`), mais la plateforme attend jusqu'à 120 s en
  synchrone.
