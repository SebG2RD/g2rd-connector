# Mesure de la bascule des fichiers à froid (arbre de substitution)

Extension du banc de la restauration (M4, R2-11), **additive** : rien du banc existant n'est modifié. Les résultats et la
méthode sont dans `docs/essais/2027-01-restauration-r2/mesure-bascule-froid.md`.

**Aucun site réel n'est touché ni lu.** L'arbre est fabriqué dans un volume Docker jetable ; `mesure-bascule.php` refuse de
tourner sans `G2RD_MESURE_FROID=1` et sans le marqueur `/arbre/ARBRE_DE_SUBSTITUTION`. La mesure sur le site réel reste à faire.

## Fichiers

- `fabriquer-extensions.sh` : vraies extensions et thèmes de wordpress.org, dupliqués jusqu'à 30 extensions (conteneur alpine).
- `fabriquer-uploads.php` : `uploads` d'un site e-commerce (originaux, six tailles dérivées, quelques gros fichiers), octets aléatoires.
- `mesure-bascule.php` : `preparer` (liste et blobs), `passage A|B|W`, `debit`, `etat`. N'utilise que les vraies classes du connecteur.
- `lancer-mesure.ps1` : orchestration (vidage du cache du noyau de la VM, conteneur neuf à chaque passage, retrait de nos ressources).
- `resumer.ps1` : moyenne, minimum et maximum par type de passage, depuis `../sortie/mesure-froid.jsonl`.

## Ressources jetables créées (toutes préfixées `g2rd-mesure-froid-`)

Volumes `g2rd-mesure-froid-arbre` et `g2rd-mesure-froid-db`, réseau `g2rd-mesure-froid-net`, conteneur `g2rd-mesure-froid-db`
(MariaDB, mot de passe jetable tiré au hasard et écrit dans `%TEMP%`, jamais dans le dépôt).
Retrait : `./lancer-mesure.ps1 -Action Retirer` (ne retire que ces quatre ressources).

## Fabrication de l'arbre (une fois)

```powershell
docker volume create g2rd-mesure-froid-arbre
docker run --rm -v g2rd-mesure-froid-arbre:/arbre wordpress:6.9-php8.1-apache sh -c 'mkdir -p /arbre/site && cp -a /usr/src/wordpress/. /arbre/site/ && rm -f /arbre/site/wp-config-docker.php && mkdir -p /arbre/site/wp-content/uploads && echo "arbre de substitution, aucun site reel" > /arbre/ARBRE_DE_SUBSTITUTION'
docker run --rm -v g2rd-mesure-froid-arbre:/arbre -v "${PWD}:/s:ro" alpine sh /s/fabriquer-extensions.sh
docker run --rm --user 0 -v g2rd-mesure-froid-arbre:/arbre -v "${PWD}:/s:ro" wordpress:cli-php8.1 php -d memory_limit=256M /s/fabriquer-uploads.php 8300 40
./lancer-mesure.ps1 -Action Preparer        # base de l'ancre
# puis `mesure-bascule.php preparer` (copie chaque fichier en blob), comme dans la méthode du compte rendu
```

## Passages

```powershell
./lancer-mesure.ps1 -Action Passage -Type A -Etat froid -Etiquette c1   # ReturnPoint seul, après vidage du cache
./lancer-mesure.ps1 -Action Passage -Type B -Etat froid -Etiquette c1   # + relecture SHA-256 de chaque blob
./lancer-mesure.ps1 -Action Passage -Type W -Etat froid -Etiquette c1   # parcours du site
./lancer-mesure.ps1 -Action Debit   -Etat froid -Etiquette c1           # débit de relecture, 1er passage puis 2e
./resumer.ps1
```

Après chaque passage A ou B, l'arbre est remis en état (hors mesure) et l'état est contrôlé dans la ligne de résultat.
