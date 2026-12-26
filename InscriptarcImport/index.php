<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-FileContributor: clepoittevin
// SPDX-License-Identifier: LGPL-3.0-only

/**
 * index.php — Point d'entrée du module Inscriptarc to Ianseo.
 *
 * Comportement :
 *  1. Contrôle d'accès IANSEO.
 *  2. À l'ouverture du module : vérifie la version locale (fichier VERSION) par rapport
 *     à celle publiée sur GitHub (résultat gardé 24 h, bouton « Vérifier maintenant »),
 *     et l'état du correctif ListLoad.php.
 *  3. Affiche la page DANS l'interface Ianseo (en-tête, menu) : bannières
 *     d'information/action si nécessaire, puis l'outil generateur_import_ianseo_v2.html
 *     (son <style> et le contenu de son <body>, sans modification du fichier sur disque).
 *  4. Fournit à l'outil la configuration de l'import direct (concours ouvert, liste des
 *     concours, droits, état du correctif) : l'import lui-même est envoyé par l'outil à
 *     Partecipants/ListLoad.php d'Ianseo, exactement comme un import manuel.
 *  5. Traite les actions de mise à jour (POST), avec confirmation explicite
 *     côté utilisateur (bouton) et jeton anti-rejeu en session.
 */

require_once(dirname(__FILE__, 4) . '/config.php');

// Même niveau de droit que les autres modules génériques pour la simple consultation.
checkFullACL(AclModules, 'modGeneric', AclReadOnly);

// --- concours actuellement ouvert dans la session Ianseo (JSON, lecture seule) ---
// Interrogé par l'outil juste avant l'import direct : Partecipants/ListLoad.php importe
// dans $_SESSION['TourId'] tel qu'il est AU MOMENT DU POST, qui peut avoir changé depuis
// l'affichage de la page (autre concours ouvert dans un autre onglet).
// Traité ici, avant la vérification de version GitHub (appel réseau) et tout rendu HTML.
// Aucune écriture, aucun effet de bord.
if (isset($_GET['inscriptarc']) && $_GET['inscriptarc'] === 'current_tour') {
    $CurrentTourId = !empty($_SESSION['TourId']) ? (int) $_SESSION['TourId'] : 0;
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array(
        'tourId'   => $CurrentTourId,
        'tourName' => $CurrentTourId ? (string) ($_SESSION['TourName'] ?? '') : '',
    ), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); // nom mal encodé : tourId reste exploitable
    exit;
}

define('INSCRIPTARC_MODULE_DIR',     dirname(__FILE__));
define('INSCRIPTARC_GITHUB_USER',    'Marakai7406');
define('INSCRIPTARC_GITHUB_REPO',    'Inscriptarc-to-Ianseo');

require_once INSCRIPTARC_MODULE_DIR . '/src/UpdateChecker.php';
require_once INSCRIPTARC_MODULE_DIR . '/src/SelfUpdater.php';
require_once INSCRIPTARC_MODULE_DIR . '/src/ListLoadPatcher.php';

// index.php est dans htdocs/Modules/Custom/InscriptarcImport/
// -> 4 niveaux au-dessus = htdocs, puis Partecipants/ListLoad.php
$ListLoadPath = dirname(__FILE__, 4) . '/Partecipants/ListLoad.php';

// --- jeton anti-rejeu (CSRF) stocké en session ---
if (empty($_SESSION['InscriptarcToken'])) {
    $_SESSION['InscriptarcToken'] = bin2hex(random_bytes(16));
}
$InscriptarcToken = $_SESSION['InscriptarcToken'];

// --- traitement d'une action (mise à jour module / correctif ListLoad) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inscriptarc_action'])) {
    $action = (string) $_POST['inscriptarc_action'];
    // Une action qui ÉCRIT sur le disque exige le niveau Lecture/Écriture du module
    // (même périmètre ACL 'modGeneric' que la consultation, mais pas en lecture seule).
    // Revérifier la version disponible ne modifie ni IANSEO ni le module : la lecture suffit.
    checkFullACL(AclModules, 'modGeneric', $action === 'check_update' ? AclReadOnly : AclReadWrite);

    if (!hash_equals($InscriptarcToken, (string) ($_POST['inscriptarc_token'] ?? ''))) {
        $_SESSION['InscriptarcFlash'] = array(
            'type'  => 'error',
            'lines' => array("Jeton de sécurité invalide ou expiré, merci de réessayer."),
        );
    } else {
        $log    = array();

        if ($action === 'update_module') {
            $ok = Inscriptarc_UpdateModule(
                INSCRIPTARC_MODULE_DIR,
                INSCRIPTARC_GITHUB_USER,
                INSCRIPTARC_GITHUB_REPO,
                $log
            );
            $_SESSION['InscriptarcFlash'] = array('type' => $ok ? 'ok' : 'error', 'lines' => $log);
        } elseif ($action === 'patch_listload') {
            $ok = Inscriptarc_ApplyListLoadPatch($ListLoadPath, $log);
            $_SESSION['InscriptarcFlash'] = array('type' => $ok ? 'ok' : 'error', 'lines' => $log);
        } elseif ($action === 'check_update') {
            Inscriptarc_CheckRemoteVersionCached(INSCRIPTARC_MODULE_DIR, INSCRIPTARC_GITHUB_USER, INSCRIPTARC_GITHUB_REPO,
                Inscriptarc_GetLocalVersion(INSCRIPTARC_MODULE_DIR), true);
        }
    }

    // Pattern Post/Redirect/Get : on évite qu'un F5 ne relance l'action.
    CD_redirect($CFG->ROOT_DIR . 'Modules/Custom/InscriptarcImport/index.php');
    exit;
}

// --- message affiché une fois, suite à une action précédente ---
$Flash = isset($_SESSION['InscriptarcFlash']) ? $_SESSION['InscriptarcFlash'] : null;
unset($_SESSION['InscriptarcFlash']);

// --- vérification de version (résultat gardé 24 h : la page ne fait plus attendre sans Internet) ---
$LocalVersion = Inscriptarc_GetLocalVersion(INSCRIPTARC_MODULE_DIR);
$UpdateInfo   = Inscriptarc_CheckRemoteVersionCached(INSCRIPTARC_MODULE_DIR, INSCRIPTARC_GITHUB_USER, INSCRIPTARC_GITHUB_REPO,
    $LocalVersion);

// --- état du correctif ListLoad.php ---
$ListLoadStatus = Inscriptarc_DetectListLoadStatus($ListLoadPath);

/**
 * Liste des concours visibles par l'utilisateur, avec le même filtre d'authentification
 * que la page d'accueil d'Ianseo (index.php). L'ouverture effective passe de toute façon
 * par Common/TourOn.php, qui applique ses propres contrôles.
 */
function Inscriptarc_ListTournaments()
{
    $AuthFilter = array();
    if (defined('AuthModule') && AuthModule && !empty($_SESSION['AUTH_ENABLE']) && empty($_SESSION['AUTH_ROOT'])) {
        $compList = array();
        foreach (($_SESSION['AUTH_COMP'] ?? array()) as $comp) {
            if (strpos($comp, '%') !== false) {
                $AuthFilter[] = 'ToCode LIKE ' . StrSafe_DB($comp);
            } else {
                $compList[] = $comp;
            }
        }
        $AuthFilter[] = count($compList)
            ? 'FIND_IN_SET(ToCode, ' . StrSafe_DB(implode(',', $compList)) . ') != 0'
            : 'ToCode IS NULL';
    }
    $Rs = safe_r_sql("SELECT ToId, ToCode, ToName, DATE_FORMAT(ToWhenFrom, '%d/%m/%Y') AS DtFrom
        FROM Tournament "
        . (count($AuthFilter) ? 'WHERE ' . implode(' OR ', $AuthFilter) . ' ' : '')
        . "ORDER BY ToWhenTo DESC, ToWhenFrom DESC, ToCode ASC");
    $List = array();
    while ($Row = safe_fetch($Rs)) {
        $List[] = array(
            'id'    => (int) $Row->ToId,
            'label' => trim($Row->ToCode . ' — ' . $Row->ToName . ($Row->DtFrom ? ' (' . $Row->DtFrom . ')' : '')),
        );
    }
    return $List;
}

// --- configuration de l'import direct, transmise à l'outil HTML ---
$CurrentTourId = !empty($_SESSION['TourId']) ? (int) $_SESSION['TourId'] : 0;
$ImportConfig  = array(
    'tourId'      => $CurrentTourId,
    'tourName'    => $CurrentTourId ? (string) ($_SESSION['TourName'] ?? '') : '',
    'tours'       => Inscriptarc_ListTournaments(),
    // Même droit que la page Participants > Import d'Ianseo (Partecipants/ListLoad.php).
    'canImport'   => $CurrentTourId ? (bool) hasFullACL(AclParticipants, 'pAdvancedEntries', AclReadWrite) : false,
    'patchStatus' => $ListLoadStatus,
    'listLoadUrl' => $CFG->ROOT_DIR . 'Partecipants/ListLoad.php',
    'tourOnUrl'   => $CFG->ROOT_DIR . 'Common/TourOn.php',
    // Vérification, juste avant l'import, que le concours ouvert en session n'a pas changé.
    'currentTourUrl' => $CFG->ROOT_DIR . 'Modules/Custom/InscriptarcImport/index.php?inscriptarc=current_tour',
    'backTo'      => $CFG->ROOT_DIR . 'Modules/Custom/InscriptarcImport/index.php',
);

/**
 * Construit le petit panneau de bannières (HTML autonome, scopé par préfixe de classes
 * "insc-" pour ne jamais entrer en collision avec le CSS de l'outil existant).
 */
function Inscriptarc_RenderBanner($Flash, $UpdateInfo, $ListLoadStatus, $LocalVersion, $Token)
{
    ob_start();
    ?>
    <style>
    .insc-banners{max-width:980px;margin:16px auto 0;padding:0 20px;font:15px/1.5 "Segoe UI",system-ui,-apple-system,Roboto,sans-serif}
    .insc-box{border-radius:6px;padding:12px 16px;margin-bottom:12px;border-left:6px solid #999}
    .insc-box.ok{background:#eaf6ee;border-color:#1d6b3a}
    .insc-box.error{background:#fdf0ee;border-color:#ff222d}
    .insc-box.warn{background:#fff8e6;border-color:#c98a00}
    .insc-box.info{background:#eef5fc;border-color:#2d6ca8}
    .insc-box form{display:inline;margin-left:8px}
    .insc-box button{padding:6px 12px;border:2px solid #16263a;border-radius:4px;background:#16263a;color:#fff;font:600 .9rem inherit;cursor:pointer}
    .insc-box button:hover{background:#ffdc13;color:#16263a;border-color:#16263a}
    .insc-box small{display:block;margin-top:4px;color:#5b6b7a}
    .insc-meta{margin:0 0 12px;font-size:.85rem;color:#5b6b7a}
    .insc-meta form{display:inline;margin-left:6px}
    .insc-meta button{padding:0;border:0;background:none;color:#2d6ca8;font:inherit;text-decoration:underline;cursor:pointer}
    </style>
    <div class="insc-banners">
        <?php if ($Flash): ?>
            <div class="insc-box <?= $Flash['type'] === 'ok' ? 'ok' : 'error' ?>">
                <?= implode('<br>', array_map(function ($l) { return htmlspecialchars((string) $l, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }, (array) ($Flash['lines'] ?? array()))) ?>
            </div>
        <?php endif; ?>

        <?php if ($UpdateInfo['ok'] && $UpdateInfo['updateAvailable']): ?>
            <div class="insc-box info">
                Une nouvelle version du module est disponible : <strong><?= htmlspecialchars($UpdateInfo['remoteVersion']) ?></strong>
                (version installée : <?= htmlspecialchars($LocalVersion) ?>).
                <form method="post">
                    <input type="hidden" name="inscriptarc_action" value="update_module">
                    <input type="hidden" name="inscriptarc_token" value="<?= htmlspecialchars($Token) ?>">
                    <button type="submit" onclick="return confirm('Télécharger et installer la version <?= htmlspecialchars($UpdateInfo['remoteVersion']) ?> du module depuis GitHub ?\n\nUne sauvegarde de la version actuelle sera créée automatiquement.');">
                        Mettre à jour maintenant
                    </button>
                </form>
                <small>Une sauvegarde horodatée du module actuel sera créée avant toute modification.</small>
            </div>
        <?php elseif (!$UpdateInfo['ok'] && empty($UpdateInfo['offline'])): ?>
            <div class="insc-box warn">
                Vérification de mise à jour impossible : <?= htmlspecialchars($UpdateInfo['error']) ?>
            </div>
        <?php endif; ?>

        <div class="insc-meta">
            Module version <?= htmlspecialchars($LocalVersion) ?>
            <?php if (!empty($UpdateInfo['offline'])): ?>
                · pas d'accès Internet : mises à jour non vérifiées, le module reste sur cette version
            <?php elseif (!empty($UpdateInfo['checkedAt'])): ?>
                · mises à jour vérifiées le <?= date('d/m/Y à H:i', (int) $UpdateInfo['checkedAt']) ?>
            <?php endif; ?>
            <form method="post">
                <input type="hidden" name="inscriptarc_action" value="check_update">
                <input type="hidden" name="inscriptarc_token" value="<?= htmlspecialchars($Token) ?>">
                <button type="submit">Vérifier maintenant</button>
            </form>
        </div>

        <?php if ($ListLoadStatus === 'needs_patch'): ?>
            <div class="insc-box warn">
                Le fichier <code>Partecipants/ListLoad.php</code> n'intègre pas encore la gestion du 6ᵉ champ (numéro de session) des lignes <code>##TARGET##</code>.
                <form method="post">
                    <input type="hidden" name="inscriptarc_action" value="patch_listload">
                    <input type="hidden" name="inscriptarc_token" value="<?= htmlspecialchars($Token) ?>">
                    <button type="submit" onclick="return confirm('Appliquer le correctif sur Partecipants/ListLoad.php ?\n\nUne sauvegarde horodatée du fichier sera créée avant modification.');">
                        Appliquer le correctif
                    </button>
                </form>
                <small>Une sauvegarde horodatée du fichier sera créée avant toute modification.</small>
            </div>
        <?php elseif ($ListLoadStatus === 'pattern_not_found'): ?>
            <div class="insc-box warn">
                Impossible de vérifier automatiquement l'état de <code>Partecipants/ListLoad.php</code> : le bloc attendu n'y a pas été retrouvé (fichier déjà modifié autrement, ou version d'Ianseo différente). Vérifiez-le manuellement si besoin.
            </div>
        <?php elseif ($ListLoadStatus === 'file_missing'): ?>
            <div class="insc-box error">
                Le fichier <code>Partecipants/ListLoad.php</code> est introuvable ou illisible à l'emplacement attendu.
            </div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

$BannerHtml = Inscriptarc_RenderBanner($Flash, $UpdateInfo, $ListLoadStatus, $LocalVersion, $InscriptarcToken);

// --- extraction de l'outil HTML (fichier autonome, non modifié sur disque) ---
// On n'en garde que le <style> de l'en-tête et le contenu du <body>, pour l'afficher
// à l'intérieur de la page Ianseo. Attention : la librairie xlsx.js embarquée contient
// elle-même les textes "<body>" et "</body>" dans une chaîne JS : on prend donc la
// PREMIÈRE balise <body ...> (la vraie, avant les scripts) et la DERNIÈRE </body>.
$ToolHtml  = file_get_contents(INSCRIPTARC_MODULE_DIR . '/generateur_import_ianseo_v2.html');
$ToolStyle = '';
if (preg_match('#<style>.*?</style>#s', $ToolHtml, $m)) {
    $ToolStyle = $m[0];
}
$BodyStart = preg_match('#<body[^>]*>#', $ToolHtml, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] + strlen($m[0][0]) : 0;
$BodyEnd   = strrpos($ToolHtml, '</body>');
$ToolBody  = substr($ToolHtml, $BodyStart, ($BodyEnd !== false ? $BodyEnd : strlen($ToolHtml)) - $BodyStart);

$PAGE_TITLE = 'Import Inscriptarc';
include('Common/Templates/head.php');

echo $ToolStyle;
echo $BannerHtml;
echo '<script>window.INSCRIPTARC_IANSEO = '
    . json_encode($ImportConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE)
    . ';</script>';
echo $ToolBody;

include('Common/Templates/tail.php');
