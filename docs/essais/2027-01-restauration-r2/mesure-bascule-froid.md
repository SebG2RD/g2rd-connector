# Mesure de la bascule des fichiers à froid (M4, 2e relecture, constat I6)

Date : 27/12/2026. Branche `test/mesure-bascule-froid`, partie de `origin/main` (4344e27).
Outils : `tools/banc-restauration/mesure-froid/` (README sur place). Preuves brutes :
`resultats-mesure-bascule-froid.jsonl` (série finale, 3 cycles) et `resultats-mesure-bascule-froid-mise-au-point.jsonl` (un essai de réglage).

## Statut de cette mesure (à lire d'abord)

**Mesurée sur arbre de substitution, à refaire sur le site réel.** Aucun accès à « Course du don » : la condition du plan
(bascule des fichiers mesurée à froid sur l'arbre du site témoin) n'est **pas remplie** ; cette mesure débloque seulement le démarrage de R3
(décision du propriétaire du 27/12). Aucun site réel n'a été touché ni lu. Les durées absolues ne se transposent pas telles quelles
au site réel ni à l'hébergement (voir « Limites »).

## Résultat en une phrase

Sur un arbre de 100 466 fichiers (8,9 Gio), la bascule dure **41 s à froid pour `ReturnPoint` seul** et **180 s avec la relecture SHA-256
des blobs** (budget : 20 s). **La condition d'arrêt du plan est atteinte, de deux façons** : le budget est dépassé (×2,1 sans relecture,
×9 avec), et avec la relecture, à froid, la durée réelle dépasse l'estimation de `SwitchEstimate` de **+124 %** (moyenne des écarts par passage : +85, +119, +167 ; plus de 50 %).
À chaud la relecture n'a pas pu être mesurée vraiment chaude (voir « Limites ») : l'écart de +50 % est établi **à froid seulement**.
Le connecteur, avec cet arbre, refuserait d'ailleurs la restauration (`restore_switch_too_long`) : l'estimation à la préparation (83 s en moyenne avec relecture) dépasse déjà 20 s.

## Arbre de substitution

Volume Docker jetable `g2rd-mesure-froid-arbre` (ext4 dans la VM Docker Desktop / WSL2, disque `/dev/sdd`), construit ainsi :

- WordPress 6.9 (image `wordpress:6.9-php8.1-apache`, 3 350 fichiers) ;
- 30 extensions : 19 vraies extensions de wordpress.org (WooCommerce, Elementor, Yoast SEO, Jetpack, LiteSpeed Cache, etc.) téléchargées
  publiquement, plus 11 copies d'arbres réels sous un autre nom ; 37 949 fichiers au total ;
- 3 thèmes réels (Astra, GeneratePress, Storefront) en plus des thèmes du cœur ;
- `uploads` : 8 300 images « originales » (lognormale autour de 300 Kio, bornée 30 Kio à 1,5 Mio) chacune avec six tailles dérivées,
  plus 40 gros fichiers (mp4, pdf, zip de 20 à 90 Mio) : 58 140 fichiers. Octets aléatoires (incompressibles, comme des JPEG).

| | Valeur |
|---|---|
| Fichiers du périmètre restauré | **100 466** (aucun exclu par `RestoreExclusions` : l'arbre n'a ni connecteur ni `wp-config.php`) |
| Dossiers | 8 096 |
| Taille | **9 518 371 402 octets (8,87 Gio)** |
| Extensions / uploads / cœur et thèmes | 37 949 / 58 140 / 4 377 fichiers |

Distribution (fichiers, octets) :

| Classe | Fichiers | Octets |
|---|---|---|
| < 4 Kio | 28 797 | 43 Mio |
| 4 – 32 Kio | 32 517 | 432 Mio |
| 32 – 256 Kio | 32 150 | 3,0 Gio |
| 256 Kio – 1 Mio | 6 542 | 2,7 Gio |
| 1 – 10 Mio | 420 | 558 Mio |
| ≥ 10 Mio | 40 | 2,1 Gio |

Les petits fichiers dominent en nombre (61 % sous 32 Kio), les images moyennes et les gros fichiers en octets. Limite de réalisme :
un vrai site a des fichiers écrits sur des années (fragmentation, répartition dans les groupes de blocs) ; ici ils sont écrits d'un trait, donc
plutôt plus voisins sur le disque que dans la vie réelle.

## Méthode

Le script `mesure-bascule.php` n'emploie que les vraies classes du connecteur (quelques fonctions WordPress simulées, comme dans les essais unitaires) :
`ReturnPoint`, `SwitchEstimate`, `RestoreExclusions`, `RestoreDir`, `WorkDir`. PHP 8.1, `fsync()` réel.

- **Blobs** : chaque fichier du périmètre est copié une fois en `f/NNNNNNNNN` dans le dossier de restauration (même volume, donc même disque, comme l'exige `ReturnPoint`).
  Le site vivant et les blobs sont identiques (c'est la bascule d'une sauvegarde sur un site inchangé : le cas le plus lourd de la piste « fichiers identiques »).
- **Passage A (`ReturnPoint` seul)** : phase `aside` (les 100 466 fichiers vivants vers `rp/<n>`) puis phase `place` (les 100 466 blobs à leur
  place), par lots de 256 (`ReturnPoint::BATCH`) : `journal_batch()` (écriture + `fsync`), écriture de l'ancre **en base** (une ligne `REPLACE` par lot, MariaDB 10.6, InnoDB, comme l'état de la restauration), puis `apply_batch()`.
  Les quatre durées sont séparées : journal, ancre, déplacements, et le total de chaque phase.
- **Passage B (A + relecture)** : comme A, mais avant chaque lot `place`, `hash_file('sha256')` de chacun des 256 blobs, comparé à l'empreinte attendue
  (R3-4 étape 7 : la requête de bascule relit l'empreinte de chaque blob). **Je n'ai pas le texte du plan R3-4 dans ce dépôt** : j'ai pris cette lecture de la consigne (relecture avant mise en place).
- **Passage W** : parcours du site vivant (`RecursiveDirectoryIterator`, taille et date de chaque fichier). C'est un **substitut** de `FileWalker`, pas la classe elle-même.
- **Débit** : relecture SHA-256 de 800 Mio de blobs (8 579 fichiers, ordre mélangé, le même à chaque cycle), deux fois de suite : le premier passage donne le débit « à l'état du cache », le second le débit chaud.
- Après A et B, l'arbre est remis dans son état de départ **hors mesure** et l'état est contrôlé (100 466 vivants, 100 466 blobs, `rp/` vide : conforme aux 12 passages).
- Estimation : `SwitchEstimate::measure_rename_us()` et `measure_hash_bytes_per_ms()` mesurés par le script en fin de passage, comme le fait le connecteur,
  puis `estimate_ms( 100466, 0 table, rename_us, octets, débit, walk_ms )`. Les tables (une seule instruction `RENAME TABLE`) ne sont pas dans cette mesure ; leur terme est négligeable (2 × tables × 0,2 ms).
  `walk_ms` est donné deux fois : 0, et le parcours à froid mesuré (5,8 s).
- Budget : `budget_ms(0)` = 20 000 ms (WP-CLI, `max_execution_time` à 0) ; `budget_ms(30)` = 15 000 ms (hôte à 30 s).
- 3 cycles, chacun dans l'ordre : W, A, B (froids, cache vidé avant chacun), A et B « chauds » (sans vidage), puis le débit froid : 18 passages mesurés (fichier brut : 18 lignes).

### Vidage du cache : procédure et efficacité réelle

Avant chaque passage froid : `docker run --rm --privileged alpine sh -c 'sync; echo 3 > /proc/sys/vm/drop_caches'`, puis **un conteneur neuf** pour la mesure
(chaque passage est un `docker run --rm` : le conteneur est « redémarré » par construction ; limite mémoire 1,5 Go, cache de pages comptés dans cette limite).

- **Efficace dans la VM Linux de Docker** : `Cached` passe de 1 394 à 1 409 Mio (passages chauds ; 3 503 Mio juste après la préparation) à 370 Mio avant chaque passage froid ; les entrées de dossiers et inodes sont libérés aussi
  (`SReclaimable` 455 → 23 Mio). Preuve : champs `cached_mb_debut` des lignes brutes (369 à 371 Mio à froid, 1 394 à 1 409 Mio à chaud).
- **Non garanti pour le disque réel** : le volume est un fichier VHDX sur le disque NTFS de l'hôte (Windows 11, NVMe Samsung). Le cache de fichiers de **Windows** (et celui du disque) **n'est pas vidé** :
  on ne peut pas le faire d'ici sans outil administrateur (RAMMap), ni arrêter la VM (`wsl --shutdown` couperait les conteneurs des autres agents : refusé). Je n'ai donc **pas** un vrai disque froid garanti.
  Aucun signe de cache hôte n'est visible (débit froid stable à 59, 64 et 66 Mio/s sur les trois cycles pour les mêmes fichiers), mais cela ne prouve pas son absence : il pourrait aussi servir à chaque fois.
- Conséquence : lire « froid » comme **« caches du noyau de la VM vidés, disque réel non garanti froid »** (la plus froide possible ici). Les chiffres « chauds » sont ceux d'un arbre dont les entrées de dossiers sont en cache
  (la limite de 1,5 Go du conteneur empêche de tenir 8,9 Gio de données en cache : le « chaud » de B est donc partiellement froid côté données, voir le débit ci-dessous pour le vrai chaud).

## Résultats (3 passages chacun ; moyenne [minimum – maximum])

### Durée de la bascule

| Mesure | Chaud (cache non vidé) | **Froid (caches VM vidés)** |
|---|---|---|
| **A : `ReturnPoint` seul**, total | 27,1 s [24,0 – 32,8] | **41,3 s [34,5 – 44,8]** |
| dont phase `aside` | 13,1 s | 24,2 s [18,7 – 27,0] |
| dont phase `place` | 14,0 s | 17,1 s [15,8 – 17,8] |
| dont journal + `fsync` (786 lots) | 11,7 s | 15,1 s [11,4 – 17,5] |
| dont ancre en base (786 écritures) | 4,3 s | 6,5 s [4,3 – 8,0] |
| dont déplacements (200 932 renommages) | 10,8 s | 19,4 s [18,5 – 20,7] |
| **B : A + relecture SHA-256**, total | 150,5 s [139,1 – 161,2] | **180,5 s [151,2 – 195,8]** |
| dont relecture des 100 466 blobs | 122,4 s [113,5 – 131,9] | 135,0 s [117,5 – 145,9] |
| W : parcours du site vivant | n/m | 5,8 s [5,5 – 6,4] |

Variabilité : les passages s'écartent de la moyenne de -16 % à +8 % (A et B froids) et de -11 % à +21 % (A chaud), avec une machine partagée par d'autres agents pendant les mesures (mémoire libre de l'hôte 3 à 6 Go).
Le froid de A (aside) est le plus variable. Pic de mémoire PHP : 74 Mio (mesure) ; le banc n'a pas touché les 128 Mo.

Débit de relecture avec hachage (800 Mio de blobs, mêmes 8 579 fichiers, ordre mélangé) : **63 Mio/s à froid** [59 – 66] ; **184 Mio/s au second passage** (chaud) [174 – 200].
Le débit chaud est limité par le calcul SHA-256 de PHP, pas par le disque ; le débit « en mémoire » que mesure le connecteur est de 230 Mio/s.

Ces 63 Mio/s sont une moyenne sur des fichiers de taille moyenne ~93 Kio : elle ne dit pas si le coût à froid est « par fichier » ou « par octet ». Pour trancher, la lecture à froid **sans hachage**
a été mesurée par classe de taille (3 cycles, cache vidé avant chacun, fichiers tirés au hasard ; lignes `debit-classes` du fichier brut) :

| Classe | Temps par fichier | Débit |
|---|---|---|
| < 4 Kio | 0,37 ms | 4 Mio/s |
| 4 – 32 Kio | 0,53 ms | 25 Mio/s |
| 32 – 256 Kio | 1,13 ms | 84 Mio/s |
| 256 Kio – 1 Mio | 2,25 ms | 194 Mio/s |
| 1 – 10 Mio | 4,35 ms | 305 Mio/s |
| ≥ 10 Mio (55 Mio en moyenne) | 116 ms | 502 Mio/s |

**Le coût est mixte.** Les gros fichiers se lisent à ~500 Mio/s : ce n'est donc pas un plancher de 63 Mio/s par octet. Mais chaque fichier coûte au moins ~0,4 ms à froid, puis le débit monte avec la taille. Appliqué à la distribution de l'arbre,
cela donne ≈ 85 s de lecture pure (28 797 × 0,37 + 32 517 × 0,53 + 32 150 × 1,13 + 6 542 × 2,25 + 420 × 4,35 + 40 × 116 ms), plus ≈ 40 à 50 s de calcul SHA-256 (9,07 Gio à 184 – 230 Mio/s), soit ≈ 126 s attendues contre 135 s mesurées à froid : **le modèle « lecture par classe + SHA-256 » rend compte de la mesure à 7 % près.**
Conséquence : le terme manquant de l'estimation est **par fichier ET par octet** ; il dépend de la distribution des tailles (beaucoup de petits fichiers = coûteux), pas d'un débit unique.

### Comparaison avec `SwitchEstimate` et le budget

L'estimation est celle de `estimate_ms()` avec les entrées mesurées par le script dans chaque passage (renommage 214 µs en moyenne, valeurs de 165 à 278 µs ; hachage 230 Mio/s en moyenne). Écart = (durée mesurée / estimation) − 1, par passage puis en moyenne.

| Cas | Mesure moyenne | Estimation moyenne | Écart (sans / avec parcours à froid 5,8 s) | Budget 20 s | Budget 15 s |
|---|---|---|---|---|---|
| A froid | 41,3 s | 43,0 s [40,9 – 44,7] | **−4 %** (passages : 0 %, −16 %, +3 %) / −15 % | **dépassé ×2,1** | ×2,8 |
| A chaud | 27,1 s | 42,4 s [33,2 – 53,2] | −36 % (−38, −41, −26) / −45 % | dépassé ×1,4 | ×1,8 |
| **B froid** (A + relecture) | 180,5 s | 82,5 s [69,0 – 105,1] | **+124 %** (+85, +119, +167 ; ratio des moyennes +119 %) / **+108 %** (+75, +102, +147) | **dépassé ×9** | ×12 |
| B « chaud » (cache non vidé, **données en grande partie non en cache**) | 150,5 s | 79,7 s [72,3 – 89,7] | +89 % (+80, +96, +92) / +76 % : **ne pas lire comme un chaud** | dépassé ×7,5 | ×10 |
| B vraiment chaud (**dérivé, non mesuré**) : A chaud 27,1 s + relecture à 184 Mio/s (9,07 Gio : 50,5 s) | ≈ 78 s | ≈ 80 s | ≈ −3 % | dépassé ×3,9 | ×5,2 |

Lecture :

- **Renommages : l'estimation est bonne** (±4 % à froid ; elle surestime de 36 % à chaud parce qu'elle mesure sur 200 fichiers neufs créés, renommés et retirés, donc coût de création compris, ce que le code dit déjà). Le terme `2 × fichiers × rename_us` colle à la réalité.
- **Relecture SHA-256 à froid : l'estimation est trop basse de plus de moitié.** Elle divise les octets par le débit de hachage **en mémoire** (230 Mio/s) : ~40 s, contre ~135 s mesurés à froid. Elle n'a aucun terme par fichier ; or le coût de lecture à froid mesuré par classe (voir plus haut) comporte ~0,4 à 1,1 ms par fichier pour les fichiers de moins de 256 Kio, qui sont 94 % des fichiers de l'arbre. À chaud (dérivé, non mesuré), l'estimation serait juste : la relecture à 184 Mio/s donne ≈ 78 s pour ≈ 80 s estimés.
- **Condition d'arrêt du plan : ATTEINTE, à froid.** (1) Dépassement du budget : tous les cas, même A chaud (27 s > 20 s) ; (2) dépassement de l'estimation de plus de 50 % : B à froid (+124 %). Le « B chaud » mesuré (+89 %) ne compte pas comme preuve : ses données n'étaient pas en cache (voir « Limites »).
  Avec cet arbre, `StageChecks::finish()` lèverait `SWITCH_TOO_LONG` avant toute bascule (estimation 83 s avec relecture, 43 s sans, pour 20 s de budget) : le garde-fou fonctionne, mais **la fonction « restaurer ce site » serait donc refusée pour un site de cette taille.**
- Ordres de grandeur (cet arbre, froid, disque réel non garanti froid) : A ≈ 0,41 ms par fichier, B ≈ 1,8 ms par fichier **avec cette distribution de tailles**. Pour tenir 20 s : ≈ 49 000 fichiers sans relecture, ≈ 11 000 avec ; à 15 s : ≈ 36 000 et ≈ 8 000. Le seuil de B dépend de la distribution (le modèle par classe ci-dessus) : ne pas le lire comme un seuil en octets.
- **Fenêtre où le garde-fou laisse passer à tort** : l'estimation de B vaut ≈ 0,82 ms par fichier (82,5 s pour 100 466 fichiers), donc `StageChecks::finish()` accepte jusqu'à ≈ 24 000 fichiers pour 20 s ; la durée réelle à froid (≈ 1,8 ms par fichier) atteint déjà 20 s vers 11 000 fichiers. **Entre ≈ 11 000 et ≈ 24 000 fichiers, la préparation donne le feu vert et la bascule réelle à froid dure de 20 à 44 s** (au-delà du budget). C'est le risque concret du terme de relecture trop bas.

### Où va le temps de `ReturnPoint` seul (froid, 41 s)

- Déplacements : 19,4 s (47 %), soit 97 µs par renommage (54 µs à chaud).
- Journal + `fsync` : 15,1 s (37 %) ; 786 `fsync` à ~19 ms. **Pessimiste ici** : sur Docker Desktop un `fsync` passe par le VHDX puis le NTFS de l'hôte ; sur un serveur Linux à disque NVMe natif, il vaut en général bien moins. Cette part est la moins transposable.
- Ancre en base : 6,5 s (16 %), 8 ms par écriture, mêmes réserves (`fsync` InnoDB).
Aucun des trois n'est négligeable : même en supposant un `fsync` dix fois plus rapide, `ReturnPoint` seul resterait vers 22 s à 100 000 fichiers (41,3 − 0,9 × 15,1 − 0,9 × 6,5).

## Limites

- **Arbre de substitution, pas le site réel** : le nombre de fichiers (100 466) peut être plus grand ou plus petit que celui de « Course du don » ; seule la mesure sur le site réel lève la condition du plan.
- **Disque réel non garanti froid** (cache Windows non vidé), et **Docker Desktop / WSL2** : chaque I/O traverse ext4, le disque virtuel et NTFS (latence ajoutée, `fsync` coûteux, lecture de petits fichiers un par un lente). Les durées absolues sont probablement pessimistes pour la lecture à froid et le `fsync` ;
  les **rapports** (relecture à froid ≈ 2,2 fois l'estimation, renommages bien estimés) sont plus fiables que les secondes.
- Machine partagée avec d'autres agents : la variabilité entre passages (de -16 % à +21 % autour de la moyenne) l'inclut.
- Le « chaud » de B n'est pas un vrai chaud pour les données : le conteneur est limité à 1,5 Go (pour ne pas saturer le poste, hôte à 3 – 6 Go libres) et `Cached` valait ~1,4 Gio au départ pour 8,9 Gio de données ; la relecture a duré 122 s contre 135 s à froid. Le chaud de B est donc **dérivé** (tableau), pas mesuré ; je n'ai pas relevé la limite pour ne pas pousser ~9 Go dans la VM.
- **L'ancre est un substitut** : une ligne `REPLACE` par lot en MariaDB (mysqli, InnoDB), sans avoir lu comment `RestoreState` persiste réellement l'état (qui peut être plus lourd), et sans redémarrer MariaDB entre les passages.
- **Fabrication non épinglée** : les extensions viennent des zips `latest-stable` de wordpress.org ; les nombres de fichiers ne se reproduiront pas à l'identique. Les nombres exacts de cet arbre sont dans `liste.tsv` (volume jetable, retiré) et dans la ligne `preparer` ci-dessus.
- Mesures **non faites** : relecture du SHA-256 des fichiers vivants (nécessaire à la piste « sauter les identiques », voir plus bas) ; durée de `RENAME TABLE` ; tables ; arbre avec fichiers identiques seulement en partie (tous les fichiers sont identiques ici : c'est le cas qui rend le plus visible le gain de la piste) ; tolérance d'une tranche de 20 s sur d'autres `max_execution_time` ;
  parcours par la vraie classe `FileWalker` ; requête REST réelle signée (le script appelle directement `ReturnPoint`) ; ordre et groupage exacts des étapes de R3-4 (texte du plan non disponible ici).
- Le journal est écrit par `ReturnPoint` ; la mise en page des blobs (`f/` à plat, 100 466 entrées dans un seul dossier) suit le format `SOURCE` du module (`f/<9 chiffres>`).

## Recommandation de recalage de `SwitchEstimate`

1. **Garder** le terme des renommages (`2 × fichiers × rename_us`) : il est juste à ±4 % à froid.
2. **Corriger le terme de relecture** : le débit « SHA-256 en mémoire » ne couvre ni le coût par fichier ni la lecture du disque. Modèle observé à froid, à confirmer sur le site réel : `fichiers × ≈ 0,4 – 1,1 ms` (selon la taille) `+ octets / (≈ 500 Mio/s)` `+ octets / débit SHA-256`.
   Forme recommandée, en attendant la mesure réelle : ajouter un terme **par fichier** (ordre de 0,7 ms par blob, valeur d'ensemble de cet arbre : 66 s pour ~100 000 fichiers) et garder le terme par octet, plutôt que de multiplier l'existant par un facteur (un facteur ×3 sur le seul terme d'octets ne couvre pas un site de beaucoup de petits fichiers).
   Avec cette correction l'estimation à froid de cet arbre passerait d'≈ 83 s à ≈ 125 – 135 s, proche de la mesure. Sans correction, l'estimation donne un feu vert trop optimiste entre ≈ 11 000 et ≈ 24 000 fichiers (fenêtre ci-dessus).
3. **Mesurer le coût de lecture à froid sur le site réel** (la mesure obligatoire avant tout essai réel) avec la même procédure, y compris `debit-classes` (par classe de taille) : `mesure-bascule.php` est prêt, avec ses gardes.
4. Documenter dans le plan que `budget_ms` vaut 20 s au plus et que, sur cet arbre, **aucune combinaison n'y tient** sans changer l'approche (section suivante).

## Pistes si la mesure dépasse le budget (elle le dépasse)

Trois leviers, du moins au plus invasif ; la mesure sur le site réel décidera de la nécessité :

1. **Sortir la relecture SHA-256 de la requête de bascule** (le plus rentable : 135 s sur 180 s). Les blobs sont dans le dossier privé du connecteur (0700, sans lien) ; la relecture peut être faite dans des requêtes préalables reprenables (comme la passe `db`),
   avec une marque « vérifié » et un contrôle bon marché au moment de la bascule (taille et date du blob, `lstat`, ~6 s pour 100 000 fichiers à froid). C'est un changement de R3-4 : la relecture « dans la requête » protège contre un blob altéré **après** la vérification ; à confirmer par le propriétaire de la conception.
2. **Sauter les fichiers identiques** (piste demandée, conception ci-dessous).
3. **Bascule en plusieurs requêtes** : `ReturnPoint` est déjà conçu par lots ancrés et reprenables (`journal_batch` / `apply_batch`, ancre écrite avant chaque lot, `revert_files` sur les seules lignes ancrées) ; seule la règle D-M4-7 « une seule requête » l'empêche. Elle suppose une garde de maintenance couvrant plusieurs requêtes (le garde `000-g2rd-restore-guard.php` existe) et une reprise après coupure : à concevoir, plus lourd.

### Piste « sauter les fichiers identiques » (conception, non implémentée)

But : ne déplacer (aside + place) que les fichiers dont le contenu diffère du blob, plus les ajoutés et les supprimés ; un fichier identique reste en place.

- **Quand le contenu est-il « identique » ?** Taille, date et mode égaux **ne suffisent pas** : une restauration est aussi un outil de reprise après compromission, et un fichier piégé peut garder la taille et la date du fichier sain. L'identité doit être celle du **contenu** : SHA-256 du fichier vivant égal à celui du manifeste.
- **Où calculer ?** À la préparation (étape `staged`, requêtes reprenables par tranches, comme `StageChecks::walk` qui compare déjà taille et date : il suffit d'ajouter le hachage du fichier vivant quand taille et date sont égales, sinon le fichier est « changé » d'emblée).
  Le coût de lecture du site vivant passe dans les requêtes de préparation, pas dans la bascule. Mesure à faire : ce coût est comparable à la ligne « relecture » ci-dessus (≈ 135 s pour 8,9 Gio à froid ici), donc plusieurs tranches de 20 s.
- **À la bascule** : garder la liste des identiques avec leur `lstat` (taille, date, inode) relevé à la préparation ; à la bascule, contrôler chaque identique par `lstat` (≈ 6 s pour 100 000 fichiers à froid) ; tout fichier dont le `lstat` a changé entre-temps **repasse dans la liste à déplacer**. C'est ce contrôle qui ferme la fenêtre entre préparation et bascule.
  Le journal ne contient alors que les `aside` et `place` des fichiers à changer.
- **Ce que ça ne change pas** : les ajoutés et les supprimés sont déjà comptés (`files_added`, `files_deleted`) ; la portée `db` ne déplace aucun fichier (exigence déjà notée au compte rendu R2).
- **Gain attendu (extrapolation, non mesurée)** : pour une part `r` de fichiers à changer, le coût de la bascule vaut `r × 41 s` (renommages) `+ 5,8 s` (contrôle des identiques) `+ r × 135 s` (relecture, si elle reste dans la requête). À `r = 5 %` : ≈ 8 s sans relecture déplacée, ≈ 15 s avec ; à `r = 100 %` rien n'est gagné (cas de la restauration d'un site vidé ou compromis en grande partie) : il faut alors le levier 3 ou le refus `SWITCH_TOO_LONG` actuel.
- **Risques** : un identique mal jugé laisserait un fichier modifié en place (d'où le hachage du contenu et le `lstat` de contrôle) ; la mémorisation de la liste (100 000 lignes) doit rester sur disque (fichier du dossier privé, comme `staged.jsonl`) ; il faut un essai « fichier modifié entre la préparation et la bascule » et « même taille et même date, contenu différent ».

## Ce qui n'est pas vérifié

- Le comportement sur le **site réel** (obligatoire avant tout essai réel ou toute ouverture) ; un disque réellement froid ; un hébergement non virtualisé.
- Les secondes de la piste « sauter les identiques » (extrapolées, pas mesurées) ; l'effet d'un `fsync` natif sur les durées du journal et de l'ancre.
- **Contrôles du dépôt : non exécutés.** Aucun code du plugin n'a été modifié (seuls `tools/banc-restauration/` et des documents sont ajoutés). Le périmètre de `composer lint` (`phpcs.xml.dist` : `g2rd-connector.php`, `includes`), de `composer analyse`
  (`phpstan.neon.dist` : mêmes chemins) et de PHPUnit (`tests`, `includes`) ne contient aucun de ces fichiers ; le dossier `vendor` est absent de cette copie. Seule la syntaxe de `mesure-bascule.php` a été contrôlée (`php -l`).
