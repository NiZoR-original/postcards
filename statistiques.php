<?php
// Statistiques publiques de la collection : envois, réceptions, distance totale et délais par pays.
// Seules les cartes publiques comptent ; les notes et autres champs privés ne sont pas lus.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/layout_public.php';

const TOUR_DE_LA_TERRE_KM = 40075;

$lang = langue_courante();
$format = new NumberFormatter($lang === 'fr' ? 'fr_FR' : 'en_GB', NumberFormatter::DECIMAL);
$nombre = function (float|int $n, int $decimales = 0) use ($format): string {
    $format->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
    $format->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimales);
    return $format->format($n);
};
$jours = fn(float|int $n, int $decimales = 0): string => t(round($n, $decimales) == 1 ? 'stats_jour' : 'stats_jours', $nombre($n, $decimales));

function mediane(array $valeurs): ?float
{
    if (!$valeurs) {
        return null;
    }
    sort($valeurs);
    $milieu = intdiv(count($valeurs), 2);
    return count($valeurs) % 2 ? (float) $valeurs[$milieu] : ($valeurs[$milieu - 1] + $valeurs[$milieu]) / 2;
}

$cartes = db()->query("SELECT id, sens, reference, titre, pays_code, distance_km,
        DATEDIFF(date_reception, date_envoi) AS jours, " . CARTE_EN_ROUTE_SQL . " AS en_route
    FROM cartes WHERE publique = 1")->fetchAll();

$total = ['envoyee' => 0, 'recue' => 0, 'en_route' => 0, 'km' => 0, 'avec_km' => 0];
$delais = ['envoyee' => [], 'recue' => []];
$pays = [];
$records = ['rapide' => null, 'lente' => null, 'loin' => null];
foreach ($cartes as $c) {
    $code = $c['pays_code'];
    $p = &$pays[$code];
    $p ??= ['envoyee' => 0, 'recue' => 0, 'km' => 0, 'delais' => ['envoyee' => [], 'recue' => []]];
    $total[$c['sens']]++;
    $p[$c['sens']]++;
    $total['en_route'] += (int) $c['en_route'];
    if ($c['distance_km'] !== null) {
        $total['km'] += (int) $c['distance_km'];
        $total['avec_km']++;
        $p['km'] += (int) $c['distance_km'];
        if (!$records['loin'] || $c['distance_km'] > $records['loin']['distance_km']) {
            $records['loin'] = $c;
        }
    }
    // Délai inconnu si une date manque ; négatif = erreur de saisie, ignoré.
    if ($c['jours'] !== null && $c['jours'] >= 0) {
        $delais[$c['sens']][] = (int) $c['jours'];
        $p['delais'][$c['sens']][] = (int) $c['jours'];
        if (!$records['rapide'] || $c['jours'] < $records['rapide']['jours']) {
            $records['rapide'] = $c;
        }
        if (!$records['lente'] || $c['jours'] > $records['lente']['jours']) {
            $records['lente'] = $c;
        }
    }
}
unset($p);
$ordre = new Collator($lang);
uksort($pays, fn($a, $b) => ($pays[$b]['envoyee'] + $pays[$b]['recue']) <=> ($pays[$a]['envoyee'] + $pays[$a]['recue'])
    ?: $ordre->compare(nom_pays($a, $lang), nom_pays($b, $lang)));

entete_public('stats', t('nav_stats'));
?>
<header class="atlas-entete">
    <h1><?= h(t('nav_stats')) ?></h1>
</header>
<?php if (!$cartes): ?>
<p class="vide"><?= h(t('stats_vide')) ?></p>
<?php else: ?>
<div class="tuiles-stats tuiles-collection">
    <div><?= h(t('stats_envoyees')) ?><span><?= h($nombre($total['envoyee'])) ?></span>
        <?php if ($total['en_route']): ?><a href="en-route.php"><?= h(t('stats_dont_en_route', $total['en_route'])) ?></a><?php endif; ?></div>
    <div><?= h(t('stats_recues')) ?><span><?= h($nombre($total['recue'])) ?></span></div>
    <div><?= h(t('stats_pays')) ?><span><?= h($nombre(count($pays))) ?></span></div>
    <div><?= h(t('stats_km')) ?><span><?= h($nombre($total['km'])) ?> km</span>
        <?php if ($total['km']): ?><?= h(t('stats_tours', $nombre($total['km'] / TOUR_DE_LA_TERRE_KM, 1))) ?><?php endif; ?>
        <?php if ($total['avec_km'] < count($cartes)): ?><small><?= h(t('stats_km_sur', $total['avec_km'])) ?></small><?php endif; ?></div>
    <?php foreach (['envoyee' => 'stats_delai_envoi', 'recue' => 'stats_delai_reception'] as $sens => $libelle): ?>
    <div><?= h(t($libelle)) ?>
        <?php if ($delais[$sens]): ?>
        <span><?= h($jours(mediane($delais[$sens]), 1)) ?></span>
        <?php if (count($delais[$sens]) > 1): ?><?= h(t('stats_moyenne', $jours(array_sum($delais[$sens]) / count($delais[$sens]), 1), count($delais[$sens]))) ?><?php endif; ?>
        <?php else: ?><span>–</span><?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($records['rapide'] || $records['loin']): ?>
<h2><?= h(t('stats_records')) ?></h2>
<ul class="records-collection">
    <?php foreach (['rapide' => 'stats_plus_rapide', 'lente' => 'stats_plus_lente', 'loin' => 'stats_plus_loin'] as $cle => $libelle):
        $c = $records[$cle];
        if (!$c || ($cle === 'lente' && $c['id'] === $records['rapide']['id'])) continue;
        $valeur = $cle === 'loin' ? $nombre($c['distance_km']) . ' km' : $jours($c['jours']); ?>
    <li>
        <span><?= h(t($libelle)) ?></span>
        <strong><?= h($valeur) ?></strong>
        <a href="carte.php?id=<?= (int) $c['id'] ?>"><?= drapeau($c['pays_code']) ?> <?= h($c['titre'] ?: ($c['reference'] ?: nom_pays($c['pays_code'], $lang))) ?></a>
        <small><?= h(t($c['sens'] === 'envoyee' ? 'stats_vers' : 'stats_depuis', nom_pays($c['pays_code'], $lang))) ?></small>
    </li>
    <?php endforeach; ?>
</ul>
<?php endif; ?>

<h2><?= h(t('stats_par_pays')) ?></h2>
<div class="table-defilante">
<table class="table-cartes table-stats-pays">
    <thead><tr>
        <th scope="col"><?= h(t('stats_col_pays')) ?></th>
        <th scope="col" class="nombre"><?= h(t('stats_col_envoyees')) ?></th>
        <th scope="col" class="nombre"><?= h(t('stats_col_recues')) ?></th>
        <th scope="col" class="nombre"><?= h(t('stats_col_delai_envoi')) ?></th>
        <th scope="col" class="nombre"><?= h(t('stats_col_delai_reception')) ?></th>
        <th scope="col" class="nombre"><?= h(t('stats_col_km')) ?></th>
    </tr></thead>
    <tbody>
    <?php foreach ($pays as $code => $p): ?>
        <tr>
            <th scope="row"><?= drapeau($code) ?> <?= h(nom_pays($code, $lang)) ?></th>
            <td class="nombre"><?= $p['envoyee'] ?: '' ?></td>
            <td class="nombre"><?= $p['recue'] ?: '' ?></td>
            <?php foreach (['envoyee', 'recue'] as $sens): $m = mediane($p['delais'][$sens]); ?>
            <td class="nombre"<?= $m !== null ? ' title="' . h(t('stats_sur', count($p['delais'][$sens]))) . '"' : '' ?>><?= $m !== null ? h($nombre($m, 1)) : '' ?></td>
            <?php endforeach; ?>
            <td class="nombre"><?= $p['km'] ? h($nombre($p['km'])) : '' ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
</div>
<p class="aide"><?= h(t('stats_note')) ?></p>
<?php endif; ?>
<?php pied_public(); ?>
