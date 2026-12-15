<?php
if (!defined('_ECRIRE_INC_VERSION')) {
	return;
}
$GLOBALS[$GLOBALS['idx_lang']] = [
	'exportcomplet_nom' => 'Export complet',
	'exportcomplet_slogan' => 'Sauvegarder toute la base et tous les fichiers du site, par petits lots',
	'exportcomplet_description' => 'Exporte la base MySQL en fichiers SQL compressés et les fichiers du site (IMG, squelettes, plugins, config, SPIP) en archives ZIP découpées en volumes. Le travail avance par petites étapes successives pour ne jamais dépasser les limites du serveur, et peut reprendre après une interruption. Réservé aux webmestres.',
];
