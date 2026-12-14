<?php
require_once __DIR__ . '/../service/FitsPreviewOverlay.php';
function solarAssert($condition, $message) { if (!$condition) throw new RuntimeException($message); }
$reference = json_decode(file_get_contents(__DIR__ . '/fixtures/solar-system-reference.json'), true);
$maxError = 0;
foreach ($reference['cases'] as $case) {
    $positions = SolarSystem::positions(strtotime($case['date']), $case['lat'], $case['lon'], $case['height']);
    solarAssert(count($positions) === 9, 'Nine solar system bodies');
    foreach ($case['bodies'] as $i => $expected) {
        $actual = $positions[$i];
        solarAssert($actual['id'] === $expected['id'], 'Body identity');
        $az = deg2rad($expected['azimuth']); $alt = deg2rad($expected['altitude']);
        $dot = sin($alt) * sin($actual['altitude']) + cos($alt) * cos($actual['altitude']) * cos($az - $actual['azimuth']);
        $error = rad2deg(acos(max(-1, min(1, $dot))));
        $maxError = max($maxError, $error);
        solarAssert($error < .05, 'Independent topocentric reference within 0.05 deg: ' . $case['date'] . ' ' . $actual['id'] . ' error=' . $error);
    }
}
// Observer parallax changes lunar position substantially near the horizon.
$time = strtotime('2026-12-14T00:00:00Z');
$low = SolarSystem::positions($time, 45, 9, 0)[1];
$high = SolarSystem::positions($time, 45, 9, 10000)[1];
solarAssert(abs($low['altitude'] - $high['altitude']) > 1e-6, 'Observer elevation is used');
$solution = array('camera_code' => 'ITLO06', 'month_start' => '2026-11-01', 'fits_rotate' => 7,
    'model' => 'proj_rotz_exp1_asym', 'parameters' => array('a0' => M_PI / 2, 'xo' => 600, 'yo' => 600,
        'xz' => 600, 'yz' => 600, 'v' => .0027, 's' => 0, 'd' => 0, 'j' => 0, 'phi' => 0));
$header = array('NAXIS1' => 1200, 'NAXIS2' => 1200, 'SITELAT' => 45, 'SITELONG' => 9, 'SITEELEV' => 150);
$drawing = new FitsPreviewOverlay($solution, 1200, 1200);
$options = array_fill_keys(MediaOverlayLogic::keys(), false); $options['previewSolarSystem'] = true;
$svg = $drawing->svg($options, $header, $time);
solarAssert(strpos($svg, 'data-layer="solar-system"') !== false && strpos($svg, 'Giove') !== false, 'Independent solar-system layer');
solarAssert(strpos($svg, 'Sole') === false && strpos($svg, 'Luna') === false, 'Below horizon bodies omitted');
foreach (array('stars', 'deep-sky', 'constellation-lines', 'meteor-radiants') as $layer) solarAssert(strpos($svg, 'data-layer="' . $layer . '"') === false, 'No unrelated layer');
$daytime = $drawing->svg($options, $header, strtotime('2026-12-14T12:00:00Z'));
solarAssert(strpos($daytime, 'Sole') !== false && strpos($daytime, 'Luna') !== false, 'Daytime Sun and Moon labels');
$bad = $header; unset($bad['SITEELEV']);
solarAssert($drawing->svg($options, $bad, $time) === '', 'No assumed observer elevation');
solarAssert($drawing->svg($options, $header, null) === '', 'No current-clock substitute');
$bad = $header; $bad['TIMESYS'] = 'TAI';
solarAssert($drawing->svg($options, $bad, $time) === '', 'UTC metadata required');
$bad = $header; $bad['SITELAT'] = 95;
solarAssert($drawing->svg($options, $bad, $time) === '', 'No invalid observer');
$path = getenv('SKY_OVERLAY_OUTPUT');
if ($path) file_put_contents($path . '/solar-system-preview.svg', $svg);
echo 'PASS: offline Sun/Moon/seven planets, independent references max error ' . round($maxError, 6) . " deg, topocentric observer and independent SVG\n";
