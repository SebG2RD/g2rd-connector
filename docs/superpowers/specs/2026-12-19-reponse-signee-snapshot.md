# Réponse signée de GET /snapshot (preuve d'adresse, lot C1, connecteur 1.19)

Contrat repris à l'identique du manager : conception du 03/12/2026
(`docs/superpowers/specs/2026-12-03-preuve-adresse-enrolement-design.md` du manager, § 5 B et
§ 7.1), classe `App\Service\ResponseSignature` (lot M2a).

## Demande et conditions

Le connecteur signe la réponse de `GET /g2rd/v1/snapshot` seulement si **tout** est vrai :

- la requête porte `X-G2RD-Response-Proof: v1` (valeur exacte ; le manager ne l'envoie que si
  `SNAPSHOT_RESPONSE_PROOF_MODE` n'est pas `off`) ;
- `Auth::require_site_token()` a accepté le jeton **pour cette requête**, qu'il soit porté par
  `Authorization: Bearer` ou par le repli `X-G2RD-Token` (`Auth::accepted_token()`). La signature
  de la requête n'est pas exigée (politique `report`) ; un refus, y compris le 401 de la politique
  `required`, n'est jamais signé ;
- la requête porte `X-G2RD-Timestamp` et `X-G2RD-Nonce` non vides ;
- méthode `GET`, route exacte `/g2rd/v1/snapshot`, réponse 200, sans `_jsonp` ni `_envelope` ;
- aucune autre extension n'a déjà servi la réponse, et les en-têtes ne sont pas déjà partis.

Sans la demande, rien ne change : WordPress sert la réponse comme avant (managers ≤ M2a éteint).

## Signature

- Clé : `KeyDerivation::derive( jeton, 'g2rd-response-v1' )` (HMAC-SHA256, clé = jeton,
  message = contexte).
- Chaîne, champs séparés par `\n` :
  `v1-response`, `GET`, `/g2rd/v1/snapshot`, `200`, horodatage de la requête, nonce de la
  requête, sha256 hexadécimal minuscule des octets du corps envoyés.
- En-tête : un seul `X-G2RD-Response-Signature: v1=<64 hexadécimaux minuscules>`, posé par
  `header( …, true )`.
- Octets signés : le connecteur encode lui-même les données (`wp_json_encode()`, sans option,
  comme `WP_REST_Server::serve_request()`), signe ces octets, pose l'en-tête, les écrit et rend
  vrai au filtre `rest_pre_serve_request` (priorité 1001, `Rest\SnapshotResponseProof`). Toute
  erreur laisse WordPress servir la réponse, non signée.

## Bloc `response_proof` et capacité

- Instantané : `"response_proof": {"entetes_deja_envoyes": <n>}`, placé après `capabilities`.
  `n` compte les réponses à signer dont les en-têtes étaient déjà partis, depuis le dernier
  instantané servi (option non autochargée `g2rd_connector_response_proof`, créée seulement
  quand le cas se produit, remise à zéro par la lecture, retirée à la désinstallation).
- Capacité annoncée, toujours : `response_signature` (nom à confirmer côté manager, qui n'en lit
  aucune pour l'instant).

## Vecteurs

`tests/fixtures/response-signature-vectors.json` et `tests/fixtures/key-derivation-vectors.json`
sont des copies à l'octet de ceux du manager (calculés par .NET `HMACSHA256`). Ne pas les
modifier sans mettre à jour les deux dépôts. La comparaison à l'octet est portée par les tests du
manager (`KeyDerivationTest`, `ResponseSignatureTest`) quand les deux dépôts sont côte à côte ;
côté connecteur, les tests rejouent les vecteurs.
