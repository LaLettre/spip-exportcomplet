/* Export complet : interface de la page privée */
(function () {
	'use strict';

	var urls = window.exportcompletUrls || {};
	var racine = document.getElementById('exportcomplet');
	var enMarche = false;
	var erreursSuivies = 0;
	var dernier = null;
	var verrouEcran = null;
	var MAX_ERREURS = 40;

	function el(tag, attrs, enfants) {
		var e = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				if (k === 'text') { e.textContent = attrs[k]; }
				else if (k === 'html') { e.innerHTML = attrs[k]; }
				else if (k.indexOf('on') === 0) { e.addEventListener(k.slice(2), attrs[k]); }
				else { e.setAttribute(k, attrs[k]); }
			});
		}
		(enfants || []).forEach(function (c) {
			if (c) { e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); }
		});
		return e;
	}

	function nombre(n) {
		return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
	}

	function taille(o) {
		if (o >= 1073741824) { return (o / 1073741824).toFixed(2).replace('.', ',') + ' Go'; }
		if (o >= 1048576) { return (o / 1048576).toFixed(1).replace('.', ',') + ' Mo'; }
		return Math.max(1, Math.round(o / 1024)) + ' ko';
	}

	function appeler(url, donnees) {
		var opts = { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
		if (donnees) { opts.body = donnees; }
		return fetch(url, opts).then(function (r) {
			return r.text().then(function (t) {
				var j = null;
				try { j = JSON.parse(t); } catch (e) { j = null; }
				if (!j) {
					var err = new Error('Réponse inattendue du serveur (code ' + r.status + ')');
					err.status = r.status;
					err.html = t;
					throw err;
				}
				return j;
			});
		});
	}

	/* ---------- Formulaire de lancement ---------- */

	function afficherFormulaire(d) {
		racine.innerHTML = '';
		racine.appendChild(el('div', { 'class': 'exportcomplet-intro' }, [
			el('p', { html: 'Cet outil enregistre <strong>toute la base de données</strong> (fichiers SQL compressés) et <strong>tous les fichiers du site</strong> (archives ZIP découpées en volumes) dans un dossier protégé du serveur. Le travail avance par petites étapes : <strong>laissez cette page ouverte</strong> jusqu’à la fin. Si elle est fermée ou si le serveur coupe, il suffit de revenir et de cliquer sur « Reprendre ».' }),
			el('p', { text: 'Espace libre sur le serveur : ' + (d.disque_libre_mo !== null ? nombre(d.disque_libre_mo) + ' Mo' : 'inconnu') + ' · PHP ' + d.limites.php + ' · durée max ' + d.limites.max_execution_time + ' s · mémoire ' + d.limites.memory_limit })
		]));
		if (d.erreur) {
			racine.appendChild(el('p', { 'class': 'exportcomplet-erreur', text: d.erreur }));
		}

		var form = el('form', { 'class': 'exportcomplet-form' });

		// Tables
		var corps = el('tbody');
		var totalLignes = 0;
		(d.tables || []).forEach(function (t) {
			if (t.vue) { return; }
			totalLignes += t.lignes;
			var cb = el('input', { type: 'checkbox', name: 'tables[]', value: t.nom });
			cb.checked = !t.stats;
			corps.appendChild(el('tr', t.stats ? { 'class': 'stats' } : null, [
				el('td', null, [el('label', null, [cb, ' ' + t.nom])]),
				el('td', { 'class': 'num', text: '~' + nombre(t.lignes) }),
				el('td', { 'class': 'num', text: taille(t.octets) }),
				el('td', { text: t.stats ? 'statistiques' : '' })
			]));
		});
		var tout = el('input', { type: 'checkbox' });
		tout.addEventListener('change', function () {
			form.querySelectorAll('input[name="tables[]"]').forEach(function (c) { c.checked = tout.checked; });
			if (typeof majTotal === 'function') { majTotal(); }
		});
		var radioUnique = el('input', { type: 'radio', name: 'base_format', value: 'unique' });
		radioUnique.checked = true;
		var radioTables = el('input', { type: 'radio', name: 'base_format', value: 'tables' });
		form.appendChild(el('fieldset', null, [
			el('legend', { text: '1. Base de données' }),
			el('p', null, [el('label', null, [radioUnique, ' Un seul fichier base.sql.gz (conseillé)'])]),
			el('p', null, [el('label', null, [radioTables, ' Un fichier par table (utile si la base est trop grosse pour être importée en une fois avec phpMyAdmin)'])]),
			el('p', { 'class': 'explication', html: 'Cochez les tables dont il faut exporter le <strong>contenu</strong>. Pour les tables non cochées, seule la <strong>structure</strong> est exportée (la table sera recréée vide). Les grosses tables de statistiques sont décochées par défaut : elles sont énormes et non indispensables.' }),
			el('table', { 'class': 'spip exportcomplet-tables' }, [
				el('thead', null, [el('tr', null, [
					el('th', null, [el('label', null, [tout, ' Table'])]),
					el('th', { text: 'Lignes' }), el('th', { text: 'Taille' }), el('th', { text: '' })
				])]),
				corps
			])
		]));

		// Fichiers
		var groupes = el('div', { 'class': 'exportcomplet-dossiers' });
		var infosRacine = d.racine || { dossiers: [], fichiers: 0 };
		var toutDossiers = el('input', { type: 'checkbox' });
		toutDossiers.checked = true;
		toutDossiers.addEventListener('change', function () {
			groupes.querySelectorAll('input[data-dossier]').forEach(function (c) { c.checked = toutDossiers.checked; });
			majTotal();
		});
		groupes.appendChild(el('p', null, [el('label', null, [toutDossiers, ' ', el('strong', { text: 'Tout cocher / tout décocher' })])]));
		var spansTaille = {};
		var tailles = {};
		var calculFini = false;
		function spanTaille(nom) {
			spansTaille[nom] = el('span', { 'class': 'taille', text: 'calcul…' });
			return spansTaille[nom];
		}
		infosRacine.dossiers.forEach(function (x) {
			var cb = el('input', { type: 'checkbox', 'data-dossier': x.nom, 'data-groupe': x.groupe });
			cb.checked = true;
			cb.addEventListener('change', majTotal);
			groupes.appendChild(el('p', null, [el('label', null, [cb, ' ' + x.nom + '/ ', spanTaille(x.nom), ' ', el('span', { 'class': 'cible', text: '→ ' + (x.groupe === 'img' ? 'IMG.zip' : 'autres.zip') })])]));
		});
		var cbRacine = el('input', { type: 'checkbox', 'data-racine': '1' });
		cbRacine.checked = true;
		cbRacine.addEventListener('change', majTotal);
		groupes.appendChild(el('p', null, [el('label', null, [cbRacine, ' Fichiers posés à la racine du site (tous, y compris les fichiers cachés) ', spanTaille(''), ' ', el('span', { 'class': 'cible', text: '→ autres.zip' })])]));
		groupes.appendChild(el('p', { 'class': 'explication', text: 'tmp/ et local/ (caches) ne sont pas dans la liste : leur contenu n’est pas copié, mais ils sont recréés vides dans autres.zip.' }));
		var total = el('p', { 'class': 'exportcomplet-total' });
		groupes.appendChild(total);
		function majTotal() {
			var o = 0;
			var n = 0;
			var ok = true;
			groupes.querySelectorAll('input[data-dossier]').forEach(function (c) {
				var t = tailles[c.getAttribute('data-dossier')];
				if (c.checked && t) { o += t.octets; n += t.nb; }
			});
			if (cbRacine.checked && tailles['']) { o += tailles[''].octets; n += tailles[''].nb; }
			var base = 0;
			form.querySelectorAll('input[name="tables[]"]').forEach(function (c) {
				if (c.checked) { (d.tables || []).forEach(function (t) { if (t.nom === c.value) { base += t.octets; } }); }
			});
			total.innerHTML = '';
			total.appendChild(el('strong', { text: (calculFini ? 'Total des dossiers cochés : ' : 'Total des dossiers cochés (calcul en cours) : ') + taille(o) + ' (' + nombre(n) + ' fichiers)' }));
			total.appendChild(document.createTextNode(' · base de données : environ ' + taille(base) + ' avant compression (le fichier final sera bien plus petit).'));
			if (d.disque_libre_mo !== null && (o + base) / 1048576 > d.disque_libre_mo * 0.9) {
				total.appendChild(el('span', { 'class': 'exportcomplet-alerte', text: ' Attention : l’espace libre sur le serveur (' + nombre(d.disque_libre_mo) + ' Mo) risque de ne pas suffire. Vous pourrez télécharger puis supprimer les fichiers au fur et à mesure.' }));
			}
		}
		function calculer(recommencer) {
			var fd = new FormData();
			if (recommencer) { fd.append('recommencer', '1'); }
			appeler(urls.tailles, fd).then(function (j) {
				tailles = j.tailles || {};
				calculFini = j.fini;
				Object.keys(spansTaille).forEach(function (k) {
					var t = tailles[k];
					spansTaille[k].textContent = t ? '(' + taille(t.octets) + ', ' + nombre(t.nb) + ' fichiers' + (j.fini ? ')' : '…)') : '';
				});
				majTotal();
				if (!j.fini && document.body.contains(form)) { setTimeout(function () { calculer(false); }, j.occupe ? 2000 : 200); }
			}).catch(function () {
				if (document.body.contains(form)) { setTimeout(function () { calculer(false); }, 3000); }
			});
		}
		var vol = el('select', { name: 'volume' });
		[[250, '250 Mo'], [500, '500 Mo'], [1000, '1 Go'], [2000, '2 Go'], [3900, '3,9 Go, maximum du format ZIP (conseillé)']].forEach(function (o) {
			var opt = el('option', { value: o[0], text: o[1] });
			if (o[0] === 3900) { opt.selected = true; }
			vol.appendChild(opt);
		});
		form.appendChild(el('fieldset', null, [
			el('legend', { text: '2. Dossiers et fichiers du site' }),
			el('p', { 'class': 'explication', text: 'Décochez les dossiers qui n’ont pas besoin d’être sauvegardés (par exemple de gros dossiers sans rapport avec SPIP).' }),
			el('p', { 'class': 'explication', text: 'Deux archives : autres.zip (tout le site sauf IMG) et IMG.zip. Au-delà de la taille choisie ci-dessous, une archive est découpée en plusieurs morceaux (IMG-1.zip, IMG-2.zip…), pour limiter le nombre de fichiers. Si la décompression échoue chez l’hébergeur, relancez avec une taille plus petite. Le contenu des caches (tmp/ et local/) n’est pas copié : ces dossiers sont recréés vides.' }),
			groupes,
			el('p', null, [el('label', null, ['Découper les archives au-delà de : ', vol])])
		]));

		var budget = el('select', { name: 'budget' });
		[[4, '4 secondes (serveur très lent)'], [8, '8 secondes (conseillé)'], [15, '15 secondes']].forEach(function (o) {
			var opt = el('option', { value: o[0], text: o[1] });
			if (o[0] === 8) { opt.selected = true; }
			budget.appendChild(opt);
		});
		form.appendChild(el('fieldset', null, [
			el('legend', { text: '3. Rythme' }),
			el('p', null, [el('label', null, ['Durée de chaque étape : ', budget])]),
			el('p', { 'class': 'explication', text: 'Si le serveur coupe une étape, l’outil s’en aperçoit et ralentit automatiquement.' })
		]));

		var bouton = el('button', { type: 'submit', 'class': 'btn btn_principal', text: 'Lancer l’export' });
		form.appendChild(el('p', { 'class': 'boutons' }, [bouton]));
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			bouton.disabled = true;
			bouton.textContent = 'Préparation…';
			var donnees = new FormData(form);
			var img = false;
			var autres = false;
			groupes.querySelectorAll('input[data-dossier]').forEach(function (c) {
				if (c.checked) {
					if (c.getAttribute('data-groupe') === 'img') { img = true; } else { autres = true; }
				} else {
					donnees.append('exclus[]', c.getAttribute('data-dossier'));
				}
			});
			if (cbRacine.checked) { autres = true; donnees.append('fichiers_racine', '1'); }
			if (autres) { donnees.append('groupes[]', 'autres'); }
			if (img) { donnees.append('groupes[]', 'img'); }
			appeler(urls.demarrer, donnees).then(function (j) {
				if (j.erreur) {
					alert(j.erreur);
					bouton.disabled = false;
					bouton.textContent = 'Lancer l’export';
					return;
				}
				afficher(j);
				demarrer();
			}).catch(function (e) {
				alert(e.message);
				bouton.disabled = false;
				bouton.textContent = 'Lancer l’export';
			});
		});
		racine.appendChild(form);
		form.querySelectorAll('input[name="tables[]"]').forEach(function (c) { c.addEventListener('change', majTotal); });
		calculer(true);
	}

	/* ---------- Suivi de l'export ---------- */

	function barre(titre, pct, detail) {
		return el('div', { 'class': 'exportcomplet-barre' }, [
			el('div', { 'class': 'titre' }, [el('strong', { text: titre }), ' ', el('span', { text: detail || '' })]),
			el('div', { 'class': 'fond' }, [el('div', { 'class': 'plein', style: 'width:' + Math.min(100, pct) + '%' })]),
			el('div', { 'class': 'pct', text: String(pct).replace('.', ',') + ' %' })
		]);
	}

	function afficherSuivi(d, message) {
		var x = d.export;
		racine.innerHTML = '';

		var depuis = '';
		if (x.derniere_activite && x.maintenant) {
			var min = Math.round((x.maintenant - x.derniere_activite) / 60);
			depuis = min < 1 ? 'il y a moins d’une minute' : (min < 120 ? 'il y a ' + min + ' min' : 'il y a ' + Math.round(min / 60) + ' h');
		}
		var reprendre = el('button', { type: 'button', 'class': 'btn btn_principal exportcomplet-gros', text: 'Reprendre l’export', onclick: demarrer });
		var statut;
		if (x.termine) {
			statut = el('div', { 'class': 'exportcomplet-ok' }, [
				el('p', { html: '<strong>✔ Export terminé.</strong> Téléchargez maintenant tous les fichiers ci-dessous, puis supprimez l’export du serveur.' })
			]);
			if (x.gros && x.gros.length) {
				statut.appendChild(el('p', { html: '<strong>Attention :</strong> ' + x.gros.length + ' fichier(s) trop gros pour une archive ZIP (plus de 4 Go) ne sont dans aucune archive. Téléchargez-les à part, plus bas, et replacez-les au même endroit dans le nouveau site.' }));
			}
		} else if (enMarche) {
			statut = el('div', { 'class': 'exportcomplet-encours' }, [
				el('p', { html: '<strong>⟳ Export en cours…</strong> Laissez cette page ouverte jusqu’à la fin. Les fichiers déjà prêts peuvent être téléchargés dès maintenant.' })
			]);
		} else if (x.erreur) {
			statut = el('div', { 'class': 'exportcomplet-erreur' }, [
				el('p', { html: '<strong>■ Export arrêté sur une erreur</strong>' + (depuis ? ' (dernière étape ' + depuis + ')' : '') + ' :' }),
				el('p', { text: x.erreur }),
				el('p', null, [reprendre])
			]);
		} else {
			statut = el('div', { 'class': 'exportcomplet-pause' }, [
				el('p', { html: '<strong>❚❚ Export interrompu, pas encore terminé</strong>' + (depuis ? ' (dernière étape ' + depuis + ')' : '') + '. Il ne continue que lorsque cette page est ouverte et que l’export est en marche. Cliquez sur le bouton pour qu’il reparte là où il s’est arrêté.' }),
				el('p', null, [reprendre])
			]);
		}
		racine.appendChild(statut);
		if (message) {
			racine.appendChild(el('p', { 'class': 'exportcomplet-erreur', text: message }));
		}

		racine.appendChild(barre('Base de données', x.sql_pct));
		racine.appendChild(barre('Fichiers', x.fichiers_pct, x.inventaire_fini
			? '(' + nombre(x.fichiers_mo) + ' Mo traités sur ' + nombre(x.fichiers_total_mo) + ' Mo)'
			: '(inventaire en cours, ' + nombre(x.fichiers_total_mo) + ' Mo trouvés)'));
		if (!x.termine && x.courante) {
			racine.appendChild(el('p', { 'class': 'exportcomplet-courante', text: 'Étape en cours : ' + x.courante }));
		}
		var infos = 'Commencé le ' + x.date + ' · espace libre : ' + (x.disque_libre_mo !== null ? nombre(x.disque_libre_mo) + ' Mo' : '?');
		if (x.interruptions) { infos += ' · ' + x.interruptions + ' coupure(s) du serveur, rattrapée(s)'; }
		if (x.nb_ignores) { infos += ' · ' + x.nb_ignores + ' élément(s) non inclus (voir LISEZMOI.txt)'; }
		racine.appendChild(el('p', { 'class': 'exportcomplet-infos', text: infos }));

		var boutons = el('p', { 'class': 'boutons' });
		if (!x.termine) {
			if (enMarche) {
				boutons.appendChild(el('button', { type: 'button', 'class': 'btn', text: 'Mettre en pause', onclick: arreter }));
			}
		}
		if (!enMarche) {
			boutons.appendChild(el('button', { type: 'button', 'class': 'btn btn_danger', text: 'Supprimer tout l’export du serveur', onclick: supprimerTout }));
		}
		racine.appendChild(boutons);

		// Fichiers
		var lignes = el('tbody');
		var total = 0;
		x.fichiers.forEach(function (f) {
			var actions = el('td');
			if (f.supprime) {
				actions.appendChild(el('em', { text: 'supprimé du serveur' }));
			} else {
				total += f.taille;
				if (f.est_direct) {
					actions.appendChild(el('a', { href: f.url_direct, 'class': 'btn btn_mini', text: 'Télécharger (lien direct)', download: f.nom }));
				} else {
					actions.appendChild(el('a', { href: f.url, 'class': 'btn btn_mini', text: 'Télécharger', download: f.nom }));
					if (f.taille > 500 * 1048576) {
						actions.appendChild(document.createTextNode(' '));
						actions.appendChild(el('button', { type: 'button', 'class': 'btn btn_mini btn_secondaire', text: 'Créer un lien direct', title: 'Si le téléchargement coupe', onclick: function () { lienDirect(f); } }));
					}
				}
				actions.appendChild(document.createTextNode(' '));
				actions.appendChild(el('button', { type: 'button', 'class': 'btn btn_mini btn_secondaire', text: 'Supprimer', onclick: function () { supprimerFichier(f); } }));
			}
			lignes.appendChild(el('tr', f.supprime ? { 'class': 'supprime' } : null, [
				el('td', { text: f.nom }), el('td', { 'class': 'num', text: taille(f.taille) }), actions
			]));
		});
		var bloc = el('div', { 'class': 'exportcomplet-fichiers' }, [
			el('h2', { text: (x.termine ? 'Fichiers prêts (' : 'Fichiers déjà prêts (') + x.fichiers.length + ', ' + taille(total) + ' sur le serveur)' })
		]);
		if (x.fichiers.length) {
			bloc.appendChild(el('p', { 'class': 'explication', text: 'Chaque fichier peut être téléchargé dès qu’il apparaît ici, même pendant l’export. Une fois un fichier téléchargé et vérifié, « Supprimer » libère de la place sur le serveur. Si le téléchargement d’un gros fichier coupe, utilisez « Créer un lien direct ».' }));
			bloc.appendChild(el('table', { 'class': 'spip' }, [
				el('thead', null, [el('tr', null, [el('th', { text: 'Fichier' }), el('th', { text: 'Taille' }), el('th', { text: '' })])]),
				lignes
			]));
		} else {
			bloc.appendChild(el('p', { text: 'Aucun fichier terminé pour l’instant.' }));
		}
		racine.appendChild(bloc);

		if (x.gros && x.gros.length) {
			var lg = el('tbody');
			x.gros.forEach(function (g) {
				lg.appendChild(el('tr', null, [
					el('td', { text: g.rel }), el('td', { 'class': 'num', text: taille(g.taille) }),
					el('td', null, [el('a', { href: g.url, 'class': 'btn btn_mini', text: 'Télécharger' })])
				]));
			});
			racine.appendChild(el('div', { 'class': 'exportcomplet-fichiers' }, [
				el('h2', { text: 'Fichiers trop gros pour une archive ZIP (' + x.gros.length + ')' }),
				el('p', { 'class': 'explication', text: 'Le format ZIP ne peut pas contenir un fichier de plus de 4 Go. Ces fichiers sont donc proposés tels quels, directement depuis leur emplacement sur le serveur (ils ne sont pas copiés et ne peuvent pas être supprimés d’ici). Après restauration, replacez chacun au chemin indiqué.' }),
				el('table', { 'class': 'spip' }, [
					el('thead', null, [el('tr', null, [el('th', { text: 'Chemin dans le site' }), el('th', { text: 'Taille' }), el('th', { text: '' })])]),
					lg
				])
			]));
		}

		if (x.journal && x.journal.length) {
			var pre = el('pre', { text: x.journal.slice().reverse().join('\n') });
			racine.appendChild(el('details', { 'class': 'exportcomplet-journal' }, [el('summary', { text: 'Journal' }), pre]));
		}
	}

	function afficher(d, message) {
		dernier = d;
		if (d.export) { afficherSuivi(d, message); } else { afficherFormulaire(d); }
	}

	/* ---------- Boucle de travail ---------- */

	function garderEcranAllume(oui) {
		try {
			if (oui && navigator.wakeLock && !verrouEcran) {
				navigator.wakeLock.request('screen').then(function (v) { verrouEcran = v; }).catch(function () {});
			} else if (!oui && verrouEcran) {
				verrouEcran.release();
				verrouEcran = null;
			}
		} catch (e) { /* facultatif */ }
	}

	function demarrer() {
		if (enMarche) { return; }
		enMarche = true;
		erreursSuivies = 0;
		garderEcranAllume(true);
		if (dernier && dernier.export) { afficherSuivi(dernier); }
		boucle();
	}

	function arreter() {
		enMarche = false;
		garderEcranAllume(false);
		if (dernier && dernier.export) { afficherSuivi(dernier); }
	}

	function boucle() {
		if (!enMarche) { return; }
		appeler(urls.etape).then(function (j) {
			if (j.occupe) {
				// une étape tourne encore côté serveur
				setTimeout(boucle, 2000);
				return;
			}
			erreursSuivies = 0;
			if (!j.export) {
				enMarche = false;
				afficher(j);
				return;
			}
			if (j.export.termine || j.export.erreur) {
				enMarche = false;
				garderEcranAllume(false);
			}
			afficher(j);
			if (enMarche) { setTimeout(boucle, 300); }
		}).catch(function (e) {
			erreursSuivies++;
			var attente = Math.min(30, 3 * erreursSuivies);
			var msg = 'Le serveur n’a pas répondu correctement (' + e.message + '). Nouvel essai dans ' + attente + ' s (' + erreursSuivies + '/' + MAX_ERREURS + ')…';
			if (e.html && /minipres|Acc[eè]s interdit|hash/i.test(e.html) && e.status !== 500) {
				msg = 'Votre session a peut-être expiré. Rechargez la page (touche F5), puis cliquez sur « Reprendre ».';
				erreursSuivies = MAX_ERREURS;
			}
			if (erreursSuivies >= MAX_ERREURS) {
				enMarche = false;
				garderEcranAllume(false);
				if (dernier && dernier.export) { afficherSuivi(dernier, msg); } else { alert(msg); }
				return;
			}
			if (dernier && dernier.export) { afficherSuivi(dernier, msg); }
			setTimeout(boucle, attente * 1000);
		});
	}

	function supprimerFichier(f) {
		if (!confirm('Supprimer « ' + f.nom + ' » du serveur ?\nFaites-le seulement si vous l’avez déjà téléchargé.')) { return; }
		appeler(f.url_supprimer).then(function (j) { if (!enMarche) { afficher(j); } else { dernier = j; } }).catch(function (e) { alert(e.message); });
	}

	function lienDirect(f) {
		if (!confirm('Créer un lien direct pour « ' + f.nom + ' » ?\n\nLe fichier sera servi directement par le serveur web, sans passer par SPIP : le téléchargement ne sera plus coupé et pourra être repris. L’adresse est impossible à deviner, mais toute personne qui la connaît pourrait télécharger ce fichier. Supprimez-le du serveur dès qu’il est récupéré.')) { return; }
		appeler(f.url_direct).then(function (j) { if (!enMarche) { afficher(j); } else { dernier = j; } }).catch(function (e) { alert(e.message); });
	}

	function supprimerTout() {
		var x = dernier && dernier.export;
		var q = x && x.termine
			? 'Supprimer définitivement l’export du serveur ?\nVérifiez d’abord que vous avez bien téléchargé tous les fichiers.'
			: 'L’export n’est pas terminé. Le supprimer et tout recommencer ?';
		if (!confirm(q)) { return; }
		appeler(urls.supprimer_tout).then(function (j) { afficher(j); }).catch(function (e) { alert(e.message); });
	}

	window.addEventListener('beforeunload', function (ev) {
		if (enMarche) {
			ev.preventDefault();
			ev.returnValue = '';
		}
	});
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'visible' && enMarche) { garderEcranAllume(true); }
	});

	appeler(urls.etat).then(function (j) { afficher(j); }).catch(function (e) {
		racine.innerHTML = '';
		racine.appendChild(el('p', { 'class': 'exportcomplet-erreur', text: 'Impossible de lire l’état de l’export : ' + e.message }));
	});
})();
