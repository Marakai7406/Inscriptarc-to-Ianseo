<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-FileContributor: clepoittevin
// SPDX-License-Identifier: LGPL-3.0-only

/**
 * SelfUpdater.php
 *
 * Télécharge l'archive ZIP de la dernière release GitHub, vérifie son empreinte SHA-256,
 * en extrait uniquement le sous-dossier InscriptarcImport/ dans un dossier temporaire, puis applique
 * la nouvelle version au module de façon sûre :
 *  1. pré-vérification des droits d'écriture AVANT de toucher au module ;
 *  2. sauvegarde vérifiée de l'ancienne version (backups/<horodatage>/) ;
 *  3. copie de la nouvelle version, avec restauration automatique depuis la
 *     sauvegarde si une écriture échoue en cours de route ;
 *  4. purge des anciennes sauvegardes, uniquement après une mise à jour réussie.
 *
 * Nécessite un accès Internet sortant du serveur. L'extension ZipArchive est
 * utilisée si elle est présente ; sinon, l'extracteur ZIP intégré
 * (PureZipExtractor.php, qui ne dépend que de gzinflate/zlib) prend le relais.
 */

require_once __DIR__ . '/UpdateChecker.php';
require_once __DIR__ . '/PureZipExtractor.php';

/**
 * Préfixe du dossier du module dans l'archive : "InscriptarcImport/" (zip de release) ou
 * "<racine>/InscriptarcImport/" (zip de branche). Repéré grâce au fichier VERSION du module.
 * Renvoie "InscriptarcImport/" par défaut : l'absence du dossier est détectée ensuite.
 */
function Inscriptarc_ModulePrefix(array $names)
{
    foreach ($names as $name) {
        if (preg_match('#^((?:[^/]+/)?InscriptarcImport/)VERSION$#', (string) $name, $m)) {
            return $m[1];
        }
    }
    return 'InscriptarcImport/';
}

/**
 * Copie récursivement $src dans $dst.
 *
 * Chaque opération (scandir, mkdir, copy) est vérifiée : la copie continue malgré
 * une erreur (pour recenser tous les problèmes) mais chaque chemin en échec est
 * remonté à l'appelant.
 *
 * @param string $src
 * @param string $dst
 * @param array  $excludeTopLevelNames Noms ignorés au premier niveau uniquement (ex: "backups").
 * @return array Liste des chemins en erreur (tableau vide si tout s'est bien passé).
 */
function Inscriptarc_RecursiveCopy($src, $dst, $excludeTopLevelNames = array())
{
    $failures = array();
    if (!is_dir($dst) && !@mkdir($dst, 0755, true) && !is_dir($dst)) {
        $failures[] = $dst;
        return $failures; // inutile de tenter de copier le contenu dans un dossier inexistant
    }
    $items = @scandir($src);
    if ($items === false) {
        $failures[] = $src;
        return $failures;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if (in_array($item, $excludeTopLevelNames, true)) {
            continue; // ex: on exclut "backups" pour ne pas se copier soi-même dedans
        }
        $s = $src . '/' . $item;
        $d = $dst . '/' . $item;
        if (is_dir($s)) {
            $failures = array_merge($failures, Inscriptarc_RecursiveCopy($s, $d));
        } elseif (!@copy($s, $d)) {
            $failures[] = $d;
        }
    }
    return $failures;
}

/**
 * Liste récursivement les chemins relatifs (fichiers et dossiers) contenus dans $dir.
 * Les dossiers sont listés avant leur contenu.
 *
 * @return array Tableau [chemin_relatif => 'dir'|'file'].
 */
function Inscriptarc_ListTree($dir, $excludeTopLevelNames = array(), $prefix = '')
{
    $result = array();
    $items  = @scandir($dir);
    if ($items === false) {
        return $result;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        if ($prefix === '' && in_array($item, $excludeTopLevelNames, true)) {
            continue;
        }
        $rel  = $prefix === '' ? $item : $prefix . '/' . $item;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            $result[$rel] = 'dir';
            $result      += Inscriptarc_ListTree($path, array(), $rel);
        } else {
            $result[$rel] = 'file';
        }
    }
    return $result;
}

/**
 * Pré-vérification, AVANT toute modification, que la nouvelle version contenue dans
 * $newDir pourra être écrite dans $moduleDir (et que la sauvegarde pourra être créée).
 *
 * @return array Liste lisible des problèmes détectés (tableau vide si tout est inscriptible).
 */
function Inscriptarc_CheckUpdateWritable($newDir, $moduleDir, $excludeTopLevelNames = array())
{
    $problems = array();

    if (!is_dir($moduleDir) || !is_writable($moduleDir)) {
        $problems[] = "dossier du module non modifiable : " . $moduleDir;
        return $problems; // inutile d'aller plus loin : rien ne pourra être écrit
    }
    $backupsRoot = $moduleDir . '/backups';
    if (file_exists($backupsRoot) && (!is_dir($backupsRoot) || !is_writable($backupsRoot))) {
        $problems[] = "dossier de sauvegardes non modifiable : backups";
    }

    if (@scandir($newDir) === false) {
        $problems[] = "nouvelle version illisible : " . $newDir;
        return $problems;
    }

    // Toute l'arborescence actuelle du module (hors sauvegardes) doit être lisible, sinon la
    // sauvegarde complète serait impossible et la mise à jour serait annulée plus tard.
    foreach (Inscriptarc_ListTree($moduleDir, $excludeTopLevelNames) as $rel => $type) {
        if (!is_readable($moduleDir . '/' . $rel)) {
            $problems[] = ($type === 'dir' ? "dossier illisible" : "fichier illisible")
                . " (la sauvegarde serait incomplète) : " . $rel;
        }
    }

    foreach (Inscriptarc_ListTree($newDir, $excludeTopLevelNames) as $rel => $type) {
        $target = $moduleDir . '/' . $rel;
        if (!file_exists($target)) {
            // Si le dossier parent existe déjà, il doit être modifiable. S'il n'existe pas,
            // il sera créé par la mise à jour elle-même (et vérifié à son propre niveau).
            $parent = dirname($target);
            if (is_dir($parent) && !is_writable($parent)) {
                $problems[] = ($type === 'dir' ? "dossier impossible à créer : " : "fichier impossible à créer : ") . $rel;
            }
            continue;
        }
        if ($type === 'dir') {
            // Un dossier existant n'a besoin d'être modifiable que s'il doit recevoir un élément
            // nouveau : ce cas est vérifié plus haut, au niveau de l'élément à créer (parent).
            if (!is_dir($target)) {
                $problems[] = "un fichier porte le nom d'un dossier de la nouvelle version : " . $rel;
            }
        } else {
            if (is_dir($target)) {
                $problems[] = "un dossier porte le nom d'un fichier de la nouvelle version : " . $rel;
            } elseif (!is_writable($target)) {
                $problems[] = "fichier non modifiable : " . $rel;
            }
        }
    }
    return $problems;
}

/**
 * Ajoute au journal une liste de chemins/problèmes, une ligne par élément, en se limitant
 * aux $max premiers. Les lignes du journal sont du TEXTE BRUT (pas de HTML) : c'est
 * l'affichage qui se charge de l'échappement.
 */
function Inscriptarc_LogPathList($items, &$log, $max = 10)
{
    foreach (array_slice($items, 0, $max) as $item) {
        $log[] = '– ' . $item;
    }
    if (count($items) > $max) {
        $log[] = '… et ' . (count($items) - $max) . ' autre(s).';
    }
}

/**
 * Remet le module dans l'état de la sauvegarde $backupDir après un échec d'application :
 * supprime d'abord les fichiers/dossiers ajoutés par la nouvelle version (absents de
 * l'ancienne), puis recopie depuis la sauvegarde les fichiers que la nouvelle version
 * a pu écraser. Les autres fichiers du module n'ont pas été touchés : ils ne sont pas
 * réécrits (un fichier local en lecture seule ne fait donc pas échouer la restauration).
 *
 * @param array $added    Chemins relatifs [rel => 'dir'|'file'] qui n'existaient pas avant la mise à jour.
 * @param array $replaced Chemins relatifs des fichiers existants que la nouvelle version remplace.
 * @return array Liste des chemins en erreur (tableau vide si la restauration est complète).
 */
function Inscriptarc_RestoreFromBackup($backupDir, $moduleDir, $added, $replaced)
{
    $failures = array();

    // Fichiers ajoutés : suppression.
    foreach ($added as $rel => $type) {
        $p = $moduleDir . '/' . $rel;
        if ($type === 'file' && (is_file($p) || is_link($p)) && !@unlink($p)) {
            $failures[] = $p;
        }
    }
    // Dossiers ajoutés : suppression du plus profond au moins profond (ils doivent être vides).
    $dirs = array();
    foreach ($added as $rel => $type) {
        if ($type === 'dir') {
            $dirs[] = $rel;
        }
    }
    rsort($dirs); // un sous-dossier "a/b" est trié avant son parent "a"
    foreach ($dirs as $rel) {
        $p = $moduleDir . '/' . $rel;
        if (is_dir($p) && !@rmdir($p)) {
            $failures[] = $p;
        }
    }

    // Recopie de l'ancienne version des fichiers remplacés.
    foreach ($replaced as $rel) {
        $from = $backupDir . '/' . $rel;
        $to   = $moduleDir . '/' . $rel;
        if (!is_file($from) || !@copy($from, $to)) {
            $failures[] = $to;
        }
    }
    return $failures;
}

/**
 * Applique au module une nouvelle version déjà extraite dans $tmpExtract.
 * Ne touche pas au réseau : c'est la partie testable de la mise à jour.
 * Ne supprime pas $tmpExtract (c'est à l'appelant de le faire).
 *
 * @param string $tmpExtract Dossier contenant la nouvelle version du module.
 * @param string $moduleDir  Chemin absolu du dossier InscriptarcImport sur le serveur.
 * @param array  $log        Tableau passé par référence, rempli de messages à afficher à l'utilisateur.
 * @return bool true si la nouvelle version a été entièrement appliquée.
 */
function Inscriptarc_ApplyExtractedUpdate($tmpExtract, $moduleDir, &$log)
{
    // Verrou exclusif non bloquant : deux mises à jour lancées en même temps (double clic,
    // deux onglets) ne doivent jamais s'entremêler, sinon la sauvegarde de la seconde
    // mélangerait ancienne et nouvelle version.
    $backupsRoot = $moduleDir . '/backups';
    if (!is_dir($backupsRoot)) {
        @mkdir($backupsRoot, 0755, true);
    }
    $lock = @fopen($backupsRoot . '/.update.lock', 'c');
    if ($lock === false) {
        // Sans doute un problème de droits : la pré-vérification donne un message plus précis.
        $problems = Inscriptarc_CheckUpdateWritable($tmpExtract, $moduleDir, array('backups'));
        if (empty($problems)) {
            $problems[] = "verrou impossible à créer : backups/.update.lock";
        }
        Inscriptarc_LogPrecheckFailure($problems, $log);
        return false;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        $log[] = "Échec : une mise à jour du module est déjà en cours. Patientez quelques instants puis rechargez la page. Rien n'a été modifié.";
        return false;
    }
    $ok = Inscriptarc_ApplyExtractedUpdateLocked($tmpExtract, $moduleDir, $log);
    flock($lock, LOCK_UN);
    fclose($lock);
    return $ok;
}

/**
 * Ajoute au journal le message d'annulation suite à l'échec de la pré-vérification.
 */
function Inscriptarc_LogPrecheckFailure($problems, &$log)
{
    $log[] = "Échec : la nouvelle version ne peut pas être écrite dans le dossier du module (droits insuffisants, fichier illisible ou conflit de noms). Mise à jour annulée, rien n'a été modifié. "
        . "Problème(s) détecté(s) (" . count($problems) . ") :";
    Inscriptarc_LogPathList($problems, $log);
}

/**
 * Corps de Inscriptarc_ApplyExtractedUpdate, appelé uniquement verrou acquis.
 */
function Inscriptarc_ApplyExtractedUpdateLocked($tmpExtract, $moduleDir, &$log)
{
    // "backups" n'est jamais copié depuis la nouvelle version ni sauvegardé dans lui-même.
    $exclude = array('backups');

    // 1) Pré-vérification : on n'a encore rien touché.
    $problems = Inscriptarc_CheckUpdateWritable($tmpExtract, $moduleDir, $exclude);
    if (!empty($problems)) {
        Inscriptarc_LogPrecheckFailure($problems, $log);
        return false;
    }

    // Recensement de ce que la nouvelle version va ajouter ou remplacer (pour pouvoir revenir
    // en arrière précisément en cas d'échec pendant la copie).
    $added    = array();
    $replaced = array();
    foreach (Inscriptarc_ListTree($tmpExtract, $exclude) as $rel => $type) {
        if (!file_exists($moduleDir . '/' . $rel)) {
            $added[$rel] = $type;
        } elseif ($type === 'file') {
            $replaced[] = $rel;
        }
    }

    // 2) Sauvegarde de l'ancienne version AVANT d'écraser quoi que ce soit.
    //
    // Important : la sauvegarde est stockée DANS le module lui-même (moduleDir/backups/<horodatage>/),
    // et non comme un dossier frère (moduleDir_backup_...). Ianseo construit son menu avec
    // glob('Modules/Custom/*/menu.php') : un dossier frère contenant une copie de menu.php
    // apparaîtrait comme un module à part entière. Un sous-dossier imbriqué à deux niveaux
    // (backups/<horodatage>/menu.php) n'est en revanche jamais vu par ce glob (vérifié).
    $backupsRoot = $moduleDir . '/backups';
    Inscriptarc_WriteDenyAllHtaccess($backupsRoot);
    $stamp     = date('Ymd_His');
    $backupDir = $backupsRoot . '/' . $stamp;
    // mkdir non récursif = création atomique : un nom déjà pris (deux mises à jour dans la
    // même seconde) fait échouer mkdir et on passe au suffixe suivant.
    for ($n = 2; !@mkdir($backupDir, 0755); $n++) {
        if (!file_exists($backupDir) || $n > 100) {
            $log[] = "Échec : impossible de créer le dossier de sauvegarde dans backups/. Mise à jour annulée, le module n'a pas été modifié.";
            return false;
        }
        $backupDir = $backupsRoot . '/' . $stamp . '_' . $n;
    }
    $backupName = 'backups/' . basename($backupDir);
    $failures = Inscriptarc_RecursiveCopy($moduleDir, $backupDir, $exclude);
    if (!empty($failures)) {
        Inscriptarc_RecursiveDelete($backupDir);
        $log[] = "Échec : la sauvegarde de la version actuelle n'a pas pu être créée entièrement. "
            . "Mise à jour annulée, le module n'a pas été modifié (sauvegarde partielle supprimée). "
            . "Chemin(s) en erreur :";
        Inscriptarc_LogPathList($failures, $log);
        return false;
    }
    $log[] = "Sauvegarde de l'ancienne version créée dans : {$backupName} (invisible du menu Ianseo).";

    // 3) Application de la nouvelle version : écrase les fichiers existants,
    // conserve d'éventuels fichiers locaux non présents dans le dépôt (ex: VERSION local si absent côté dépôt).
    $failures = Inscriptarc_RecursiveCopy($tmpExtract, $moduleDir, $exclude);
    if (!empty($failures)) {
        $log[] = "Échec pendant la copie de la nouvelle version. Chemin(s) en erreur :";
        Inscriptarc_LogPathList($failures, $log);
        $restoreFailures = Inscriptarc_RestoreFromBackup($backupDir, $moduleDir, $added, $replaced);
        if (empty($restoreFailures)) {
            // La sauvegarde de cette tentative fait doublon avec le module restauré : on la
            // supprime pour éviter que les échecs répétés n'accumulent des sauvegardes.
            Inscriptarc_RecursiveDelete($backupDir);
            $log[] = "L'ancienne version a été restaurée automatiquement : le module est revenu à son état d'avant la mise à jour (sauvegarde temporaire {$backupName} supprimée).";
        } else {
            $log[] = "ATTENTION : la restauration automatique a échoué, le module peut être dans un état incohérent. "
                . "Restaurez-le manuellement en recopiant le contenu du dossier " . $backupDir
                . " dans " . $moduleDir . ". Chemin(s) en erreur pendant la restauration :";
            Inscriptarc_LogPathList($restoreFailures, $log);
        }
        return false; // aucune purge des sauvegardes après un échec
    }

    // 4) Purge des anciennes sauvegardes, seulement maintenant que la mise à jour a réussi.
    $backupsToKeep = 5;
    Inscriptarc_PruneBackups($backupsRoot, $backupsToKeep, $log);

    $newVersion = Inscriptarc_GetLocalVersion($moduleDir);
    $log[]      = "Mise à jour appliquée avec succès. Version installée : " . $newVersion . ".";
    return true;
}

/**
 * Crée, si elle n'existe pas déjà, une règle Apache interdisant tout accès direct
 * au dossier (défense en profondeur : les sauvegardes contiennent du code PHP
 * qui ne doit jamais être exécuté ou téléchargé directement via une URL).
 * Sans effet sous Nginx : à configurer manuellement côté serveur dans ce cas.
 */
function Inscriptarc_WriteDenyAllHtaccess($dir)
{
    $path = $dir . '/.htaccess';
    if (is_file($path)) {
        return;
    }
    @mkdir($dir, 0755, true);
    @file_put_contents($path, "# Généré automatiquement : interdit tout accès direct à ce dossier de sauvegardes.\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n");
}

/**
 * Ne conserve que les $keep sauvegardes les plus récentes dans $backupsRoot
 * (sous-dossiers nommés par un horodatage, donc triables alphabétiquement).
 */
function Inscriptarc_PruneBackups($backupsRoot, $keep, &$log)
{
    if (!is_dir($backupsRoot)) {
        return;
    }
    $entries = array();
    foreach (scandir($backupsRoot) as $item) {
        if ($item === '.' || $item === '..' || $item === '.htaccess') {
            continue;
        }
        if (is_dir($backupsRoot . '/' . $item)) {
            $entries[] = $item;
        }
    }
    sort($entries); // les noms sont des horodatages AAAAMMJJ_HHMMSS, donc triables tels quels
    $toDelete = array_slice($entries, 0, max(0, count($entries) - $keep));
    foreach ($toDelete as $old) {
        Inscriptarc_RecursiveDelete($backupsRoot . '/' . $old);
        $log[] = "Ancienne sauvegarde supprimée (purge, conservation des {$keep} dernières) : {$old}.";
    }
}

/**
 * Protection "Zip Slip" : refuse tout chemin relatif issu d'une archive qui tenterait
 * de sortir du dossier d'extraction prévu (via "..", un chemin absolu, ou un caractère nul).
 * Sans ce contrôle, une entrée d'archive malveillante (compte GitHub compromis, dépôt mal
 * configuré, etc.) pourrait écrire un fichier n'importe où sur le serveur.
 */
function Inscriptarc_IsSafeRelativePath($relative)
{
    if ($relative === '' || strpos($relative, "\0") !== false) {
        return false;
    }
    // Chemin absolu (Unix "/..." ou Windows "C:\...")
    if ($relative[0] === '/' || $relative[0] === '\\' || preg_match('#^[a-zA-Z]:#', $relative)) {
        return false;
    }
    $parts = preg_split('#[\\\\/]+#', $relative);
    foreach ($parts as $part) {
        if ($part === '..') {
            return false;
        }
    }
    return true;
}

function Inscriptarc_RecursiveDelete($dir)
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $p = $dir . '/' . $item;
        if (is_dir($p)) {
            Inscriptarc_RecursiveDelete($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/**
 * Applique la mise à jour du module depuis GitHub.
 *
 * @param string $moduleDir Chemin absolu du dossier InscriptarcImport sur le serveur.
 * @param array  $log       Tableau passé par référence, rempli de messages à afficher à l'utilisateur.
 * @return bool true si la mise à jour a été appliquée avec succès.
 */
function Inscriptarc_UpdateModule($moduleDir, $ghUser, $ghRepo, &$log)
{
    $log[] = "Démarrage de la mise à jour du module…";

    $useZipArchive = class_exists('ZipArchive');
    if ($useZipArchive) {
        $log[] = "Extension ZipArchive détectée.";
    } else {
        $log[] = "Extension ZipArchive absente : bascule automatique sur l'extracteur ZIP intégré (nécessite gzinflate/zlib).";
    }

    // Dernière release (contenu figé par un tag) et son empreinte SHA-256, relues au moment du clic.
    $release = Inscriptarc_FetchLatestRelease($ghUser, $ghRepo);
    if (!$release['ok']) {
        $log[] = "Échec : " . $release['error'] . " Mise à jour annulée, rien n'a été touché.";
        return false;
    }
    $localVersion = Inscriptarc_GetLocalVersion($moduleDir);
    if (!version_compare($release['remoteVersion'], $localVersion, '>')) {
        $log[] = "Le module est déjà à jour (version " . $localVersion . "). Rien n'a été modifié.";
        return false;
    }
    $log[] = "Version à installer : " . $release['remoteVersion'] . " (release GitHub v" . $release['remoteVersion'] . ").";

    $zipData = Inscriptarc_HttpGet($release['zipUrl'], 60);
    if ($zipData === false) {
        $log[] = "Échec : impossible de télécharger l'archive de la release depuis GitHub (vérifiez l'accès Internet sortant du serveur).";
        return false;
    }
    // Vérification d'intégrité AVANT toute extraction : une archive tronquée ou modifiée est refusée.
    $actual = hash('sha256', $zipData);
    if (!hash_equals($release['sha256'], $actual)) {
        $log[] = "Échec par sécurité : l'empreinte SHA-256 de l'archive téléchargée ne correspond pas à celle publiée avec la release. Mise à jour annulée, rien n'a été touché.";
        return false;
    }
    $log[] = "Empreinte SHA-256 de l'archive vérifiée.";

    $tmpZip = tempnam(sys_get_temp_dir(), 'inscriptarc_');
    if ($tmpZip === false || file_put_contents($tmpZip, $zipData) === false) {
        if ($tmpZip !== false) {
            @unlink($tmpZip);
        }
        $log[] = "Échec : impossible d'écrire le fichier temporaire de l'archive sur le serveur.";
        return false;
    }
    unset($zipData);

    $tmpExtract = sys_get_temp_dir() . '/inscriptarc_new_' . uniqid();
    if (!@mkdir($tmpExtract, 0755, true)) {
        @unlink($tmpZip);
        $log[] = "Échec : impossible de créer le dossier temporaire d'extraction sur le serveur.";
        return false;
    }
    $found       = false;
    $writeErrors = array(); // fichiers de la nouvelle version qui n'ont pas pu être extraits

    if ($useZipArchive) {
        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            Inscriptarc_RecursiveDelete($tmpExtract);
            $log[] = "Échec : l'archive téléchargée est invalide ou corrompue.";
            return false;
        }

        // Le zip de release contient InscriptarcImport/ à la racine (ancien zip de branche :
        // sous un dossier "Inscriptarc-to-Ianseo-main/"). On ne garde que InscriptarcImport/.
        $names = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $rootPrefix = Inscriptarc_ModulePrefix($names);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (strpos($name, $rootPrefix) !== 0) {
                continue;
            }
            $relative = substr($name, strlen($rootPrefix));
            if ($relative === '' || substr($name, -1) === '/') {
                continue; // dossier : recréé implicitement via les fichiers qu'il contient
            }
            if (!Inscriptarc_IsSafeRelativePath($relative)) {
                $log[] = "Échec par sécurité : entrée d'archive suspecte ignorée (chemin invalide) : " . $name;
                continue;
            }
            $found    = true;
            $destPath = $tmpExtract . '/' . $relative;
            @mkdir(dirname($destPath), 0755, true);
            $content = $zip->getFromIndex($i);
            if ($content === false || @file_put_contents($destPath, $content) === false) {
                $writeErrors[] = $relative;
            }
        }
        $zip->close();
    } else {
        $allFiles = Inscriptarc_PureUnzip($tmpZip, $log);
        if ($allFiles === false) {
            @unlink($tmpZip);
            Inscriptarc_RecursiveDelete($tmpExtract);
            return false;
        }

        $rootPrefix = Inscriptarc_ModulePrefix(array_keys($allFiles));

        foreach ($allFiles as $name => $content) {
            if (strpos($name, $rootPrefix) !== 0) {
                continue;
            }
            $relative = substr($name, strlen($rootPrefix));
            if ($relative === '') {
                continue;
            }
            if (!Inscriptarc_IsSafeRelativePath($relative)) {
                $log[] = "Échec par sécurité : entrée d'archive suspecte ignorée (chemin invalide) : " . $name;
                continue;
            }
            $found    = true;
            $destPath = $tmpExtract . '/' . $relative;
            @mkdir(dirname($destPath), 0755, true);
            if (@file_put_contents($destPath, $content) === false) {
                $writeErrors[] = $relative;
            }
        }
        unset($allFiles);
    }

    @unlink($tmpZip);

    if (!$found) {
        Inscriptarc_RecursiveDelete($tmpExtract);
        $log[] = "Échec : le dossier InscriptarcImport est introuvable dans l'archive GitHub (structure du dépôt modifiée ?). Mise à jour annulée, rien n'a été touché.";
        return false;
    }
    if (!empty($writeErrors)) {
        // Une nouvelle version incomplète ne doit jamais être appliquée.
        Inscriptarc_RecursiveDelete($tmpExtract);
        $log[] = "Échec : extraction incomplète de l'archive dans le dossier temporaire du serveur (disque plein ou droits insuffisants ?). "
            . "Mise à jour annulée, rien n'a été touché. Fichier(s) en erreur :";
        Inscriptarc_LogPathList($writeErrors, $log);
        return false;
    }

    $ok = Inscriptarc_ApplyExtractedUpdate($tmpExtract, $moduleDir, $log);
    Inscriptarc_RecursiveDelete($tmpExtract);
    return $ok;
}
