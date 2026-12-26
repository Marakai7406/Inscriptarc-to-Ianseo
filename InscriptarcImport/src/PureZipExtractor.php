<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-License-Identifier: LGPL-3.0-only

/**
 * PureZipExtractor.php
 *
 * Lecteur ZIP minimal en PHP pur, utilisé UNIQUEMENT si l'extension ZipArchive
 * n'est pas disponible sur le serveur. Ne dépend que de gzinflate() (extension
 * zlib), quasiment toujours présente, contrairement à ZipArchive.
 *
 * Limites assumées (suffisantes pour une archive de dépôt GitHub) :
 *  - gère les méthodes de compression "stockée" (0) et "deflate" (8), les deux
 *    seules utilisées par les archives générées par codeload.github.com ;
 *  - ne gère pas le format ZIP64 (fichiers/archives > 4 Go — hors sujet ici) ;
 *  - lecture via la table centrale du ZIP (fiable), pas via les en-têtes locaux.
 *
 * Retourne un tableau de fichiers : ['nom/relatif' => contenu_binaire, ...]
 * (les répertoires, qui se terminent par '/', sont ignorés : ils sont recréés
 * implicitement via les chemins des fichiers).
 *
 * @return array|false
 */
function Inscriptarc_PureUnzip($zipPath, &$log)
{
    $data = @file_get_contents($zipPath);
    if ($data === false) {
        $log[] = "Échec (dézippage manuel) : impossible de lire l'archive téléchargée.";
        return false;
    }
    $len = strlen($data);

    // 1) Localiser l'enregistrement "End Of Central Directory" (EOCD), signature PK\x05\x06.
    //    Il se trouve en fin de fichier, précédé d'un éventuel commentaire (65535 octets max).
    $eocdSig = "\x50\x4b\x05\x06";
    $searchStart = max(0, $len - 65557); // 22 (taille EOCD) + 65535 (commentaire max)
    $eocdPos = strrpos(substr($data, $searchStart), $eocdSig);
    if ($eocdPos === false) {
        $log[] = "Échec (dézippage manuel) : signature de fin d'archive introuvable (fichier corrompu, ou ZIP64 non géré).";
        return false;
    }
    $eocdPos += $searchStart;

    $eocd = unpack('Vsig/vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen', substr($data, $eocdPos, 22));
    $entriesTotal = $eocd['entriesTotal'];
    $cdOffset     = $eocd['cdOffset'];

    $files = array();
    $pos   = $cdOffset;
    $cdEntrySig = "\x50\x4b\x01\x02";

    for ($i = 0; $i < $entriesTotal; $i++) {
        if (substr($data, $pos, 4) !== $cdEntrySig) {
            $log[] = "Échec (dézippage manuel) : entrée de table centrale inattendue à l'index {$i} (archive corrompue ?).";
            return false;
        }
        $hdr = unpack(
            'Vsig/vverMade/vverNeed/vflag/vmethod/vmtime/vmdate/Vcrc32/VcompSize/VuncompSize/' .
            'vnameLen/vextraLen/vcommentLen/vdiskStart/vintAttr/VextAttr/VlocalOffset',
            substr($data, $pos, 46)
        );
        $nameLen    = $hdr['nameLen'];
        $extraLen   = $hdr['extraLen'];
        $commentLen = $hdr['commentLen'];
        $name       = substr($data, $pos + 46, $nameLen);

        $pos += 46 + $nameLen + $extraLen + $commentLen; // avance vers l'entrée suivante

        if (substr($name, -1) === '/') {
            continue; // répertoire : rien à extraire, sera recréé via mkdir sur les fichiers
        }
        if ($hdr['method'] !== 0 && $hdr['method'] !== 8) {
            $log[] = "Échec (dézippage manuel) : méthode de compression non gérée ({$hdr['method']}) pour {$name}.";
            return false;
        }

        // Lecture de l'en-tête local pour connaître le véritable offset des données
        // (les longueurs de nom/extra peuvent légèrement différer de la table centrale).
        $localOffset = $hdr['localOffset'];
        $localHdr = unpack('Vsig/vverNeed/vflag/vmethod/vmtime/vmdate/Vcrc32/VcompSize/VuncompSize/vnameLen/vextraLen', substr($data, $localOffset, 30));
        $dataStart = $localOffset + 30 + $localHdr['nameLen'] + $localHdr['extraLen'];
        $compressed = substr($data, $dataStart, $hdr['compSize']);

        if ($hdr['method'] === 8) {
            $content = @gzinflate($compressed);
            if ($content === false) {
                $log[] = "Échec (dézippage manuel) : décompression impossible pour {$name}.";
                return false;
            }
        } else {
            $content = $compressed; // méthode 0 = stocké tel quel
        }

        $files[$name] = $content;
    }

    return $files;
}
