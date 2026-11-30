# Historique des versions

## [1.1.1] - 2026-11-30

### Corrigé
- Inscriptarc ajoute désormais dans son export CSV des lignes `##TARGET##` sans le 6ᵉ champ (départ). L'outil les supprime automatiquement et les remplace par ses propres lignes `##TARGET##`, avec le départ. Le résumé indique le nombre de lignes supprimées.

## [1.1.0] - 2026-11-30

### Ajouté
- Vérification automatique des mises à jour depuis GitHub à chaque ouverture du module, et mise à jour en un clic avec sauvegarde horodatée de l'ancienne version.
- Correctif automatique de `Partecipants/ListLoad.php` (prise en compte du 6ᵉ champ « départ » des lignes `##TARGET##`), avec sauvegarde du fichier.
- Extraction ZIP en PHP pur si l'extension `ZipArchive` n'est pas disponible.
- Protection contre les archives malveillantes (« Zip Slip ») pendant la mise à jour.

### Modifié
- Dépôt remis au propre : le module se trouve uniquement dans `InscriptarcImport/`.

## [1.0.0]

- Première version.
