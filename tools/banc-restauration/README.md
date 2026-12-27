# Banc de la restauration à blanc (plan M4, R2-11)

Banc **local seul** : tout tourne dans des conteneurs Docker sur le poste, avec un faux site WordPress.
Il ne touche, ne lit et n'installe rien sur un site réel ou de production. Aucun port n'est publié sur le
poste, aucune clé de production n'est utilisée : les clés sont des clés de TEST dérivées de libellés.

`tools/` est exclu du ZIP de release : rien de ce dossier n'est livré.

## Ce que le banc exerce

Le pilote `banc.php` joue le rôle de la plateforme (faux service de clés, orchestration des commandes
`backup_*` et `restore_*`) et appelle les vraies classes du connecteur (`BackupCommands::run`,
`SiteRestoreCommands::run`) contre un vrai stockage S3 (MinIO, bucket versionné) via un vrai WordPress.

Écarts au plan, voir `docs/essais/2027-01-restauration-r2/compte-rendu.md` : MinIO compilé depuis les
sources, service de clés en PHP (pas le service Node du manager), route REST signée non exercée.

## Garde de sécurité

`banc.php` refuse de tourner (message explicite, code 2) sauf si : `ABSPATH` existe, `G2RD_BANC_R2_11=1`,
l'environnement WordPress est `local` et l'hôte du site finit par `.banc.test`.

## Prérequis

Docker Desktop (Compose v2) et de la place disque : le scénario 12 avec une base de 1 Go en demande davantage (non chiffré ici).

## Mise en route

Depuis ce dossier (`tools/banc-restauration`), sous PowerShell :

```powershell
docker compose up -d --build base stockage devant autre site
# WordPress (une seule fois). Mot de passe jetable propre au banc, à définir d'abord : $env:MDP_JETABLE = '<à choisir>'
docker compose run --rm -T wpcli wp core install --url=http://site.banc.test --title=Banc --admin_user=banc --admin_password=$env:MDP_JETABLE --admin_email=banc@banc.test --skip-email
docker compose run --rm -T wpcli wp plugin activate g2rd-connector
```

Raccourci pour la suite :

```powershell
function banc($svc,[string[]]$a){ docker compose run --rm -T $svc wp eval-file /var/www/html/wp-content/plugins/g2rd-connector/tools/banc-restauration/banc.php @a 2>&1 }
banc wpcli init          # bucket versionné, clé de service de test, interrupteurs
banc wpcli cles          # pose la clé de sauvegarde du site de test
banc wpcli donnees       # site témoin (idempotent : repart d'un arbre connu)
banc wpcli scenarios,'1,2,3,4,5,6,7,8,9,10'
banc wpcli scenarios,'11'          # ~2 min (deux attentes de 61 s)
banc wpcli-compat scenarios,'1,3,4,5,6,7,8,9'   # moteur « compat » (sodium_compat)
```

Commandes : `init | cles | donnees [n] | gros-fichiers [Mo] | gros-db [Mo] [ligne_Mo] | empreinte |
scenarios [n,n|tous] | sauvegarder [both|db|files] | mesurer <id> [étiquette] | insert <id> | pcre <id>`.

Mesures du scénario 12 : `gros-fichiers 320`, `sauvegarder both`, `mesurer <id> <étiquette>` ; puis
`gros-db 200 4`, `sauvegarder db`, `mesurer`, `insert`, `pcre`. Avant de repasser les scénarios 1 à 11,
supprimer les gros contenus (tables `wp_banc_gros` et `wp_banc_lignes`, dossier `uploads/banc-gros`) puis
relancer `donnees`.

## Résultats

`sortie/resultats.jsonl` (ignoré par git) : une ligne par scénario (attendu, obtenu, durée, moteur, pic de
mémoire, détails). Les journaux nginx (`sortie/journal/`) servent de preuve « aucune requête partie ».

## Arrêt

```powershell
docker compose --profile outils down        # garde les volumes (reprise possible)
docker compose --profile outils down -v     # retire aussi les volumes du banc (jetables)
```

## Limites connues

- La bascule des fichiers à froid sur l'arbre d'un site réel n'est PAS mesurée (aucune copie de site) ; elle l'est sur un arbre de substitution : voir `mesure-froid/README.md` et `docs/essais/2027-01-restauration-r2/mesure-bascule-froid.md`.
- La couche de signature de la route REST (en-têtes `x-g2rd-*`, fenêtre de 300 s, nonce) n'est pas exercée.
- Un vidage du cache disque à froid n'est pas fait (non utilisé : aucune mesure de bascule).
