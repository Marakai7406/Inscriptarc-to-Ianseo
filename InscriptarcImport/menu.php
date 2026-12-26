<?php
// Inscriptarc to Ianseo — Idée originale et développement : Marakai7406
// SPDX-FileCopyrightText: 2026 Marakai7406
// SPDX-License-Identifier: LGPL-3.0-only

// Module Custom : Import Inscriptarc -> IANSEO (blasons / ##TARGET##)
// Ce fichier est inclus automatiquement par Common/Menu.php lors de la construction du menu.
// Format d'une entree : 'Libelle|lien' (sans cible : la page s'ouvre dans la fenetre Ianseo).
$version='2026-11-14 00:00:00';

$ret['MODS'][] = MENU_DIVIDER;
$ret['MODS'][] = 'Import Inscriptarc' . '|' . $CFG->ROOT_DIR . 'Modules/Custom/InscriptarcImport/index.php';
