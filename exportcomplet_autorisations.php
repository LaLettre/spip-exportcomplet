<?php
if (!defined('_ECRIRE_INC_VERSION')) {
	return;
}

function exportcomplet_autoriser() {
}

/** Le menu et la page sont réservés aux webmestres. */
function autoriser_exportcomplet_menu_dist($faire, $type, $id, $qui, $opt) {
	return autoriser('webmestre', '', 0, $qui);
}

function autoriser_exportcomplet_dist($faire, $type, $id, $qui, $opt) {
	return autoriser('webmestre', '', 0, $qui);
}
