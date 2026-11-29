<?php
// Géocodage privé demandé explicitement depuis le formulaire d’une carte.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../includes/adresse.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');

function reponse_distance(array $donnees, int $statut = 200): never
{
    http_response_code($statut);
    echo json_encode($donnees, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    reponse_distance(['erreur' => 'Utilise le formulaire de la carte.'], 405);
}
if (!est_admin()) {
    reponse_distance(['erreur' => 'Reconnecte-toi à l’administration pour calculer la distance.'], 403);
}
csrf_verifier();
$_SESSION['pc_last'] = time();
session_write_close();

function lieux_geocodes(string $terme, string $pays, string $langue = 'fr'): array
{
    $url = 'https://geocoding-api.open-meteo.com/v1/search?' . http_build_query([
        'name' => $terme, 'countryCode' => $pays, 'count' => 12, 'language' => $langue,
    ]);
    $requete = curl_init($url);
    curl_setopt_array($requete, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_FAILONERROR => true,
    ]);
    $contenu = curl_exec($requete);
    if (!is_string($contenu)) {
        throw new RuntimeException('Géocodage indisponible.');
    }
    $resultats = json_decode($contenu, true, 512, JSON_THROW_ON_ERROR);
    $lieux = [];
    foreach ($resultats['results'] ?? [] as $lieu) {
        if (($lieu['country_code'] ?? '') !== $pays || !isset($lieu['name'], $lieu['latitude'], $lieu['longitude'])) {
            continue;
        }
        $parties = array_unique(array_filter([$lieu['name'], $lieu['admin2'] ?? '', $lieu['admin1'] ?? '']));
        $lieux[] = [
            'id' => $lieu['id'] ?? null,
            'population' => (int) ($lieu['population'] ?? 0),
            'nom' => $lieu['name'],
            'libelle' => implode(' · ', $parties),
            'latitude' => (float) $lieu['latitude'],
            'longitude' => (float) $lieu['longitude'],
        ];
    }
    return $lieux;
}

function lieux_exacts(array $lieux, string $ville): array
{
    $comparateur = new Collator('fr');
    $comparateur->setStrength(Collator::PRIMARY);
    return array_values(array_filter($lieux, fn($lieu) => $comparateur->compare($lieu['nom'], $ville) === 0
        || (isset($lieu['autre_nom']) && $comparateur->compare($lieu['autre_nom'], $ville) === 0)));
}

function lieux_prioritaires(array $lieux, string $ville): array
{
    $lieux = lieux_exacts($lieux, $ville) ?: $lieux;
    // Le plus peuplé d'abord : c'est le plus souvent la bonne localité parmi des homonymes.
    usort($lieux, fn($a, $b) => $b['population'] <=> $a['population']);
    return array_map(fn($lieu) => array_diff_key($lieu, ['id' => true, 'population' => true, 'autre_nom' => true]), $lieux);
}

/**
 * Les noms renvoyés sont localisés : en français, « Guangzhou » ne désigne qu'un village, la ville s'appelant « Canton ».
 * Les correspondances exactes en anglais sont donc ajoutées à la recherche en français.
 */
function lieux_correspondant(string $recherche, string $ville, string $pays): array
{
    $lieux = lieux_geocodes($recherche, $pays);
    foreach (lieux_exacts(lieux_geocodes($recherche, $pays, 'en'), $ville) as $lieu) {
        $k = $lieu['id'] === null ? false : array_search($lieu['id'], array_column($lieux, 'id'), true);
        if ($k === false) {
            $lieux[] = $lieu;
        } else {
            $lieux[$k]['autre_nom'] = $lieu['nom']; // libellé français conservé (« Canton »)
        }
    }
    return $lieux;
}

$pays = is_string($_POST['pays'] ?? null) ? strtoupper($_POST['pays']) : '';
$ville = is_string($_POST['ville'] ?? null) ? trim($_POST['ville']) : '';
if (!pays_valide($pays) || $ville === '' || mb_strlen($ville) > 120) {
    reponse_distance(['erreur' => 'Indique le pays et la ville de ton correspondant.'], 422);
}
$adresse = adresse_personnelle();
$paysMaison = $adresse['pays'];
$villeMaison = $adresse['ville'] ?? '';
$postalMaison = $adresse['code_postal'] ?? '';
if ($villeMaison === '' && $postalMaison === '') {
    reponse_distance(['erreur' => 'Renseigne ta ville ou ton code postal dans Paramètres → Mon adresse.'], 422);
}
if (!function_exists('curl_init')) {
    reponse_distance(['erreur' => 'Le calcul de distance est indisponible sur ce serveur.'], 503);
}

try {
    $domicile = $postalMaison !== '' ? lieux_geocodes($postalMaison, $paysMaison) : [];
    if (!$domicile && $villeMaison !== '') {
        $domicile = lieux_geocodes($villeMaison, $paysMaison);
    }
    $subdivision = $_POST['subdivision'] ?? null;
    $recherche = in_array($pays, PAYS_USA_CANADA, true) && is_string($subdivision) && subdivision_valide($subdivision, $pays)
        ? $ville . ', ' . substr($subdivision, 3)
        : $ville;
    $correspondant = lieux_correspondant($recherche, $ville, $pays);
    if (!$domicile || !$correspondant) {
        $erreur = !$domicile
            ? 'Ton adresse n’a pas pu être localisée. Vérifie la ville et le code postal dans les paramètres.'
            : 'La ville du correspondant est introuvable. Vérifie le pays, la ville et la subdivision.';
        reponse_distance(['erreur' => $erreur], 422);
    }
    reponse_distance([
        'domicile' => lieux_prioritaires($domicile, $villeMaison),
        'correspondant' => lieux_prioritaires($correspondant, $ville),
    ]);
} catch (RuntimeException | JsonException $e) {
    reponse_distance(['erreur' => 'Le service de géocodage est indisponible. Tu peux saisir la distance manuellement.'], 502);
}
