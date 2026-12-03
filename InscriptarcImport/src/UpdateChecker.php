<?php
/**
 * UpdateChecker.php
 *
 * Vérifie la version locale du module (fichier VERSION) par rapport à la version
 * publiée sur la branche GitHub du dépôt Inscriptarc-to-Ianseo.
 *
 * Aucune dépendance externe : utilise cURL si disponible, sinon file_get_contents
 * (si allow_url_fopen est activé côté serveur). Si ni l'un ni l'autre n'est
 * disponible, ou si le serveur n'a pas d'accès Internet sortant, la vérification
 * échoue proprement (pas de blocage de la page, juste une information en moins).
 */

if (!function_exists('Inscriptarc_HttpGet')) {
    /**
     * Récupère le contenu d'une URL en HTTPS.
     * @return string|false Le corps de la réponse, ou false en cas d'échec.
     */
    function Inscriptarc_HttpGet($url, $timeoutSec = 5)
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => $timeoutSec,
                CURLOPT_TIMEOUT        => $timeoutSec,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT      => 'InscriptarcImport-UpdateChecker',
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
                'http' => array('timeout' => $timeoutSec, 'ignore_errors' => true),
                'ssl'  => array('verify_peer' => true, 'verify_peer_name' => true),
            ));
            $body = @file_get_contents($url, false, $context);
            if ($body === false) {
                return false;
            }
            if (!empty($http_response_header[0]) && !preg_match('#\s(2\d\d)\s#', $http_response_header[0])) {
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
 * Compare la version locale à celle publiée sur GitHub (fichier InscriptarcImport/VERSION
 * sur la branche indiquée).
 *
 * @return array{ok:bool,error:?string,localVersion:string,remoteVersion:?string,updateAvailable:bool}
 */
function Inscriptarc_CheckRemoteVersion($ghUser, $ghRepo, $ghBranch, $localVersion)
{
    $url  = "https://raw.githubusercontent.com/{$ghUser}/{$ghRepo}/{$ghBranch}/InscriptarcImport/VERSION";
    $body = Inscriptarc_HttpGet($url, 5);

    if ($body === false) {
        return array(
            'ok'              => false,
            'error'           => "Impossible de contacter GitHub pour vérifier la version (pas d'accès Internet depuis le serveur, ou dépôt/branche indisponible).",
            'localVersion'    => $localVersion,
            'remoteVersion'   => null,
            'updateAvailable' => false,
        );
    }

    $remoteVersion = trim($body);
    if ($remoteVersion === '' || !preg_match('/^\d+\.\d+\.\d+$/', $remoteVersion)) {
        return array(
            'ok'              => false,
            'error'           => "Le fichier VERSION distant est introuvable ou invalide sur GitHub.",
            'localVersion'    => $localVersion,
            'remoteVersion'   => null,
            'updateAvailable' => false,
        );
    }

    return array(
        'ok'              => true,
        'error'           => null,
        'localVersion'    => $localVersion,
        'remoteVersion'   => $remoteVersion,
        'updateAvailable' => version_compare($remoteVersion, $localVersion, '>'),
    );
}

/**
 * Inscriptarc_CheckRemoteVersion() avec un cache de 24 h (fichier dans le dossier temporaire de PHP).
 *
 * Sans cache, chaque ouverture de la page interrogeait GitHub (jusqu'à 5 s d'attente sans Internet).
 * Le résultat, réussi ou non, est gardé 24 h ; il est refait plus tôt si la version installée a
 * changé ou si l'utilisateur clique sur « Vérifier maintenant » ($force).
 *
 * @return array mêmes clés que Inscriptarc_CheckRemoteVersion() + checkedAt (horodatage Unix)
 */
function Inscriptarc_CheckRemoteVersionCached($moduleDir, $ghUser, $ghRepo, $ghBranch, $localVersion, $force = false)
{
    $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'inscriptarc-version-'
        . md5($moduleDir . '|' . $ghUser . '|' . $ghRepo . '|' . $ghBranch) . '.json';

    if (!$force) {
        $cached = json_decode((string) @file_get_contents($file), true);
        if (is_array($cached) && isset($cached['checkedAt'], $cached['localVersion'])
            && $cached['localVersion'] === $localVersion
            && time() - (int) $cached['checkedAt'] < 86400) {
            return $cached;
        }
    }

    $result = Inscriptarc_CheckRemoteVersion($ghUser, $ghRepo, $ghBranch, $localVersion);
    $result['checkedAt'] = time();
    @file_put_contents($file, json_encode($result), LOCK_EX);
    return $result;
}
