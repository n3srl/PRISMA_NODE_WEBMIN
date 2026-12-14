<?php
require_once __DIR__ . '/../service/FitsPreviewOverlay.php';
require_once __DIR__ . '/../lib/ft/V2/logic/GrafanaCalibrationLogic.php';
require_once __DIR__ . '/../lib/ft/V2/logic/api/FreetureFinalApiLogic.php';
function historyAssert($condition, $message) { if (!$condition) throw new RuntimeException($message); }
function historyFrame(array $rows) {
    $frame = array('schema' => array('fields' => array()), 'data' => array('values' => array()));
    if ($rows) foreach (array_keys($rows[0]) as $key) {
        $frame['schema']['fields'][] = array('name' => $key);
        $frame['data']['values'][] = array_column($rows, $key);
    }
    return array('results' => array('A' => array('status' => 200, 'frames' => array($frame))));
}
function historyIndex(array $references) {
    $entries = array();
    foreach ($references as $ref) $entries[] = array('files' => array('/solutions/ITLO06/' . $ref . '/' . $ref . '_astro_solution.txt'));
    return historyFrame(array(array('camera_code' => 'ITLO06', 'solutions_json' => json_encode($entries))));
}
$base = array('camera_code' => 'ITLO06', 'month_start' => '2026-11-01', 'model' => 'proj_rotz_exp1_asym',
    'fits_rotate' => 3, 'parameters' => array('a0' => 1.5, 'xo' => 600, 'yo' => 600, 'xz' => 600, 'yz' => 600,
        'v' => .0027, 's' => 0, 'd' => 0, 'j' => 0, 'phi' => 0));
$references = array('ITLO06_202611', 'ITLO06_202606', 'ITLO06_20261200', 'ITLO06_202609');
$rows = array();
foreach ($references as $i => $ref) {
    $date = MonthlyAstrometryLogic::referenceDate('ITLO06', $ref);
    $parameters = $base['parameters']; $parameters['a0'] += $i * .3;
    $rows[] = array('requested_reference' => $ref, 'camera_code' => 'ITLO06', 'month_start' => substr($date, 0, 7) . '-01',
        'model' => $base['model'], 'star_count' => 100 + $i, 'residual_az' => 1, 'residual_zd' => 2,
        'parameters_json' => json_encode($parameters));
}
$config = tempnam(__DIR__, 'history_cfg_');
$preferences = tempnam(__DIR__, 'history_prefs_');
$fits = tempnam(__DIR__, 'ITLO06_20260921T230704_UT');
define('_FREETURE_', $config);
try {
    file_put_contents($config, "STATION_CODE = ITLO06\r\nUNRELATED_SETTING = kept\r\n");
    file_put_contents($fits, random_bytes(8192));
    $fitsHash = hash_file('sha256', $fits);
    MonthlyAstrometryLogic::save($config, $base);
    $originalCount = FreetureFinalApiLogic::countFreetureValues();
    $calls = 0;
    $fetch = function ($payload) use (&$calls, $references, $rows) {
        $calls++;
        $sql = $payload['queries'][0]['rawSql'];
        if ($calls === 1) {
            historyAssert(strpos($sql, 'solutions::text') !== false && strpos($sql, "code = 'ITLO06'") !== false, 'Station-scoped index request');
            return historyIndex($references);
        }
        historyAssert($calls === 2 && strpos($sql, 'LIMIT') === false && strpos($sql, 'UNION ALL') !== false, 'All indexed references fetched in one request');
        foreach ($references as $ref) historyAssert(strpos($sql, $ref) !== false, 'Every indexed reference is requested');
        return historyFrame($rows);
    };
    $saved = GrafanaCalibrationLogic::synchronize($config, 'ITLO06', $fetch);
    historyAssert($calls === 2 && count($saved['history']) === 4 && $saved === MonthlyAstrometryLogic::read($config), 'Full archive persisted and reloaded locally');
    historyAssert(array_column($saved['history'], 'solution_reference') === array('ITLO06_202606', 'ITLO06_202609', 'ITLO06_202611', 'ITLO06_20261200'), 'History sorted by actual solution date including day 00');
    historyAssert(count(array_filter($saved['history'], function ($s) { return $s['fits_rotate'] === 3; })) === 4, 'Local FITS rotation preserved for every solution');
    historyAssert(strpos(file_get_contents($config), "UNRELATED_SETTING = kept\r\n") !== false, 'Other configuration and CRLF preserved');
    historyAssert(FreetureFinalApiLogic::countFreetureValues() === $originalCount, 'History JSON is a comment, not an extra Freeture parameter');
    $setting = new stdClass();
    $setting->id = (string) FreetureFinalApiLogic::getId('UNRELATED_SETTING');
    $setting->key = 'UNRELATED_SETTING'; $setting->value = 'updated';
    FreetureFinalApiLogic::updateValue($setting);
    historyAssert(MonthlyAstrometryLogic::read($config) === $saved, 'Complete archive survives ordinary station configuration saves');
    foreach (array('2026-05-01T00:00:00Z' => 'ITLO06_202606', '2026-06-01T00:00:00Z' => 'ITLO06_202606',
        '2026-08-31T23:59:59Z' => 'ITLO06_202606', '2026-09-01T00:00:00Z' => 'ITLO06_202609',
        '2026-09-21T23:07:04Z' => 'ITLO06_202609', '2026-11-01T00:00:00Z' => 'ITLO06_202611',
        '2026-11-30T00:00:00Z' => 'ITLO06_20261200', '2027-01-01T00:00:00Z' => 'ITLO06_20261200') as $date => $ref) {
        historyAssert(MonthlyAstrometryLogic::forObservation($saved, strtotime($date))['solution_reference'] === $ref, 'UTC validity interval: ' . $date);
    }
    $all = array_fill_keys(MediaOverlayLogic::keys(), true);
    file_put_contents($preferences, json_encode($all));
    $header = array('NAXIS1' => 1200, 'NAXIS2' => 1200, 'DATE-OBS' => '2026-09-21T23:07:04Z', 'SITELAT' => 45, 'SITELONG' => 9, 'SITEELEV' => 150);
    $time = FitsPreviewOverlay::observationTime($header, $fits);
    $expected = (new FitsPreviewOverlay($saved['history'][1], 1200, 1200))->svg($all, $header, $time);
    $latest = (new FitsPreviewOverlay($saved['history'][3], 1200, 1200))->svg($all, $header, $time);
    $configHash = hash_file('sha256', $config);
    for ($i = 0; $i < 3; $i++) {
        historyAssert(FitsPreviewOverlay::forSource($header, $fits, $preferences, $config) === $expected && $expected !== $latest, 'Preview selects the period solution locally, not the latest');
    }
    $later = $header; $later['DATE-OBS'] = '2026-09-22T05:07:04Z';
    historyAssert(FitsPreviewOverlay::forSource($later, $fits, $preferences, $config) !== $expected, 'Objects retain FITS observation time within the same calibration interval');
    historyAssert($calls === 2 && hash_file('sha256', $config) === $configHash && hash_file('sha256', $fits) === $fitsHash, 'Repeated previews perform zero Grafana requests and change neither configuration nor original FITS');
    // Missing coefficients in a non-empty index abort the whole sync, preserving the previous archive.
    $calls = 0;
    try {
        GrafanaCalibrationLogic::synchronize($config, 'ITLO06', function () use (&$calls, $references, $rows) {
            return ++$calls === 1 ? historyIndex($references) : historyFrame(array_slice($rows, 1));
        });
        throw new LogicException('Incomplete archive accepted');
    } catch (RuntimeException $expectedError) {}
    historyAssert($calls === 2 && hash_file('sha256', $config) === $configHash, 'No partial archive or latest fallback on missing indexed coefficients');
    $badRows = array($rows, $rows, $rows, $rows, array_merge($rows, array($rows[0])), array());
    $badRows[0][0]['camera_code'] = 'ITLO11';
    $badRows[1][0]['month_start'] = '2025-01-01';
    $badRows[2][0]['parameters_json'] = '{}';
    $badRows[3][0]['requested_reference'] = 'ITLO06_202601';
    foreach ($badRows as $bad) {
        $calls = 0;
        try {
            GrafanaCalibrationLogic::synchronize($config, 'ITLO06', function () use ($references, $bad, &$calls) { return ++$calls === 1 ? historyIndex($references) : historyFrame($bad); });
            throw new LogicException('Invalid archive coefficients accepted');
        } catch (RuntimeException $expectedError) {}
        historyAssert($calls === 2 && hash_file('sha256', $config) === $configHash, 'Invalid/wrong/duplicate/empty coefficient responses preserve previous archive');
    }
    $badIndexes = array(historyFrame(array(array('camera_code' => 'ITLO06', 'solutions_json' => '{broken'))),
        historyIndex(array('ITLO06_202606', 'ITLO06_202606')), historyIndex(array('ITLO11_202606')),
        array('results' => array('A' => array('status' => 500, 'error' => 'failed'))),
        array('results' => array('A' => array('status' => 200))));
    foreach ($badIndexes as $bad) {
        $calls = 0;
        try {
            GrafanaCalibrationLogic::synchronize($config, 'ITLO06', function () use ($bad, &$calls) { $calls++; return $bad; });
            throw new LogicException('Bad index accepted');
        } catch (RuntimeException | InvalidArgumentException $expectedError) {}
        historyAssert($calls === 1 && hash_file('sha256', $config) === $configHash, 'Bad indexes never trigger fallback or overwrite saved archive');
    }
    // Empty index is the only archive-level fallback to one latest monthly calibration.
    $calls = 0;
    $single = GrafanaCalibrationLogic::synchronize($config, 'ITLO06', function ($payload) use (&$calls, $rows) {
        if (++$calls === 1) return historyIndex(array());
        historyAssert(strpos($payload['queries'][0]['rawSql'], 'ORDER BY month_start DESC LIMIT 1') !== false, 'Empty index uses latest monthly query');
        return historyFrame(array($rows[0]));
    });
    historyAssert($calls === 2 && !isset($single['history']) && $single['month_start'] === '2026-11-01' && $single['fits_rotate'] === 3, 'Empty index saves one latest monthly and removes old archive');
    historyAssert(MonthlyAstrometryLogic::forObservation($single, strtotime('2025-01-01 UTC')) === $single, 'Single fallback also applies before calibration date');
    // Manual override explicitly returns to a single calibration.
    MonthlyAstrometryLogic::save($config, $saved);
    MonthlyAstrometryLogic::save($config, $base);
    historyAssert(!isset(MonthlyAstrometryLogic::read($config)['history']), 'Manual override replaces the synchronized archive');
    foreach (array('nested', 'duplicate', 'mismatch') as $type) {
        $bad = $saved;
        if ($type === 'nested') $bad['history'][0]['history'] = array($base);
        if ($type === 'duplicate') $bad['history'][] = $bad['history'][0];
        if ($type === 'mismatch') $bad['parameters']['a0'] = 999;
        try { MonthlyAstrometryLogic::validate($bad); throw new LogicException('Invalid history accepted'); }
        catch (InvalidArgumentException $expectedError) {}
    }
    historyAssert(hash_file('sha256', $fits) === $fitsHash, 'FITS remains unchanged through all sync/render operations');
    echo "PASS: archive synchronization, empty-index monthly fallback, UTC intervals/day00, offline repeated previews, guarded persistence and original FITS preservation\n";
} finally {
    unlink($config); unlink($preferences); unlink($fits);
}
