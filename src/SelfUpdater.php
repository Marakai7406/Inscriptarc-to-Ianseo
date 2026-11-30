<?php
/**
 * SelfUpdater.php
 *
 * Télécharge l'archive ZIP de la branche GitHub du dépôt, en extrait uniquement
 * le sous-dossier Inscriptarc-to-Ianseo/, sauvegarde l'ancienne version du module
 * puis applique la nouvelle.
 *
 * Nécessite l'extension PHP ZipArchive et un accès Internet sortant du serveur.
 */

require_once __DIR__ . '/UpdateChecker.php';
require_once __DIR__ . '/PureZipExtractor.php';

function Inscriptarc_RecursiveCopy($src, $dst, $excludeTopLevelNames = array())
{
    if (!is_dir($dst)) {
        mkdir($dst, 0755, true);
    }
    $items = scandir($src);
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
            Inscriptarc_RecursiveCopy($s, $d);
        } else {
            copy($s, $d);
        }
    }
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
 * @param string $moduleDir Chemin absolu du dossier Inscriptarc-to-Ianseo sur le serveur.
 * @param array  $log       Tableau passé par référence, rempli de messages à afficher à l'utilisateur.
 * @return bool true si la mise à jour a été appliquée avec succès.
 */
function Inscriptarc_UpdateModule($moduleDir, $ghUser, $ghRepo, $ghBranch, &$log)
{
    $log[] = "Démarrage de la mise à jour du module…";

    $useZipArchive = class_exists('ZipArchive');
    if ($useZipArchive) {
        $log[] = "Extension ZipArchive détectée.";
    } else {
        $log[] = "Extension ZipArchive absente : bascule automatique sur l'extracteur ZIP intégré (nécessite gzinflate/zlib).";
    }

    $zipUrl  = "https://codeload.github.com/{$ghUser}/{$ghRepo}/zip/refs/heads/{$ghBranch}";
    $zipData = Inscriptarc_HttpGet($zipUrl, 30);
    if ($zipData === false) {
        $log[] = "Échec : impossible de télécharger l'archive depuis GitHub (vérifiez l'accès Internet sortant du serveur).";
        return false;
    }

    $tmpZip = tempnam(sys_get_temp_dir(), 'inscriptarc_');
    if ($tmpZip === false || file_put_contents($tmpZip, $zipData) === false) {
        $log[] = "Échec : impossible d'écrire le fichier temporaire de l'archive sur le serveur.";
        return false;
    }

    $tmpExtract = sys_get_temp_dir() . '/inscriptarc_new_' . uniqid();
    mkdir($tmpExtract, 0755, true);
    $found = false;

    if ($useZipArchive) {
        $zip = new ZipArchive();
        if ($zip->open($tmpZip) !== true) {
            @unlink($tmpZip);
            $log[] = "Échec : l'archive téléchargée est invalide ou corrompue.";
            return false;
        }

        // Le zip GitHub contient un dossier racine du type "Inscriptarc-to-Ianseo-main/".
        // On ne garde que son sous-dossier Inscriptarc-to-Ianseo/.
        $rootEntry  = $zip->getNameIndex(0);
        $rootPrefix = explode('/', rtrim($rootEntry, '/'))[0] . '/Inscriptarc-to-Ianseo/';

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
            file_put_contents($destPath, $zip->getFromIndex($i));
        }
        $zip->close();
    } else {
        $allFiles = Inscriptarc_PureUnzip($tmpZip, $log);
        if ($allFiles === false) {
            @unlink($tmpZip);
            return false;
        }

        // Nom du dossier racine = préfixe du premier nom de fichier trouvé (ex: "Inscriptarc-to-Ianseo-main/").
        $firstName  = array_key_first($allFiles);
        $rootPrefix = ($firstName !== null ? explode('/', $firstName)[0] : '') . '/Inscriptarc-to-Ianseo/';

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
            file_put_contents($destPath, $content);
        }
    }

    @unlink($tmpZip);

    if (!$found) {
        Inscriptarc_RecursiveDelete($tmpExtract);
        $log[] = "Échec : le dossier Inscriptarc-to-Ianseo est introuvable dans l'archive GitHub (structure du dépôt modifiée ?). Mise à jour annulée, rien n'a été touché.";
        return false;
    }

    // Sauvegarde de l'ancienne version AVANT d'écraser quoi que ce soit.
    //
    // Important : la sauvegarde est stockée DANS le module lui-même (moduleDir/backups/<horodatage>/),
    // et non comme un dossier frère (moduleDir_backup_...). Ianseo construit son menu avec
    // glob('Modules/Custom/*/menu.php') : un dossier frère contenant une copie de menu.php
    // apparaîtrait comme un module à part entière. Un sous-dossier imbriqué à deux niveaux
    // (backups/<horodatage>/menu.php) n'est en revanche jamais vu par ce glob (vérifié).
    $backupsRoot = $moduleDir . '/backups';
    $backupDir   = $backupsRoot . '/' . date('Ymd_His');
    Inscriptarc_WriteDenyAllHtaccess($backupsRoot);
    // On exclut "backups" de la copie pour ne pas copier le dossier de sauvegardes dans lui-même.
    Inscriptarc_RecursiveCopy($moduleDir, $backupDir, array('backups'));
    $log[] = "Sauvegarde de l'ancienne version créée dans : backups/" . basename($backupDir) . " (invisible du menu Ianseo).";

    $backupsToKeep = 5;
    Inscriptarc_PruneBackups($backupsRoot, $backupsToKeep, $log);

    // Application de la nouvelle version : écrase les fichiers existants,
    // conserve d'éventuels fichiers locaux non présents dans le dépôt (ex: VERSION local si absent côté dépôt).
    Inscriptarc_RecursiveCopy($tmpExtract, $moduleDir);
    Inscriptarc_RecursiveDelete($tmpExtract);

    $newVersion = Inscriptarc_GetLocalVersion($moduleDir);
    $log[]      = "Mise à jour appliquée avec succès. Version installée : {$newVersion}.";
    return true;
}
