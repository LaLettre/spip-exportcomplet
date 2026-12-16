<?php

/**
 * Export complet : moteur.
 *
 * Tout le travail est découpé en petites unités (un lot de lignes SQL,
 * un fichier ajouté au ZIP…). Chaque appel à exportcomplet_etape() fait
 * autant d'unités que possible pendant quelques secondes, enregistre l'état
 * sur le disque et rend la main. Si le serveur coupe la requête, l'appel
 * suivant remet les fichiers en cours à leur dernière taille enregistrée et
 * reprend, avec des lots plus petits.
 */

if (!defined('_ECRIRE_INC_VERSION')) {
	return;
}

const EXPORTCOMPLET_VERSION = '1.4.0';
/** Taille maximale (octets, compressé) d'un fichier SQL avant de passer au suivant */
const EXPORTCOMPLET_SQL_PART_MAX = 256 * 1024 * 1024;
/** Taille visée (octets, non compressé) d'un lot de lignes lu en une requête */
const EXPORTCOMPLET_SQL_LOT_OCTETS = 4 * 1024 * 1024;
/** Taille max d'une instruction INSERT */
const EXPORTCOMPLET_SQL_INSERT_MAX = 1024 * 1024;
/** Au-delà, un fichier est stocké sans compression (copie en flux) */
const EXPORTCOMPLET_ZIP_DEFLATE_MAX = 32 * 1024 * 1024;
/** Nombre max d'entrées par volume ZIP (format ZIP classique : 65535) */
const EXPORTCOMPLET_ZIP_ENTREES_MAX = 65000;
/** Limite du format ZIP classique (sans ZIP64) */
const EXPORTCOMPLET_ZIP_TAILLE_MAX = 4294967295 - 64 * 1024 * 1024;
/** Marge d'espace disque à garder libre */
const EXPORTCOMPLET_MARGE_DISQUE = 200 * 1024 * 1024;

/** Tables de statistiques : par défaut, seule leur structure est exportée */
function exportcomplet_tables_stats() {
	return ['visites_articles', 'referers', 'referers_articles'];
}

/** Groupes de fichiers, dans l'ordre de traitement */
function exportcomplet_groupes() {
	return [
		'autres' => 'Tout le site sauf IMG : SPIP, squelettes, plugins, config (contient l’accès à la base), fichiers à la racine → autres.zip',
		'img' => 'Documents et images (dossier IMG/) → IMG.zip',
	];
}

 /** URL signée (absolue) d'une commande de l'action exportcomplet */
function exportcomplet_url($arg) {
	return generer_action_auteur('exportcomplet', $arg, '', true, '', true);
}

/* ------------------------------------------------------------------ */
/* Emplacements                                                        */
/* ------------------------------------------------------------------ */

function exportcomplet_racine() {
	$r = defined('_ROOT_RACINE') ? _ROOT_RACINE : dirname(__DIR__, 3) . '/';
	$r = realpath($r);
	return rtrim(str_replace('\\', '/', $r), '/') . '/';
}

/** Dossier parent (tmp/exportcomplet/), protégé */
function exportcomplet_dossier_base() {
	$tmp = defined('_DIR_TMP') ? _DIR_TMP : 'tmp/';
	$tmp = realpath($tmp) ?: (exportcomplet_racine() . 'tmp');
	$dir = rtrim(str_replace('\\', '/', $tmp), '/') . '/exportcomplet/';
	if (!is_dir($dir)) {
		@mkdir($dir, 0755, true);
	}
	if (!file_exists($dir . '.htaccess')) {
		@file_put_contents($dir . '.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
	}
	if (!file_exists($dir . 'index.html')) {
		@file_put_contents($dir . 'index.html', '');
	}
	return $dir;
}

/**
 * Dossier de l'export en cours : tmp/exportcomplet/<nom aléatoire>/
 * Le nom aléatoire empêche de deviner l'adresse même si le serveur
 * web ignore les .htaccess (nginx).
 */
function exportcomplet_dossier_job() {
	$base = exportcomplet_dossier_base();
	foreach (glob($base . '*', GLOB_ONLYDIR) ?: [] as $d) {
		if (file_exists($d . '/etat.json')) {
			return $d . '/';
		}
	}
	return '';
}

function exportcomplet_lire_etat() {
	$dir = exportcomplet_dossier_job();
	if (!$dir) {
		return null;
	}
	$etat = json_decode((string) @file_get_contents($dir . 'etat.json'), true);
	if (!is_array($etat)) {
		// une écriture interrompue : on reprend la copie de secours
		$etat = json_decode((string) @file_get_contents($dir . 'etat.json.bak'), true);
	}
	if (!is_array($etat)) {
		return null;
	}
	$etat['dir'] = $dir;
	return $etat;
}

function exportcomplet_ecrire_etat(array $etat) {
	$dir = $etat['dir'];
	unset($etat['dir']);
	$json = json_encode($etat, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	if ($json === false) {
		return false;
	}
	if (file_exists($dir . 'etat.json')) {
		@copy($dir . 'etat.json', $dir . 'etat.json.bak');
	}
	$tmp = $dir . 'etat.json.tmp';
	if (@file_put_contents($tmp, $json) === false) {
		return false;
	}
	return @rename($tmp, $dir . 'etat.json');
}

/** Verrou : un seul pas de travail à la fois */
function exportcomplet_verrou($attendre = false) {
	$f = @fopen(exportcomplet_dossier_base() . 'verrou', 'c');
	if (!$f) {
		return null;
	}
	$fin = microtime(true) + ($attendre ? 30 : 0);
	do {
		if (flock($f, LOCK_EX | LOCK_NB)) {
			return $f;
		}
		if ($attendre) {
			usleep(250000);
		}
	} while (microtime(true) < $fin);
	fclose($f);
	return null;
}

function exportcomplet_deverrou($f) {
	if ($f) {
		flock($f, LOCK_UN);
		fclose($f);
	}
}

/* ------------------------------------------------------------------ */
/* Base de données                                                     */
/* ------------------------------------------------------------------ */

/** @return mysqli|null */
function exportcomplet_mysqli() {
	static $link = null;
	if ($link) {
		return $link;
	}
	if (function_exists('spip_connect')) {
		include_spip('base/abstract_sql');
		$c = spip_connect('');
		if (is_array($c) && isset($c['link']) && $c['link'] instanceof mysqli) {
			$link = $c['link'];
		}
	}
	if (!$link && isset($GLOBALS['connexions'][0]['link']) && $GLOBALS['connexions'][0]['link'] instanceof mysqli) {
		$link = $GLOBALS['connexions'][0]['link'];
	}
	if (!$link && isset($GLOBALS['exportcomplet_mysqli']) && $GLOBALS['exportcomplet_mysqli'] instanceof mysqli) {
		$link = $GLOBALS['exportcomplet_mysqli']; // tests hors SPIP
	}
	return $link;
}

function exportcomplet_q($sql) {
	$link = exportcomplet_mysqli();
	try {
		$r = $link->query($sql);
	} catch (\Throwable $e) {
		throw new \RuntimeException('Erreur SQL : ' . $e->getMessage());
	}
	if ($r === false) {
		throw new \RuntimeException('Erreur SQL : ' . $link->error . ' (' . substr($sql, 0, 200) . ')');
	}
	return $r;
}

function exportcomplet_id($nom) {
	return '`' . str_replace('`', '``', $nom) . '`';
}

/** Liste des tables avec leurs tailles approximatives */
function exportcomplet_lister_tables() {
	$tables = [];
	$stats = exportcomplet_tables_stats();
	$r = exportcomplet_q('SHOW TABLE STATUS');
	while ($row = $r->fetch_assoc()) {
		$row = array_change_key_case($row, CASE_LOWER);
		$nom = $row['name'];
		$est_vue = (strtoupper((string) ($row['comment'] ?? '')) === 'VIEW') || $row['engine'] === null;
		$court = preg_replace('/^[a-z0-9]+_/i', '', $nom);
		$tables[] = [
			'nom' => $nom,
			'vue' => $est_vue,
			'lignes' => (int) $row['rows'],
			'octets' => (int) $row['data_length'],
			'moyenne' => (int) $row['avg_row_length'],
			'stats' => in_array($court, $stats, true),
		];
	}
	return $tables;
}

function exportcomplet_cle_primaire($table) {
	$cols = [];
	$r = exportcomplet_q('SHOW KEYS FROM ' . exportcomplet_id($table) . " WHERE Key_name = 'PRIMARY'");
	$rows = [];
	while ($row = $r->fetch_assoc()) {
		$rows[(int) $row['Seq_in_index']] = $row['Column_name'];
	}
	ksort($rows);
	foreach ($rows as $c) {
		$cols[] = $c;
	}
	return $cols;
}

/** Valeur SQL pour un champ */
function exportcomplet_valeur($v, $champ, $link) {
	if ($v === null) {
		return 'NULL';
	}
	static $numeriques = null;
	if ($numeriques === null) {
		$numeriques = [
			MYSQLI_TYPE_TINY, MYSQLI_TYPE_SHORT, MYSQLI_TYPE_LONG, MYSQLI_TYPE_LONGLONG,
			MYSQLI_TYPE_INT24, MYSQLI_TYPE_DECIMAL, MYSQLI_TYPE_NEWDECIMAL,
			MYSQLI_TYPE_FLOAT, MYSQLI_TYPE_DOUBLE, MYSQLI_TYPE_YEAR,
		];
	}
	$v = (string) $v;
	if ($champ->type === MYSQLI_TYPE_BIT) {
		// mysqlnd renvoie les champs BIT sous forme d'entier décimal
		return ctype_digit($v) ? $v : '0x' . bin2hex($v);
	}
	if (in_array($champ->type, $numeriques, true) && is_numeric($v)) {
		return $v;
	}
	if (($champ->charsetnr === 63 && ($champ->flags & MYSQLI_BINARY_FLAG)
		&& in_array($champ->type, [MYSQLI_TYPE_BLOB, MYSQLI_TYPE_TINY_BLOB, MYSQLI_TYPE_MEDIUM_BLOB, MYSQLI_TYPE_LONG_BLOB, MYSQLI_TYPE_STRING, MYSQLI_TYPE_VAR_STRING, MYSQLI_TYPE_GEOMETRY], true))) {
		return $v === '' ? "''" : '0x' . bin2hex($v);
	}
	return "'" . $link->real_escape_string($v) . "'";
}

function exportcomplet_entete_sql($etat) {
	return "-- Export complet SPIP " . EXPORTCOMPLET_VERSION . " - " . $etat['date'] . "\n"
		. "/*!40101 SET NAMES " . $etat['charset'] . " */;\n"
		. "SET FOREIGN_KEY_CHECKS=0;\n"
		. "SET UNIQUE_CHECKS=0;\n"
		. "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n"
		. "SET time_zone='+00:00';\n\n";
}

/* ------------------------------------------------------------------ */
/* Création d'un export                                               */
/* ------------------------------------------------------------------ */

/**
 * @param array $options
 *   - tables_donnees : tables dont on exporte les données (les autres : structure seule)
 *   - groupes : groupes de fichiers à archiver
 *   - volume_mo : taille des volumes ZIP en Mo
 */
function exportcomplet_creer(array $options) {
	if (exportcomplet_dossier_job()) {
		throw new \RuntimeException('Un export existe déjà. Supprimez-le avant d’en lancer un autre.');
	}
	$link = exportcomplet_mysqli();
	if (!$link) {
		throw new \RuntimeException('Connexion MySQL introuvable (seules les bases MySQL/MariaDB sont prises en charge).');
	}
	$base = exportcomplet_dossier_base();
	$dir = $base . 'export-' . date('Ymd-His') . '-' . bin2hex(random_bytes(12)) . '/';
	if (!@mkdir($dir, 0755, true)) {
		throw new \RuntimeException("Impossible de créer le dossier $dir");
	}
	@file_put_contents($dir . 'index.html', '');

	$donnees = array_flip($options['tables_donnees'] ?? []);
	$taches = [];
	foreach (exportcomplet_lister_tables() as $t) {
		if ($t['vue']) {
			continue;
		}
		$pk = exportcomplet_cle_primaire($t['nom']);
		$moy = max(50, $t['moyenne']);
		$lot = (int) max(50, min(20000, floor(EXPORTCOMPLET_SQL_LOT_OCTETS / $moy)));
		$taches[] = [
			'type' => 'sql',
			'table' => $t['nom'],
			'donnees' => isset($donnees[$t['nom']]),
			'pk' => $pk,
			'dernier' => null,
			'offset' => 0,
			'faites' => 0,
			'estimees' => $t['lignes'],
			'lot' => $lot,
			'partie' => 1,
			'entete' => false,
			'fini' => false,
		];
	}
	$groupes_ok = exportcomplet_groupes();
	foreach (array_keys($groupes_ok) as $g) {
		if (in_array($g, $options['groupes'] ?? [], true)) {
			$taches[] = ['type' => 'scan', 'groupe' => $g, 'file' => [''], 'nb' => 0, 'octets' => 0, 'fini' => false];
			$taches[] = ['type' => 'zip', 'groupe' => $g, 'curseur' => 0, 'fait' => 0, 'octets_faits' => 0,
				'volume' => 0, 'vol_taille' => 0, 'vol_entrees' => 0, 'cd_taille' => 0, 'fini' => false];
		}
	}
	$taches[] = ['type' => 'fin', 'fini' => false];

	$volume = (int) ($options['volume_mo'] ?? 3900);
	$volume = max(50, min(3900, $volume)) * 1024 * 1024;

	$etat = [
		'version' => EXPORTCOMPLET_VERSION,
		'dir' => $dir,
		'date' => date('Y-m-d H:i:s'),
		'nom' => 'export-' . date('Ymd'),
		'charset' => $link->character_set_name() ?: 'utf8mb4',
		'volume' => $volume,
		'sql_unique' => ($options['base_format'] ?? 'unique') !== 'tables',
		'exclus' => array_values(array_map('strval', $options['exclus'] ?? [])),
		'fichiers_racine' => $options['fichiers_racine'] ?? true,
		'budget' => (float) ($options['budget'] ?? 8),
		'budget_initial' => (float) ($options['budget'] ?? 8),
		'en_cours' => false,
		'interruptions' => 0,
		'tache' => 0,
		'taches' => $taches,
		'ouverts' => [],
		'fichiers' => [],
		'ignores' => [],
		'racine_incluse' => [],
		'journal' => [],
		'erreur' => '',
		'termine' => false,
		'pas' => 0,
	];
	exportcomplet_journal($etat, 'Export créé : ' . count($taches) . ' tâches.');
	exportcomplet_ecrire_etat($etat);
	return $etat;
}

function exportcomplet_journal(array &$etat, $msg) {
	$etat['journal'][] = date('H:i:s') . ' ' . $msg;
	if (count($etat['journal']) > 60) {
		$etat['journal'] = array_slice($etat['journal'], -60);
	}
}

/** Supprime tout l'export en cours */
function exportcomplet_supprimer_tout() {
	$dir = exportcomplet_dossier_job();
	if (!$dir) {
		return true;
	}
	$etat = exportcomplet_lire_etat();
	if ($etat && !empty($etat['dir_public'])) {
		$pub = exportcomplet_racine() . $etat['dir_public'];
		foreach (glob($pub . '*') ?: [] as $f) {
			@unlink($f);
		}
		@unlink($pub . '.htaccess');
		@rmdir($pub);
	}
	foreach (scandir($dir) as $f) {
		if ($f !== '.' && $f !== '..') {
			@unlink($dir . $f);
		}
	}
	return @rmdir($dir);
}

/* ------------------------------------------------------------------ */
/* Un pas de travail                                                   */
/* ------------------------------------------------------------------ */

/**
 * Fait avancer l'export pendant quelques secondes.
 * @return array état (sans le chemin du dossier)
 */
function exportcomplet_etape() {
	@ignore_user_abort(true);
	@set_time_limit(300);
	$verrou = exportcomplet_verrou(false);
	if (!$verrou) {
		return ['occupe' => true];
	}
	$etat = exportcomplet_lire_etat();
	if (!$etat) {
		exportcomplet_deverrou($verrou);
		return ['absent' => true];
	}
	if ($etat['termine']) {
		exportcomplet_deverrou($verrou);
		return $etat;
	}

	// Le pas précédent a été coupé par le serveur : on réduit la cadence
	if ($etat['en_cours']) {
		$etat['interruptions']++;
		$etat['budget'] = max(1.0, round($etat['budget'] / 2, 1));
		$t = &$etat['taches'][$etat['tache']];
		if ($t['type'] === 'sql') {
			$t['lot'] = max(10, (int) floor($t['lot'] / 2));
		}
		unset($t);
		exportcomplet_journal($etat, 'Interruption détectée par le serveur : reprise avec des lots plus petits (' . $etat['budget'] . ' s).');
	}
	// Remettre les fichiers en cours à leur taille enregistrée
	foreach ($etat['ouverts'] as $f => $taille) {
		$chemin = $etat['dir'] . $f;
		clearstatcache(true, $chemin);
		if (file_exists($chemin) && filesize($chemin) > $taille) {
			$h = fopen($chemin, 'r+');
			ftruncate($h, $taille);
			fclose($h);
		}
	}
	$etat['erreur'] = '';
	$etat['en_cours'] = true;
	$etat['pas']++;
	exportcomplet_ecrire_etat($etat);

	$debut = microtime(true);
	$limite = $debut + $etat['budget'];
	$ctx = ['limite' => $limite, 'derniere_sauvegarde' => $debut];
	try {
		while (!$etat['termine'] && microtime(true) < $limite) {
			$t = &$etat['taches'][$etat['tache']];
			if ($t['fini']) {
				$etat['tache']++;
				unset($t);
				continue;
			}
			switch ($t['type']) {
				case 'sql':
					exportcomplet_unite_sql($etat, $t);
					exportcomplet_ecrire_etat($etat);
					break;
				case 'scan':
					exportcomplet_unite_scan($etat, $t, $ctx);
					exportcomplet_ecrire_etat($etat);
					break;
				case 'zip':
					exportcomplet_unite_zip($etat, $t, $ctx);
					exportcomplet_ecrire_etat($etat);
					break;
				case 'fin':
					exportcomplet_finir($etat);
					$t['fini'] = true;
					$etat['termine'] = true;
					break;
			}
			unset($t);
		}
	} catch (\Throwable $e) {
		$etat['erreur'] = $e->getMessage();
		exportcomplet_journal($etat, 'Erreur : ' . $e->getMessage());
	}
	$etat['en_cours'] = false;
	// tout s'est bien passé : on regagne peu à peu la cadence
	if (!$etat['erreur'] && $etat['budget'] < $etat['budget_initial'] && $etat['pas'] % 10 === 0) {
		$etat['budget'] = min($etat['budget_initial'], $etat['budget'] + 1);
	}
	exportcomplet_ecrire_etat($etat);
	exportcomplet_deverrou($verrou);
	return $etat;
}

/** Ajoute un fichier terminé à la liste des fichiers téléchargeables */
function exportcomplet_publier(array &$etat, $nom) {
	unset($etat['ouverts'][$nom]);
	clearstatcache(true, $etat['dir'] . $nom);
	$etat['fichiers'][] = ['nom' => $nom, 'taille' => (int) @filesize($etat['dir'] . $nom), 'supprime' => false];
}

function exportcomplet_verifier_disque(array $etat, $besoin) {
	$libre = @disk_free_space($etat['dir']);
	if ($libre !== false && $libre < $besoin + EXPORTCOMPLET_MARGE_DISQUE) {
		throw new \RuntimeException('Espace disque insuffisant sur le serveur (' . round($libre / 1048576) . ' Mo libres). '
			. 'Téléchargez les fichiers terminés, supprimez-les avec le bouton « Supprimer », puis cliquez sur « Reprendre ».');
	}
}

/* ---------- SQL ---------- */

function exportcomplet_nom_sql($t, $etat = null) {
	if (!empty($etat['sql_unique'])) {
		return 'base.sql.gz';
	}
	$nom = preg_replace('/[^a-zA-Z0-9_-]/', '_', $t['table']);
	return 'base-' . $nom . '-' . sprintf('%03d', $t['partie']) . '.sql.gz';
}

function exportcomplet_ecrire_gz(array &$etat, $nom, $texte) {
	$chemin = $etat['dir'] . $nom;
	$gz = gzopen($chemin, 'ab6');
	if (!$gz) {
		throw new \RuntimeException("Écriture impossible : $nom");
	}
	if (gzwrite($gz, $texte) === false) {
		gzclose($gz);
		throw new \RuntimeException("Écriture impossible : $nom");
	}
	gzclose($gz);
	clearstatcache(true, $chemin);
	$etat['ouverts'][$nom] = filesize($chemin);
}

function exportcomplet_unite_sql(array &$etat, array &$t) {
	$link = exportcomplet_mysqli();
	$table = $t['table'];
	$nom = exportcomplet_nom_sql($t, $etat);
	$unique = !empty($etat['sql_unique']);
	exportcomplet_verifier_disque($etat, 16 * 1024 * 1024);
	// En mode « un seul fichier », on ne le publie qu'après la dernière table
	$publier = function () use (&$etat, &$t, $nom, $unique) {
		if ($unique) {
			foreach ($etat['taches'] as $autre) {
				if ($autre['type'] === 'sql' && !$autre['fini'] && $autre['table'] !== $t['table']) {
					return;
				}
			}
		}
		exportcomplet_publier($etat, $nom);
	};

	if (!$t['entete']) {
		$r = exportcomplet_q('SHOW CREATE TABLE ' . exportcomplet_id($table));
		$row = $r->fetch_row();
		$nouveau = !$unique || !isset($etat['ouverts'][$nom]);
		$sql = ($nouveau ? exportcomplet_entete_sql($etat) : '')
			. '-- Table ' . $table . ($t['donnees'] ? '' : ' (structure seule)') . "\n"
			. 'DROP TABLE IF EXISTS ' . exportcomplet_id($table) . ";\n"
			. $row[1] . ";\n\n";
		exportcomplet_ecrire_gz($etat, $nom, $sql);
		$t['entete'] = true;
		if (!$t['donnees']) {
			$t['fini'] = true;
			$publier();
			exportcomplet_journal($etat, "Table $table : structure exportée.");
		}
		return;
	}

	// Lecture d'un lot de lignes
	$sql = 'SELECT * FROM ' . exportcomplet_id($table);
	if ($t['pk']) {
		if ($t['dernier'] !== null) {
			$ou = [];
			$n = count($t['pk']);
			for ($i = 0; $i < $n; $i++) {
				$conds = [];
				for ($j = 0; $j < $i; $j++) {
					$conds[] = exportcomplet_id($t['pk'][$j]) . " = '" . $link->real_escape_string($t['dernier'][$j]) . "'";
				}
				$conds[] = exportcomplet_id($t['pk'][$i]) . " > '" . $link->real_escape_string($t['dernier'][$i]) . "'";
				$ou[] = '(' . implode(' AND ', $conds) . ')';
			}
			$sql .= ' WHERE ' . implode(' OR ', $ou);
		}
		$sql .= ' ORDER BY ' . implode(', ', array_map('exportcomplet_id', $t['pk']));
		$sql .= ' LIMIT ' . (int) $t['lot'];
	} else {
		$sql .= ' LIMIT ' . (int) $t['offset'] . ', ' . (int) $t['lot'];
	}
	$r = exportcomplet_q($sql);
	$champs = $r->fetch_fields();
	$cols = '(' . implode(', ', array_map(function ($c) {
		return exportcomplet_id($c->name);
	}, $champs)) . ')';
	$debut_insert = 'INSERT INTO ' . exportcomplet_id($table) . ' ' . $cols . " VALUES\n";

	$sortie = '';
	$courant = '';
	$nb = 0;
	$derniere = null;
	while ($row = $r->fetch_row()) {
		$vals = [];
		foreach ($row as $i => $v) {
			$vals[] = exportcomplet_valeur($v, $champs[$i], $link);
		}
		$tuple = '(' . implode(',', $vals) . ')';
		if ($courant !== '' && strlen($courant) + strlen($tuple) > EXPORTCOMPLET_SQL_INSERT_MAX) {
			$sortie .= $courant . ";\n";
			$courant = '';
		}
		$courant .= ($courant === '' ? $debut_insert : ",\n") . $tuple;
		$nb++;
		$derniere = $row;
	}
	$r->free();
	if ($courant !== '') {
		$sortie .= $courant . ";\n";
	}
	if ($nb) {
		exportcomplet_ecrire_gz($etat, $nom, $sortie);
		$t['faites'] += $nb;
		$t['offset'] += $nb;
		if ($t['pk']) {
			$index = [];
			foreach ($champs as $i => $c) {
				$index[$c->name] = $i;
			}
			$t['dernier'] = array_map(function ($c) use ($derniere, $index) {
				return (string) $derniere[$index[$c]];
			}, $t['pk']);
		}
	}
	if ($nb < $t['lot']) {
		$t['fini'] = true;
		$publier();
		exportcomplet_journal($etat, "Table $table : " . $t['faites'] . ' lignes exportées.');
	} elseif (!$unique && ($etat['ouverts'][$nom] ?? 0) > EXPORTCOMPLET_SQL_PART_MAX) {
		exportcomplet_publier($etat, $nom);
		$t['partie']++;
		exportcomplet_ecrire_gz($etat, exportcomplet_nom_sql($t, $etat), exportcomplet_entete_sql($etat) . '-- Table ' . $table . ' (suite, partie ' . $t['partie'] . ")\n");
	}
}

/* ---------- Inventaire des fichiers ---------- */

function exportcomplet_groupe_de($nom, $est_dossier) {
	$img = defined('_NOM_PERMANENTS_ACCESSIBLES') ? rtrim(_NOM_PERMANENTS_ACCESSIBLES, '/') : 'IMG';
	if ($est_dossier) {
		if (in_array($nom, exportcomplet_dossiers_caches(), true) || $nom === 'tmp' || $nom === 'local') {
			return null; // caches, régénérés automatiquement (recréés vides dans autres.zip)
		}
		if ($nom === $img) {
			return 'img';
		}
	}
	return 'autres';
}

/**
 * Dossiers à la racine du site, pour les cases à cocher
 * @return array [['nom' => 'IMG', 'groupe' => 'img'], ...]
 */
function exportcomplet_lister_racine() {
	$racine = exportcomplet_racine();
	$dossiers = [];
	$fichiers = 0;
	foreach (scandir($racine) ?: [] as $e) {
		if ($e === '.' || $e === '..' || (is_link($racine . $e) && !is_file($racine . $e))) {
			continue;
		}
		if (is_dir($racine . $e)) {
			$g = exportcomplet_groupe_de($e, true);
			if ($g) {
				$dossiers[] = ['nom' => $e, 'groupe' => $g];
			}
		} else {
			$fichiers++;
		}
	}
	usort($dossiers, function ($a, $b) {
		return strcasecmp($a['nom'], $b['nom']);
	});
	return ['dossiers' => $dossiers, 'fichiers' => $fichiers];
}

function exportcomplet_dossiers_caches() {
	$tmp = defined('_NOM_TEMPORAIRES_INACCESSIBLES') ? rtrim(_NOM_TEMPORAIRES_INACCESSIBLES, '/') : 'tmp';
	$local = defined('_NOM_TEMPORAIRES_ACCESSIBLES') ? rtrim(_NOM_TEMPORAIRES_ACCESSIBLES, '/') : 'local';
	return array_unique([$tmp, $local]);
}

function exportcomplet_unite_scan(array &$etat, array &$t, array &$ctx) {
	$racine = exportcomplet_racine();
	$exclu = rtrim(str_replace('\\', '/', realpath(exportcomplet_dossier_base())), '/');
	$liste = 'liste-' . $t['groupe'] . '.txt';
	$chemin_liste = $etat['dir'] . $liste;
	$h = fopen($chemin_liste, 'ab');
	if (!$h) {
		throw new \RuntimeException("Écriture impossible : $liste");
	}
	while ($t['file'] && microtime(true) < $ctx['limite']) {
		$rel = array_shift($t['file']);
		$abs = $racine . $rel;
		$entrees = @scandir($abs);
		if ($entrees === false) {
			$etat['ignores'][] = $rel . '/ (dossier illisible)';
			continue;
		}
		$lignes = '';
		if ($rel === '' && $t['groupe'] === 'autres') {
			// tmp/ et local/ ne sont pas copiés, mais le site en a besoin :
			// on les crée vides dans l'archive
			foreach (exportcomplet_dossiers_caches() as $d) {
				$lignes .= '/' . $d . "\n";
			}
		}
		if ($rel !== '' && count($entrees) <= 2) {
			// dossier vide : ligne spéciale « /chemin », pour le recréer
			$lignes .= '/' . $rel . "\n";
		}
		foreach ($entrees as $e) {
			if ($e === '.' || $e === '..') {
				continue;
			}
			$r = ($rel === '' ? '' : $rel . '/') . $e;
			$a = $racine . $r;
			if (is_link($a) && !is_file($a)) {
				// lien vers un dossier (risque de boucle) ou lien cassé
				$etat['ignores'][] = $r . ' (lien symbolique vers un dossier, ou cassé)';
				continue;
			}
			$dossier = is_dir($a);
			if ($rel === '' && exportcomplet_groupe_de($e, $dossier) !== $t['groupe']) {
				continue;
			}
			if ($rel === '' && $dossier && in_array($e, $etat['exclus'] ?? [], true)) {
				continue; // dossier décoché par la personne
			}
			if ($rel === '' && !$dossier && empty($etat['fichiers_racine'])) {
				continue;
			}
			if ($dossier) {
				if (rtrim($a, '/') === $exclu) {
					continue;
				}
				$t['file'][] = $r;
			} elseif (is_file($a)) {
				if (strpos($r, "\n") !== false) {
					$etat['ignores'][] = str_replace("\n", ' ', $r) . ' (nom invalide)';
					continue;
				}
				$taille = (int) @filesize($a);
				if ($rel === '') {
					$etat['racine_incluse'][] = $e; // pour LISEZMOI
				}
				$lignes .= $r . "\n";
				$t['nb']++;
				$t['octets'] += $taille;
			}
		}
		if ($lignes !== '') {
			fwrite($h, $lignes);
		}
	}
	fflush($h);
	fclose($h);
	clearstatcache(true, $chemin_liste);
	$etat['ouverts'][$liste] = (int) @filesize($chemin_liste);
	if (!$t['file']) {
		$t['fini'] = true;
		unset($etat['ouverts'][$liste]);
		exportcomplet_journal($etat, 'Inventaire ' . $t['groupe'] . ' : ' . $t['nb'] . ' fichiers, ' . round($t['octets'] / 1048576) . ' Mo.');
	}
}

/* ---------- Écriture ZIP (en flux, sans réécrire l'archive) ---------- */

function exportcomplet_dos_date($ts) {
	$d = getdate($ts);
	if ($d['year'] < 1980) {
		return [0, (1 << 5) | 1];
	}
	$heure = ($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2);
	$jour = (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'];
	return [$heure, $jour];
}

function exportcomplet_prefixe_zip($groupe) {
	return $groupe === 'img' ? 'IMG' : $groupe;
}

/** Nom d'un volume en cours : IMG-1.zip, IMG-2.zip… (renommé IMG.zip à la fin s'il est seul) */
function exportcomplet_nom_zip($t) {
	return exportcomplet_prefixe_zip($t['groupe']) . '-' . $t['volume'] . '.zip';
}

function exportcomplet_ouvrir_volume(array &$etat, array &$t) {
	$t['volume']++;
	$t['vol_taille'] = 0;
	$t['vol_entrees'] = 0;
	$t['cd_taille'] = 0;
	$nom = exportcomplet_nom_zip($t);
	@unlink($etat['dir'] . $nom);
	@unlink($etat['dir'] . $nom . '.cd');
	touch($etat['dir'] . $nom);
	touch($etat['dir'] . $nom . '.cd');
	$etat['ouverts'][$nom] = 0;
	$etat['ouverts'][$nom . '.cd'] = 0;
}

function exportcomplet_fermer_volume(array &$etat, array &$t) {
	$nom = exportcomplet_nom_zip($t);
	$zip = $etat['dir'] . $nom;
	$cd = $zip . '.cd';
	$h = fopen($zip, 'r+b');
	fseek($h, $t['vol_taille']);
	$c = fopen($cd, 'rb');
	$cd_taille = stream_copy_to_stream($c, $h, $t['cd_taille']);
	fclose($c);
	$fin = pack('VvvvvVVv', 0x06054b50, 0, 0, $t['vol_entrees'], $t['vol_entrees'], $cd_taille, $t['vol_taille'], 0);
	fwrite($h, $fin);
	fflush($h);
	ftruncate($h, $t['vol_taille'] + $cd_taille + strlen($fin));
	fclose($h);
	// le fichier .cd est effacé plus tard, une fois l'état enregistré
	unset($etat['ouverts'][$nom . '.cd']);
	exportcomplet_publier($etat, $nom);
	exportcomplet_journal($etat, 'Archive ' . $nom . ' terminée (' . $t['vol_entrees'] . ' fichiers).');
	$t['vol_taille'] = 0;
	$t['vol_entrees'] = 0;
	$t['cd_taille'] = 0;
}

function exportcomplet_compresser($ext) {
	static $deja = null;
	if ($deja === null) {
		$deja = array_flip(['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp3', 'mp4', 'm4a', 'm4v', 'mov', 'avi',
			'mkv', 'webm', 'ogg', 'ogv', 'oga', 'flv', 'wmv', 'wma', 'aac', 'flac', 'zip', 'gz', 'tgz', 'bz2', 'xz',
			'7z', 'rar', 'jar', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'epub', 'woff', 'woff2', 'pdf', 'swf']);
	}
	return !isset($deja[strtolower($ext)]);
}

function exportcomplet_unite_zip(array &$etat, array &$t, array &$ctx) {
	$racine = exportcomplet_racine();
	$liste = $etat['dir'] . 'liste-' . $t['groupe'] . '.txt';
	$lh = fopen($liste, 'rb');
	if (!$lh) {
		throw new \RuntimeException('Liste de fichiers introuvable');
	}
	fseek($lh, $t['curseur']);
	if ($t['volume'] === 0) {
		exportcomplet_ouvrir_volume($etat, $t);
	}
	$nom = exportcomplet_nom_zip($t);
	$zh = fopen($etat['dir'] . $nom, 'r+b');
	$ch = fopen($etat['dir'] . $nom . '.cd', 'r+b');
	fseek($zh, $t['vol_taille']);
	fseek($ch, $t['cd_taille']);

	$sauver = function () use (&$etat, &$t, &$nom, &$zh, &$ch, $lh) {
		fflush($zh);
		fflush($ch);
		$t['curseur'] = ftell($lh);
		$etat['ouverts'][$nom] = $t['vol_taille'];
		$etat['ouverts'][$nom . '.cd'] = $t['cd_taille'];
		exportcomplet_ecrire_etat($etat);
	};

	$changer_volume = function ($pos) use (&$etat, &$t, &$nom, &$zh, &$ch) {
		fclose($zh);
		fclose($ch);
		exportcomplet_fermer_volume($etat, $t);
		exportcomplet_ouvrir_volume($etat, $t);
		$nom = exportcomplet_nom_zip($t);
		$zh = fopen($etat['dir'] . $nom, 'r+b');
		$ch = fopen($etat['dir'] . $nom . '.cd', 'r+b');
		$t['curseur'] = $pos;
		exportcomplet_ecrire_etat($etat);
	};

	$fin = false;
	while (microtime(true) < $ctx['limite']) {
		$pos = ftell($lh);
		$ligne = fgets($lh);
		if ($ligne === false) {
			$fin = true;
			break;
		}
		$rel = rtrim($ligne, "\n");
		if ($rel === '') {
			continue;
		}
		if ($rel[0] === '/') {
			// Dossier vide : une entrée « dossier/ » et un petit fichier « dossier/.ok »,
			// car certains outils de décompression (Infomaniak…) ignorent les dossiers vides
			if ($t['vol_entrees'] >= EXPORTCOMPLET_ZIP_ENTREES_MAX) {
				$changer_volume($pos);
			}
			$d = substr($rel, 1);
			foreach ([[$d . '/', '', 0x10 | (040755 << 16)], [$d . '/.ok', '', 0100644 << 16]] as [$n, $contenu, $attr]) {
				[$heure, $jour] = exportcomplet_dos_date(time());
				$dr = mb_check_encoding($n, 'UTF-8') ? 0x0800 : 0;
				$entete = pack('VvvvvvVVVvv', 0x04034b50, 20, $dr, 0, $heure, $jour, 0, 0, 0, strlen($n), 0) . $n;
				$central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, $dr, 0, $heure, $jour, 0, 0, 0,
					strlen($n), 0, 0, 0, 0, $attr & 0xFFFFFFFF, $t['vol_taille']) . $n;
				fwrite($zh, $entete);
				fwrite($ch, $central);
				$t['vol_taille'] += strlen($entete);
				$t['cd_taille'] += strlen($central);
				$t['vol_entrees']++;
			}
			continue;
		}
		$abs = $racine . $rel;
		clearstatcache(true, $abs);
		if (!is_file($abs) || !is_readable($abs)) {
			$etat['ignores'][] = $rel . ' (disparu ou illisible)';
			continue;
		}
		$taille = (int) filesize($abs);
		if ($taille >= EXPORTCOMPLET_ZIP_TAILLE_MAX) {
			$etat['ignores'][] = $rel . ' (trop gros pour une archive ZIP : ' . round($taille / 1048576) . ' Mo)';
			$etat['gros'][] = ['rel' => $rel, 'taille' => $taille];
			continue;
		}
		// Changer de volume ?
		if ($t['vol_entrees'] > 0 && ($t['vol_taille'] + $taille + 1024 > $etat['volume'] || $t['vol_entrees'] >= EXPORTCOMPLET_ZIP_ENTREES_MAX)) {
			$changer_volume($pos);
		}
		exportcomplet_verifier_disque($etat, $taille);

		$ext = pathinfo($rel, PATHINFO_EXTENSION);
		$methode = 0;
		$donnees = null;
		if ($taille > 0 && $taille <= EXPORTCOMPLET_ZIP_DEFLATE_MAX && exportcomplet_compresser($ext)) {
			$brut = @file_get_contents($abs);
			if ($brut === false) {
				$etat['ignores'][] = $rel . ' (lecture impossible)';
				continue;
			}
			$taille = strlen($brut);
			$crc = crc32($brut);
			$comp = gzdeflate($brut, 6);
			if ($comp !== false && strlen($comp) < $taille) {
				$methode = 8;
				$donnees = $comp;
			} else {
				$donnees = $brut;
			}
			unset($brut, $comp);
			$taille_comp = strlen($donnees);
		} else {
			$hex = @hash_file('crc32b', $abs);
			if ($hex === false) {
				$etat['ignores'][] = $rel . ' (lecture impossible)';
				continue;
			}
			$crc = hexdec($hex);
			$taille_comp = $taille;
		}
		[$heure, $jour] = exportcomplet_dos_date((int) @filemtime($abs));
		$drapeaux = mb_check_encoding($rel, 'UTF-8') ? 0x0800 : 0;
		$entete = pack('VvvvvvVVVvv', 0x04034b50, 20, $drapeaux, $methode, $heure, $jour, $crc, $taille_comp, $taille, strlen($rel), 0) . $rel;
		$offset = $t['vol_taille'];
		fwrite($zh, $entete);
		if ($donnees !== null) {
			fwrite($zh, $donnees);
			$ecrits = $taille_comp;
		} else {
			$src = fopen($abs, 'rb');
			$ecrits = $src ? stream_copy_to_stream($src, $zh, $taille) : 0;
			if ($src) {
				fclose($src);
			}
			if ($ecrits < $taille) {
				// fichier raccourci pendant la lecture : on complète pour garder une archive cohérente
				fwrite($zh, str_repeat("\0", $taille - $ecrits));
				$etat['ignores'][] = $rel . ' (modifié pendant la copie, contenu incomplet)';
			}
		}
		$donnees = null;
		$t['vol_taille'] += strlen($entete) + $taille_comp;
		$perms = (int) @fileperms($abs) & 0xFFFF ?: 0100644;
		$central = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 0x0314, 20, $drapeaux, $methode, $heure, $jour, $crc, $taille_comp, $taille,
			strlen($rel), 0, 0, 0, 0, ($perms << 16) & 0xFFFFFFFF, $offset) . $rel;
		fwrite($ch, $central);
		$t['cd_taille'] += strlen($central);
		$t['vol_entrees']++;
		$t['fait']++;
		$t['octets_faits'] += $taille;

		if (microtime(true) - $ctx['derniere_sauvegarde'] > 1.5) {
			$sauver();
			$ctx['derniere_sauvegarde'] = microtime(true);
		}
	}
	$sauver();
	fclose($zh);
	fclose($ch);
	fclose($lh);
	if ($fin) {
		if ($t['vol_entrees'] > 0) {
			exportcomplet_fermer_volume($etat, $t);
		} else {
			unset($etat['ouverts'][$nom], $etat['ouverts'][$nom . '.cd']);
			@unlink($etat['dir'] . $nom);
			@unlink($etat['dir'] . $nom . '.cd');
		}
		$t['fini'] = true;
		exportcomplet_ecrire_etat($etat);
		@unlink($liste);
		foreach (glob($etat['dir'] . exportcomplet_prefixe_zip($t['groupe']) . '-*.zip.cd') ?: [] as $f) {
			@unlink($f);
		}
		exportcomplet_journal($etat, 'Fichiers ' . $t['groupe'] . ' : ' . $t['fait'] . ' fichiers archivés.');
	}
}

/* ---------- Fin ---------- */

function exportcomplet_finir(array &$etat) {
	// Un groupe en un seul volume : IMG-1.zip devient IMG.zip
	foreach ($etat['taches'] as $t) {
		if ($t['type'] !== 'zip' || $t['volume'] !== 1) {
			continue;
		}
		$avant = exportcomplet_prefixe_zip($t['groupe']) . '-1.zip';
		$apres = exportcomplet_prefixe_zip($t['groupe']) . '.zip';
		foreach ($etat['fichiers'] as &$f) {
			if ($f['nom'] === $avant && !$f['supprime'] && is_file($etat['dir'] . $avant)) {
				if (@rename($etat['dir'] . $avant, $etat['dir'] . $apres)) {
					$f['nom'] = $apres;
				}
			}
		}
		unset($f);
	}
	exportcomplet_ecrire_etat($etat);
	$l = [];
	$l[] = 'EXPORT COMPLET DU SITE - ' . $etat['date'];
	$l[] = str_repeat('=', 60);
	$l[] = '';
	$l[] = 'BASE DE DONNÉES (' . (!empty($etat['sql_unique']) ? 'base.sql.gz' : 'un fichier base-*.sql.gz par table') . ')';
	$l[] = 'Jeu de caractères de la connexion : ' . $etat['charset'];
	foreach ($etat['taches'] as $t) {
		if ($t['type'] === 'sql') {
			$l[] = sprintf('  %-32s %s', $t['table'], $t['donnees'] ? $t['faites'] . ' lignes' : 'structure seule');
		}
	}
	$l[] = '';
	$l[] = 'FICHIERS (archives *.zip, à décompresser à la racine du site)';
	foreach ($etat['taches'] as $t) {
		if ($t['type'] === 'zip') {
			$l[] = sprintf('  %-12s %d fichiers, %d Mo, %d volume(s)', $t['groupe'], $t['fait'], round($t['octets_faits'] / 1048576), $t['volume']);
		}
	}
	$l[] = '';
	if (!empty($etat['exclus'])) {
		$l[] = 'Dossiers volontairement non sauvegardés : ' . implode(', ', $etat['exclus']);
	}
	if (empty($etat['fichiers_racine'])) {
		$l[] = 'Fichiers à la racine du site : non sauvegardés (choix au lancement)';
	} elseif (!empty($etat['racine_incluse'])) {
		$racine_incluse = array_values(array_unique($etat['racine_incluse']));
		$l[] = 'Fichiers à la racine du site, dans autres.zip : ' . implode(', ', $racine_incluse);
		$caches = array_filter($racine_incluse, function ($n) { return $n[0] === '.'; });
		if ($caches) {
			$l[] = '  Attention : ' . implode(', ', $caches) . ' commence(nt) par un point. Ces fichiers sont « cachés » :';
			$l[] = '  invisibles par défaut sur Mac (Cmd+Maj+point pour les voir) et dans certains gestionnaires';
			$l[] = '  de fichiers. Ils sont bien dans l’archive : vérifiez qu’ils ont été décompressés.';
		}
	}
	$l[] = '';
	$l[] = 'RESTAURATION';
	if (!empty($etat['sql_unique'])) {
		$l[] = '  1. Créer une base vide, puis y importer base.sql.gz';
		$l[] = '     (phpMyAdmin > Importer si la taille le permet, sinon en ligne de commande :';
		$l[] = '      gunzip -c base.sql.gz | mysql -u UTILISATEUR -p BASE )';
	} else {
		$l[] = '  1. Créer une base vide, puis importer chaque fichier base-*.sql.gz, dans l’ordre alphabétique';
		$l[] = '     (phpMyAdmin > Importer, ou en ligne de commande :';
		$l[] = '      for f in base-*.sql.gz; do gunzip -c "$f" | mysql -u UTILISATEUR -p BASE; done )';
	}
	$l[] = '  2. Décompresser autres.zip et IMG.zip (ou IMG-1.zip, IMG-2.zip…) à la racine du nouveau site.';
	$l[] = '  3. Mettre à jour config/connect.php avec les accès de la nouvelle base.';
	$l[] = '  4. Vérifier que les dossiers tmp/ et local/ existent et sont accessibles en écriture
     (les archives les contiennent, avec un petit fichier .ok).';
	$gros = exportcomplet_gros_fichiers($etat);
	if ($gros) {
		$l[] = '';
		$l[] = 'FICHIERS TROP GROS POUR UNE ARCHIVE ZIP (' . count($gros) . ')';
		$l[] = 'Ils ne sont dans aucune archive : téléchargez-les à part depuis la page de l’export,';
		$l[] = 'puis replacez-les au même endroit dans le nouveau site :';
		foreach ($gros as $g) {
			$l[] = '  ' . $g['rel'] . ' (' . round($g['taille'] / 1048576) . ' Mo)';
		}
	}
	if ($etat['ignores']) {
		$l[] = '';
		$l[] = 'ÉLÉMENTS NON INCLUS (' . count($etat['ignores']) . ')';
		foreach ($etat['ignores'] as $i) {
			$l[] = '  ' . $i;
		}
	}
	file_put_contents($etat['dir'] . 'LISEZMOI.txt', implode("\r\n", $l) . "\r\n");
	exportcomplet_publier($etat, 'LISEZMOI.txt');
	$etat['ouverts'] = [];
	exportcomplet_journal($etat, 'Export terminé.');
}

/* ------------------------------------------------------------------ */
/* Résumé pour l'interface                                             */
/* ------------------------------------------------------------------ */

function exportcomplet_resume(array $etat) {
	$sql_total = 0;
	$sql_faits = 0;
	$f_total = 0;
	$f_faits = 0;
	$scan_fini = true;
	$courante = '';
	foreach ($etat['taches'] as $i => $t) {
		if ($t['type'] === 'sql') {
			$poids = $t['donnees'] ? max(1, $t['estimees']) : 1;
			$sql_total += $poids;
			$sql_faits += $t['fini'] ? $poids : min($poids, $t['faites']);
		} elseif ($t['type'] === 'scan') {
			$scan_fini = $scan_fini && $t['fini'];
			$f_total += $t['octets'];
		} elseif ($t['type'] === 'zip') {
			$f_faits += $t['octets_faits'];
		}
		if ($i === $etat['tache'] && !$etat['termine']) {
			switch ($t['type']) {
				case 'sql':
					$courante = 'Base : table ' . $t['table'] . ($t['donnees'] ? ' (' . number_format($t['faites'], 0, ',', ' ') . ' / ~' . number_format($t['estimees'], 0, ',', ' ') . ' lignes)' : ' (structure)');
					break;
				case 'scan':
					$courante = 'Inventaire des fichiers : ' . $t['groupe'] . ' (' . number_format($t['nb'], 0, ',', ' ') . ' fichiers trouvés)';
					break;
				case 'zip':
					$courante = 'Archive ' . $t['groupe'] . ', volume ' . $t['volume'] . ' (' . number_format($t['fait'], 0, ',', ' ') . ' fichiers)';
					break;
				case 'fin':
					$courante = 'Finalisation';
					break;
			}
		}
	}
	return [
		'date' => $etat['date'],
		'termine' => $etat['termine'],
		'erreur' => $etat['erreur'],
		'courante' => $courante,
		'sql_pct' => $sql_total ? round(100 * $sql_faits / $sql_total, 1) : 100,
		'fichiers_pct' => $etat['termine'] ? 100 : ($f_total ? min(100, round(100 * $f_faits / $f_total, 1)) : ($scan_fini ? 100 : 0)),
		'fichiers_mo' => round($f_faits / 1048576),
		'fichiers_total_mo' => round($f_total / 1048576),
		'inventaire_fini' => $scan_fini,
		'interruptions' => $etat['interruptions'],
		'budget' => $etat['budget'],
		'fichiers' => $etat['fichiers'],
		'nb_ignores' => count($etat['ignores']),
		'gros' => exportcomplet_gros_fichiers($etat),
		'journal' => array_slice($etat['journal'], -15),
		'disque_libre_mo' => ($l = @disk_free_space($etat['dir'])) ? round($l / 1048576) : null,
		'derniere_activite' => isset($etat['dir']) ? (int) @filemtime($etat['dir'] . 'etat.json') : 0,
		'maintenant' => time(),
	];
}

/** Marque un fichier terminé comme supprimé (pour libérer de la place) */
function exportcomplet_supprimer_fichier($nom) {
	$verrou = exportcomplet_verrou(true);
	if (!$verrou) {
		return false;
	}
	$etat = exportcomplet_lire_etat();
	$ok = false;
	if ($etat) {
		foreach ($etat['fichiers'] as &$f) {
			if ($f['nom'] === $nom && !$f['supprime']) {
				@unlink(exportcomplet_chemin_entree($etat, $f));
				$f['supprime'] = true;
				$ok = true;
			}
		}
		unset($f);
		if ($ok) {
			exportcomplet_ecrire_etat($etat);
		}
	}
	exportcomplet_deverrou($verrou);
	return $ok;
}

/** Chemin d'un fichier terminé, ou '' */
function exportcomplet_chemin_fichier($nom) {
	$etat = exportcomplet_lire_etat();
	if (!$etat || !preg_match('/^[A-Za-z0-9_.-]+$/', $nom)) {
		return '';
	}
	foreach ($etat['fichiers'] as $f) {
		if ($f['nom'] === $nom && !$f['supprime'] && is_file(exportcomplet_chemin_entree($etat, $f))) {
			return exportcomplet_chemin_entree($etat, $f);
		}
	}
	return '';
}

/**
 * Fichiers trop gros pour une archive ZIP : on les propose au téléchargement
 * directement depuis leur emplacement d'origine (sans copie sur le disque).
 * Les exports faits avec une version antérieure n'ont que la liste « ignores ».
 */
function exportcomplet_gros_fichiers(array $etat) {
	if (isset($etat['gros'])) {
		return $etat['gros'];
	}
	$gros = [];
	foreach ($etat['ignores'] ?? [] as $i) {
		if (preg_match('/^(.*) \(trop gros pour une archive ZIP : (\d+) Mo\)$/', $i, $m)) {
			$gros[] = ['rel' => $m[1], 'taille' => (int) $m[2] * 1048576];
		}
	}
	return $gros;
}

/** Chemin absolu du n-ième gros fichier, ou '' */
function exportcomplet_chemin_gros($n) {
	$etat = exportcomplet_lire_etat();
	if (!$etat || !ctype_digit((string) $n)) {
		return '';
	}
	$gros = exportcomplet_gros_fichiers($etat);
	if (!isset($gros[(int) $n])) {
		return '';
	}
	$racine = exportcomplet_racine();
	$chemin = realpath($racine . $gros[(int) $n]['rel']);
	if (!$chemin || strpos(str_replace('\\', '/', $chemin), $racine) !== 0 || !is_file($chemin)) {
		return '';
	}
	return $chemin;
}

/* ------------------------------------------------------------------ */
/* Calcul de la taille des dossiers, par lots                          */
/* ------------------------------------------------------------------ */

/**
 * Fait avancer le calcul de la taille des dossiers de la racine pendant
 * quelques secondes. L'état est gardé dans tmp/exportcomplet/tailles.json.
 * @return array ['fini' => bool, 'tailles' => [nom => ['octets' => n, 'nb' => n]]]
 */
function exportcomplet_calculer_tailles($recommencer = false, $budget = 5.0) {
	$verrou = exportcomplet_verrou(false);
	$fichier = exportcomplet_dossier_base() . 'tailles.json';
	$etat = $recommencer ? null : json_decode((string) @file_get_contents($fichier), true);
	if (!$verrou) {
		return is_array($etat) ? $etat + ['occupe' => true] : ['fini' => false, 'tailles' => [], 'occupe' => true];
	}
	$racine = exportcomplet_racine();
	if (!is_array($etat)) {
		$etat = ['fini' => false, 'file' => [], 'tailles' => []];
		$etat['tailles'][''] = ['octets' => 0, 'nb' => 0];
		foreach (scandir($racine) ?: [] as $e) {
			if ($e === '.' || $e === '..' || (is_link($racine . $e) && !is_file($racine . $e))) {
				continue;
			}
			if (is_dir($racine . $e)) {
				if (exportcomplet_groupe_de($e, true)) {
					$etat['tailles'][$e] = ['octets' => 0, 'nb' => 0];
					$etat['file'][] = [$e, $e];
				}
			} elseif (is_file($racine . $e)) {
				$etat['tailles']['']['octets'] += (int) @filesize($racine . $e);
				$etat['tailles']['']['nb']++;
			}
		}
	}
	$limite = microtime(true) + $budget;
	while ($etat['file'] && microtime(true) < $limite) {
		[$haut, $rel] = array_shift($etat['file']);
		foreach (@scandir($racine . $rel) ?: [] as $e) {
			if ($e === '.' || $e === '..') {
				continue;
			}
			$a = $racine . $rel . '/' . $e;
			if (is_link($a) && !is_file($a)) {
				continue;
			}
			if (is_dir($a)) {
				$etat['file'][] = [$haut, $rel . '/' . $e];
			} else {
				$etat['tailles'][$haut]['octets'] += (int) @filesize($a);
				$etat['tailles'][$haut]['nb']++;
			}
		}
	}
	$etat['fini'] = !$etat['file'];
	@file_put_contents($fichier, json_encode($etat, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	exportcomplet_deverrou($verrou);
	return $etat;
}

/* ------------------------------------------------------------------ */
/* Lien direct (téléchargement servi par le serveur web, sans PHP)     */
/* ------------------------------------------------------------------ */

/** Chemin réel d'un fichier de la liste (dossier privé, ou public après « lien direct ») */
function exportcomplet_chemin_entree(array $etat, array $f) {
	if (!empty($f['direct'])) {
		return exportcomplet_racine() . $f['direct'];
	}
	return $etat['dir'] . $f['nom'];
}

/**
 * Déplace un fichier terminé dans local/exportcomplet-<aléatoire>/ pour qu'il soit
 * téléchargé directement par le serveur web : plus de limite de durée PHP, reprise
 * native. L'adresse est impossible à deviner, mais quiconque la connaît peut
 * télécharger le fichier : à supprimer dès qu'il est récupéré.
 */
function exportcomplet_lien_direct($nom) {
	$verrou = exportcomplet_verrou(true);
	if (!$verrou) {
		return false;
	}
	$etat = exportcomplet_lire_etat();
	$ok = false;
	if ($etat) {
		$local = defined('_NOM_TEMPORAIRES_ACCESSIBLES') ? _NOM_TEMPORAIRES_ACCESSIBLES : 'local/';
		if (empty($etat['dir_public'])) {
			$etat['dir_public'] = rtrim($local, '/') . '/exportcomplet-' . bin2hex(random_bytes(16)) . '/';
		}
		$pub = exportcomplet_racine() . $etat['dir_public'];
		if (!is_dir($pub)) {
			@mkdir($pub, 0755, true);
			// index.html vide : pas de liste du dossier. Pas de .htaccess, qui peut
			// provoquer une erreur 500 si le serveur limite AllowOverride.
			@file_put_contents($pub . 'index.html', '');
		}
		foreach ($etat['fichiers'] as &$f) {
			if ($f['nom'] === $nom && !$f['supprime'] && empty($f['direct'])) {
				if (@rename($etat['dir'] . $nom, $pub . $nom)) {
					$f['direct'] = $etat['dir_public'] . $nom;
					$ok = true;
				}
			}
		}
		unset($f);
		exportcomplet_ecrire_etat($etat);
	}
	exportcomplet_deverrou($verrou);
	return $ok;
}
