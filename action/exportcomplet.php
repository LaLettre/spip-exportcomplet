<?php

/**
 * Point d'entrée unique des actions de l'export complet.
 *
 * arg = etat | demarrer | etape | supprimer_tout | telecharger:<fichier> | supprimer:<fichier>
 * Toutes les URL sont signées pour l'auteur connecté, et réservées aux webmestres.
 */

if (!defined('_ECRIRE_INC_VERSION')) {
	return;
}

function action_exportcomplet_dist($arg = null) {
	if ($arg === null) {
		$securiser_action = charger_fonction('securiser_action', 'inc');
		$arg = $securiser_action();
	}
	include_spip('inc/autoriser');
	if (!autoriser('webmestre')) {
		exportcomplet_json(['erreur' => 'Accès réservé aux webmestres.'], 403);
	}
	include_spip('inc/exportcomplet');

	[$commande, $param] = array_pad(explode(':', (string) $arg, 2), 2, '');

	switch ($commande) {
		case 'etat':
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'demarrer':
			$tables = _request('tables');
			$groupes = _request('groupes');
			try {
				exportcomplet_creer([
					'tables_donnees' => is_array($tables) ? array_values($tables) : [],
					'groupes' => is_array($groupes) ? array_values($groupes) : [],
					'exclus' => is_array(_request('exclus')) ? array_values(_request('exclus')) : [],
					'fichiers_racine' => (bool) _request('fichiers_racine'),
					'volume_mo' => (int) _request('volume'),
					'base_format' => _request('base_format') === 'tables' ? 'tables' : 'unique',
					'budget' => max(2, min(20, (int) _request('budget') ?: 8)),
				]);
			} catch (\Throwable $e) {
				exportcomplet_json(['erreur' => $e->getMessage()]);
			}
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'tailles':
			$t = exportcomplet_calculer_tailles((bool) _request('recommencer'));
			exportcomplet_json(['fini' => $t['fini'], 'tailles' => $t['tailles'], 'occupe' => !empty($t['occupe'])]);
			break;

		case 'etape':
			$r = exportcomplet_etape();
			if (!empty($r['occupe'])) {
				exportcomplet_json(['occupe' => true]);
			}
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'supprimer_tout':
			$v = exportcomplet_verrou(true);
			exportcomplet_supprimer_tout();
			exportcomplet_deverrou($v);
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'direct':
			exportcomplet_lien_direct($param);
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'supprimer':
			exportcomplet_supprimer_fichier($param);
			exportcomplet_json(exportcomplet_reponse_etat());
			break;

		case 'telecharger':
			$chemin = exportcomplet_chemin_fichier($param);
			if (!$chemin) {
				http_response_code(404);
				echo 'Fichier introuvable';
				exit;
			}
			exportcomplet_envoyer_fichier($chemin, $param);
			break;

		case 'original':
			$chemin = exportcomplet_chemin_gros($param);
			if (!$chemin) {
				http_response_code(404);
				echo 'Fichier introuvable';
				exit;
			}
			exportcomplet_envoyer_fichier($chemin, basename($chemin));
			break;

		default:
			exportcomplet_json(['erreur' => 'Commande inconnue'], 400);
	}
}

function exportcomplet_json($data, $code = 200) {
	while (ob_get_level()) {
		ob_end_clean();
	}
	http_response_code($code);
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: no-store');
	header('X-Robots-Tag: noindex');
	echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	exit;
}

function exportcomplet_reponse_etat() {
	$etat = exportcomplet_lire_etat();
	$r = [
		'limites' => [
			'max_execution_time' => ini_get('max_execution_time'),
			'memory_limit' => ini_get('memory_limit'),
			'php' => PHP_VERSION,
		],
	];
	$base = exportcomplet_dossier_base();
	$libre = @disk_free_space($base);
	$r['disque_libre_mo'] = $libre ? round($libre / 1048576) : null;
	if ($etat) {
		$r['export'] = exportcomplet_resume($etat);
		foreach ($r['export']['fichiers'] as &$f) {
			if (!$f['supprime']) {
				$f['url'] = exportcomplet_url('telecharger:' . $f['nom']);
				$f['url_supprimer'] = exportcomplet_url('supprimer:' . $f['nom']);
				$f['url_direct'] = !empty($f['direct'])
					? url_de_base() . implode('/', array_map('rawurlencode', explode('/', $f['direct'])))
					: exportcomplet_url('direct:' . $f['nom']);
				$f['est_direct'] = !empty($f['direct']);
				unset($f['direct']);
			}
		}
		unset($f);
		foreach ($r['export']['gros'] as $i => &$g) {
			$g['url'] = exportcomplet_url('original:' . $i);
		}
		unset($g);
	} else {
		$r['export'] = null;
		try {
			$r['tables'] = exportcomplet_lister_tables();
		} catch (\Throwable $e) {
			$r['erreur'] = $e->getMessage();
			$r['tables'] = [];
		}
		$r['groupes'] = exportcomplet_groupes();
		$r['racine'] = exportcomplet_lister_racine();
	}
	return $r;
}

/** Envoi d'un fichier par morceaux, avec reprise (en-tête Range) */
function exportcomplet_envoyer_fichier($chemin, $nom) {
	@set_time_limit(0);
	@ignore_user_abort(false);
	while (ob_get_level()) {
		ob_end_clean();
	}
	if (function_exists('apache_setenv')) {
		@apache_setenv('no-gzip', '1');
	}
	@ini_set('zlib.output_compression', '0');
	$taille = filesize($chemin);
	$debut = 0;
	$fin = $taille - 1;
	if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
		if ($m[1] !== '') {
			$debut = (int) $m[1];
			if ($m[2] !== '') {
				$fin = min($fin, (int) $m[2]);
			}
		} elseif ($m[2] !== '') {
			$debut = max(0, $taille - (int) $m[2]);
		}
		if ($debut > $fin || $debut >= $taille) {
			http_response_code(416);
			header("Content-Range: bytes */$taille");
			exit;
		}
		http_response_code(206);
		header("Content-Range: bytes $debut-$fin/$taille");
	}
	$types = ['zip' => 'application/zip', 'gz' => 'application/gzip', 'txt' => 'text/plain; charset=utf-8'];
	$ext = pathinfo($nom, PATHINFO_EXTENSION);
	header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
	$ascii = preg_replace('/[^A-Za-z0-9._-]/', '_', $nom);
	header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($nom));
	header('Content-Length: ' . ($fin - $debut + 1));
	header('Accept-Ranges: bytes');
	header('Cache-Control: no-store, no-transform');
	header('X-Robots-Tag: noindex');
	header('X-Accel-Buffering: no');
	$h = fopen($chemin, 'rb');
	fseek($h, $debut);
	$reste = $fin - $debut + 1;
	while ($reste > 0 && !feof($h) && !connection_aborted()) {
		$bloc = fread($h, (int) min(1048576, $reste));
		if ($bloc === false || $bloc === '') {
			break;
		}
		echo $bloc;
		flush();
		$reste -= strlen($bloc);
	}
	fclose($h);
	exit;
}
