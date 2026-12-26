<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-License-Identifier: LGPL-3.0-only

/**
 * ListLoadPatcher.php
 *
 * Détecte et corrige, après confirmation de l'utilisateur, le bloc "##TARGET##"
 * de htdocs/Partecipants/ListLoad.php afin de gérer le 6e champ optionnel
 * (numéro de session) des lignes ##TARGET##.
 *
 * Les blocs "avant" / "après" sont stockés dans src/patch/old_block.txt et
 * src/patch/new_block.txt : ils ont été extraits octet pour octet des fichiers
 * réels (tabulations comprises), pas retapés à la main, pour garantir une
 * correspondance exacte avec le fichier cœur d'Ianseo.
 */

define('INSCRIPTARC_PATCH_DIR', __DIR__ . '/patch');

/**
 * Interdit l'accès web direct au dossier de sauvegardes (défense en profondeur).
 * Sans effet sous Nginx : à configurer manuellement côté serveur dans ce cas.
 */
function Inscriptarc_WriteDenyAllHtaccessIfAvailable($dir)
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

function Inscriptarc_ReadPatchBlock($name)
{
    $path = INSCRIPTARC_PATCH_DIR . '/' . $name;
    if (!is_file($path)) {
        return false;
    }
    return file_get_contents($path);
}

/**
 * Indique l'état du fichier ListLoad.php réel par rapport au correctif.
 * @return string 'needs_patch' | 'already_patched' | 'pattern_not_found' | 'file_missing'
 */
function Inscriptarc_DetectListLoadStatus($listLoadPath)
{
    if (!is_file($listLoadPath) || !is_readable($listLoadPath)) {
        return 'file_missing';
    }

    $content = file_get_contents($listLoadPath);
    $old     = Inscriptarc_ReadPatchBlock('old_block.txt');
    $new     = Inscriptarc_ReadPatchBlock('new_block.txt');

    if ($old !== false && strpos($content, $old) !== false) {
        return 'needs_patch';
    }
    if ($new !== false && strpos($content, $new) !== false) {
        return 'already_patched';
    }
    return 'pattern_not_found';
}

/**
 * Applique le correctif sur ListLoad.php, après sauvegarde horodatée du fichier d'origine.
 * N'agit que si le bloc "avant" est retrouvé EXACTEMENT UNE FOIS, par sécurité.
 *
 * @param array $log Rempli de messages à afficher à l'utilisateur.
 * @return bool true si le correctif a été appliqué avec succès.
 */
function Inscriptarc_ApplyListLoadPatch($listLoadPath, &$log)
{
    if (!is_file($listLoadPath) || !is_writable($listLoadPath)) {
        $log[] = "Échec : " . $listLoadPath . " introuvable ou non modifiable par le serveur web (droits d'écriture ?).";
        return false;
    }

    $content = file_get_contents($listLoadPath);
    $old     = Inscriptarc_ReadPatchBlock('old_block.txt');
    $new     = Inscriptarc_ReadPatchBlock('new_block.txt');

    if ($old === false || $new === false) {
        $log[] = "Échec : fichiers de référence du correctif (src/patch/) introuvables dans le module.";
        return false;
    }

    $occurrences = substr_count($content, $old);
    if ($occurrences === 0) {
        $log[] = "Échec : le bloc attendu n'a pas été retrouvé dans ListLoad.php (fichier déjà modifié différemment, ou version d'Ianseo différente de celle prévue). Aucune modification appliquée.";
        return false;
    }
    if ($occurrences > 1) {
        $log[] = "Échec par sécurité : le bloc a été trouvé {$occurrences} fois (1 seule occurrence attendue). Correctif non appliqué pour éviter toute erreur.";
        return false;
    }

    // Sauvegarde dans un sous-dossier dédié (pas directement dans Partecipants/) et protégé
    // d'un accès web direct, plutôt qu'un simple fichier ".bak_..." à côté de l'original.
    $backupsRoot = dirname($listLoadPath) . '/inscriptarc_backups';
    $backupPath  = $backupsRoot . '/ListLoad.php.bak_' . date('Ymd_His');
    if (!is_dir($backupsRoot)) {
        @mkdir($backupsRoot, 0755, true);
    }
    Inscriptarc_WriteDenyAllHtaccessIfAvailable($backupsRoot);

    if (!copy($listLoadPath, $backupPath)) {
        $log[] = "Échec : impossible de créer la sauvegarde avant modification.";
        return false;
    }

    $newContent = str_replace($old, $new, $content);
    if (file_put_contents($listLoadPath, $newContent) === false) {
        $log[] = "Échec : impossible d'écrire le fichier ListLoad.php modifié (la sauvegarde " . basename($backupPath) . " reste disponible dans inscriptarc_backups/).";
        return false;
    }

    $log[] = "Correctif appliqué avec succès sur ListLoad.php (sauvegarde : inscriptarc_backups/" . basename($backupPath) . ").";

    // Purge : ne conserve que les 5 dernières sauvegardes de ListLoad.php.
    $backupFiles = glob($backupsRoot . '/ListLoad.php.bak_*');
    if ($backupFiles !== false) {
        sort($backupFiles);
        $toDelete = array_slice($backupFiles, 0, max(0, count($backupFiles) - 5));
        foreach ($toDelete as $old_file) {
            @unlink($old_file);
            $log[] = "Ancienne sauvegarde ListLoad.php supprimée (purge) : " . basename($old_file) . ".";
        }
    }

    return true;
}
