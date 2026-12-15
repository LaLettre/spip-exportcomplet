<?php
if (!defined('_ECRIRE_INC_VERSION')) {
	return;
}

/** URL signées des commandes, pour le JavaScript de la page */
function exportcomplet_urls_json($x = '') {
	include_spip('inc/exportcomplet');
	$urls = [];
	foreach (['etat', 'demarrer', 'etape', 'supprimer_tout', 'tailles'] as $c) {
		$urls[$c] = exportcomplet_url($c);
	}
	return json_encode($urls, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
}
