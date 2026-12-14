<?php
require_once __DIR__ . '/../lib/core/v1/model/Exception.php';
require_once __DIR__ . '/../service/FitsPreviewConverter.php';
require_once __DIR__ . '/../service/FitsPreviewOverlay.php';
require_once __DIR__ . '/../lib/capture/V2/logic/api/CaptureApiLogic.php';
require_once __DIR__ . '/../lib/stack/V2/logic/api/StackApiLogic.php';
require_once __DIR__ . '/../lib/detection/V2/logic/api/DetectionApiLogic.php';
require_once __DIR__ . '/../lib/scheduled/V2/logic/api/ScheduledApiLogic.php';

function overlayAssert($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

function overlayFixture($path, array $metadata) {
    $header = '';
    foreach (array('SIMPLE' => 'T', 'BITPIX' => 16, 'NAXIS' => 2, 'NAXIS1' => 320,
        'NAXIS2' => 240, 'BZERO' => 32768, 'BSCALE' => 1, 'SATURATE' => 4095) + $metadata as $key => $value) {
        $header .= str_pad(str_pad($key, 8) . '= ' . str_pad($value, 20, ' ', STR_PAD_LEFT), 80);
    }
    $header .= str_pad('END', 80);
    $header = str_pad($header, (int) ceil(strlen($header) / 2880) * 2880);
    $data = str_repeat(pack('n', (800 - 32768) & 0xffff), 320 * 240);
    file_put_contents($path, $header . str_pad($data, (int) ceil(strlen($data) / 2880) * 2880, "\0"));
}

function overlayRgb($uri, $root, $converter, $commands) {
    file_put_contents($root . '/preview.png', base64_decode(substr($uri, strpos($uri, ',') + 1)));
    $converter->runCommand(array_merge($commands['convert'], array($root . '/preview.png', '-depth', '8',
        'rgb:' . $root . '/preview.rgb')), $root);
    return file_get_contents($root . '/preview.rgb');
}

function overlayColors($bytes) {
    $counts = array('compass' => 0, 'grid' => 0);
    for ($i = 0; $i < strlen($bytes); $i += 3) {
        $r = ord($bytes[$i]); $g = ord($bytes[$i + 1]); $b = ord($bytes[$i + 2]);
        if ($r > $g + 15 && $g > $b + 35) $counts['compass']++;
        if ($g > $r + 50 && $b > $r + 70) $counts['grid']++;
    }
    return $counts;
}

function overlayRemoveFixtures($directory) {
    foreach (scandir($directory) as $file) {
        if ($file === '.' || $file === '..') continue;
        $path = $directory . '/' . $file;
        if (is_dir($path) && !is_link($path)) overlayRemoveFixtures($path);
        else unlink($path);
    }
    rmdir($directory);
}

if (($argv[1] ?? '') === '--worker') {
    define('_WEBROOTDIR_', $argv[2] . '/');
    define('_FREETURE_', $argv[2] . '/configuration.cfg');
    $magick = getenv('IMAGEMAGICK_BINARY');
    $converter = new FitsPreviewConverter($argv[2] . '/tmp-media', array(
        'fitspng' => array(getenv('FITSPNG_BINARY') ?: 'fitspng'),
        'convert' => $magick ? array($magick, 'convert') : array('convert'),
        'composite' => $magick ? array($magick, 'composite') : array('composite')));
    $uri = $converter->renderBase64($argv[3], $argv[2] . '/img/watermark.png', true);
    file_put_contents($argv[4], base64_decode(substr($uri, strpos($uri, ',') + 1)));
    exit(0);
}

$root = sys_get_temp_dir() . '/sky overlays ' . bin2hex(random_bytes(6));
mkdir($root);
foreach (array('tmp-media', 'info-media', 'img', 'event') as $directory) mkdir($root . '/' . $directory);
define('_WEBROOTDIR_', $root . '/');
define('_FREETURE_', $root . '/configuration.cfg');
$magick = getenv('IMAGEMAGICK_BINARY');
$commands = array('fitspng' => array(getenv('FITSPNG_BINARY') ?: 'fitspng'),
    'convert' => $magick ? array($magick, 'convert') : array('convert'),
    'composite' => $magick ? array($magick, 'composite') : array('composite'));
$converter = new FitsPreviewConverter($root . '/tmp-media', $commands);
$preferencesPath = $root . '/info-media/info_media.json';
$solution = array('camera_code' => 'ITLO06', 'month_start' => '2026-12-01',
    'model' => 'proj_rotz_exp1_asym', 'fits_rotate' => 1,
    'parameters' => array('a0' => 0.3, 'xo' => 118, 'yo' => 158, 'xz' => 120, 'yz' => 160,
        'v' => 0.012, 's' => 0.003, 'd' => 0.007, 'j' => 0.12, 'phi' => 0.7));
$checks = 0;
try {
    // Independent numeric vectors evaluated from the upstream xy2az.pro equations.
    $reference = array('model' => 'proj_rotz_exp1_asym', 'parameters' => array(
        'a0' => 5.87009, 'xo' => 467.7314, 'yo' => 643.479, 'xz' => 467.3769,
        'yz' => 643.7733, 'v' => .002892691, 's' => .003410467,
        'd' => .008662367, 'j' => .0006572593, 'phi' => 4.40044));
    $projection = new AstrometricProjection($reference, 966, 1296);
    foreach (array(array(350, 500, 3.6143443421492734, 1.020557525859373),
        array(600, 800, .45415768931082745, .9609898087090822),
        array(467.3769, 643.7733, 5.177213608548499, 1.5707950861445827)) as $vector) {
        $sky = $projection->pixelToHorizontal($vector[0], $vector[1]);
        overlayAssert(abs($sky['azimuth'] - $vector[2]) < 1e-8 && abs($sky['altitude'] - $vector[3]) < 1e-8,
            'Source equation reference vector, including asymmetric tilt');
        $point = $projection->horizontalToPixel($sky['azimuth'], $sky['altitude']);
        overlayAssert(hypot($point[0] - $vector[0], $point[1] - $vector[1]) < .001, 'Projection inverse');
        $checks++;
    }
    // Known quarter-turn and reflection examples from the IDL ROTATE coordinate table.
    foreach (array(array(2, 1), array(3, 2), array(5, 3), array(1, 5), array(1, 2),
        array(5, 1), array(3, 5), array(2, 3)) as $rotation => $calibrated) {
        overlayAssert(AstrometricProjection::calibrationToPng($calibrated[0], $calibrated[1], 8, 5, $rotation)
            === array(2, 3), 'IDL rotation ' . $rotation . ' and PNG vertical flip');
        $checks++;
    }
    $flat = $solution;
    $flat['parameters'] = array('a0' => 0, 'xo' => 160, 'yo' => 120, 'xz' => 160, 'yz' => 120,
        'v' => .01, 's' => .5, 'd' => 0, 'j' => 0, 'phi' => 0);
    $projection = new AstrometricProjection($flat, 320, 240);
    $point = $projection->horizontalToPixel(0, M_PI / 2 - 1);
    overlayAssert(abs($point[0] - 260) < 1e-8 && abs($point[1] - 120) < 1e-8, 'D=0 inverse, no Lambert W singularity');
    overlayAssert($projection->horizontalToPixel(0, -.01) === null, 'Below horizon excluded');
    $checks++;
    $zenith = AstrometricProjection::equatorialToHorizontal(1, deg2rad(45), deg2rad(45), 1);
    overlayAssert(abs($zenith['altitude'] - M_PI / 2) < 1e-7, 'RA=LST and Dec=latitude is zenith');
    overlayAssert(abs(rad2deg(AstrometricProjection::siderealTime(946728000, 0)) - 280.46061837) < 1e-8, 'J2000 GMST reference');
    $checks++;

    $header = array('NAXIS1' => 320, 'NAXIS2' => 240, 'DATE-OBS' => "'2026-12-14T02:00:00.125'",
        'SITELAT' => 45, 'SITELONG' => 9, 'EXPOSURE' => 5);
    $source = $root . '/ITLO06_20261214T020000.125_UT-0.fit';
    overlayFixture($source, $header);
    $hash = hash_file('sha256', $source);
    $time = FitsPreviewOverlay::observationTime($header, $source);
    overlayAssert(abs($time - 1797213602.625) < .001, 'UTC fractional DATE-OBS plus half exposure');
    overlayAssert(FitsPreviewOverlay::observationTime(array(), $source) === $time - 2.5, 'UTC filename fallback');
    overlayAssert(FitsPreviewOverlay::observationTime(array('DATE-OBS' => "'2026-02-31T02:00:00'"), $source) === null, 'Invalid date rejected');
    $checks++;
    file_put_contents(_FREETURE_, "STATION_CODE = ITLO06\n");
    MonthlyAstrometryLogic::save(_FREETURE_, $solution);
    file_put_contents($preferencesPath, '{"mediaPreview":true,"other":"retained"}');
    $converter->runCommand(array_merge($commands['convert'], array('-size', '18x18', 'xc:white', $root . '/img/watermark.png')), $root);
    $baseline = overlayRgb($converter->renderBase64($source, $root . '/img/watermark.png'), $root, $converter, $commands);
    overlayAssert(strlen($baseline) === 320 * 240 * 3, 'PNG dimensions');

    foreach (array(array(false, false), array(true, false), array(false, true), array(true, true), array(false, false)) as $options) {
        MediaOverlayLogic::save($preferencesPath, array('previewCompass' => $options[0], 'previewEquatorialGrid' => $options[1]));
        $bytes = overlayRgb($converter->renderBase64($source, $root . '/img/watermark.png', true), $root, $converter, $commands);
        $colors = overlayColors($bytes);
        overlayAssert($options[0] ? $colors['compass'] > 50 : $colors['compass'] === 0, 'Compass preference and PNG pixels: ' . json_encode($colors));
        overlayAssert($options[1] ? $colors['grid'] > 100 : $colors['grid'] === 0, 'RA/Dec preference and PNG pixels: ' . json_encode($colors));
        if ($options[0] && $options[1]) $bothRgb = $bytes;
        if (!$options[0] && !$options[1]) overlayAssert($bytes === $baseline, 'Disabled overlays preserve original pixels');
        overlayAssert(substr($bytes, (239 * 320 + 319) * 3, 3) === "\xff\xff\xff", 'Watermark retained');
        $white = 0;
        for ($i = 0; $i < 320 * 30 * 3; $i += 3) {
            if (substr($baseline, $i, 3) === "\xff\xff\xff" && substr($bytes, $i, 3) === "\xff\xff\xff") $white++;
        }
        overlayAssert($white > 20, 'Filename retained');
        echo 'PASS preferences ' . json_encode($options) . ', PNG colors ' . json_encode($colors) . PHP_EOL;
        $checks++;
    }
    MediaOverlayLogic::save($preferencesPath, array('previewCompass' => true, 'previewEquatorialGrid' => true));
    $svg = FitsPreviewOverlay::forSource($header, $source, $preferencesPath, _FREETURE_);
    overlayAssert(strpos($svg, '>N</text>') !== false && strpos($svg, 'RA ') !== false && strpos($svg, 'Dec ') !== false, 'Labels are cardinal and equatorial');
    $later = $header; $later['DATE-OBS'] = "'2026-12-14T08:00:00.125'";
    overlayAssert($svg !== FitsPreviewOverlay::forSource($later, $source, $preferencesPath, _FREETURE_), 'RA/Dec grid follows observation time');
    $missing = $header; unset($missing['SITELAT']);
    $withoutGrid = FitsPreviewOverlay::forSource($missing, $source, $preferencesPath, _FREETURE_);
    overlayAssert(strpos($withoutGrid, '>N</text>') !== false && strpos($withoutGrid, 'RA ') === false, 'Missing site omits grid, preserves compass');
    $checks++;

    $future = $solution; $future['month_start'] = '2027-01-01';
    MonthlyAstrometryLogic::save(_FREETURE_, $future);
    overlayAssert(FitsPreviewOverlay::forSource($header, $source, $preferencesPath, _FREETURE_) === $svg, 'Newer saved calibration applies without changing FITS observation time');
    foreach (array('model' => 'unknown', 'camera_code' => 'ITTO14') as $key => $value) {
        $bad = $solution; $bad[$key] = $value;
        MonthlyAstrometryLogic::save(_FREETURE_, $bad);
        overlayAssert(FitsPreviewOverlay::forSource($header, $source, $preferencesPath, _FREETURE_) === '', 'Invalid or mismatched calibration is not drawn');
        $checks++;
    }
    file_put_contents(_FREETURE_, "STATION_CODE = ITLO06\n");
    overlayAssert(FitsPreviewOverlay::forSource($header, $source, $preferencesPath, _FREETURE_) === '', 'Missing calibration is not fabricated');
    MonthlyAstrometryLogic::save(_FREETURE_, $solution);
    $checks++;
    $workers = array();
    for ($i = 0; $i < 4; $i++) {
        $process = proc_open(array(PHP_BINARY, __FILE__, '--worker', $root, $source, $root . '/worker-' . $i . '.png'),
            array(0 => array('pipe', 'r'), 1 => array('file', $root . '/worker-' . $i . '.log', 'w'),
                2 => array('redirect', 1)), $pipes, null, null, array('bypass_shell' => true));
        overlayAssert(is_resource($process), 'Start concurrent overlay request');
        fclose($pipes[0]);
        $workers[] = $process;
    }
    foreach ($workers as $i => $worker) {
        overlayAssert(proc_close($worker) === 0, 'Concurrent overlay request ' . $i);
        $uri = 'data:image/png;base64,' . base64_encode(file_get_contents($root . '/worker-' . $i . '.png'));
        overlayAssert(overlayRgb($uri, $root, $converter, $commands) === $bothRgb, 'Concurrent overlay pixels ' . $i);
        $checks++;
    }
    echo 'PASS four concurrent overlay requests' . PHP_EOL;
    if (getenv('FITS_OVERLAY_TEST_API')) {
        copy($source, $root . '/event/' . basename($source));
        $uris = array(CaptureApiLogic::processCapture(basename($source), $root),
            StackApiLogic::processStack(basename($source), $root), DetectionApiLogic::processDetection('event', $root)[0]);
        foreach ($uris as $uri) {
            $colors = overlayColors(overlayRgb($uri, $root, $converter, $commands));
            overlayAssert($colors['compass'] > 50 && $colors['grid'] > 100, 'API preview draws both saved preferences');
            $checks++;
        }
        $scheduled = ScheduledApiLogic::processScheduled(basename($source), $root);
        overlayAssert(overlayRgb($scheduled, $root, $converter, $commands) === $baseline, 'Scheduled preview unchanged');
        $checks++;
        echo 'PASS capture, stack, detection and scheduled API paths' . PHP_EOL;
    }
    overlayAssert(hash_file('sha256', $source) === $hash, 'Original FITS unchanged');
    overlayAssert(count(glob($root . '/tmp-media/fits-*')) === 0, 'SVG and PNG request temporaries cleaned');
    echo 'OK: ' . $checks . ' overlay checks' . PHP_EOL;
} finally {
    if (getenv('FITS_OVERLAY_KEEP_FIXTURES')) echo 'Fixtures: ' . $root . PHP_EOL;
    else overlayRemoveFixtures($root);
}
