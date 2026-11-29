<?php
// Règles de saisie des cartes partagées par le formulaire (admin/carte.php) et l'import en lot (admin/import.php).

const PLATEFORMES_CARTE = ['postcrossing', 'cardzilla', 'swap', 'autre'];
const FORMATS_REFERENCE_CARTE = [
    'postcrossing' => ['exemple' => 'FR-123456789', 'segments' => ['[A-Z]{2}', '[0-9]{1,9}']],
    'cardzilla' => ['exemple' => 'FR-123456-AB', 'segments' => ['[A-Z]{2}', '[0-9]{1,9}', '[A-Z]{2}']],
];

function normaliser_reference_carte(string $plateforme, string $reference): ?string
{
    $segments = FORMATS_REFERENCE_CARTE[$plateforme]['segments'];
    $motif = '(' . implode(')[\s-]*(', $segments) . ')';
    if (!preg_match('/\A' . $motif . '\z/', strtoupper(trim($reference)), $groupes)) {
        return null;
    }
    return implode('-', array_slice($groupes, 1));
}

function pays_reference_carte(string $plateforme, string $sens, ?string $reference): string
{
    if ($reference === null || !isset(FORMATS_REFERENCE_CARTE[$plateforme])
        || ($sens === 'envoyee' && $plateforme !== 'cardzilla')) {
        return '';
    }
    $normalisee = normaliser_reference_carte($plateforme, $reference);
    if ($normalisee === null) {
        return '';
    }
    $parties = explode('-', $normalisee);
    $pays = $sens === 'envoyee' ? $parties[2] : $parties[0];
    return pays_valide($pays) ? $pays : '';
}

/** Mots clés dédoublonnés, séparés par « , », ou null. */
function normaliser_mots_cles(?string $saisie): ?string
{
    $mots = array_filter(array_map('trim', explode(',', $saisie ?? '')), fn($mot) => $mot !== '');
    return $mots ? mb_substr(implode(', ', array_unique($mots)), 0, 1000) : null;
}

/** Minuscules sans accents ni ponctuation, pour comparer des libellés saisis à la main. */
function cle_libelle(string $texte): string
{
    $texte = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $texte) ?: strtolower($texte);
    return preg_replace('/[^a-z0-9]+/', '', $texte);
}

/** Code pays d'après un nom en français ou en anglais (« Tchéquie », « Czechia »…), ou ''. */
function pays_par_nom(string $nom): string
{
    static $index = null;
    if ($index === null) {
        $index = [];
        foreach (CODES_PAYS as $code) {
            foreach (['fr', 'en'] as $lang) {
                $index[cle_libelle(nom_pays($code, $lang))] = $code;
            }
        }
    }
    return $index[cle_libelle($nom)] ?? '';
}

/**
 * Interprète une ligne du tableur d'import (valeurs texte, dates déjà en AAAA-MM-JJ).
 * Clés attendues : sens, plateforme, reference, lien, pays, code_pays, subdivision, ville, correspondant,
 * date_envoi, date_reception, distance_km, titre, description, mots_cles, notes, publique.
 * @return array{data: array<string, mixed>, erreurs: string[], avertissements: string[]}
 */
function interpreter_ligne_import(array $brut): array
{
    $texte = function (string $cle, int $max = 255) use ($brut): ?string {
        $v = trim((string) ($brut[$cle] ?? ''));
        return $v === '' ? null : mb_substr($v, 0, $max);
    };
    $erreurs = [];
    $avertissements = [];

    $sensSaisi = cle_libelle((string) ($brut['sens'] ?? ''));
    $sens = match (true) {
        str_starts_with($sensSaisi, 'recu'), str_starts_with($sensSaisi, 'received') => 'recue',
        str_starts_with($sensSaisi, 'envoy'), str_starts_with($sensSaisi, 'sent') => 'envoyee',
        default => null,
    };
    if ($sens === null) {
        $erreurs[] = 'Sens « ' . ($texte('sens') ?? '') . ' » : Reçue ou Envoyée attendu.';
    }

    $plateforme = cle_libelle((string) ($brut['plateforme'] ?? ''));
    if (!in_array($plateforme, PLATEFORMES_CARTE, true)) {
        $erreurs[] = 'Plateforme « ' . ($texte('plateforme') ?? '') . ' » : Postcrossing, Cardzilla, Swap ou Autre attendu.';
        $plateforme = null;
    }

    $reference = $texte('reference', 50);
    if ($reference !== null && $plateforme !== null && isset(FORMATS_REFERENCE_CARTE[$plateforme])) {
        $normalisee = normaliser_reference_carte($plateforme, $reference);
        if ($normalisee === null) {
            $erreurs[] = "Référence « $reference » invalide, format attendu : " . FORMATS_REFERENCE_CARTE[$plateforme]['exemple'] . '.';
        }
        $reference = $normalisee ?? $reference;
    }

    $lien = $texte('lien');
    if ($lien !== null && !preg_match('#^https?://#i', $lien)) {
        $erreurs[] = 'Le lien doit commencer par http:// ou https://.';
    }
    // Un lien identique à celui déduit de la référence n'est pas stocké : il suivra les changements de référence.
    if ($lien !== null && $plateforme !== null && rtrim($lien, '/') === lien_deduit($plateforme, $reference)) {
        $lien = null;
    }

    $codeSaisi = strtoupper((string) $texte('code_pays', 10));
    $pays = match (true) {
        pays_valide($codeSaisi) => $codeSaisi,
        $texte('pays') !== null => pays_par_nom($texte('pays')),
        default => '',
    };
    if ($pays === '' && $codeSaisi === '' && $plateforme !== null && $sens !== null) {
        $pays = pays_reference_carte($plateforme, $sens, $reference);
    }
    if ($pays === '') {
        $erreurs[] = 'Pays introuvable' . ($codeSaisi !== '' ? " (code « $codeSaisi »)" : '') . '.';
    }

    $subdivision = strtoupper((string) $texte('subdivision', 10));
    if ($subdivision !== '' && $pays !== '' && !str_contains($subdivision, '-')) {
        $subdivision = $pays . '-' . $subdivision;
    }
    if ($subdivision !== '' && !subdivision_valide($subdivision, $pays)) {
        $avertissements[] = "Subdivision « $subdivision » ignorée pour ce pays.";
        $subdivision = '';
    }

    $dates = [];
    foreach (['date_envoi' => 'Date d\'envoi', 'date_reception' => 'Date de réception'] as $cle => $libelle) {
        $v = $texte($cle, 20);
        $d = $v === null ? false : DateTime::createFromFormat('!Y-m-d', $v);
        $dates[$cle] = $d && $d->format('Y-m-d') === $v ? $v : null;
        if ($v !== null && $dates[$cle] === null) {
            $erreurs[] = "$libelle « $v » invalide (AAAA-MM-JJ ou JJ/MM/AAAA).";
        }
    }
    if ($dates['date_envoi'] && $dates['date_reception'] && $dates['date_reception'] < $dates['date_envoi']) {
        $avertissements[] = 'Date de réception antérieure à la date d\'envoi.';
    }

    $distance = null;
    $distanceSaisie = str_replace([' ', "\u{a0}", "\u{202f}", ','], ['', '', '', '.'], (string) $texte('distance_km', 20));
    if ($distanceSaisie !== '') {
        if (is_numeric($distanceSaisie) && $distanceSaisie >= 0 && $distanceSaisie <= 4294967295) {
            $distance = (int) round((float) $distanceSaisie);
        } else {
            $erreurs[] = "Distance « $distanceSaisie » invalide.";
        }
    }

    $publiqueSaisie = cle_libelle((string) ($brut['publique'] ?? ''));
    $publique = match ($publiqueSaisie) {
        '', '1', 'oui', 'o', 'yes', 'y', 'vrai', 'true', 'x' => 1,
        '0', 'non', 'n', 'no', 'faux', 'false' => 0,
        default => null,
    };
    if ($publique === null) {
        $erreurs[] = 'Publique « ' . $texte('publique') . ' » : Oui ou Non attendu.';
    }

    return [
        'data' => [
            'sens' => $sens,
            'plateforme' => $plateforme,
            'reference' => $reference,
            'lien' => $lien,
            'pays_code' => $pays,
            'subdivision' => $subdivision !== '' ? $subdivision : null,
            'ville' => $texte('ville', 120),
            'correspondant' => $texte('correspondant', 120),
            'date_envoi' => $dates['date_envoi'],
            'date_reception' => $dates['date_reception'],
            'distance_km' => $distance,
            'titre' => $texte('titre'),
            'description' => $texte('description', 10000),
            'mots_cles' => normaliser_mots_cles($texte('mots_cles', 10000)),
            'notes' => $texte('notes', 10000),
            'publique' => $publique ?? 1,
        ],
        'erreurs' => $erreurs,
        'avertissements' => $avertissements,
    ];
}
