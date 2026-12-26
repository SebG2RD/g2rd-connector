# Propositions : passe `db` d'un seul tenant et estimation de bascule bruitée

Date : 27/12/2026. Statut : **proposition, rien n'est codé** (défauts 2 et 4 du banc R2-11, voir `compte-rendu.md`).
Sources lues : `Stager::database()`, `DumpStatements`, `SwitchEstimate`, `StageChecks::finish()`, plan M4 (R2-7, ligne 3923 sur les segments `db`, R3-4).

## 1. Le problème, chiffres du banc

- Passe `db` de 1208,6 Mio de SQL : **59,4 s en une seule étape** (pic 81,3 Mo), soit environ 20 Mio de SQL par seconde.
- Limites : tranche de 20 s (plafond 50 s) et environ 60 s au bout desquelles le CDN rejoue une requête. La passe ne
  s'interrompt qu'entre deux étapes de `Stager::advance()` : la `$deadline` n'est jamais testée **dans** la passe `db`.
- À 246 Mio : 10,2 s, tout va bien. Le seuil pratique d'une tranche de 20 s est donc d'environ 400 Mio de SQL, celui du plafond de 50 s d'environ 1 Gio.
- Hors WP-CLI, le banc tournait avec `max_execution_time` à 0. Sur un hébergement à 30 s, la passe serait tuée
  par PHP vers 600 Mio. Une passe tuée recommence au même point à chaque appel : **elle n'aboutit jamais** (pas de
  corruption : aucun clair n'est écrit, mais aucune progression non plus, et le message vu est générique).

## 2. Pourquoi la passe est monolithique (justification du plan, à ne pas affaiblir)

- Une instruction SQL peut chevaucher deux segments. `DumpStatements` garde dans `$buffer` le début de l'instruction
  (jusqu'à 64 Mio, `MAX_STATEMENT_BYTES`) et son état d'analyse (`in_quote`, `in_ident`, `escape`, `scan`).
- Entre deux tranches (deux requêtes), tout ce qui est gardé doit passer par le disque ou par l'état en base. Y mettre le
  début de l'instruction **en clair** violerait la règle « aucun clair de base sur le disque » (D-M4-5).
- Le plan a prévu la sortie (R2-7 bis, « report chiffré par une clé dérivée de la clé éphémère ») et exige de ne rien contourner.

Ce qu'il faut reporter d'une tranche à l'autre : `$buffer` (instruction en cours), les drapeaux d'analyse, `count`,
`dropped`, `tables`, `foreign_keys`, `header`, et côté `Stager` : `$urls` (siteurl, home) et `$bytes`. Tout le reste est recalculable.

## 3. Options

### Option A (recommandée) : reprise au segment, report scellé

À chaque frontière de segment `db`, si la `$deadline` est atteinte, l'état de `DumpStatements` est **scellé** puis la
tranche s'arrête ; la suivante le rouvre et reprend au segment suivant. L'instruction à cheval n'est jamais en clair sur le disque.

- Scellement : chiffrement authentifié (XChaCha20-Poly1305 de libsodium, comme le reste du module) avec une clé
  **dérivée** de la clé éphémère de la restauration (contexte propre `g2rd-restore-dbcarry-v1`), nonce aléatoire de 24 octets.
- Données associées (AAD) : `restore_id`, `backup_id`, numéro du **prochain** segment, compteur de tranche, empreinte du
  report précédent. Cela empêche de rejouer un ancien report, d'en échanger un entre deux sauvegardes ou de sauter un segment.
- Fichier dans le dossier de la restauration (0600, via `WorkDir`), son empreinte et le prochain segment dans l'état en base ;
  retiré par `restore_abort` et au nettoyage final comme les autres fichiers (`RestoreDir::OWN`).
- Les segments `db` ne sont plus « tous dans la même tranche » : `Stager::database()` rend la main entre deux segments.
- Contrôle de dernier segment : le rapport de fin (`finish()`, tables, clés étrangères) n'est rendu qu'après le dernier segment, comme aujourd'hui.

Sécurité (à revoir par Opus, c'est du code sensible) :
- risque principal : une clé mal dérivée ou un nonce réutilisé. Atténuation : nonce aléatoire par report, clé jamais écrite, essai de non-réutilisation ;
- rejeu ou retour en arrière du report : couvert par l'AAD et la chaîne d'empreintes ; essais d'attaque (report échangé, tronqué, ancien) à écrire d'abord ;
- taille du report : jusqu'à 64 Mio + états, donc un pic mémoire et un fichier de cette taille (écrit une fois par tranche, pas par segment) ;
- le report contient du SQL (donc des données du client) : il est chiffré et supprimé comme le reste, il ne sort jamais du dossier de la restauration.

Limite : le temps d'une tranche dépasse la `$deadline` d'au plus la durée d'**un** segment (environ 2,6 s pour 53 Mo, d'après le banc).
`MAX_SEGMENT_BYTES` du format autorise 1 Gio par segment : tant que les sauvegardes réelles font environ 64 Mio, c'est négligeable,
mais il faut le **vérifier dans l'index signé** (refus clair d'un segment `db` dont la taille annoncée dépasse un plafond, voir option C).

Effort : moyen, environ 3 à 5 jours : sérialisation de l'état de `DumpStatements`, scellement, `Stager::database()` reprenable,
essais (reprise au milieu d'une instruction, attaques sur le report, abandon, rejeu à 61 s comme le CDN), relecture sécurité.

### Option B : reprise par curseur d'octets dans un segment

Même principe que A, mais le curseur est un décalage de bloc **dans** le segment (blocs de 8 à 64 Mio du format G2BK),
pour borner le dépassement même avec de gros segments.

- Avantage : dépassement de `$deadline` borné par un bloc, quelle que soit la taille du segment.
- Risque : touche `SegmentReader` et `PayloadStream`, c'est-à-dire le cœur du format signé. Il faut sauter des blocs sans
  perdre la vérification d'ordre, de troncature et de dernier bloc. À **vérifier d'abord** : si le chiffrement d'un bloc
  dépend du précédent (flux chaîné), la reprise exige de relire le segment depuis son début.
- Effort : élevé (une à deux semaines), plus de surface d'attaque. À ne faire que si des segments `db` de plusieurs centaines de Mio existent.

### Option C : plafond de taille avec refus clair (garde-fou, pas une solution)

Avant de lire le moindre segment, l'index signé donne la taille des segments `db`. Refuser, avec un message explicite, au-dessus d'un plafond
(par exemple une somme de segments dont l'estimation dépasse la tranche).

- Avantage : très simple (une demi-journée), aucun nouveau secret, ne change pas le format.
- Limite : la taille annoncée est celle du texte compressé et chiffré (la passe a mesuré qu'elle sous-estime le SQL : constat 3 de la revue),
  donc le plafond est approximatif ; et une base de 1 Gio reste **non restaurable**.
- Message proposé : « Restauration refusée : la base de données de cette sauvegarde est trop volumineuse pour être préparée en une seule étape
  sur ce site. Cause probable : base de plus de N Mio avec une limite de temps PHP de X s. Action : demander à G2RD d'augmenter la limite de temps
  du site ou de restaurer une sauvegarde plus ancienne, plus petite. » Les codes restent en base.

## 4. Recommandation sur la passe `db`

**Option A, livrée avec l'option C comme garde-fou**, en une tâche R2-7 bis **avant R3**, comme le plan l'exige.

- A supprime la cause (la passe tient dans des tranches) sans affaiblir la règle « aucun clair de base sur le disque ».
- C protège dès le premier jour contre un segment démesuré et donne un refus lisible au lieu d'une passe qui ne finit jamais.
- B n'est pas justifiée tant que les segments `db` restent d'environ 64 Mio : à rouvrir si le banc ou le parc montre le contraire.
- Avant de coder : (1) mesurer en moteur `compat` sur 1 Gio (non fait), (2) mesurer un INSERT de 8 Mio et plus (non fait),
  (3) confirmer la taille réelle des segments `db` du parc, (4) faire relire la conception du scellement par Opus.

Sans R2-7 bis, la restauration d'une base de plus de 400 Mio de SQL doit rester **refusée** (option C seule) : ne pas ouvrir R3 sur ce cas.

## 5. Défaut 4 : estimation de bascule bruitée (`switch_estimate_ms` de 2,5 s à 11,6 s)

Constats dans le code (`SwitchEstimate`, `StageChecks::finish()`) :

- Le coût d'un renommage est **une seule mesure** de 200 créations, renommages et suppressions de fichiers vides, prise à la fin de la préparation.
  Un disque occupé la gonfle (sens sûr : refus), un disque calme l'écrase. Elle sert ensuite à une décision de refus (`restore_switch_too_long`).
- Le débit de hachage est mesuré sur **8 Mio en mémoire** : il ne voit pas la lecture disque à froid, donc il **sous-estime** le coût de relecture des blobs
  (sens **non sûr**). C'est la partie que le banc n'a pas pu mesurer (aucune copie de site réel, voir « Non mesuré »).
- `walk_ms` est la durée du parcours du site vivant, qui dépend de la charge de la machine et du cache disque.
- Une partie de l'écart sur les mesures en portée `db` venait du défaut 1 (3791 fichiers « supprimés » à tort, comptés dans l'estimation) : corrigé.
  L'écart en portée avec fichiers (2,5 s à 11,6 s) reste à expliquer par la charge de l'hôte, cause probable non prouvée.

Options :

1. **Médiane de 3 mesures espacées** du coût de renommage, plus une **seconde mesure avant de refuser** si le résultat dépasse le budget
   (un refus ne tombe que si deux mesures consécutives le confirment). Effort faible (1 jour), sens sûr conservé. Recommandée pour le bruit.
2. **Remesurer au moment de la bascule** (début de R3-4, avant la garde) : l'estimation de la préparation date de plusieurs heures (autorisation jusqu'à 12 h).
   Effort faible, mais dépend de R3 ; à écrire avec R3-4.
3. **Mesurer le hachage sur disque** (relire un vrai blob de l'arbre préparé, hors cache si possible) au lieu de 8 Mio en mémoire. Corrige le sens non sûr ; à valider au banc avec une copie de site réel.
4. Message de refus plus utile : distinguer « disque occupé, réessayer dans quelques minutes » d'un « site trop gros pour ce budget ».

**Recommandation** : 1 + 4 maintenant (petites, sûres), 3 et 2 avec la mesure à froid sur une copie de site réel, qui est de toute façon la condition de lancement de R3.
Aucun changement du budget de 20 s tant que cette mesure n'existe pas.

## 6. Ce qui n'est pas vérifié ici

- Aucune mesure nouvelle : les chiffres sont ceux du banc du 26/12.
- Le caractère chaîné ou non des blocs G2BK (option B) n'a pas été vérifié dans `SegmentReader`.
- Aucun essai sur un hébergement à `max_execution_time` borné (30 s) : les 600 Mio de la section 1 sont un calcul à 20 Mio/s.
