// Import en lot (admin/import.php) : lecture locale du tableur .xlsx et des archives ZIP de photos,
// aperçu validé par le serveur, puis envoi d'une carte par requête avec ses photos.
(function () {
  'use strict';
  const formulaire = document.getElementById('import-lot');
  const champTableur = document.getElementById('import-tableur');
  const champPhotos = document.getElementById('import-photos');
  const champPubliques = document.getElementById('import-photos-publiques');
  const apercu = document.getElementById('import-apercu');
  const resume = document.getElementById('import-resume');
  const remarques = document.getElementById('import-remarques');
  const corps = document.getElementById('import-lignes');
  const lancer = document.getElementById('import-lancer');
  const arreter = document.getElementById('import-arreter');
  const progression = document.getElementById('import-progression');
  const champDistances = document.getElementById('import-distances');
  const choixDomicile = document.getElementById('import-domicile');
  const selectDomicile = choixDomicile.querySelector('select');
  const csrf = formulaire.dataset.csrf;

  // ---------- ZIP (le .xlsx en est un aussi) ----------

  async function lireZip(fichier) {
    const longueurFin = Math.min(fichier.size, 22 + 65535);
    const fin = new DataView(await fichier.slice(fichier.size - longueurFin).arrayBuffer());
    let eocd = -1;
    for (let i = longueurFin - 22; i >= 0; i--) {
      if (fin.getUint32(i, true) === 0x06054b50) { eocd = i; break; }
    }
    if (eocd < 0) throw new Error(fichier.name + ' : archive ZIP illisible.');
    const nombre = fin.getUint16(eocd + 10, true);
    const tailleRepertoire = fin.getUint32(eocd + 12, true);
    const debutRepertoire = fin.getUint32(eocd + 16, true);
    if (nombre === 0xffff || debutRepertoire === 0xffffffff) {
      throw new Error(fichier.name + ' : archive ZIP64 non prise en charge, la découper en plusieurs archives.');
    }
    const rep = new DataView(await fichier.slice(debutRepertoire, debutRepertoire + tailleRepertoire).arrayBuffer());
    const utf8 = new TextDecoder();
    const entrees = [];
    let p = 0;
    for (let n = 0; n < nombre; n++) {
      if (rep.getUint32(p, true) !== 0x02014b50) throw new Error(fichier.name + ' : répertoire ZIP corrompu.');
      const longueurNom = rep.getUint16(p + 28, true);
      entrees.push({
        nom: utf8.decode(new Uint8Array(rep.buffer, p + 46, longueurNom)),
        chiffree: (rep.getUint16(p + 8, true) & 1) === 1,
        methode: rep.getUint16(p + 10, true),
        tailleCompressee: rep.getUint32(p + 20, true),
        position: rep.getUint32(p + 42, true),
      });
      p += 46 + longueurNom + rep.getUint16(p + 30, true) + rep.getUint16(p + 32, true);
    }
    return entrees.map(e => ({ nom: e.nom, lire: () => extraire(fichier, e) }));
  }

  async function extraire(fichier, e) {
    if (e.chiffree) throw new Error(e.nom + ' : fichier chiffré.');
    const local = new DataView(await fichier.slice(e.position, e.position + 30).arrayBuffer());
    if (local.getUint32(0, true) !== 0x04034b50) throw new Error(e.nom + ' : entrée ZIP corrompue.');
    const debut = e.position + 30 + local.getUint16(26, true) + local.getUint16(28, true);
    const brut = fichier.slice(debut, debut + e.tailleCompressee);
    if (e.methode === 0) return brut;
    if (e.methode === 8) return new Response(brut.stream().pipeThrough(new DecompressionStream('deflate-raw'))).blob();
    throw new Error(e.nom + ' : compression ' + e.methode + ' non prise en charge.');
  }

  // ---------- Tableur .xlsx ----------

  const ENTETES = {
    sens: 'sens',
    plateforme: 'plateforme', platform: 'plateforme',
    reference: 'reference', ref: 'reference',
    lien: 'lien', url: 'lien', link: 'lien',
    pays: 'pays', paysdorigine: 'pays', paysdedestination: 'pays', paysdorigineoudestination: 'pays', country: 'pays',
    codepays: 'code_pays', code: 'code_pays', countrycode: 'code_pays',
    subdivision: 'subdivision', etat: 'subdivision', province: 'subdivision', etatprovince: 'subdivision', departement: 'subdivision', state: 'subdivision',
    ville: 'ville', city: 'ville',
    correspondant: 'correspondant',
    datedenvoi: 'date_envoi', dateenvoi: 'date_envoi', envoi: 'date_envoi', sent: 'date_envoi',
    datedereception: 'date_reception', datereception: 'date_reception', reception: 'date_reception', received: 'date_reception',
    distancekm: 'distance_km', distance: 'distance_km',
    titresujet: 'titre', titre: 'titre', sujet: 'titre', title: 'titre',
    description: 'description',
    motscles: 'mots_cles', motcles: 'mots_cles', tags: 'mots_cles',
    notes: 'notes', note: 'notes',
    publique: 'publique', public: 'publique',
  };

  const cle = texte => texte.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '');
  const parXml = texte => new DOMParser().parseFromString(texte, 'application/xml');
  const elements = (noeud, nom) => Array.from(noeud.getElementsByTagNameNS('*', nom));

  // Texte d'un élément de chaîne, sans les annotations phonétiques (rPh).
  function texteChaine(noeud) {
    return elements(noeud, 't').filter(t => t.parentNode.localName !== 'rPh').map(t => t.textContent).join('');
  }

  function colonne(reference) {
    let n = 0;
    for (const lettre of reference.replace(/[0-9]+$/, '')) n = n * 26 + lettre.charCodeAt(0) - 64;
    return n - 1;
  }

  async function lireTableur(fichier) {
    const contenu = new Map((await lireZip(fichier)).map(e => [e.nom.replace(/^\/+/, ''), e]));
    const lireTexte = async chemin => {
      const e = contenu.get(chemin);
      return e ? (await e.lire()).text() : null;
    };
    const classeur = await lireTexte('xl/workbook.xml');
    if (!classeur) throw new Error(fichier.name + ' : ce n’est pas un classeur .xlsx.');
    const docClasseur = parXml(classeur);
    const date1904 = elements(docClasseur, 'workbookPr').some(n => ['1', 'true'].includes(n.getAttribute('date1904')));
    const premiere = elements(docClasseur, 'sheet')[0];
    if (!premiere) throw new Error(fichier.name + ' : aucune feuille.');
    const idRel = premiere.getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
    const liens = parXml(await lireTexte('xl/_rels/workbook.xml.rels') || '<r/>');
    const cible = (elements(liens, 'Relationship').find(r => r.getAttribute('Id') === idRel) || { getAttribute: () => 'worksheets/sheet1.xml' }).getAttribute('Target');
    const cheminFeuille = cible.startsWith('/') ? cible.slice(1) : 'xl/' + cible;
    const chaines = elements(parXml(await lireTexte('xl/sharedStrings.xml') || '<sst/>'), 'si').map(texteChaine);
    const feuille = await lireTexte(cheminFeuille);
    if (!feuille) throw new Error(fichier.name + ' : feuille introuvable.');

    const lignes = [];
    for (const ligne of elements(parXml(feuille), 'row')) {
      const valeurs = [];
      for (const cellule of elements(ligne, 'c')) {
        const type = cellule.getAttribute('t');
        const v = elements(cellule, 'v')[0];
        let valeur = '';
        if (type === 's') valeur = chaines[Number(v && v.textContent)] ?? '';
        else if (type === 'inlineStr') valeur = elements(cellule, 'is').map(texteChaine).join('');
        else if (v) valeur = v.textContent;
        valeurs[colonne(cellule.getAttribute('r'))] = valeur.trim();
      }
      lignes.push({ numero: Number(ligne.getAttribute('r')) || lignes.length + 1, valeurs });
    }
    return { lignes, date1904 };
  }

  // Numéro de série Excel, JJ/MM/AAAA ou AAAA-MM-JJ → AAAA-MM-JJ (le serveur valide).
  function dateIso(valeur, date1904) {
    if (/^\d+(\.\d+)?$/.test(valeur)) {
      const origine = date1904 ? Date.UTC(1904, 0, 1) : Date.UTC(1899, 11, 30);
      return new Date(origine + Math.floor(Number(valeur)) * 86400000).toISOString().slice(0, 10);
    }
    const fr = valeur.match(/^(\d{1,2})[/.](\d{1,2})[/.](\d{4})$/);
    if (fr) return fr[3] + '-' + fr[2].padStart(2, '0') + '-' + fr[1].padStart(2, '0');
    const iso = valeur.match(/^(\d{4}-\d{2}-\d{2})([ T].*)?$/);
    return iso ? iso[1] : valeur;
  }

  function cartesDuTableur({ lignes, date1904 }) {
    const entete = lignes.find(l => l.valeurs.some(v => v));
    if (!entete) throw new Error('Le tableur est vide.');
    const champs = entete.valeurs.map(v => ENTETES[cle(v || '')] || null);
    const ignorees = entete.valeurs.filter((v, i) => v && !champs[i]);
    for (const requis of ['sens', 'plateforme']) {
      if (!champs.includes(requis)) throw new Error('Colonne « ' + requis + ' » absente de la première ligne du tableur.');
    }
    const cartes = [];
    for (const ligne of lignes.slice(lignes.indexOf(entete) + 1)) {
      if (!ligne.valeurs.some(v => v)) continue;
      const carte = { ligne: ligne.numero };
      champs.forEach((champ, i) => {
        if (!champ || carte[champ]) return;
        let v = ligne.valeurs[i] || '';
        if (v && champ.startsWith('date_')) v = dateIso(v, date1904);
        carte[champ] = v;
      });
      cartes.push(carte);
    }
    return { cartes, ignorees };
  }

  // ---------- Photos ----------

  const IMAGE = /\.(jpe?g|png|webp)$/i;
  const TYPES = { jpg: 'image/jpeg', jpeg: 'image/jpeg', png: 'image/png', webp: 'image/webp' };
  const cleReference = texte => texte.toUpperCase().trim().replace(/[\s_-]+/g, '-');

  // « Dossier/DE-47-FR_02.jpg » → { reference: 'DE-47-FR', ordre: 2 }
  function analyserNomPhoto(chemin) {
    const nom = chemin.split('/').pop().replace(IMAGE, '');
    const m = nom.match(/^(.*?)(?:[_ ]\(?(\d{1,3})\)?)?$/);
    return { reference: cleReference(m[1]), ordre: m[2] ? Number(m[2]) : 0, nom: chemin.split('/').pop() };
  }

  async function lirePhotos(fichiers) {
    const photos = [];
    for (const fichier of fichiers) {
      if (/\.zip$/i.test(fichier.name)) {
        for (const e of await lireZip(fichier)) {
          const base = e.nom.split('/').pop();
          if (!IMAGE.test(base) || base.startsWith('._') || e.nom.startsWith('__MACOSX/')) continue;
          photos.push({ ...analyserNomPhoto(e.nom), source: fichier.name, lire: e.lire });
        }
      } else if (IMAGE.test(fichier.name)) {
        photos.push({ ...analyserNomPhoto(fichier.name), source: fichier.name, lire: async () => fichier });
      }
    }
    const index = new Map();
    for (const photo of photos) {
      if (!index.has(photo.reference)) index.set(photo.reference, []);
      index.get(photo.reference).push(photo);
    }
    for (const liste of index.values()) liste.sort((a, b) => a.ordre - b.ordre || a.nom.localeCompare(b.nom));
    return index;
  }

  // ---------- Échanges avec le serveur ----------

  async function envoyer(donnees) {
    donnees.append('csrf', csrf);
    const reponse = await fetch(location.pathname, { method: 'POST', body: donnees, credentials: 'same-origin' });
    const type = reponse.headers.get('Content-Type') || '';
    if (!type.includes('application/json')) {
      if (reponse.redirected || /login\.php/.test(reponse.url)) throw new Error('Session expirée : se reconnecter puis relancer l’import.');
      throw new Error('Réponse inattendue du serveur (' + reponse.status + ') : ' + (await reponse.text()).slice(0, 200));
    }
    const json = await reponse.json();
    if (!reponse.ok) throw new Error(json.erreur || 'Erreur ' + reponse.status);
    return json;
  }

  // ---------- Distances manquantes (même service que le bouton « Calculer » d'une fiche) ----------

  // Homonymes plus éloignés que ce seuil : le choix revient à l'utilisateur.
  const ECART_HOMONYMES_KM = 25;

  function kmEntre(a, b) {
    const radians = degres => degres * Math.PI / 180;
    const lat1 = radians(a.latitude);
    const lat2 = radians(b.latitude);
    const demiEcartLon = radians(b.longitude - a.longitude) / 2;
    const h = Math.sin((lat2 - lat1) / 2) ** 2 + Math.cos(lat1) * Math.cos(lat2) * Math.sin(demiEcartLon) ** 2;
    return Math.round(2 * 6371 * Math.asin(Math.min(1, Math.sqrt(h))));
  }

  async function geocoder(r) {
    const reponse = await fetch('distance.php', {
      method: 'POST',
      credentials: 'same-origin',
      body: new URLSearchParams({ csrf, pays: r.pays_code, ville: r.ville, subdivision: r.subdivision || '' }),
    });
    const json = await reponse.json().catch(() => ({ erreur: 'Réponse inattendue du serveur (' + reponse.status + ').' }));
    if (reponse.ok) return json;
    // Ville introuvable : propre à la carte. Adresse non configurée, service ou session indisponible : on arrête.
    if (reponse.status === 422 && !/adresse|Paramètres/i.test(json.erreur || '')) return { erreur: json.erreur };
    throw new Error(json.erreur || 'Calcul des distances indisponible.');
  }

  function distanceCalculee(i) {
    const d = etat.distances[i];
    const maison = etat.domicile && etat.domicile[selectDomicile.value];
    const lieu = d && d.choix !== null ? d.candidats[d.choix] : null;
    return maison && lieu ? kmEntre(maison, lieu) : null;
  }

  function majTexteDistance(i) {
    const d = etat.distances[i];
    const km = distanceCalculee(i);
    d.valeur.textContent = km !== null ? km + ' km' : '';
    d.detail.textContent = d.erreur || (km !== null ? d.candidats[d.choix].libelle
      : 'Plusieurs localités « ' + etat.resultats[i].ville + ' » : choisir.');
  }

  function afficherDistance(i) {
    const td = corps.rows[i].cells[7];
    const d = etat.distances[i];
    td.textContent = '';
    d.valeur = document.createElement('span');
    d.detail = document.createElement('small');
    td.append(d.valeur, d.detail);
    if (d.ambigu) {
      const liste = document.createElement('select');
      liste.setAttribute('aria-label', 'Localité de ' + etat.resultats[i].ville);
      liste.add(new Option('— Sans distance —', ''));
      d.candidats.forEach((lieu, n) => liste.add(new Option(lieu.libelle, n)));
      liste.addEventListener('change', () => {
        d.choix = liste.value === '' ? null : Number(liste.value);
        majTexteDistance(i);
      });
      td.append(liste);
    }
    majTexteDistance(i);
  }

  function definirDomicile(candidats) {
    etat.domicile = candidats;
    selectDomicile.replaceChildren(...candidats.map((lieu, n) => new Option(lieu.libelle, n)));
    choixDomicile.hidden = candidats.length < 2;
  }

  selectDomicile.addEventListener('change', () => {
    etat.distances.forEach((d, i) => { if (d) majTexteDistance(i); });
  });

  async function calculerDistances() {
    const cibles = etat.resultats.map((r, i) => i).filter(i => {
      const r = etat.resultats[i];
      return r.statut === 'nouvelle' && r.ville && r.pays_code && r.distance_km === null;
    });
    if (!cibles.length) return;
    etat.enCours = true;
    lancer.disabled = true;
    progression.max = cibles.length;
    progression.value = 0;
    progression.hidden = false;
    const remarque = document.createElement('li');
    remarques.append(remarque);
    remarque.textContent = 'Calcul des distances…';
    const cache = new Map();
    let interruption = null;
    for (const i of cibles) {
      const r = etat.resultats[i];
      const cle = [r.pays_code, r.subdivision || '', r.ville.toLocaleLowerCase('fr')].join('|');
      try {
        if (!cache.has(cle)) cache.set(cle, await geocoder(r));
      } catch (erreur) {
        interruption = erreur.message;
        break;
      }
      const reponse = cache.get(cle);
      if (reponse.erreur) {
        etat.distances[i] = { candidats: [], choix: null, erreur: reponse.erreur };
      } else {
        if (!etat.domicile) definirDomicile(reponse.domicile);
        const c = reponse.correspondant;
        const ambigu = c.some(lieu => kmEntre(lieu, c[0]) > ECART_HOMONYMES_KM);
        etat.distances[i] = { candidats: c, choix: ambigu ? null : 0, ambigu };
      }
      afficherDistance(i);
      progression.value++;
    }
    const traitees = etat.distances.filter(Boolean);
    const compte = filtre => traitees.filter(filtre).length;
    remarque.textContent = 'Distances : ' + compte(d => d.choix !== null) + ' calculée(s), '
      + compte(d => d.ambigu) + ' à choisir parmi des homonymes, ' + compte(d => d.erreur) + ' ville(s) introuvable(s)'
      + (interruption ? '. Calcul interrompu : ' + interruption : '') + '. Les cartes sans distance restent importables.';
    progression.hidden = true;
    lancer.disabled = false;
    etat.enCours = false;
  }

  // ---------- Affichage ----------

  let etat = null; // { cartes, resultats, photos, distances, domicile, enCours, arret }

  const ETATS = {
    nouvelle: ['À importer', ''],
    existe: ['Déjà présente', 'disponible'],
    erreur: ['Erreur', 'erreur'],
    importee: ['Importée', 'disponible'],
    encours: ['Envoi…', ''],
  };

  function cellule(ligne, contenu) {
    const td = ligne.insertCell();
    if (contenu instanceof Node) td.append(contenu); else td.textContent = contenu ?? '';
    return td;
  }

  function majEtat(i, statut, messages = [], id = null) {
    const td = corps.rows[i].cells[9];
    td.textContent = '';
    const pastille = document.createElement('span');
    pastille.className = 'pastille ' + ETATS[statut][1];
    pastille.textContent = ETATS[statut][0];
    if (id) {
      const lien = document.createElement('a');
      lien.href = 'carte.php?id=' + id;
      lien.append(pastille);
      td.append(lien);
    } else {
      td.append(pastille);
    }
    for (const message of messages) {
      const petit = document.createElement('small');
      petit.textContent = message;
      td.append(petit);
    }
    corps.rows[i].dataset.statut = statut;
  }

  function photosDe(resultat) {
    return resultat.reference ? etat.photos.get(cleReference(resultat.reference)) || [] : [];
  }

  function afficherApercu(ignorees) {
    corps.textContent = '';
    const utilisees = new Set();
    etat.resultats.forEach((r, i) => {
      const ligne = corps.insertRow();
      const photos = photosDe(r);
      if (photos.length) utilisees.add(cleReference(r.reference));
      cellule(ligne, etat.cartes[i].ligne);
      cellule(ligne, r.sens === 'envoyee' ? 'Envoyée' : r.sens === 'recue' ? 'Reçue' : etat.cartes[i].sens);
      cellule(ligne, r.plateforme || etat.cartes[i].plateforme);
      cellule(ligne, r.reference);
      cellule(ligne, r.pays);
      cellule(ligne, r.date_envoi);
      cellule(ligne, r.date_reception);
      cellule(ligne, r.distance_km !== null ? r.distance_km + ' km' : '');
      const tdPhotos = cellule(ligne, String(photos.length));
      tdPhotos.title = photos.map(p => p.source + ' : ' + p.nom).join('\n');
      cellule(ligne, '');
      majEtat(i, r.statut, [...r.erreurs, ...r.avertissements], r.id);
    });

    const compte = statut => etat.resultats.filter(r => r.statut === statut).length;
    const aImporter = compte('nouvelle');
    const nbPhotos = etat.resultats.filter(r => r.statut === 'nouvelle').reduce((n, r) => n + photosDe(r).length, 0);
    resume.textContent = etat.resultats.length + ' ligne(s) : ' + aImporter + ' à importer avec ' + nbPhotos + ' photo(s), '
      + compte('existe') + ' déjà présente(s), ' + compte('erreur') + ' en erreur.';

    remarques.textContent = '';
    const remarque = texte => { const li = document.createElement('li'); li.textContent = texte; remarques.append(li); };
    if (ignorees.length) remarque('Colonnes ignorées : ' + ignorees.join(', ') + '.');
    const sansPhoto = etat.resultats.filter(r => r.statut === 'nouvelle' && !photosDe(r).length).map(r => r.reference || '(sans référence)');
    if (sansPhoto.length) remarque(sansPhoto.length + ' carte(s) à importer sans photo : ' + sansPhoto.join(', ') + '.');
    const orphelines = [...etat.photos.entries()].filter(([ref]) => !utilisees.has(ref)).flatMap(([, liste]) => liste);
    if (orphelines.length) remarque(orphelines.length + ' photo(s) sans carte correspondante, non importées : ' + orphelines.map(p => p.nom).join(', ') + '.');

    lancer.hidden = aImporter === 0;
    lancer.disabled = false;
    lancer.lastChild.textContent = ' Importer ' + aImporter + ' carte(s)';
    progression.hidden = true;
    apercu.hidden = false;
    apercu.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  // ---------- Déroulement ----------

  formulaire.addEventListener('submit', async e => {
    e.preventDefault();
    if (etat && etat.enCours) return;
    const bouton = formulaire.querySelector('button[type=submit]');
    bouton.disabled = true;
    apercu.hidden = true;
    try {
      if (typeof DecompressionStream !== 'function') throw new Error('Navigateur trop ancien pour lire les archives : utiliser une version récente de Firefox, Chrome ou Safari.');
      const { cartes, ignorees } = cartesDuTableur(await lireTableur(champTableur.files[0]));
      if (!cartes.length) throw new Error('Aucune carte dans le tableur.');
      const photos = await lirePhotos(Array.from(champPhotos.files));
      const donnees = new FormData();
      donnees.append('action', 'verifier');
      donnees.append('lignes', JSON.stringify(cartes));
      const { lignes } = await envoyer(donnees);
      etat = { cartes, resultats: lignes, photos, distances: [], domicile: null, enCours: false, arret: false };
      choixDomicile.hidden = true;
      afficherApercu(ignorees);
      if (champDistances.checked) await calculerDistances();
    } catch (erreur) {
      alerter(erreur.message);
    } finally {
      bouton.disabled = false;
    }
  });

  function alerter(message) {
    resume.textContent = message;
    remarques.textContent = '';
    corps.textContent = '';
    lancer.hidden = true;
    apercu.hidden = false;
  }

  lancer.addEventListener('click', async () => {
    if (!etat || etat.enCours) return;
    etat.enCours = true;
    etat.arret = false;
    lancer.disabled = true;
    arreter.hidden = false;
    formulaire.querySelector('button[type=submit]').disabled = true;
    const aFaire = etat.resultats.map((r, i) => i).filter(i => etat.resultats[i].statut === 'nouvelle');
    progression.max = aFaire.length;
    progression.value = 0;
    progression.hidden = false;
    const bilan = { importee: 0, existe: 0, erreur: 0, photos: 0 };
    let interruption = null;
    for (const i of aFaire) {
      if (etat.arret) break;
      majEtat(i, 'encours');
      try {
        const donnees = new FormData();
        donnees.append('action', 'importer');
        const km = distanceCalculee(i);
        donnees.append('ligne', JSON.stringify(km !== null ? { ...etat.cartes[i], distance_km: String(km) } : etat.cartes[i]));
        if (champPubliques.checked) donnees.append('photos_publiques', '1');
        for (const photo of photosDe(etat.resultats[i])) {
          const blob = await photo.lire();
          const extension = photo.nom.split('.').pop().toLowerCase();
          donnees.append('photos[]', new File([blob], photo.nom, { type: TYPES[extension] || 'application/octet-stream' }));
        }
        const r = await envoyer(donnees);
        etat.resultats[i].statut = r.statut;
        bilan[r.statut]++;
        if (r.photos) bilan.photos += r.photos;
        majEtat(i, r.statut, r.erreurs || [], r.id);
      } catch (erreur) {
        etat.resultats[i].statut = 'nouvelle';
        majEtat(i, 'erreur', [erreur.message]);
        bilan.erreur++;
        // Une session expirée ou un serveur injoignable arrête tout ; une photo illisible ne bloque que sa carte.
        if (/Session expirée|Failed to fetch|NetworkError|Load failed/.test(erreur.message)) { interruption = erreur.message; break; }
      }
      progression.value++;
    }
    etat.enCours = false;
    arreter.hidden = true;
    formulaire.querySelector('button[type=submit]').disabled = false;
    const restantes = etat.resultats.filter(r => r.statut === 'nouvelle').length;
    resume.textContent = bilan.importee + ' carte(s) importée(s) avec ' + bilan.photos + ' photo(s)'
      + (bilan.existe ? ', ' + bilan.existe + ' déjà présente(s)' : '')
      + (bilan.erreur ? ', ' + bilan.erreur + ' en erreur' : '') + '.'
      + (interruption ? ' Import interrompu : ' + interruption : '')
      + (restantes ? ' ' + restantes + ' carte(s) restent à importer : relancer pour reprendre.' : '');
    lancer.disabled = false;
    lancer.hidden = restantes === 0;
    lancer.lastChild.textContent = ' Importer ' + restantes + ' carte(s)';
  });

  arreter.addEventListener('click', () => {
    if (etat) etat.arret = true;
    arreter.hidden = true;
  });
})();
