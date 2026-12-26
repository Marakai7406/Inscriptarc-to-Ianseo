# Inscriptarc to Ianseo

Module complémentaire Ianseo (PHP + un outil HTML/JS autonome). Langue du projet : français.

## Règles de travail (John)
- Travail en local → John teste → push sur `dev`. Publication sur `main` uniquement sur décision de John (voir plus bas). Jamais de push forcé.
- Mettre à jour ce CLAUDE.md (sur `dev`) à chaque nouvelle info de contexte. Poser des questions avant d'agir. Tout en français.
- Version : fichier `VERSION` + ligne du README + section en tête du `CHANGELOG.md` (semver).
- Fonctionnement d'IANSEO, tables, vocabulaire : base commune du projet Claude « Modules complémentaires Ianseo » (`kb/base-connaissance-ianseo.md`). Code de référence : dépôt `Marakai7406/Ianseo_20250210` (vérifier toute hypothèse sur le cœur dedans).

## Structure
- `InscriptarcImport/` : le module, à copier dans `htdocs/Modules/Custom/` d'Ianseo. C'est le seul dossier téléchargé par la mise à jour automatique (`src/SelfUpdater.php`).
- `InscriptarcImport/VERSION` : version du module. Depuis 1.2.3, le module installé compare ce fichier à la **dernière release GitHub** (API `releases/latest`), télécharge son zip `InscriptarcImport_vX.Y.Z.zip` et vérifie l'empreinte SHA-256 (fichier `.sha256` joint par le workflow et/ou champ `digest` de GitHub, identiques si les deux existent ; sans empreinte = refus). Les versions ≤ 1.2.2 lisent encore `main/InscriptarcImport/VERSION` et le zip de branche : **ne pas déplacer ni renommer `VERSION` ni le dossier `InscriptarcImport/`**.
- Sans Internet (exigence de John : le PC IANSEO est souvent hors ligne) : aucune alerte, mention discrète, le module reste sur sa version. `Inscriptarc_HttpGet` peut être redéfinie avant l'inclusion (garde `function_exists`) : pratique pour tester sans réseau.
- `InscriptarcImport/generateur_import_ianseo_v2.html` : l'outil de conversion CSV/XLS (toute la logique est dans le dernier `<script>`, la ligne géante avant est SheetJS minifié : ne pas la modifier).
- `InscriptarcImport/src/patch/*.txt` : blocs avant/après du correctif de `Partecipants/ListLoad.php`, vérifiés sur Ianseo 20250210 (dépôt `Marakai7406/Ianseo_20250210`). Ne pas les retaper à la main.

## Branches
- `main` : version publiée. Le module installé chez les utilisateurs lit `main` pour se mettre à jour : on n'y pousse **que** lors d'une publication.
- `dev` : branche de travail commune (plusieurs machines). Tout le développement se fait ici : `git fetch origin dev && git checkout dev` (ou `git pull origin dev`) avant de commencer, puis commit et `git push origin dev`.
- Si une session est sur une autre branche (ex. `claude/...`), partir de `dev` et y fusionner le travail ; ne jamais forcer un push sur `dev` ni sur `main`.

## Publier une nouvelle version (quand l'utilisateur demande de « publier »)
1. Choisir le numéro (semver : correctif → X.Y.Z+1, fonctionnalité → X.Y+1.0).
2. Mettre à jour `InscriptarcImport/VERSION`, la ligne `**Version X.Y.Z**` du `README.md`, et ajouter une section `## [X.Y.Z] - AAAA-MM-JJ` en haut de `CHANGELOG.md`.
3. Commiter sur `dev` et pousser `dev`, puis publier `dev` sur `main` (l'utilisateur l'a autorisé pour les publications) : `git push origin dev:main`. Si `main` a avancé (modification faite directement sur GitHub), fusionner `origin/main` dans `dev` d'abord ; ne jamais forcer.
4. Le workflow `.github/workflows/release.yml` crée alors tout seul le tag `vX.Y.Z` et la release GitHub avec le zip et les notes tirées du CHANGELOG. Vérifier ensuite avec `gh api repos/Marakai7406/Inscriptarc-to-Ianseo/releases/latest`.

La session cloud ne peut pas créer de release ni pousser de tag elle-même : passer par ce workflow.

## Logique de conversion (dernier `<script>` du générateur)
0. Supprime les lignes `##TARGET##` de l'export Inscriptarc (elles n'ont pas le 6ᵉ champ départ) et les compte dans le résumé.
1. Colonnes 7 à 10 (`EnTeamClEvent`, `EnIndFEvent`, `EnTeamFEvent`, `EnTeamMixEvent`) : « 1 » gardé sur la 1re ligne de chaque licence + division, « 0 » ensuite. Une autre division garde ses « 1 » (correctif multi-armes).
   - Colonne 6 (`EnIndClEvent`, clé `IndClEvent`, « Qual. Ind. » dans PopEdit.php ; John l'appelle « Tir individuel ») : laissée telle quelle depuis 1.3.0 (demande de John, 25/12/2026 : sinon les résultats des seconds départs ne sont pas exportés). À ne pas confondre avec `EnIndFEvent` (« Finale Ind. », épreuve individuelle).
   - Effet : IANSEO classe aussi le second départ (`QuClRank`), l'archer peut figurer deux fois dans sa catégorie. L'export FR de 20250210 ne filtre pas sur `EnIndClEvent` et retire déjà le rang du second départ ; l'export de la version de John (rev-16) est différent et n'a pas été lu.
   - LiveScreen 1.2.1+ reconnaît un second tir à `EnIndClEvent=0` : avec 1.3.0, il est classé avec les autres au lieu d'aller sous « Seconds tirs ».
2. `##TARGET##;licence;div;classe;1[;départ]` générées depuis l'XLS (clé licence + départ ; trispot « o/oui » et arme ≠ « co »). Option « Sans numéro de départ » = 5 champs.
- Import direct : POST vers `Partecipants/ListLoad.php` (`TextList=1`, `txtList` séparé par tabulations, options `OverwritePreviousArchers`, `DeletePreviousArchers`, `NoTeamUpdate`) ; droit `AclParticipants/'pAdvancedEntries'` RW. ListLoad importe dans le concours de la session **au moment du POST**. Résultat lu dans le dernier `table.Tabella` hors `form`, recopié sans rien d'actif (ListLoad n'échappe pas les champs).
- `index.php` injecte le `<style>` et le `<body>` du HTML dans la page IANSEO (styles limités à `#insc-app`, script isolé à cause du `$` de jQuery) avec `window.INSCRIPTARC_IANSEO`.

## Bugs et leçons
- Inscriptarc a changé son export (lignes `##TARGET##` sans départ) → suppression automatique (1.1.1).
- Un `ListLoad.php` fourni tout fait venait d'une version d'IANSEO plus récente et cassait l'import sur 20250210 → seul le correctif automatique est documenté.
- Vérification de version synchrone = jusqu'à 5 s d'attente sans Internet → cache 24 h (1.2.1).
- Sauvegardes imbriquées dans le module : un dossier frère avec `menu.php` apparaîtrait dans le menu IANSEO.

## État (25/12/2026)
- John met à jour IANSEO avec son propre module de mise à jour : vérifier le correctif ListLoad.php après chaque mise à jour d'IANSEO (le bloc peut changer).
- v1.3.0 (publiée le 25/12/2026 sur décision de John) : tir individuel gardé sur les seconds départs.
- v1.2.3 (publiée le 05/12/2026, validée par John ; tag et release créés par le workflow, avec `.sha256`).
- 1.2.3 : mise à jour depuis la release vérifiée par SHA-256 (issue #2). 1.2.2 validée par John : reprend les PR #8 (concours vérifié juste avant l'import, endpoint `index.php?inscriptarc=current_tour`) et #6 (mise à jour sûre : pré-vérification, sauvegarde vérifiée, restauration, verrou `backups/.update.lock`).
- Issues et PR proposées par un contributeur externe, clepoittevin : relire tout code externe avant de l'intégrer ; reprendre ses PR sur `dev` (cherry-pick), jamais les fusionner directement dans `main`.
- #5/#7 fermées (corrigé en 1.2.1). #4 corrigée en 1.2.1 (cache 24 h). Issues #1 à #5 et PR #6 à #8 toutes fermées le 05/12/2026 (commentaire « Merci bcp Cédric ! »).
- Cédric = clepoittevin. Audit du 05/12/2026 : toutes ses issues (#1 à #5) et PR (#6 à #8) sont couvertes sur `dev` (1.2.3). Choix assumés : #4 traitée par le cache (pas de vérification asynchrone en JS) ; #8 garde une fenêtre de quelques millisecondes entre vérification et POST (fermable seulement en modifiant ListLoad.php).

## Licence (décision de John, 26/12/2026)
- LGPL v3 (`LGPL-3.0-only`) pour tous les modules de John, actuels et futurs, sauf Entraîneurs (autre projet, non concerné). Mention obligatoire : « Idée originale et développement : Marakai7406 ».
- `COPYING` (GPL v3), `COPYING.LESSER` (LGPL v3) et `NOTICE` existent à la racine (pour GitHub) et dans `InscriptarcImport/` (pour rester avec le module installé) : garder les deux copies identiques. Tout nouveau fichier source reçoit l'en-tête SPDX.
- Buts de John : gratuit pour les clubs, intégration possible par l'équipe de IANSEO, idée toujours attribuée, pouvoir lui-même en tirer de l'argent, éviter la revente tel quel (la LGPL ne l'interdit pas).
- Contributions de Cédric (clepoittevin) : John a son accord écrit pour la LGPL v3 (26/12/2026), rien à lui redemander. Une autre licence (vente, intégration sous la licence de IANSEO) demande aussi son accord pour son code.
- IANSEO 20250210 n'est pas en LGPL : `LICENSE.txt` = FSL-1.1-ALv2 (usage non concurrent, puis Apache 2.0 deux ans après chaque version). Ne pas recopier de code de IANSEO dans un module sans le signaler dans `NOTICE`.
- `src/patch/*.txt` = extraits de `ListLoad.php` de IANSEO : ils restent sous FSL, sans en-tête (comparés octet par octet). SheetJS 0.18.5 : Apache 2.0.
- `main` = `dev` = 1.3.1 (publiée le 26/12/2026 sur décision de John, sans test dans IANSEO) : ajout de la licence, aucun changement de fonctionnement.
