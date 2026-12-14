<?php
require_once __DIR__ . '/../service/FitsPreviewOverlay.php';
function skyAssert($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$stars = SkyCatalog::load('stars');
$dsos = SkyCatalog::load('deep-sky');
$figures = SkyCatalog::load('constellations');
$showers = SkyCatalog::load('meteor-showers');
skyAssert(count($stars) === 288 && count($dsos) === 88 && count($figures) === 89 && count($showers) === 53, 'Pinned catalog counts');
foreach (array($stars, $dsos) as $catalog) {
    skyAssert(count(array_unique(array_column($catalog, 'id'))) === count($catalog), 'Unique object IDs');
    foreach ($catalog as $object) skyAssert(is_finite($object['ra']) && $object['ra'] >= 0 && $object['ra'] < 360
        && abs($object['dec']) <= 90 && is_finite($object['mag']), 'Catalog coordinates/magnitudes');
}
skyAssert(in_array('Betelgeuse', array_column($stars, 'name'), true) && in_array('Sirius', array_column($stars, 'name'), true), 'Bright star names');
skyAssert(in_array('M31', array_column($dsos, 'id'), true) && in_array('M42', array_column($dsos, 'id'), true)
    && in_array('M45', array_column($dsos, 'id'), true), 'Andromeda, Orion and Pleiades');
// Numerical solar reference: Astronomy Engine EQJ -> J2000 ecliptic, Sun vector.
foreach (array('2000-01-01T12:00:00Z' => 280.3784275537783, '2026-12-14T00:00:00Z' => 261.61997068612675,
    '2026-08-12T00:00:00Z' => 138.95913482577708) as $date => $reference) {
    skyAssert(abs(SkyCatalog::solarLongitude(strtotime($date)) - $reference) < .02, 'Solar longitude independent reference: ' . $date);
}
skyAssert(in_array('GEM', array_column(SkyCatalog::activeShowers(strtotime('2026-12-14 UTC')), 'code'), true), 'December Geminids');
skyAssert(!in_array('GEM', array_column(SkyCatalog::activeShowers(strtotime('2026-06-14 UTC')), 'code'), true), 'No Geminids out of season');
skyAssert(in_array('PER', array_column(SkyCatalog::activeShowers(strtotime('2026-08-12 UTC')), 'code'), true), 'August Perseids');
$time = strtotime('2026-03-21T12:00:00Z');
$wrap = array(array('code' => 'WRAP', 'start' => 350, 'end' => 20, 'peak' => 359,
    'ra' => 359, 'dec' => 10, 'dra' => 2, 'ddec' => -.5));
$active = SkyCatalog::activeShowers($time, $wrap);
skyAssert(count($active) === 1 && $active[0]['ra'] < 20 && $active[0]['dec'] < 10, 'Circular activity window and RA drift through zero');
$atPeak = $showers[array_search('GEM', array_column($showers, 'code'), true)];
$gem = array_values(array_filter(SkyCatalog::activeShowers(strtotime('2026-12-14 UTC')), function ($s) { return $s['code'] === 'GEM'; }))[0];
skyAssert(abs($gem['ra'] - $atPeak['ra']) > .1 && abs($gem['dec'] - $atPeak['dec']) > .01, 'Radiant drift applied, not static peak');
foreach (array(array(0, 0), array(6.28, 1.4), array(2, -.8)) as $p) {
    $ofDate = SkyCatalog::precess($p[0], $p[1], $time);
    $back = SkyCatalog::precess($ofDate[0], $ofDate[1], $time, true);
    skyAssert(abs($back[0] - $p[0]) < 1e-10 && abs($back[1] - $p[1]) < 1e-10, 'Precession forward/inverse');
    $epoch = SkyCatalog::precess($p[0], $p[1], 946728000);
    skyAssert(abs($epoch[0] - $p[0]) < 1e-10 && abs($epoch[1] - $p[1]) < 1e-10, 'J2000 identity');
}
$referenceDate = SkyCatalog::precess(deg2rad(83.818667), deg2rad(-5.389667), strtotime('2026-12-13T00:00:00Z'));
// Astronomy Engine EQJ -> true equator-of-date adds nutation; allow 0.01 deg.
skyAssert(abs(rad2deg($referenceDate[0]) - 84.15227968606067) < .01 &&
    abs(rad2deg($referenceDate[1]) + 5.371948690084365) < .01, 'Independent precession comparison');
$arc = SkyCatalog::arc(array(359, 0), array(1, 0));
skyAssert(count($arc) <= 3 && abs($arc[0][0] + 1) < 1e-8 && abs(end($arc)[0] - 1) < 1e-8, 'Constellation arcs take short RA seam');

$solution = array('camera_code' => 'ITLO06', 'month_start' => '2026-11-01', 'fits_rotate' => 7,
    'model' => 'proj_rotz_exp1_asym', 'parameters' => array('a0' => M_PI / 2, 'xo' => 600, 'yo' => 600,
        'xz' => 600, 'yz' => 600, 'v' => .0027, 's' => 0, 'd' => 0, 'j' => 0, 'phi' => 0));
$header = array('NAXIS1' => 1200, 'NAXIS2' => 1200, 'SITELAT' => 45, 'SITELONG' => 9, 'SITEELEV' => 150,
    'DATE-OBS' => '2026-12-13T00:00:00Z');
$time = FitsPreviewOverlay::observationTime($header, '');
$drawing = new FitsPreviewOverlay($solution, 1200, 1200);
$off = array_fill_keys(MediaOverlayLogic::keys(), false);
skyAssert($drawing->svg($off, $header, $time) === '', 'All toggles off');
$layers = array('previewStarNames' => 'stars', 'previewDeepSkyNames' => 'deep-sky',
    'previewConstellations' => 'constellation-lines', 'previewMeteorRadiants' => 'meteor-radiants', 'previewSolarSystem' => 'solar-system');
foreach ($layers as $option => $layer) {
    $options = $off; $options[$option] = true;
    $svg = $drawing->svg($options, $header, $time);
    if ($option === 'previewStarNames') skyAssert(strpos($svg, 'Betelgeuse') !== false, 'Orion bright star labelled');
    if ($option === 'previewDeepSkyNames') skyAssert(strpos($svg, 'M42 Orione') !== false, 'Orion Nebula labelled');
    if ($option === 'previewConstellations') skyAssert(strpos($svg, 'Orione') !== false, 'Orion constellation labelled');
    if ($option === 'previewMeteorRadiants') skyAssert(strpos($svg, 'Geminidi (rad.)') !== false, 'Active Geminid radiant labelled');
    skyAssert(strpos($svg, 'data-layer="' . $layer . '"') !== false, 'Independent rendering: ' . $option);
    foreach ($layers as $other => $otherLayer) {
        if ($other !== $option) skyAssert(strpos($svg, 'data-layer="' . $otherLayer . '"') === false, 'No unintended catalog layer');
    }
    skyAssert(strpos($svg, 'NaN') === false && strpos($svg, 'INF') === false, 'Finite SVG');
    $dom = new DOMDocument();
    skyAssert($dom->loadXML($svg, LIBXML_NONET), 'Valid self-contained SVG');
}
$all = array_fill_keys(MediaOverlayLogic::keys(), true);
$selected = $off; $selected['previewCompass'] = true; $selected['previewMeteorRadiants'] = true;
$selectedSvg = $drawing->svg($selected, $header, $time);
skyAssert(strpos($selectedSvg, '>N</text>') !== false && strpos($selectedSvg, 'Geminidi (rad.)') !== false, 'Compass and meteor radiants render together');
foreach (array('stars', 'deep-sky', 'constellation-lines', 'constellation-names', 'solar-system') as $disabledLayer) {
    skyAssert(strpos($selectedSvg, 'data-layer="' . $disabledLayer . '"') === false, 'Disabled layer absent with compass + radiants: ' . $disabledLayer);
}
skyAssert(strpos($selectedSvg, 'RA 2h') === false && strpos($selectedSvg, 'Dec +15') === false, 'Grid stays disabled');
$svg = $drawing->svg($all, $header, $time);
$directory = getenv('SKY_OVERLAY_OUTPUT');
if ($directory) file_put_contents($directory . '/sky-catalog-preview.svg', $svg);
foreach ($layers as $layer) skyAssert(strpos($svg, 'data-layer="' . $layer . '"') !== false, 'Combined layer: ' . $layer);
$withoutTime = $drawing->svg($all, $header, null);
skyAssert(strpos($withoutTime, 'data-layer=') === false && strpos($withoutTime, '>N</text>') !== false, 'No catalogs without UTC; compass remains');
$badHeader = $header; unset($badHeader['SITELAT']);
skyAssert(strpos($drawing->svg($all, $badHeader, $time), 'data-layer=') === false, 'No invented station location');
$config = tempnam(__DIR__, 'sky_cfg_');
$preferences = tempnam(__DIR__, 'sky_prefs_');
$fits = tempnam(__DIR__, 'ITLO06_20261213T000000_UT');
try {
    // Binary source fixture: the annotation layer must only read metadata, never write it.
    file_put_contents($fits, str_pad('SIMPLE  =                    T', 80) . random_bytes(8192));
    $fitsHash = hash_file('sha256', $fits);
    file_put_contents($config, "STATION_CODE = ITLO06\n");
    MonthlyAstrometryLogic::save($config, $solution);
    file_put_contents($preferences, json_encode($all));
    $hash = hash_file('sha256', $config);
    $sourceSvg = FitsPreviewOverlay::forSource($header, $fits, $preferences, $config);
    skyAssert(strpos($sourceSvg, 'data-layer="stars"') !== false && strpos($sourceSvg, 'M42 Orione') !== false, 'Shared preview path loads saved toggles and catalog');
    file_put_contents($preferences, json_encode($selected));
    skyAssert(FitsPreviewOverlay::forSource($header, $fits, $preferences, $config) === $selectedSvg, 'Saved compass + radiants selection is applied immediately without other layers');
    skyAssert(FitsPreviewOverlay::forSource($header, 'ITMO01_20261213T000000_UT.fit', $preferences, $config) === '', 'No catalog from another station calibration');
    skyAssert(hash_file('sha256', $config) === $hash, 'Rendering never changes calibration');
    skyAssert(hash_file('sha256', $fits) === $fitsHash, 'Original FITS bytes never changed by annotations');
    // Historical capture: both monthly and explicitly referenced newer solutions apply.
    file_put_contents($preferences, json_encode($all));
    $historical = $header; $historical['DATE-OBS'] = '2026-09-21T23:07:04Z';
    $historicalTime = FitsPreviewOverlay::observationTime($historical, $fits);
    $expectedHistorical = $drawing->svg($all, $historical, $historicalTime);
    skyAssert($expectedHistorical !== '' && $expectedHistorical !== $sourceSvg, 'Sky positions change with the historical FITS date');
    foreach (array(false, true) as $referenced) {
        $newer = $solution; $newer['month_start'] = '2027-01-01';
        if ($referenced) {
            $newer['solution_reference'] = 'ITLO06_20270115';
            $newer['solution_date'] = '2027-01-15';
        }
        MonthlyAstrometryLogic::save($config, $newer);
        $newerHash = hash_file('sha256', $config);
        $actualHistorical = FitsPreviewOverlay::forSource($historical, $fits, $preferences, $config);
        skyAssert($actualHistorical === $expectedHistorical, 'Historical FITS uses saved geometry and its own UTC, with monthly or exact-reference solution');
        skyAssert(strpos($actualHistorical, '>N</text>') !== false && strpos($actualHistorical, 'data-layer="solar-system"') !== false, 'Historical compass and solar system remain enabled');
        skyAssert(hash_file('sha256', $config) === $newerHash && hash_file('sha256', $fits) === $fitsHash, 'Historical rendering changes neither calibration nor original FITS');
    }
} finally {
    unlink($config);
    unlink($preferences);
    unlink($fits);
}
echo "PASS: offline datasets, solar reference, seasonal radiants/drift, precession, spherical arcs and independent SVG layers\n";
