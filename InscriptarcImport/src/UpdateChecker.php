<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-License-Identifier: LGPL-3.0-only

/**
 * UpdateChecker.php
 *
 * Compare la version locale du module (fichier VERSION) à la DERNIÈRE RELEASE publiée
 * sur GitHub (et non plus au contenu de la branche main) : seul un contenu figé par un
 * tag, accompagné de son empreinte SHA-256, peut être proposé en mise à jour.
 *
 * Aucune dépendance externe : utilise cURL si disponible, sinon file_get_contents
 * (si allow_url_fopen est activé côté serveur). Sans accès Internet, la vérification
 * échoue sans bruit : le module reste simplement sur sa version.
 */

if (!function_exists('Inscriptarc_HttpGet')) {
    /**
     * Récupère le contenu d'une URL en HTTPS, en suivant les redirections
     * (les téléchargements de release GitHub redirigent toujours vers un autre domaine).
     *
     * @param array $headers En-têtes supplémentaires (« Nom: valeur »).
     * @return string|false Le corps de la réponse, ou false en cas d'échec.
     */
    function Inscriptarc_HttpGet($url, $timeoutSec = 5, $headers = array())
    {
        $userAgent = 'InscriptarcImport-UpdateChecker'; // obligatoire pour l'API GitHub

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => min($timeoutSec, 5),
                CURLOPT_TIMEOUT        => $timeoutSec,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => $userAgent,
                CURLOPT_HTTPHEADER     => $headers,
            ));
            $body  = curl_exec($ch);
            $errno = curl_errno($ch);
            $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($errno !== 0 || $body === false || $code < 200 || $code >= 300) {
                return false;
            }
            return $body;
        }

        if (function_exists('ini_get') && ini_get('allow_url_fopen')) {
            $context = stream_context_create(array(
                'http' => array(
                    'timeout'         => $timeoutSec,
                    'ignore_errors'   => true,
                    'follow_location' => 1,
                    'max_redirects'   => 5,
                    'user_agent'      => $userAgent,
                    'header'          => implode("\r\n", $headers),
                ),
                'ssl'  => array('verify_peer' => true, 'verify_peer_name' => true),
            ));
            $body = @file_get_contents($url, false, $context);
            if ($body === false || empty($http_response_header)) {
                return false;
            }
            // Après des redirections, $http_response_header contient TOUTES les réponses :
            // c'est la dernière ligne de statut qui compte (la première est la redirection 302).
            $status = '';
            foreach ($http_response_header as $line) {
                if (stripos($line, 'HTTP/') === 0) {
                    $status = $line;
                }
            }
            if (!preg_match('#^HTTP/\S+\s+2\d\d\b#i', $status)) {
                return false;
            }
            return $body;
        }

        // Ni cURL ni allow_url_fopen : le serveur ne peut pas sortir sur Internet en PHP.
        return false;
    }
}

/**
 * Lit la version locale du module (fichier VERSION à la racine du module).
 */
function Inscriptarc_GetLocalVersion($moduleDir)
{
    $path = $moduleDir . '/VERSION';
    if (!is_file($path)) {
        return '0.0.0';
    }
    $v = trim((string) @file_get_contents($path));
    return $v !== '' ? $v : '0.0.0';
}

/**
 * Lit la dernière release GitHub : version, adresse du zip du module et empreinte SHA-256 attendue.
 *
 * L'empreinte vient du fichier InscriptarcImport_vX.Y.Z.zip.sha256 publié par le workflow
 * (.github/workflows/release.yml) et/ou du champ « digest » que GitHub calcule pour chaque
 * fichier de release. Si les deux existent, ils doivent être identiques. Sans empreinte,
 * la release est refusée : pas de mise à jour sans vérification possible.
 *
 * @return array{ok:bool,offline:bool,error:?string,remoteVersion:?string,zipUrl:?string,sha256:?string}
 */
function Inscriptarc_FetchLatestRelease($ghUser, $ghRepo)
{
    $fail = function ($error, $offline = false) {
        return array('ok' => false, 'offline' => $offline, 'error' => $error,
            'remoteVersion' => null, 'zipUrl' => null, 'sha256' => null);
    };

    $body = Inscriptarc_HttpGet("https://api.github.com/repos/{$ghUser}/{$ghRepo}/releases/latest", 5,
        array('Accept: application/vnd.github+json'));
    if ($body === false) {
        return $fail("GitHub injoignable depuis ce PC (pas d'accès Internet ?).", true);
    }
    $release = json_decode($body, true);
    if (!is_array($release) || !isset($release['tag_name'])
        || !preg_match('/^v(\d+\.\d+\.\d+)$/', (string) $release['tag_name'], $m)) {
        return $fail("Réponse inattendue de GitHub pour la dernière release.");
    }
    $version  = $m[1];
    $zipName  = 'InscriptarcImport_v' . $version . '.zip';
    $zipUrl   = null;
    $digest   = null;
    $shaUrl   = null;
    foreach ((array) ($release['assets'] ?? array()) as $asset) {
        $name = (string) ($asset['name'] ?? '');
        $url  = (string) ($asset['browser_download_url'] ?? '');
        if (strpos($url, 'https://github.com/') !== 0) {
            continue; // seuls les téléchargements GitHub sont acceptés
        }
        if ($name === $zipName) {
            $zipUrl = $url;
            if (preg_match('/^sha256:([0-9a-f]{64})$/i', (string) ($asset['digest'] ?? ''), $d)) {
                $digest = strtolower($d[1]);
            }
        } elseif ($name === $zipName . '.sha256') {
            $shaUrl = $url;
        }
    }
    if ($zipUrl === null) {
        return $fail("La release v{$version} ne contient pas le fichier {$zipName}.");
    }

    $published = null;
    if ($shaUrl !== null) {
        $shaBody = Inscriptarc_HttpGet($shaUrl, 10);
        if ($shaBody === false || !preg_match('/^\s*([0-9a-f]{64})\b/i', $shaBody, $s)) {
            return $fail("Empreinte SHA-256 de la release v{$version} illisible.");
        }
        $published = strtolower($s[1]);
    }
    if ($published !== null && $digest !== null && $published !== $digest) {
        return $fail("Les deux empreintes SHA-256 de la release v{$version} ne concordent pas : mise à jour refusée par sécurité.");
    }
    $sha256 = $published ?? $digest;
    if ($sha256 === null) {
        return $fail("La release v{$version} n'a pas d'empreinte SHA-256 : mise à jour refusée par sécurité.");
    }

    return array('ok' => true, 'offline' => false, 'error' => null,
        'remoteVersion' => $version, 'zipUrl' => $zipUrl, 'sha256' => $sha256);
}

/**
 * Compare la version locale à la dernière release GitHub.
 *
 * @return array{ok:bool,offline:bool,error:?string,localVersion:string,remoteVersion:?string,updateAvailable:bool}
 */
function Inscriptarc_CheckRemoteVersion($ghUser, $ghRepo, $localVersion)
{
    $r = Inscriptarc_FetchLatestRelease($ghUser, $ghRepo);
    return array(
        'ok'              => $r['ok'],
        'offline'         => $r['offline'],
        'error'           => $r['error'],
        'localVersion'    => $localVersion,
        'remoteVersion'   => $r['remoteVersion'],
        'updateAvailable' => $r['ok'] && version_compare($r['remoteVersion'], $localVersion, '>'),
    );
}

/**
 * Inscriptarc_CheckRemoteVersion() avec un cache (fichier dans le dossier temporaire de PHP).
 *
 * Un résultat réussi est gardé 24 h, un échec 1 h (sans Internet, la page ne fait donc
 * attendre qu'une fois par heure au plus). La vérification est refaite plus tôt si la version
 * installée a changé ou si l'utilisateur clique sur « Vérifier maintenant » ($force).
 *
 * @return array mêmes clés que Inscriptarc_CheckRemoteVersion() + checkedAt (horodatage Unix)
 */
function Inscriptarc_CheckRemoteVersionCached($moduleDir, $ghUser, $ghRepo, $localVersion, $force = false)
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inscriptarc-release-'
        . md5($moduleDir . '|' . $ghUser . '|' . $ghRepo) . '.json';

    if (!$force) {
        $cached = json_decode((string) @file_get_contents($file), true);
        if (is_array($cached) && isset($cached['checkedAt'], $cached['localVersion'], $cached['ok'])
            && $cached['localVersion'] === $localVersion
            && time() - (int) $cached['checkedAt'] < ($cached['ok'] ? 86400 : 3600)) {
            return $cached;
        }
    }

    $result = Inscriptarc_CheckRemoteVersion($ghUser, $ghRepo, $localVersion);
    $result['checkedAt'] = time();
    @file_put_contents($file, json_encode($result), LOCK_EX);
    return $result;
}
