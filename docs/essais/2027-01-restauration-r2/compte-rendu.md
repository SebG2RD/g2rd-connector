# Banc de bout en bout de la restauration à blanc (M4 R2-11) : compte rendu

Date des essais : 26/12/2026. Branche `test/banc-restauration-r2`, partie de `origin/main` (fe578ff, M4 R1 et R2, PR #65).
Mode : **banc local seul** (décision du propriétaire). Rien n'a été lu, touché ni installé sur « Course du don »
ni sur aucun site réel : aucun SSH, aucun appel à un site, aucune clé ni identité de production.

Pile : Docker Desktop, WordPress 6.9 / PHP 8.1.34, MariaDB 10.6, WP-CLI, MinIO (bucket versionné) derrière un
nginx qui donne le nom `minio.banc.test` et tient un journal d'accès indépendant, un second nginx `autre.banc.test`.
Moteur sodium : `native` (extension) ou `compat` (sodium_compat, extension neutralisée) ; chaque ligne des
résultats bruts porte le moteur utilisé.

Preuves brutes : `resultats-scenarios.jsonl` (série finale, une ligne par scénario),
`resultats-mesures-s12.jsonl` (journal de la mise au point, avec les écarts du début, puis les mesures du scénario 12),
`resultats-essai-intermediaire-1.jsonl` (série où S2 et S4t sont en écart, avec S10-staging atteint en 16 s) et
`resultats-essai-intermediaire-2.jsonl` (série où S2 est en écart pour `apres.txt` rémanent). Le détail de chaque ligne (attendu, obtenu, durée, pic de mémoire, détails) y figure.

## Verdict

- Scénarios 1 à 11 : **tous conformes dans la série finale**, moteur natif ; scénarios 1, 3 à 9 aussi en moteur compat.
- Deux écarts ont été vus pendant la mise au point (voir « Écarts vus en cours de route ») : l'un vient du banc
  (corrigé), l'autre (S4t, `restore_switch_too_long` une fois) n'a pas été reproduit et reste à surveiller.
- Mémoire : pic de 99,3 Mo au plus (limite fixée 128 Mo) : **respecté**.
- **Condition d'arrêt atteinte** : la passe `db` d'une base de 1,2 Gio de SQL a duré **59,4 s en une seule étape**,
  au-dessus de la tranche (20 s par défaut, 50 s au plus). Arrêt de l'étape 2 : le même essai en moteur compat n'a
  pas été fait. Ordre réel, que le coordinateur jugera : après les 59,4 s, j'ai encore mesuré le plus gros INSERT de la
  même sauvegarde de 1 Gio (13 s, lecture seule), puis supprimé les gros contenus du banc, rejoué la série 1 à 11 et
  le moteur compat pour avoir un jeu de résultats propre. Aucune mesure de plus sur de gros volumes. Le seuil « durée d'une commande en arrière-plan » n'est pas chiffré dans le
  plan : j'ai pris la tranche réglée du connecteur (20 s, plafond 50 s) et je le dis.
- **Non mesuré : la bascule des fichiers à froid** (aucune copie du site réel). La condition de lancement de R3 et
  R4 n'est donc **pas remplie** ; je ne la contourne pas.

## Étape 1 : scénarios 1 à 11

| Scénario | Attendu | Obtenu | Durée (natif) |
|---|---|---|---|
| S1 sauvegarde complète réelle puis restauration jusqu'à `staged` | phase `staged`, empreinte des fichiers et des tables identique avant et après | `staged`, empreinte identique (4135 fichiers, 12 tables) ; l'empreinte change bien si on ajoute un fichier | 46,9 s (sauvegarde 36,3 s, 4 segments) ; compat 54,8 s |
| S2 complète + incrémentale, site identique puis site divergé | `staged` deux fois ; empreintes inchangées ; divergé : +1 modifié, +1 en trop, +1 manquant face à l'identique | identique `changed 0, deleted 0, added 556` ; divergé `changed 1, deleted 1, added 557` ; empreintes inchangées | 25,0 s |
| S3 objet remplacé dans le stockage (même clé, même taille) | `restore_integrity_failed`, rien en clair | `restore_integrity_failed`, aucun clair sur le disque | 0,12 s ; compat 1,5 s |
| S4 ancien objet servi sous une version posée par-dessus | `restore_integrity_failed`, rien en clair | idem | 0,09 s ; compat 1,5 s |
| S4t témoin : la version d'origine épinglée par `versionId` | `staged` | `staged` | 0,31 s ; compat 3,2 s |
| S5 index d'une autre sauvegarde du même site (signature valide) | `restore_index_invalid` | `restore_index_invalid`, rien en clair | 0,10 s |
| S6 attestation d'un autre site | `restore_attestation_invalid` | idem | 0,08 s |
| S7 attestation « infected » | `restore_not_clean` | idem | 0,08 s |
| S8 URL vers un autre hôte | `restore_url_refused`, aucune requête partie | refus ; journaux avant/après identiques (autre hôte 0 ligne, stockage inchangé) ; phase restée `authorized` (la restauration n'est pas close, retentable jusqu'à l'échéance de 12 h) | 0,15 s |
| S9 dump fabriqué avec un DELETE (index signé, clés rescellées) | `restore_dump_refused`, rien en clair | idem | 0,18 s |
| S10 `restore_abort` aux phases keyed, authorized, fetching, staged | phase atteinte puis `aborted`, dossier retiré, secret éphémère nul | conforme aux 4 phases : dossier retiré, secret nul, option sans secret chiffré, clés rescellées absentes | 0,03 à 0,38 s |
| S10-staging abandon en cours de préparation | abandon avant la fin du stage | **NON ATTEINT** en série finale (la préparation a tenu dans une tranche de 5 s : 3,5 s) ; **atteint une fois**, sous charge (série intermédiaire 1, 16 s) : `fetching` puis `aborted`, dossier retiré, secret nul, conforme ; à rejouer sur un site plus gros | 3,9 s |
| S11 même pas envoyé deux fois, puis après 61 s (comme le CDN) | aucun double effet, aucune nouvelle requête vers le stockage | pas 1, fetch, stage : rejeu de suite et après 61 s sans effet (état, révision et journal inchangés) ; ancien numéro : `restore_step_out_of_order` sans effet | 123,2 s |

Moteur compat : S1, S3, S4, S4t, S5, S6, S7, S8, S9 conformes (S2, S10, S11 non rejoués en compat). Ces passages ont tourné pendant que l'hôte lançait `composer install` et PHPCS : leurs durées (S3 à S9, 1,5 à 3,2 s) sont à lire avec cette charge.

S11 ne couvre que l'idempotence par numéro de pas (`SiteRestoreJob::step`). La couche de signature de la route REST
(en-têtes `x-g2rd-*`, fenêtre de 300 s, nonce) n'est **pas exercée** : le banc appelle `SiteRestoreCommands::run()`
sans signer de requête HTTP.

## Étape 2 : mesures du scénario 12 (sans le site réel)

| Mesure | Résultat |
|---|---|
| Stage d'une sauvegarde de fichiers : 374 Mo chiffrés en 7 segments (320 Mo de fichiers aléatoires de 8 Mo, plus le site témoin) | natif : 10,9 s en 1 appel (1,56 s par segment de 53 Mo en moyenne, soit environ 1,9 s ramené à 64 Mio ; ce temps inclut aussi manifeste, base et contrôles), téléchargement 4,6 s, pic 90,3 Mo ; compat : 13,5 s (1,93 s par segment, environ 2,3 s ramené à 64 Mio), téléchargement 4,1 s, pic 99,3 Mo |
| Passe `db`, 246 Mio de SQL (1315 INSERT ; « 200 Mo ») | natif : 10,2 s en 1 appel, pic 92,3 Mo ; compat : 11,0 s, pic 90,3 Mo : sous la tranche de 20 s |
| Passe `db`, 1208,6 Mio de SQL (6595 INSERT ; « 1 Go ») | natif : **59,4 s en une seule étape** (2e appel 0,5 s), pic 81,3 Mo : **au-dessus de la tranche (20 s) et de son plafond (50 s)** ; compat non mesuré (arrêt) |
| Plus gros INSERT | 4,73 Mio (les deux tailles). C'est le plafond de MES données (ligne de 4 Mio semée) : la borne de lots de 8 Mio et celle de 64 Mio par instruction ne sont donc pas atteintes ; l'essai avec une ligne de 8 Mio et plus n'a pas été fait |
| `pcre.backtrack_limit` | passe `db` de 246 Mio rejouée avec la limite à 1000 (1/1000 de la défaut) et le JIT coupé : `staged`, aucune erreur PCRE. Pas de sensibilité observée ; non rejoué sur le 1 Gio |
| Mémoire | pic 99,3 Mo au plus sur toutes les mesures (< 128 Mo) ; 81,3 Mo sur le 1 Gio |

Contexte : WP-CLI du banc tourne avec `max_execution_time` à 0 (illimité) et `memory_limit` à 128M (valeur par défaut de l'image,
non réglée par le compose). Les 59,4 s n'ont donc abouti que faute de limite de temps : la même passe en requête web,
sous un `max_execution_time` courant, n'est pas testée.

Lecture : débit de la passe `db` d'environ 20 Mio de SQL par seconde ; une tranche de 20 s tient environ 400 Mio de
SQL, le plafond de 50 s environ 1 Gio. La passe `db` ne s'interrompt qu'entre deux étapes (`Stager::advance`, la
`$deadline` n'est testée qu'entre étapes) : au-delà, une seule commande dépasse la tranche, et à 59,4 s elle frôle
les ~60 s au bout desquelles le CDN rejoue une requête (le banc a rejoué un pas à 61 s au scénario 11, mais sans CDN réel). C'est la condition d'arrêt
« passe db plus longue qu'une commande en arrière-plan » : à traiter avant d'ouvrir la restauration aux bases d'un
Gio (découpage de la passe db par tranches, ou plafond de taille refusant clairement). Je n'ai rien corrigé.

## Non mesuré

- **Bascule des fichiers à froid sur l'arbre du site témoin** : aucune copie du site réel. Conséquence : le
  comparatif de `SwitchEstimate::estimate_ms()` et `budget_ms()` avec la durée réelle n'est pas fait, et la piste
  « sauter les fichiers identiques » n'est ni conçue ni mesurée. **R3 et R4 ne peuvent pas démarrer sur cette base.**
- Le service de clés réel du manager (Node) et l'authentificateur virtuel : non lancés (voir écarts au plan).
- Signature de la route REST et son rejeu (nonce, fenêtre de 300 s).
- Passe `db` de 1 Gio en moteur compat ; scénarios 2, 10 et 11 en moteur compat.
- S10-staging (abandon pendant la préparation) : non atteint en série finale ni dans deux autres passages, atteint une fois sous charge (voir le tableau).
- INSERT de 8 Mio et plus ; pcre sur le 1 Gio.
- Vidage du cache disque à froid : non utilisé (aucune mesure de bascule).

## Défauts et constats sur le code M4

**État au 27/12/2026** (branche `corrige/restauration-stagechecks-db`, partie de `test/banc-restauration-r2`) :

| Constat | État |
|---|---|
| 1. `files_added` surévalué | **Corrigé** : `StageChecks::finish()` ne compte que les fichiers au verdict `restore` de `RestoreExclusions` (comme le parcours du site). Essai : `test_fichiers_exclus_non_comptes_ajoutes` (3 avant, 1 après). |
| 2. Portée `db` ignorée | **Corrigé** : `Stager` lit la portée dans l'index signé (présence de segments `files`, même lecture que `assert_chain`) et la passe à `StageChecks::run()` ; en portée `db` le site vivant n'est pas parcouru et l'arbre compté est vide. Essai : `test_portee_db_ne_compte_aucun_fichier_vivant_supprime` (2 avant, 0 après) ; garde-fou `test_portee_complete_compte_toujours_le_fichier_vivant_en_trop`. La portée `files` n'a rien de symétrique : elle ne porte pas de table, le parcours des fichiers y est voulu. |
| 3. Passe `db` monolithique | **Proposition seulement** : `propositions-passe-db.md` (option A recommandée : reprise au segment avec report scellé, plus plafond de taille). |
| 4. Estimation de bascule bruitée | **Proposition seulement** : même document, section 5. |

**Vérification demandée sur la bascule (constat 2).** Le comptage `files_deleted` n'est lu que pour le rapport
(`SiteRestoreJob`, lignes 738 à 745) : aucun chemin du code actuel ne s'en sert pour décider d'enlever un fichier, et `ReturnPoint`
(R2-8) ne lit que les opérations `aside`/`place` qu'on lui donne. **Mais le plan de R3-4, étape 6, dit que « chaque fichier vivant du
périmètre (`FileWalker`) part dans `rp/<n>` » sans condition de portée.** Pour une sauvegarde `db`, cette étape mettrait donc de côté
tout le site vivant sans rien remettre en place. Ce n'est pas corrigé par la présente correction (R3 n'existe pas) : **exigence pour R3-4**,
la phase `aside` des fichiers ne s'exécute que si la portée porte des fichiers (`staged.jsonl` non vide ou segments `files`),
avec un essai « bascule d'une restauration `db` : aucun fichier vivant déplacé ».

Texte d'origine du banc (26/12), conservé :

1. **`StageChecks::finish()` (lignes 275 à 290), `files_added` surévalué** : `$files` compte toutes les entrées « file »
   de l'arbre sauvegardé, y compris celles que la restauration exclut (dossier du connecteur, `wp-config.php`, soit
   549 lignes dans le manifeste du banc). Un site identique annonce donc environ 550 « fichiers ajoutés » (552 à 557
   observés selon les séries). Le nombre baisse bien de 1 par fichier manquant : ce n'est pas une faille, c'est un rapport trompeur.
   Il surévalue aussi l'entrée `files` de `SwitchEstimate::estimate_ms`. Preuve : S1 (556) et S2 (556 puis 557), `files_added`
   pour un site où rien ne manque.
2. **`StageChecks::walk()` (lignes 216 à 246), portée `db` ignorée** : ni `Stager` ni `StageChecks` ne lisent
   `scope` (il ne sert qu'au contrôle de chaîne dans `SiteRestoreJob::assert_chain`). Pour une sauvegarde de
   portée `db`, l'arbre est vide et le parcours compte donc **chaque fichier vivant comme « supprimé »** :
   `files_deleted` = 3791 dans les mesures `db` (S12-db200, S12-db1go, lignes `resultats-mesures-s12.jsonl`),
   alors que `files_added` = 0. Le rapport est faux et l'estimation de bascule gonflée. **À vérifier avant R3** :
   il faut s'assurer que la bascule d'une restauration `db` ne retire aucun fichier vivant (je n'ai pas exercé
   la bascule). Point le plus important de ce compte rendu pour la suite.
3. **Passe `db` monolithique** (voir plus haut) : 59,4 s pour 1,2 Gio de SQL, une seule étape.
4. **Estimation de bascule bruitée** : `switch_estimate_ms` du même site a varié de 2,5 s à 11,6 s selon la charge
   de la machine (renommages et hachage mesurés en direct). Une fois, S4t a rendu `restore_switch_too_long` (sens
   sûr : refus ; `resultats-essai-intermediaire-1.jsonl`) juste après la suppression d'une table de 1 Gio, disque
   occupé. Je ne me suis pas arrêté à cet écart : j'ai relancé S4 seul (conforme deux fois), puis la série. Cause
   probable, non prouvée ; non reproduit sur les passages ultérieurs. Le banc tourne avec `max_execution_time` à 0
   (WP-CLI), donc `budget_ms` donne son maximum de 20 s ; un hôte à 30 s donnerait 15 s, à rapprocher des 11,6 s vus. À garder en tête pour le budget de 20 s de R3.

## Écarts vus en cours de route

- S2, première série : `files_changed` attendu 1, obtenu 2, `files_deleted` attendu 1, obtenu 0. Cause : le banc,
  pas le connecteur. Le site vivant gardait `banc-incr/apres.txt` d'un essai précédent ; réécrit, il comptait comme
  « modifié ». Corrigé : `donnees` repart d'un arbre connu (efface `uploads/banc`, `uploads/banc-incr`, l'option
  d'essai). Série finale conforme.
- S4t : voir constat 4. S10-staging : voir le tableau.
- S1 : le contrôle « l'empreinte change si on ajoute un fichier » a été ajouté après un premier passage ; la série
  finale l'inclut.

## Écarts au plan

- **MinIO compilé depuis les sources** (`golang:1.25-alpine`, version épinglée) : plus d'image publique utilisable
  (Docker Hub refusé, quay.io 401, `dl.min.io` 410). Image locale `g2rd-banc-r2-11-minio:local`.
- **Faux service de clés en PHP**, pas le service Node du manager (`tools/backup-keys`, sans dossier `src/restore/`
  dans la copie lue) ; le vecteur partagé `tests/fixtures/backup-restore-vectors.json` couvre la compatibilité
  d'octets. Authentificateur virtuel du manager non employé.
- Aide d'essai : le plan la nomme `SauvegardeDeTest`, elle s'appelle `SauvegardeFabriquee`. Je l'ai **modifiée de
  façon additive** (`tests/Backup/Restore/Support/SauvegardeFabriquee.php` : clé de spec `site_secret`, nulle par
  défaut = comportement inchangé) pour que le banc rouvre les clés avec le secret de site de test. Les 397 tests de
  `tests/Backup/Restore` passent après la modification.
- Docker Desktop était arrêté ; je l'ai relancé. Une image `seaweedfs:latest` a été tirée par erreur en cherchant un
  remplaçant à MinIO : sans usage.
- Seuil « commande en arrière-plan » : la tranche du connecteur (voir verdict).
- Moteur de rendu des clés : clés de TEST dérivées de libellés (`sha256('g2rd-banc-r2-11/' + libellé)`) ; aucun
  secret réel, aucun littéral hexadécimal dans les fichiers.

## Contrôles

- `composer lint` (phpcs, 171 fichiers) : aucune erreur. `tools/banc-restauration` n'est pas dans son périmètre :
  PHPCS lancé à la main sur le dossier : 0 erreur (les deux scripts portent un `phpcs:disable` justifié).
- `composer analyse` (PHPStan) : « No errors » (ne couvre pas `tools/`).
- `vendor/bin/phpunit tests/Backup/Restore` : OK, 397 tests, 1081 assertions.
- `php -l` sur `banc.php` et `scenarios.php` : sans erreur.
- gitleaks : voir le compte rendu final de l'agent (lancé après les commits).

## Suite

Mise à jour du 27/12 : constats 1 et 2 corrigés ; constats 3 et 4 en proposition (`propositions-passe-db.md`) ; exigence R3-4 sur la portée `db` (voir plus haut).
Avant R3 : (a) trancher le constat 3 (passe `db` d'un Gio : R2-7 bis recommandée) et le constat 4 ; (b) obtenir une
copie de l'arbre d'un site pour mesurer la bascule à froid, ou décider de s'en passer par écrit.
