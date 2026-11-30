# Inscriptarc to Ianseo

Module complémentaire Ianseo (PHP + un outil HTML/JS autonome). Langue du projet : français.

## Structure
- `InscriptarcImport/` : le module, à copier dans `htdocs/Modules/Custom/` d'Ianseo. C'est le seul dossier téléchargé par la mise à jour automatique (`src/SelfUpdater.php`).
- `InscriptarcImport/VERSION` : version du module. Le module installé compare ce fichier à celui de la branche `main` (raw.githubusercontent.com) : **ne pas le déplacer ni le renommer**, ni renommer le dossier `InscriptarcImport/`.
- `InscriptarcImport/generateur_import_ianseo_v2.html` : l'outil de conversion CSV/XLS (toute la logique est dans le dernier `<script>`, la ligne géante avant est SheetJS minifié : ne pas la modifier).
- `InscriptarcImport/src/patch/*.txt` : blocs avant/après du correctif de `Partecipants/ListLoad.php`, vérifiés sur Ianseo 20250210 (dépôt `Marakai7406/Ianseo_20250210`). Ne pas les retaper à la main.

## Publier une nouvelle version (quand l'utilisateur demande de « publier »)
1. Choisir le numéro (semver : correctif → X.Y.Z+1, fonctionnalité → X.Y+1.0).
2. Mettre à jour `InscriptarcImport/VERSION`, la ligne `**Version X.Y.Z**` du `README.md`, et ajouter une section `## [X.Y.Z] - AAAA-MM-JJ` en haut de `CHANGELOG.md`.
3. Commiter puis pousser sur `main` (l'utilisateur l'a autorisé pour les publications). Si `main` a avancé, fusionner `origin/main` d'abord, ne jamais forcer.
4. Le workflow `.github/workflows/release.yml` crée alors tout seul le tag `vX.Y.Z` et la release GitHub avec le zip et les notes tirées du CHANGELOG. Vérifier ensuite avec `gh api repos/Marakai7406/Inscriptarc-to-Ianseo/releases/latest`.

La session cloud ne peut pas créer de release ni pousser de tag elle-même : passer par ce workflow.
