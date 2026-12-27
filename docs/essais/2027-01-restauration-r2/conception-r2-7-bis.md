# Conception R2-7 bis : passe `db` reprenable, report scellé et plafond de taille

Date : 27/12/2026. Statut : **conception écrite avant le code** (M4, connecteur WordPress). Suite de `propositions-passe-db.md`
(options A et C, PR #67) et du compte rendu du banc R2-11 (passe `db` de 1208,6 Mio : 59,4 s d'un seul tenant, face à une tranche de 20 s
et un plafond de 50 s). À faire relire par Opus (sécurité) avant toute fusion.

## 1. Écart assumé à l'option A : le tampon de l'instruction n'est pas reporté

L'option A listait `$buffer` (le début de l'instruction à cheval, jusqu'à 64 Mio) parmi ce qui est scellé. Deux constats l'écartent.

- **Coût du scellement en moteur `compat`.** Mesure du 27/12/2026 (poste de dev, PHP 8.4, `ParagonIE_Sodium_Compat::crypto_aead_xchacha20poly1305_ietf_encrypt`) :
  64 Kio en 0,17 s, soit environ **0,37 Mio/s**. Un report de 8 Mio (un lot d'INSERT, `DatabaseDumper::BATCH_BYTES`) coûterait plus de 20 s à sceller
  et autant à rouvrir ; 64 Mio, plusieurs minutes. Un essai à 4 Mio n'a pas fini en 120 s. Impossible sans l'extension sodium.
- **Mémoire.** Sceller d'un bloc double le tampon (clair + chiffré), face aux 128 Mo du banc.

**Variante retenue : ne reporter aucun octet de SQL.** Le report scellé ne porte que le petit état de `DumpStatements` à la **dernière instruction complète**
(qui est aussi l'état au début de l'instruction en attente) et la **position de début de l'instruction en attente** (segment + octets à sauter).
À la reprise, la tranche relit le ou les segments qui portent cette instruction, saute les octets déjà validés, et nourrit un analyseur propre
avec le début de l'instruction. Conséquences :

- **aucun octet du SQL sur le disque, même chiffré** (plus fort que l'option A) ;
- un report de quelques Kio à quelques centaines de Kio, quel que soit le moteur : XChaCha20-Poly1305 reste praticable en `compat` (0,17 s par 64 Kio) ;
- coût : une tranche relit au plus les segments de l'instruction en attente (un segment, rarement deux ; au pire 64 Mio de SQL, `MAX_STATEMENT_BYTES`).
  Le banc donne 2,6 s pour 53 Mo : le surcoût est borné et se paie une fois par tranche.

## 2. Ce qui est scellé (le « report »)

La longueur de l'instruction en attente n'est pas écrite : elle est recalculée (`somme(lens) - skip`) et recontrôlée après la relecture. Contenu JSON (`JSON_THROW_ON_ERROR`, jamais `unserialize`), valeurs binaires en base64 (les noms de tables sont « en octets », non forcément UTF-8) :

| Champ | Sens |
| --- | --- |
| `v` | version du report (1) |
| `header`, `count`, `ended`, `dropped`, `tables`, `foreign_keys` | état de `DumpStatements` à la dernière instruction complète |
| `urls` | `siteurl` et `home` vus dans la table des options (restent hors de l'état en base : constat 6 de la revue) |
| `from`, `skip`, `lens` | rang (dans la liste des segments `db`) du segment où commence l'instruction en attente, octets de SQL à sauter dans ce segment, longueurs en SQL des segments `from` à `next - 1` |
| `bytes_before` | octets de SQL des segments avant `from` (le total en clair compte chaque octet une fois) |

Taille bornée à 2 Mio (`DbCarry::MAX_PLAIN_BYTES`) : au-delà (des dizaines de milliers de tables), refus `restore_db_too_large`.

## 3. Scellement

- **Chiffrement** : XChaCha20-Poly1305 IETF, nonce aléatoire de 24 octets par report. L'AEAD est ajouté à `Sodium` (méthodes privées `*_native` / `*_compat`, moteur choisi par
  `extension_loaded`, comme le reste de la classe). Pas d'AES-GCM d'`Aead` : la consigne est XChaCha20-Poly1305 ; la phrase « comme le reste du module » de la proposition est inexacte
  (le format G2BK utilise AES-256-GCM et HPKE ; XChaCha n'existait pas dans le module).
- **Clé** : `Hkdf::extract( 'g2rd-restore-dbcarry-v1', secret )` puis `Hkdf::expand( prk, 'g2rd-restore-dbcarry-v1/key' ‖ restore_id ‖ backup_id ‖ compteur, 32 )`,
  où `secret` est la clé éphémère X25519 de la sauvegarde (la même qui rescelle ses segments). Pas de BLAKE2b ni `sodium_crypto_kdf` (exclus par `Sodium`).
  La clé est donc **propre à chaque report** (le compteur y entre) en plus du nonce aléatoire. Jamais écrite.
- **Données associées (AAD)** : `g2rd-restore-dbcarry-v1` ‖ `restore_id` (16 octets) ‖ `backup_id` (16 octets) ‖ prochain segment (`N`) ‖ compteur (`N`) ‖ SHA-256 du report précédent (32 octets, zéros pour le premier).
- **Fichier** : `dbcarry-<backup_id>-<compteur>.bin` dans le dossier de la restauration (privé, créé par `WorkDir::replace_private`), contenu : nonce ‖ chiffré. Nom ajouté à `RestoreDir::OWN` :
  `restore_abort`, les clôtures et la désinstallation le retirent comme le reste.
- **Ancre dans l'état** (`$stage['db_carry']`, rien de secret) : `backup` (id), `next` (rang du prochain segment), `counter`, `sha256` (du fichier), `prev` (empreinte du report précédent).
  L'AAD seule n'empêche pas de reposer un ancien report valide : c'est l'ancre, comparée avant tout déchiffrement, qui l'empêche.
- **Effacement** : clé dérivée, clair du report et secret passent par `Sodium::wipe()` dans un `finally` (jamais `sodium_memzero` direct : il lève en `compat`).

## 4. Transitions

```
(aucun report) --tranche, un segment au moins lu, échéance atteinte, il en reste--> report n°1 (next = segments lus, ancre dans stage)
report n°k     --tranche : ouvre k, relit l'instruction en attente, lit >= 1 segment neuf--> report n°k+1 | fin de passe
fin de passe   : finish() de DumpStatements, stage['db_carry'] = null (les reports restants ne sont PAS retirés ici : une tranche tuée reviendrait à l'ancre précédente ; ils le sont au début de la tranche suivante, quand l'état enregistré porte db_carry = null, et à la clôture), étape suivante (files)
```

- **Progression garantie** : une tranche lit au moins un segment neuf avant de tester l'échéance (la relecture n'est jamais interrompue).
- **Pas de report au dernier segment** : le rapport de fin (tables, clés étrangères, URL) n'est rendu qu'après le dernier segment, comme aujourd'hui.
- **Ordre d'écriture et tranche tuée.** `$stage` n'est persisté qu'après `advance()`. Le report n°k reste sur le disque tant que k+1 n'est pas acquis : les fichiers sont nommés par compteur,
  le reliquat k+1 d'une tranche tuée est retiré avant réécriture, et k n'est retiré qu'à l'ouverture réussie de k+1. Une tranche tuée est donc refaite depuis le report n°k.

## 5. Cas d'échec (tous définitifs, aucun repli en clair)

Code `restore_db_carry_invalid` (phrase : quoi, cause probable, action ; aucune donnée du site ni de la base) pour : ancre incohérente (forme, `backup`, `next`, `counter` hors bornes) ;
fichier absent, trop gros, lien, empreinte différente de l'ancre ; étiquette Poly1305 fausse (report altéré, rejoué, échangé avec une autre restauration ou une autre sauvegarde,
ancre modifiée, segment sauté) ; JSON ou champs invalides ; longueurs relues différentes de `lens` ; longueur de l'instruction en attente différente de `pending`.
`restore_internal_error` si le moteur de chiffrement manque. `SiteRestoreJob` clôt la restauration en `failed` (dossier retiré, secret effacé) : aucun refus de ce lot n'est réessayable.

## 6. Plafond de taille (option C, garde-fou)

Nouveau code `restore_db_too_large` (« base trop volumineuse », quoi / cause / action, sans chiffre variable). Trois contrôles, du plus tôt au plus tard :

1. **`authorize()`**, juste après `assert_chain`, sur l'**index signé**, avant toute écriture et tout téléchargement : un segment `db` de plus de `MAX_DB_SEGMENT_BYTES`, ou une somme des segments `db`
   de plus de `MAX_DB_SQL_BYTES`.
2. **`Stager::database()`**, mêmes règles (défense en profondeur : la passe ne dépend pas de l'appelant).
3. **Pendant la passe, sur les octets de SQL en clair** (la taille de l'index est celle du compressé chiffré : elle sous-estime, constat 3 de la revue).

Valeurs (constantes nommées, **à trancher par le propriétaire**) :

- `MAX_DB_SQL_BYTES` = 2 Gio de SQL. Le banc a mesuré 1,2 Gio (20 Mio/s) ; la reprise le rend faisable, le plafond ne doit pas le refuser. Au-delà, le goulot est l'import (R3), non mesuré.
- `MAX_DB_SEGMENT_BYTES` = 64 Mio (compressé et chiffré, la taille cible des parties). Une tranche relit l'instruction en attente puis un segment neuf : à 256 Mio elle pourrait dépasser `max_execution_time` (30 s) et être tuée en boucle ; à 64 Mio elle coûte environ 3 s.

## 7. Effet sur les tranches et les moteurs

- Tranche de 20 s (plafond 50 s) : la passe `db` s'arrête à la première frontière de segment après l'échéance. Dépassement maximal : un segment, plus la relecture de l'instruction en attente.
- Les segments `db` ne sont plus « tous dans la même tranche » ; les commentaires de `Stager` sont mis à jour.
- Moteur `native` : XChaCha20-Poly1305 de l'extension. Moteur `compat` : `ParagonIE_Sodium_Compat`, report de quelques Kio (0,17 s par 64 Kio). Les essais forcent `compat` par le constructeur de `Sodium`.
- Mémoire : aucun tampon doublé ; le pic reste celui d'avant (le tampon de l'instruction dans `DumpStatements`, jusqu'à 64 Mio).

## 8. Essais prévus (écrits avant le code)

Reprise après chaque frontière de segment ; instruction à cheval sur deux segments, puis sur trois ; report altéré (un bit), tronqué, rejoué (ancien report), échangé (autre restauration, autre sauvegarde),
segment sauté (`next` modifié), compteur modifié, fichier retiré ; tranche tuée après l'écriture du report ; abandon pendant la reprise (`RestoreDir::remove` : aucun fichier, aucun clair) ;
plafond : index (segment, somme), pendant la passe (SQL en clair), report trop gros ; `native` et `compat` ; non-réutilisation du nonce et de la clé d'un report à l'autre.

## 9. Non vérifié à la livraison

Banc Docker de 1,2 Gio (non rejoué) ; mesure du moteur `compat` à grande échelle ; valeurs des plafonds ; relecture de sécurité Opus ; liste des codes côté manager (traductions des messages API).
