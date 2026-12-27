#!/bin/sh
# Arbre de substitution, étape 2 : vraies extensions et thèmes de wordpress.org (téléchargement public),
# dupliqués sous d'autres noms jusqu'à ~30 extensions. S'exécute dans un conteneur alpine, volume monté en /arbre.
set -eu
cd /arbre/site/wp-content
for slug in woocommerce contact-form-7 wordpress-seo elementor akismet classic-editor updraftplus wp-mail-smtp redirection query-monitor duplicate-post really-simple-ssl litespeed-cache woocommerce-gateway-stripe mailchimp-for-wp advanced-custom-fields tablepress wpforms-lite jetpack; do
  wget -q -O "/tmp/$slug.zip" "https://downloads.wordpress.org/plugin/$slug.latest-stable.zip" && unzip -q -o "/tmp/$slug.zip" -d plugins && echo "plugin $slug" || echo "ECHEC $slug"
  rm -f "/tmp/$slug.zip"
done
for slug in astra generatepress storefront; do
  wget -q -O "/tmp/$slug.zip" "https://downloads.wordpress.org/theme/$slug.latest-stable.zip" && unzip -q -o "/tmp/$slug.zip" -d themes && echo "theme $slug" || echo "ECHEC $slug"
  rm -f "/tmp/$slug.zip"
done
# Duplication jusqu'à 30 extensions (arbres réels recopiés sous un autre nom).
n=$(find plugins -mindepth 1 -maxdepth 1 -type d | wc -l)
i=1
for d in $(find plugins -mindepth 1 -maxdepth 1 -type d | sort); do
  [ "$n" -ge 30 ] && break
  cp -a "$d" "$d-copie-$i"; n=$((n+1)); i=$((i+1))
done
echo "extensions: $(find plugins -mindepth 1 -maxdepth 1 -type d | wc -l)  fichiers plugins: $(find plugins -type f | wc -l)"
