<?php
// Import en lot de cartes depuis un tableur .xlsx et des photos (ZIP ou fichiers).
// Le navigateur lit le tableur et les archives (assets/import.js), puis envoie une carte par requête
// avec ses photos : chaque envoi reste petit et court, quelles que soient les limites de l'hébergement.
require_once __DIR__ . '/../includes/admin.php';
require_once __DIR__ . '/../includes/cartes.php';

function repondre_json(array $donnees, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

function lignes_postees(string $champ): array
{
    try {
        $v = json_decode((string) ($_POST[$champ] ?? ''), true, 8, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        repondre_json(['erreur' => 'Données illisibles.'], 400);
    }
    return is_array($v) ? $v : [];
}

/** Identifiant de la carte déjà enregistrée sous cette référence, ou null. */
function carte_existante(array $data): ?int
{
    if ($data['reference'] === null || $data['plateforme'] === null) {
        return null;
    }
    $st = db()->prepare('SELECT id FROM cartes WHERE plateforme = ? AND reference = ?');
    $st->execute([$data['plateforme'], $data['reference']]);
    $id = $st->fetchColumn();
    return $id === false ? null : (int) $id;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $action = $_POST['action'] ?? '';

    // Aperçu : interprète toutes les lignes sans rien enregistrer.
    if ($action === 'verifier') {
        $resultats = [];
        $vues = [];
        foreach (lignes_postees('lignes') as $brut) {
            ['data' => $data, 'erreurs' => $erreurs, 'avertissements' => $avertissements] = interpreter_ligne_import((array) $brut);
            $statut = $erreurs ? 'erreur' : 'nouvelle';
            $existante = null;
            if ($data['reference'] !== null && $data['plateforme'] !== null) {
                $cle = $data['plateforme'] . '|' . $data['reference'];
                if (isset($vues[$cle])) {
                    $erreurs[] = 'Référence déjà présente plus haut dans le tableur (ligne ' . $vues[$cle] . ').';
                    $statut = 'erreur';
                } else {
                    $vues[$cle] = (int) ($brut['ligne'] ?? 0);
                }
                if ($statut === 'nouvelle' && ($existante = carte_existante($data)) !== null) {
                    $statut = 'existe';
                }
            } elseif (!$erreurs) {
                $avertissements[] = 'Sans référence : un nouvel import créerait un doublon.';
            }
            $resultats[] = [
                'statut' => $statut,
                'id' => $existante,
                'erreurs' => $erreurs,
                'avertissements' => $avertissements,
                'sens' => $data['sens'],
                'plateforme' => $data['plateforme'] !== null ? libelle_plateforme($data['plateforme']) : null,
                'reference' => $data['reference'],
                'pays' => $data['pays_code'] !== '' ? nom_pays($data['pays_code']) : null,
                // Champs normalisés pour le calcul des distances manquantes (admin/distance.php).
                'pays_code' => $data['pays_code'],
                'subdivision' => $data['subdivision'],
                'ville' => $data['ville'],
                'distance_km' => $data['distance_km'],
                'date_envoi' => $data['date_envoi'],
                'date_reception' => $data['date_reception'],
            ];
        }
        repondre_json(['lignes' => $resultats]);
    }

    // Import d'une carte et de ses photos, tout ou rien.
    if ($action === 'importer') {
        ['data' => $data, 'erreurs' => $erreurs] = interpreter_ligne_import(lignes_postees('ligne'));
        if ($erreurs) {
            repondre_json(['statut' => 'erreur', 'erreurs' => $erreurs]);
        }
        if (($existante = carte_existante($data)) !== null) {
            repondre_json(['statut' => 'existe', 'id' => $existante]);
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $cols = array_keys($data);
            $pdo->prepare('INSERT INTO cartes (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($data));
            $id = (int) $pdo->lastInsertId();
            $erreursPhotos = enregistrer_photos('carte', $id, fichiers_envoyes('photos'), !empty($_POST['photos_publiques']));
            $photos = photos_de('carte', $id, false);
            if ($erreursPhotos) {
                $pdo->rollBack();
                foreach ($photos as $p) {
                    supprimer_fichiers_photo($p['fichier']);
                }
                repondre_json(['statut' => 'erreur', 'erreurs' => $erreursPhotos]);
            }
            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($photos ?? [] as $p) {
                supprimer_fichiers_photo($p['fichier']);
            }
            // Course avec un autre import de la même référence : la contrainte d'unicité tranche.
            if ($e->getCode() === '23000' && ($existante = carte_existante($data)) !== null) {
                repondre_json(['statut' => 'existe', 'id' => $existante]);
            }
            throw $e;
        }
        repondre_json(['statut' => 'importee', 'id' => $id, 'photos' => count($photos)]);
    }

    repondre_json(['erreur' => 'Action inconnue.'], 400);
}

entete_admin('import', 'Import en lot');
?>
<h1>Import en lot</h1>
<p class="aide">Le tableur et les archives sont lus par le navigateur ; les cartes sont ensuite envoyées une à une avec leurs photos.
    Les cartes dont la référence existe déjà sont ignorées : un import interrompu peut être relancé sans créer de doublon.</p>

<form class="formulaire import-lot" id="import-lot" data-csrf="<?= h(csrf_token()) ?>">
    <div class="grille-form">
        <label class="large">Tableur des cartes (.xlsx)
            <input type="file" id="import-tableur" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
            <small>Première feuille, une carte par ligne, en-têtes en ligne 1 : Sens, Plateforme, Référence, Lien, Pays d'origine,
                Code pays, Subdivision, Ville, Correspondant, Date d'envoi, Date de réception, Distance (km), Titre / sujet,
                Description, Mots clés, Notes, Publique. Seuls Sens, Plateforme et un pays (ou une référence qui l'indique) sont indispensables.</small>
        </label>
        <label class="large">Photos (archives .zip ou images, plusieurs possibles)
            <input type="file" id="import-photos" accept=".zip,application/zip,image/jpeg,image/png,image/webp" multiple>
            <small>Chaque image est rattachée à la carte dont elle porte la référence : <code>FR-1234567.jpg</code>,
                <code>DE-47-FR_01.jpg</code>, <code>DE-47-FR_02.jpg</code>… Le suffixe <code>_01</code>, <code>_02</code> fixe l'ordre.</small>
        </label>
        <label class="large"><input type="checkbox" id="import-photos-publiques" checked> Photos importées publiques</label>
        <label class="large"><input type="checkbox" id="import-distances" checked> Calculer les distances manquantes
            <small>Pour les cartes avec une ville et sans distance : à vol d’oiseau depuis la localité de
                <a href="parametres.php#adresse">Mon adresse</a>, comme le bouton « Calculer » d’une fiche.
                Seuls le pays, la ville et la subdivision sont transmis à <a href="https://open-meteo.com/en/docs/geocoding-api">Open-Meteo</a> / <a href="https://www.geonames.org/">GeoNames</a>.</small>
        </label>
    </div>
    <div class="actions">
        <button type="submit" class="bouton"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Analyser</button>
    </div>
</form>

<section id="import-apercu" hidden>
    <h2>Aperçu</h2>
    <p id="import-resume" role="status"></p>
    <ul id="import-remarques" class="import-remarques"></ul>
    <label id="import-domicile" hidden>Ma localité pour les distances <select></select></label>
    <div class="actions">
        <button type="button" class="bouton" id="import-lancer"><i class="fa-solid fa-file-import" aria-hidden="true"></i> Importer</button>
        <button type="button" class="bouton secondaire" id="import-arreter" hidden><i class="fa-solid fa-stop" aria-hidden="true"></i> Arrêter</button>
        <progress id="import-progression" max="1" value="0" hidden></progress>
    </div>
    <div class="table-defilante">
        <table class="table-cartes table-import">
            <thead><tr><th>Ligne</th><th>Sens</th><th>Plateforme</th><th>Référence</th><th>Pays</th><th>Envoi</th><th>Réception</th><th>Distance</th><th>Photos</th><th>État</th></tr></thead>
            <tbody id="import-lignes"></tbody>
        </table>
    </div>
</section>

<script src="<?= h(url_asset('assets/import.js', '../')) ?>"></script>
<?php
pied_admin();
