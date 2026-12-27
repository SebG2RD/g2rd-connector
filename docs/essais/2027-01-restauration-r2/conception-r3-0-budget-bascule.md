# R3-0 : tenir le budget de bascule (conception, à relire avant tout code)

Date : 27/12/2026. Branche `ajout/restauration-bascule-conception` (depuis `origin/main` 4344e27). **Aucun code de R3 n'est écrit.** Ce document sera relu par un relecteur Opus avant toute implémentation.

Sources : `docs/essais/2027-01-restauration-r2/mesure-bascule-froid.md` (branche `test/mesure-bascule-froid`, PR #69) ; plan M4 (`2026-12-24-m4-restauration.md`) : R3-1 à R3-6, R3-9, R2-8, § 11, prérequis R3 ; `ReturnPoint.php` et `SwitchEstimate.php` du dépôt.

## 0. Statut des chiffres (à lire d'abord)

Tous les chiffres viennent d'un **arbre de substitution** (100 466 fichiers, 8,87 Gio, Docker Desktop / WSL2, caches de la VM vidés, disque réel non garanti froid, machine partagée, variation de -16 % à +21 % entre passages). **La mesure sur le site réel n'est pas faite.** Les durées absolues ne se transposent pas telles quelles ; les rapports sont plus fiables que les secondes. Les valeurs marquées « estimé » sont dérivées du document de mesure, pas mesurées : en particulier le contrôle par `lstat` de 100 000 fichiers (≈ 6 s) est pris sur le parcours W (5,8 s) et n'a pas été mesuré seul.

## 1. Ce qui est déjà fait : `SwitchEstimate` recalé (commit de cette branche)

Terme de relecture = parcours par fichier (1,1 ms) + octets / 500 Mio/s (lecture à froid) + octets / débit SHA-256 mesuré en mémoire (inchangé) ; terme des renommages inchangé. Constantes documentées dans `SwitchEstimate` (origine : arbre de substitution, **à refaire sur le site réel**).

| Cas (arbre de 100 466 fichiers, renommage 214 µs, SHA-256 230 Mio/s) | Mesure à froid | Ancienne estimation | Nouvelle estimation |
| --- | --- | --- | --- |
| A, `ReturnPoint` seul | 41,3 s | 43,0 s (-4 %) | 43,0 s (+4 %) |
| B, avec relecture | 180,5 s [151 – 196] | 82,5 s (+124 % de dépassement) | **211,1 s (+17 %, côté sûr)** |

Essais ajoutés : non-régression A et B à ± 30 % (B jamais sous le passage le plus rapide, 151,2 s) ; refus de 11 000, 15 000, 20 000 et 24 000 fichiers au budget de 20 s (la fenêtre où l'ancienne estimation donnait à tort le feu vert) ; un site de 2 000 fichiers reste accepté (≈ 4,2 s).

**Conséquence qui motive tout le reste.** Avec R3-4 tel qu'écrit (relecture SHA-256 dans la requête), le garde-fou honnête refuse désormais tout site de plus d'environ **9 500 fichiers** à 20 s (7 100 à 15 s). Le recalage ne rend pas la bascule plus rapide : il retire un faux feu vert. Sans levier, R3 serait inutilisable pour la plupart des sites réels. D'où ce document.

## 2. Le problème, en chiffres (froid, 100 466 fichiers, budget 20 s, ou 15 s si `max_execution_time` = 30 s)

| Poste | Durée | Par fichier |
| --- | --- | --- |
| `ReturnPoint`, phase `aside` (24,2 s) + phase `place` (17,1 s) | 41,3 s | 0,41 ms |
| dont journal + `fsync` / ancre en base / renommages | 15,1 / 6,5 / 19,4 s | |
| Relecture SHA-256 de chaque blob (R3-4 étape 7) | 135,0 s | 1,34 ms |
| Parcours du site vivant (`FileWalker`, R3-4 étape 6), substitut W | 5,8 s | 0,06 ms |
| Contrôle `lstat` des blobs (estimé d'après W) | ≈ 6 s | 0,06 ms |

Le coût de la relecture est **par fichier et par octet** (0,37 ms par fichier sous 4 Kio, 1,13 ms jusqu'à 256 Kio, ≈ 500 Mio/s au-delà de 10 Mio, plus le calcul SHA-256). Le `fsync` du journal (37 % de `ReturnPoint`) est pessimiste ici (Docker Desktop) : même dix fois plus rapide, `ReturnPoint` seul resterait vers 22 s à 100 000 fichiers.

**Constat à ne pas perdre :** le retour arrière a le même problème. `revert_files()` déplace chaque fichier restauré vers `rp/` et ramène chaque fichier d'avant : deux renommages par fichier, donc ≈ 40 s à 100 000 fichiers, déjà plus que le budget d'une requête. Le plan dit que `Reverter` travaille « dans la même requête si le budget le permet, sinon à la reprise » ; or la reprise de R3-5 n'a lieu qu'après `STALE_SECONDS` (900 s) ou sur commande. Cela vaut **quel que soit le levier choisi** : à traiter au même titre (voir § 6).

## 3. Les leviers, un par un

### (a) Sortir la relecture SHA-256 de la requête de bascule

**Principe.** La sous-étape `verify` (R3-2, `StagedCheck`, en tranches reprenables) relit **déjà** chaque blob. On ne refait pas le hachage dans la bascule : `verify` relève, pour chaque blob, un **sceau** (`lstat` : inode, taille, mtime, **ctime**, nombre de liens, fichier ordinaire) écrit dans un fichier du dossier privé dont l'empreinte est ancrée dans l'état (comme `staged_sha256`). La bascule recontrôle le sceau par `lstat` (≈ 6 s) au lieu de relire (135 s).

**Durée.** `ReturnPoint` 41,3 s + parcours 5,8 s + `lstat` ≈ 6 s ≈ **53 s** (0,53 ms par fichier). Tient dans 20 s jusqu'à ≈ **37 800 fichiers** (28 300 à 15 s). Sur l'arbre de 100 466 fichiers : ×2,7 le budget, **ne suffit pas seul**. Avant : 11 000 fichiers.

**Ce que la relecture dans la requête protégeait, et ce que le sceau protège.**
- Menace visée : un blob de l'arbre de préparation altéré **entre `verify` et la bascule** (fenêtre = durée de l'import, quelques minutes, pas des heures, puisque `verify` commence à `restore_apply`).
- Le sceau détecte une écriture en place (mtime **et ctime** changent ; **le ctime ne se remet pas à zéro avec `touch`**), un remplacement (inode différent), un lien, un fichier devenu partagé (liens > 1). Deux conditions : le sceau n'est accepté que si le ctime est antérieur d'au moins 2 s à l'instant du relevé (règle « racy » : horodatage grossier), et le fichier de sceaux est ancré en base (sinon il serait réécrit avec le blob).
- **Ce que le sceau ne couvre pas :** un attaquant qui falsifie l'horloge ou a les droits du système ; un descripteur de fichier laissé ouvert sur le blob par un processus de l'attaquant (écriture après le `lstat`). La relecture dans la requête avait la même limite (fenêtre entre le hachage et le `rename`) : elle la réduisait à quelques millisecondes par lot au lieu de la durée de l'import.
- **Honnêteté sur le modèle.** L'état de la restauration vit dans la base : un attaquant qui écrit **dans la base et dans les fichiers** (site compromis, justement le cas d'usage) peut tout recalculer, avec ou sans relecture. La relecture ne protège donc qu'une altération des **fichiers seuls** ou accidentelle (disque, copie interrompue, processus concurrent). Le sceau couvre le même périmètre ; la différence résiduelle est la fenêtre du descripteur ouvert. À soumettre au relecteur de sécurité (question Q1).
- Gardé tel quel dans la requête : l'empreinte de `staged.jsonl` recalculée (fichier d'une dizaine de Mio : négligeable) et le recontrôle ligne à ligne (verdict `RestoreExclusions`, blob ordinaire et pas un lien).

**Effort (estimation, non mesurée).** Petit : environ 1 journée. Un fichier de sceaux, un contrôle dans `Switcher`, `SwitchEstimate` scindé (terme de bascule / terme de vérification).

### (b) Sauter les fichiers identiques

**Principe.** Ne déplacer (`aside` puis `place`) que les fichiers dont le **contenu** diffère, plus les ajoutés (vivants absents de l'arbre, mis de côté) et les supprimés (présents dans l'arbre, absents du site). Identique = **SHA-256 du fichier vivant égal à celui du manifeste ET mode (masqué) égal**, jamais « taille et date égales » seules (reprise après compromission : un fichier piégé peut garder taille et date).

**Où.** À la préparation (`staged`, en tranches reprenables), pas à la bascule : on hache les fichiers vivants dont taille et date sont égales à celles du blob (les autres sont « changés » d'emblée, sans lecture). Le résultat est un fichier `identical.jsonl` du dossier privé, ancré en base. **Cela modifie du code R2 déjà fusionné** (`StageChecks::walk`, `Stager`) et le format de la préparation.

**À la bascule.** Le parcours du site vivant (`FileWalker`, déjà nécessaire pour mettre de côté les fichiers inconnus) compare le `lstat` de chaque identique au sceau relevé à la préparation (taille, mtime, ctime, inode, liens = 1). Tout écart, y compris un fichier modifié après la préparation, **repasse dans la liste à déplacer** : le défaut est sûr. Le contrôle est fondu dans le parcours : pas de seconde passe. Un identique dont seul le mtime diffère du manifeste reçoit un `touch` en place (un appel système, pas un renommage).

**Durée** (`r` = part des fichiers à déplacer, ajoutés et supprimés compris) : parcours 5,8 s + `r` × 41,3 s.
- Sans levier (a), relecture gardée dans la requête : 5,8 s + `r` × (41,3 + 135) s : `r` = 5 % → 14,6 s ; 8 % → 20 s ; **(b) seul tient jusqu'à ≈ 8 000 fichiers déplacés**, guère mieux que l'actuel hors cas des petites modifications.
- Avec (a) : `r` = 5 % → 7,9 s ; 10 % → 10 s ; 20 % → 14 s ; 34 % → 20 s. Tient jusqu'à ≈ **34 000 fichiers déplacés** et un arbre vivant de ≈ 340 000 fichiers (parcours seul 20 s). `r` = 100 % : rien de gagné (site vidé ou compromis en grande partie).
- Un vrai cas : restauration d'une sauvegarde récente (cœur, quelques extensions, peu d'envois depuis) : `r` de quelques pour cent ; restauration d'une sauvegarde ancienne d'un site d'envois : les ajoutés (nouveaux envois, mis de côté) comptent dans `r`.

**Coût ailleurs.** La préparation doit lire le site vivant (≈ 135 s à froid pour 8,9 Gio, soit quelques tranches de 20 s en plus), en lecture seule, sans toucher au site.

**Risques propres.** Un identique mal jugé laisserait un fichier modifié en place (d'où hachage du contenu, sceau `lstat` avec ctime et liens = 1) ; la liste (100 000 lignes) reste sur disque ; un fichier qui change entre la préparation et la bascule fait **augmenter** `r` donc la durée réelle au-delà de l'estimation : il faut une marge et, à la bascule, un refus **avant la garde** si le parcours préalable (site encore vivant, lecture seule) donne un `r` hors budget. Effet de bord : sur un site actif (cache, journaux), `r` bouge ; ces fichiers sont dans l'exclusion de la sauvegarde ou comptés en ajoutés.

**Effort (estimation).** Moyen à grand : 3 à 4 jours. Retouche de R2 (préparation et son essai), nouveau fichier ancré, contrôle dans `Switcher`, vérification dans `StagedCheck`, estimation, essais de fraude.

### (c) Basculer en plusieurs requêtes

**Principe.** `ReturnPoint` est déjà par lots ancrés et reprenables (`journal_batch` / `apply_batch`, ancre écrite avant chaque lot, `revert_files` sur les seules lignes ancrées). La règle D-M4-7 « une seule requête » est levée : chaque requête fait une tranche du budget, et la garde reste posée entre deux.

**Durée.** Chaque requête reste sous 20 s (aucun problème de rejeu du CDN, qui rejoue au-delà de ≈ 60 s). Le **site est en 503 plus longtemps** : (c) avec (a) ≈ 53 s de travail, soit 3 à 4 requêtes et ≈ 1 minute de 503 ; (c) seul ≈ 186 s, soit 10 à 12 requêtes et plus de 3 minutes. Pas de plafond de taille, seulement un plafond de durée à fixer par le propriétaire (à 5 minutes de 503 : ≈ 566 000 fichiers avec (a), ≈ 160 000 sans).

**Risques.** (1) Une garde qui traverse des requêtes : `.maintenance` n'est ignoré par WordPress qu'après 10 min sans rafraîchissement, mais la **garde mu-plugin** reste ; si le manager cesse d'appeler `restore_step` plus de 900 s, il n'y a plus de pas : `HeartbeatJob` ne tourne pas (la garde rend 503 aux requêtes WP, `wp-cron` compris) et le site reste en 503 jusqu'à la prochaine commande. (2) La règle de R3-5 « `switching` mort = on défait » ne tient plus telle quelle : une pause normale entre deux requêtes n'est plus une mort. Il faut distinguer pause voulue et requête morte (battement + numéro de pas), sinon chaque lenteur d'hébergeur déclenche un retour arrière de 40 s et plus. (3) La reprise d'un lot interrompu est sûre (idempotence de `ReturnPoint`), mais le **choix reprendre en avant ou défaire** devient une décision de plus à prouver (R3-9). (4) Le manager devient pilote de la bascule : une panne du manager laisse un site en 503.

**Effort (estimation).** Grand : 5 à 8 jours, et une **nouvelle relecture Opus de R3-1 à R3-6** (la sûreté de D-M4-7, B1 et B2 a été démontrée sur « une requête »).

## 4. Combinaisons

| Combinaison | Durée sur 100 466 fichiers (froid) | Tient 20 s jusqu'à | Public en 503 | Touche R2 déjà fusionné | Effort |
| --- | --- | --- | --- | --- | --- |
| Plan tel qu'écrit (aucun levier) | ≈ 186 s | ≈ 11 000 fichiers (refus au-dessus de ≈ 9 500 après recalage) | ≤ 20 s | non | 0 |
| (a) | ≈ 53 s | ≈ 37 800 fichiers | ≤ 20 s | non | petit |
| (b) | ≈ 6 s + `r` × 176 s | ≈ 8 000 fichiers déplacés | ≤ 20 s | oui | moyen-grand |
| **(a) + (b)** | **≈ 6 s + `r` × 41 s** | **≈ 34 000 fichiers déplacés, arbre de ≈ 340 000** | ≤ 20 s | oui | moyen-grand |
| (c) seul | ≈ 186 s | sans plafond | 3 min et plus | non | grand |
| (a) + (c) | ≈ 53 s | sans plafond | ≈ 1 min | non | grand |
| (a) + (b) + (c) | ≈ 6 s + `r` × 41 s en requêtes de 20 s | sans plafond | quelques secondes à ≈ 1 min | oui | très grand |

## 5. Recommandation : (a) puis (b), en une seule requête, avec refus explicite au-delà ; (c) écartée pour R3

1. **(a) d'abord, obligatoire.** Peu coûteux, ne touche pas R2, et c'est le seul levier qui retire le terme de 135 s. Il ne dégrade la sécurité qu'à la marge (fenêtre d'un descripteur ouvert, § 3 a) et la fenêtre d'exposition est celle de l'import, pas celle de l'attente de confirmation.
2. **(b) ensuite, dans R3 avant la pré-version rc.2.** Il change la **classe** de sites couverts : sans lui, le plafond est le nombre total de fichiers (≈ 38 000), avec lui c'est le nombre de fichiers **changés** (≈ 34 000), ce qui couvre aussi un site de 100 000 fichiers restauré depuis une sauvegarde récente. À décider par une seule donnée : le nombre de fichiers du site témoin réel. S'il est sous ≈ 25 000, (b) peut attendre une 2e livraison ; le document de conception le dit explicitement et le plan garde un refus propre.
3. **(c) écartée pour R3.** Elle seule n'a pas de plafond de taille, mais elle défait la démonstration de sûreté de R3-1 à R3-6 (une requête, une garde, un retour arrière prouvé) et crée des risques qui n'existent pas aujourd'hui (503 de plusieurs minutes, dépendance du manager, distinction pause / mort). Elle est à rouvrir **seulement** si la mesure sur le site réel montre que des restaurations voulues par l'agence dépassent le budget après (a) + (b).
4. **Site trop gros : refus explicite, jamais une bascule partielle.** `restore_switch_too_long` reste, calculé sur les fichiers **à déplacer** (avec (b)) et sur le parcours. Le message dit quoi, pourquoi, quoi faire : « La restauration touche trop de fichiers pour être faite d'un coup (X à remplacer, environ Y possibles ici). Cause probable : site volumineux ou sauvegarde ancienne. Action : restaurer la base seule (portée base de données, aucun fichier déplacé), ou contacter le support G2RD. » La portée `db` reste donc toujours possible (elle ne déplace aucun fichier : prérequis n° 3 du plan, à tenir).
5. **Le retour arrière doit suivre** (§ 2, constat) : `Reverter` découpé par lots avec **continuation explicite** (la requête suivante, sans attendre 900 s), sous la garde, avec le même plafond de durée que la bascule. (b) le divise par `r`.

## 6. Tâches du plan R3 touchées

**Si (a) + (b) (recommandé).**
- **R3-2** (`verify`, `StagedCheck`) : relève et ancre les sceaux des blobs et la liste des identiques ; contrôle l'empreinte de `identical.jsonl` ; essais « sceau altéré », « liste altérée ».
- **R3-4** (étapes 6 et 7) : `aside`/`place` ne portent que les fichiers à déplacer ; étape 7 remplace « SHA-256 de chaque blob » par « sceau `lstat` de chaque blob et de chaque identique » (le SHA-256 de `staged.jsonl` reste) ; essai `test_blob_modifie_entre_verify_et_switch` réécrit (même taille, mtime remis, ctime différent) ; ajouts : fichier modifié après la préparation repasse à déplacer, même taille et même date mais contenu différent, lien physique, fichier ajouté mis de côté. La phrase « tout tient dans une requête » reste vraie.
- **R3-5** : la ligne `switching` du tableau de reprise ne change pas ; la reprise de `verify` refait les tranches de sceaux.
- **R3-6** : `Reverter::check()` et `revert_files` ne voient que les fichiers déplacés ; le retour arrière doit pouvoir continuer par lots (§ 5.5).
- **R3-9** : pannes ajoutées (modification entre sceau et bascule, identique devenu modifié) ; le critère « écart de plus de 50 % arrête R3 » compare la durée réelle à l'estimation recalculée sur les fichiers à déplacer.
- **R3-1 :** rien. **R2 (déjà fusionné) :** `StageChecks::walk` et `Stager` (hachage des identiques, compte des fichiers à déplacer dans `switch_estimate_ms`).
- **`SwitchEstimate` :** à scinder en deux : durée de la **bascule** (renommages × fichiers à déplacer, parcours, `lstat`), comparée au budget ; durée de la **vérification** (le terme recalé de ce commit), simplement affichée. Le recalage de ce commit reste valable pour le plan tel qu'écrit et pour la vérification.

**Si (c) était choisi (pour mémoire).**
- **R3-1** : sous-états de `applying` pour la bascule (base faite, `aside` à tel lot, `place` à tel lot), transitions et essais.
- **R3-2** : `restore_step` `apply` fait une tranche de bascule ; la garde est reprise (`adopt`) entre deux requêtes.
- **R3-4** : réécriture du déroulé 2 à 8 en machine à états ; D-M4-7 reformulée ; l'essai « bascule complète en une requête » devient « en N requêtes, avec arrêt entre chacune ».
- **R3-5** : la ligne `switching` du tableau est à remplacer (pause voulue ou requête morte) ; `HeartbeatJob` ne peut pas reprendre sous la garde ; essais de reprise à chaque frontière.
- **R3-6** : `Reverter` par lots avec continuation.
- **R3-9** : chaque panne × chaque frontière de requête ; durée du 503 mesurée.
- **R3-11** : inchangée. **§ 11** : nouvelle relecture Opus de R3-1 à R3-6 avant code.

## 7. Questions pour le relecteur Opus

- **Q1.** Le sceau `lstat` (avec ctime, liens = 1, règle « racy », ancré en base) est-il un substitut acceptable à la relecture SHA-256 dans la requête, vu le modèle de menace ci-dessus ? Quelle exigence manque ?
- **Q2.** Le retour arrière sans plafond de durée (§ 2) : le plan accepte-t-il qu'il dépasse une requête ? La continuation sans attendre `STALE_SECONDS` crée-t-elle une course avec `HeartbeatJob` ?
- **Q3.** (b) : « identique » = SHA-256 + mode ; la préparation lit le site vivant ; la liste est ancrée. Un cas d'évasion subsiste-t-il (lien dur, fichier échangé après le parcours, dossier remplacé par un lien) ?
- **Q4.** Le refus avant la garde sur un `r` recalculé en lecture seule : cette lecture double-t-elle inutilement le parcours (5,8 s) ?

## 8. Ce qui n'est pas vérifié

- Tout ce qui vient du site réel (nombre de fichiers, répartition des tailles, `max_execution_time`, `fsync` natif, disque froid garanti).
- Le contrôle `lstat` de 100 000 fichiers (≈ 6 s : estimé) ; la durée du hachage des fichiers vivants à la préparation pour (b) ; le coût réel de `RENAME TABLE`.
- Le gain de (b) est extrapolé du coût par fichier de `ReturnPoint`, pas mesuré avec une part de fichiers identiques ; la durée d'un retour arrière complet n'a pas été mesurée (déduite de `revert_files`).
- Les efforts en jours sont des estimations, pas des mesures.
- Le comportement de `ctime` sur l'hébergement réel (système de fichiers, montage) n'est pas relevé.
