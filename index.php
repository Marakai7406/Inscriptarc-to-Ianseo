<?php
/**
 * index.php — Point d'entrée du module Inscriptarc to Ianseo.
 *
 * Comportement :
 *  1. Contrôle d'accès IANSEO (identique à avant).
 *  2. À chaque ouverture du module : vérifie la version locale (fichier VERSION)
 *     par rapport à celle publiée sur GitHub, et l'état du correctif ListLoad.php.
 *  3. Affiche une bannière d'information/action si nécessaire, puis l'outil
 *     HTML existant (generateur_import_ianseo_v2.html), INCHANGÉ : il est injecté
 *     tel quel, la bannière est simplement insérée juste après <body>.
 *  4. Traite les actions de mise à jour (POST), avec confirmation explicite
 *     côté utilisateur (bouton) et jeton anti-rejeu en session.
 */

require_once(dirname(__FILE__, 4) . '/config.php');

// Même niveau de droit que les autres modules génériques pour la simple consultation.
checkFullACL(AclModules, 'modGeneric', AclReadOnly);

define('INSCRIPTARC_MODULE_DIR',     dirname(__FILE__));
define('INSCRIPTARC_GITHUB_USER',    'Marakai7406');
define('INSCRIPTARC_GITHUB_REPO',    'Inscriptarc-to-Ianseo');
define('INSCRIPTARC_GITHUB_BRANCH',  'main');

require_once INSCRIPTARC_MODULE_DIR . '/src/UpdateChecker.php';
require_once INSCRIPTARC_MODULE_DIR . '/src/SelfUpdater.php';
require_once INSCRIPTARC_MODULE_DIR . '/src/ListLoadPatcher.php';

// index.php est dans htdocs/Modules/Custom/Inscriptarc-to-Ianseo/
// -> 4 niveaux au-dessus = htdocs, puis Partecipants/ListLoad.php
$ListLoadPath = dirname(__FILE__, 4) . '/Partecipants/ListLoad.php';

// --- jeton anti-rejeu (CSRF) stocké en session ---
if (empty($_SESSION['InscriptarcToken'])) {
    $_SESSION['InscriptarcToken'] = bin2hex(random_bytes(16));
}
$InscriptarcToken = $_SESSION['InscriptarcToken'];

// --- traitement d'une action (mise à jour module / correctif ListLoad) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['inscriptarc_action'])) {
    // Une action qui ÉCRIT sur le disque exige le niveau Lecture/Écriture du module
    // (même périmètre ACL 'modGeneric' que la consultation, mais pas en lecture seule).
    checkFullACL(AclModules, 'modGeneric', AclReadWrite);

    if (!hash_equals($InscriptarcToken, (string) ($_POST['inscriptarc_token'] ?? ''))) {
        $_SESSION['InscriptarcFlash'] = array(
            'type' => 'error',
            'text' => "Jeton de sécurité invalide ou expiré, merci de réessayer.",
        );
    } else {
        $log    = array();
        $action = $_POST['inscriptarc_action'];

        if ($action === 'update_module') {
            $ok = Inscriptarc_UpdateModule(
                INSCRIPTARC_MODULE_DIR,
                INSCRIPTARC_GITHUB_USER,
                INSCRIPTARC_GITHUB_REPO,
                INSCRIPTARC_GITHUB_BRANCH,
                $log
            );
            $_SESSION['InscriptarcFlash'] = array('type' => $ok ? 'ok' : 'error', 'text' => implode('<br>', $log));
        } elseif ($action === 'patch_listload') {
            $ok = Inscriptarc_ApplyListLoadPatch($ListLoadPath, $log);
            $_SESSION['InscriptarcFlash'] = array('type' => $ok ? 'ok' : 'error', 'text' => implode('<br>', $log));
        }
    }

    // Pattern Post/Redirect/Get : on évite qu'un F5 ne relance l'action.
    CD_redirect($CFG->ROOT_DIR . 'Modules/Custom/Inscriptarc-to-Ianseo/index.php');
    exit;
}

// --- message affiché une fois, suite à une action précédente ---
$Flash = isset($_SESSION['InscriptarcFlash']) ? $_SESSION['InscriptarcFlash'] : null;
unset($_SESSION['InscriptarcFlash']);

// --- vérification de version (à chaque ouverture du module) ---
$LocalVersion = Inscriptarc_GetLocalVersion(INSCRIPTARC_MODULE_DIR);
$UpdateInfo   = Inscriptarc_CheckRemoteVersion(INSCRIPTARC_GITHUB_USER, INSCRIPTARC_GITHUB_REPO, INSCRIPTARC_GITHUB_BRANCH, $LocalVersion);

// --- état du correctif ListLoad.php ---
$ListLoadStatus = Inscriptarc_DetectListLoadStatus($ListLoadPath);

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
    </style>
    <div class="insc-banners">
        <?php if ($Flash): ?>
            <div class="insc-box <?= $Flash['type'] === 'ok' ? 'ok' : 'error' ?>">
                <?= $Flash['text'] /* messages déjà en texte brut échappé construits côté PHP */ ?>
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
        <?php elseif (!$UpdateInfo['ok']): ?>
            <div class="insc-box warn">
                Vérification de mise à jour impossible : <?= htmlspecialchars($UpdateInfo['error']) ?>
            </div>
        <?php endif; ?>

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

// --- injection de la bannière dans l'outil HTML existant, SANS le modifier sur disque ---
$ToolHtml = file_get_contents(INSCRIPTARC_MODULE_DIR . '/generateur_import_ianseo_v2.html');
// Important : la librairie xlsx.js embarquée contient elle-même, dans une chaîne JS minifiée,
// le texte "<body>" (export HTML interne de SheetJS). Un remplacement global casserait ce script.
// On ne remplace donc QUE la première occurrence, qui est forcément la vraie balise d'ouverture du document.
// preg_replace_callback (plutôt que preg_replace) évite tout souci d'échappement de $ ou \ dans $BannerHtml.
$ToolHtml = preg_replace_callback('/<body>/', function ($m) use ($BannerHtml) {
    return $m[0] . $BannerHtml;
}, $ToolHtml, 1);

header('Content-Type: text/html; charset=utf-8');
echo $ToolHtml;
