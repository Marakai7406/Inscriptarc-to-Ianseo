# Historique des versions

## [1.3.1] - 2026-12-26

- Le module est désormais sous licence GNU LGPL v3 (`COPYING.LESSER`, `COPYING`), avec un fichier `NOTICE` et une mention dans chaque fichier source. Aucun changement de fonctionnement.

## [1.3.0] - 2026-12-25

Correctif de la gestion des seconds tirs pour permettre le bon affichage et l'export des autres tirs.

### Modifié
- Départs additionnels d'un archer : le **tir individuel** (6ᵉ colonne, « Qual. Ind. », `EnIndClEvent`) n'est plus mis à « Non », pour que leurs résultats puissent être exportés. L'équipe, la finale individuelle, la finale par équipe et l'équipe mixte restent à « Non ».
- Conséquence : IANSEO classe aussi ces départs dans le classement individuel par catégorie ; un archer peut donc y apparaître deux fois.

## [1.2.3] - 2026-12-05

### Sécurité
- La mise à jour automatique installe la **dernière release publiée** (contenu figé par un tag) au lieu du contenu de la branche `main` au moment du clic (issue #2, proposée par clepoittevin).
- L'empreinte SHA-256 du zip, publiée avec chaque release, est vérifiée avant toute extraction : une archive tronquée ou modifiée est refusée.
- Tableau de résultat de l'import : seules les classes simples sont recopiées (jamais celles du module, `insc-*`), et une imbrication trop profonde est coupée. Messages : un texte mal encodé reste affiché au lieu de disparaître. Complète la 1.2.1 avec les derniers points de la PR #7.

### Modifié
- Sans accès Internet, plus de bandeau d'avertissement : une mention discrète indique que le module reste sur sa version. Un échec de vérification n'est gardé qu'1 h (24 h pour une vérification réussie).
- Le workflow de publication joint le fichier `InscriptarcImport_vX.Y.Z.zip.sha256` à chaque release.

### Corrigé
- Sans cURL, le téléchargement de secours suit désormais les redirections de GitHub (indispensables pour les fichiers de release).

## [1.2.2] - 2026-12-05

### Corrigé
- Import direct : juste avant l'envoi, le module vérifie que le concours ouvert dans Ianseo est toujours celui affiché. Sinon rien n'est importé et un message l'explique (issue #1, proposée par clepoittevin).
- Mise à jour automatique : droits vérifiés avant de toucher au module, sauvegarde vérifiée, restauration automatique de l'ancienne version si une copie échoue, verrou contre deux mises à jour simultanées (issue #3, proposée par clepoittevin).

## [1.2.1] - 2026-12-03

### Modifié
- La vérification de mise à jour sur GitHub est gardée 24 h : la page ne fait plus attendre jusqu'à 5 s à chaque ouverture, surtout sans Internet. Une ligne discrète indique la version installée et l'heure de la dernière vérification, avec un bouton « Vérifier maintenant ».
- Résumé de conversion : le nombre de lignes ##TARGET## d'origine supprimées du CSV Inscriptarc est indiqué entre parenthèses.

### Sécurité
- Les messages de mise à jour et de correctif sont affichés en texte échappé.
- Le tableau de résultat renvoyé par Ianseo après un import est recopié sans rien d'actif (structure du tableau et texte seulement) : un nom contenant du HTML ne peut plus s'exécuter dans la page.

## [1.2.0] - 2026-11-30

### Ajouté
- **Import direct dans Ianseo** : un bouton « Importer dans Ianseo » envoie les lignes générées à l'import standard d'Ianseo (`Partecipants/ListLoad.php`), sans copier-coller ni téléchargement. Confirmation avec récapitulatif avant l'écriture, puis affichage du résultat d'Ianseo (lignes insérées, mises à jour, refusées) dans le module.
- Choix du concours depuis le module (liste des concours, ouverture via Ianseo).
- Options d'import d'Ianseo : « Écraser les archers existants », « Supprimer les archers précédents » (avec confirmation), « Ne pas mettre à jour les équipes ».
- L'import est bloqué, avec explication, si aucun concours n'est ouvert, si les droits Ianseo sont insuffisants, ou si le correctif de `ListLoad.php` manque pour des lignes `##TARGET##` avec départ.

### Modifié
- Le module s'ouvre dans la fenêtre Ianseo, avec l'en-tête et le menu d'Ianseo, au lieu d'un nouvel onglet.
- Dans Ianseo, les boutons « Télécharger » et « Copier » sont remplacés par l'import direct ; ils restent disponibles quand le fichier HTML est ouvert seul.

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
