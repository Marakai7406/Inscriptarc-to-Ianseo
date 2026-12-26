# Inscriptarc to Ianseo

**Version 1.3.1**

Ce module complémentaire pour **Ianseo** permet l'intégration facilitée dans le logiciel d'une gestion des inscriptions via **Inscriptarc**. Il gère également les départs additionnels des archers : le tir individuel reste à « Oui » (résultats exportables), l'équipe et les finales passent à « Non ».

## Installation

1. Ajoutez le dossier téléchargé `InscriptarcImport` tel quel dans le dossier `htdocs > Modules > Custom`.
2. Utilisez le module dans Ianseo depuis l'onglet **Modules** > **Import Inscriptarc** : il s'ouvre directement dans la fenêtre Ianseo, sous le menu habituel.

## Utilisation

1. Déposez l'export CSV « Export pour I@nseo » d'Inscriptarc, puis l'export XLS personnalisé contenant les blasons.
2. Vérifiez l'aperçu et les éventuels avertissements.
3. Dans **Importer dans Ianseo**, choisissez le concours (le concours ouvert dans Ianseo est présélectionné ; en choisir un autre l'ouvre dans Ianseo), réglez les options d'import puis cliquez sur **Importer dans Ianseo**. Après confirmation, les lignes sont envoyées à l'import standard d'Ianseo (*Participants > Import*) et le résultat (lignes insérées, mises à jour, refusées) s'affiche sous le bouton.

L'import direct nécessite le droit Ianseo d'écriture sur « Participants avancés » (le même que pour *Participants > Import*). Tant que le correctif de `ListLoad.php` n'est pas appliqué, l'import des lignes `##TARGET##` avec numéro de départ est bloqué (cochez « Sans numéro de départ » ou appliquez le correctif).

Le fichier `generateur_import_ianseo_v2.html` peut aussi être ouvert seul dans un navigateur, hors d'Ianseo : l'import direct est alors remplacé par les boutons « Télécharger » et « Copier ».

## Correctif de `ListLoad.php`

Pour profiter du module à 100 % (prise en compte du numéro de départ/session de chaque inscription), le fichier `htdocs/Partecipants/ListLoad.php` de Ianseo doit être légèrement adapté.

Le module s'en charge automatiquement : à chaque ouverture du module, celui-ci détecte si le correctif est déjà présent. S'il manque, un bandeau propose de l'appliquer en un clic (avec confirmation et sauvegarde horodatée automatique du fichier avant modification). Si le fichier a été modifié autrement ou correspond à une version d'Ianseo différente, le module vous avertit sans rien modifier.

Le correctif a été vérifié sur Ianseo 20250210.

## Mise à jour du module

À l'ouverture du module, la version installée (fichier `VERSION`) est comparée à la **dernière release publiée** sur GitHub (vérification gardée 24 h, bouton « Vérifier maintenant »). Si une version plus récente existe, un bandeau le signale et propose une mise à jour en un clic : le module télécharge le zip de cette release, **vérifie son empreinte SHA-256** (publiée avec la release), sauvegarde l'ancienne version du dossier `InscriptarcImport` (horodatée, à côté de celui-ci) puis installe la nouvelle. Si une copie échoue, l'ancienne version est remise en place automatiquement.

Sans accès Internet, le module fonctionne normalement : il l'indique discrètement et reste sur sa version. Une archive dont l'empreinte ne correspond pas est refusée, rien n'est modifié.

Prérequis côté serveur pour que la mise à jour automatique fonctionne :
- accès Internet sortant depuis PHP (cURL, ou `allow_url_fopen` activé) ;
- droits d'écriture du serveur web sur le dossier `Modules/Custom/InscriptarcImport` et sur `Partecipants/ListLoad.php`.

L'extraction de l'archive utilise l'extension PHP `ZipArchive` si elle est disponible, et bascule automatiquement sur un extracteur ZIP minimal écrit en PHP pur (`src/PureZipExtractor.php`, basé sur `gzinflate`/zlib) si elle ne l'est pas — ce qui couvre la quasi-totalité des hébergements, `zlib` étant quasiment toujours disponible contrairement à `ZipArchive`.

Si l'accès Internet ou les droits d'écriture manquent, le module l'indique clairement au lieu d'échouer silencieusement ; la mise à jour manuelle (remplacement des fichiers depuis GitHub) reste toujours possible.

## Sauvegardes et restauration

- **Avant toute mise à jour du module** : une copie complète du dossier `InscriptarcImport` est créée dans `InscriptarcImport/backups/AAAAMMJJ_HHMMSS/`.
- **Avant tout correctif de `ListLoad.php`** : une copie du fichier est créée dans `Partecipants/inscriptarc_backups/ListLoad.php.bak_AAAAMMJJ_HHMMSS`.

Ces deux dossiers de sauvegardes sont volontairement **imbriqués** (et non des dossiers frères) : Ianseo construit son menu avec `glob('Modules/Custom/*/menu.php')`, qui ne descend qu'un seul niveau. Un dossier de sauvegarde placé à côté du module (contenant lui aussi un `menu.php`) serait donc détecté comme un module à part entière et apparaîtrait dans le menu Ianseo. Imbriqué deux niveaux plus bas, il est invisible pour ce `glob`, ce qui a été vérifié avec le code réel d'Ianseo. Chaque dossier de sauvegardes contient aussi un `.htaccess` interdisant tout accès web direct (sous Apache ; à configurer manuellement sous Nginx).

Seules les **5 dernières** sauvegardes de chaque type sont conservées : à chaque nouvelle sauvegarde, les plus anciennes sont automatiquement supprimées.

Pour restaurer manuellement (par FTP/SFTP ou gestionnaire de fichiers de l'hébergeur) :
- *Module* : supprimez le contenu actuel de `InscriptarcImport` (hors sous-dossier `backups`), copiez-y le contenu de `InscriptarcImport/backups/<horodatage le plus récent>/`.
- *ListLoad.php* : supprimez le `ListLoad.php` défaillant, copiez `Partecipants/inscriptarc_backups/ListLoad.php.bak_<horodatage>` le plus récent vers `Partecipants/ListLoad.php`.

## Licence

Idée originale et développement : [Marakai7406](https://github.com/Marakai7406). Contributions : [clepoittevin](https://github.com/clepoittevin).

Module libre et gratuit, sous licence [GNU LGPL v3](COPYING.LESSER) (`LGPL-3.0-only`), sans garantie. Toute redistribution, même modifiée, doit conserver la licence et le fichier [NOTICE](NOTICE). Les extraits de `ListLoad.php` de IANSEO et la bibliothèque SheetJS gardent leur propre licence, détaillée dans `NOTICE`.
