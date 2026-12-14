<?php
require_once __DIR__ . '/../lib/ft/V2/logic/MonthlyAstrometryLogic.php';
require_once __DIR__ . '/../lib/ft/V2/logic/GrafanaCalibrationLogic.php';
function verifyGrafana($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function grafanaFixture($changes = array()) {
    $values = array_merge(array('camera_code' => 'ITLO11', 'month_start' => '2026-11-01',
        'star_count' => 11270, 'residual_az' => 25.81, 'residual_zd' => 42.56,
        'model' => 'proj_rotz_exp1_asym',
        'parameters_json' => '{"a0":5.87009,"xo":467.7314,"yo":643.479,"xz":467.3769,"yz":643.7733,"v":0.002892691,"s":0.003410467,"d":0.008662367,"j":0.0006572593,"phi":4.40044}'), $changes);
    $frame = array('schema' => array('fields' => array()), 'data' => array('values' => array()));
    // Field order deliberately differs from SELECT to verify name-based decoding.
    foreach (array_reverse($values, true) as $key => $value) {
        $frame['schema']['fields'][] = array('name' => $key);
        $frame['data']['values'][] = array($value);
    }
    return array('results' => array('A' => array('status' => 200, 'frames' => array($frame))));
}
$path = tempnam(__DIR__, 'grafana_');
if ($path === false) throw new RuntimeException('Cannot create config fixture');
try {
    $previousIp = getenv('WEBMIN_GRAFANA_IP');
    putenv('WEBMIN_GRAFANA_IP');
    verifyGrafana(GrafanaCalibrationLogic::dnsFallback('http://monitoring.prisma.inaf:3000', CURLE_COULDNT_RESOLVE_HOST) ===
        array('ip' => '10.8.0.3', 'resolve' => 'monitoring.prisma.inaf:3000:10.8.0.3'), 'Standard hostname DNS fallback');
    verifyGrafana(GrafanaCalibrationLogic::dnsFallback('http://other.example:3000', CURLE_COULDNT_RESOLVE_HOST) === null, 'No implicit fallback for custom hosts');
    foreach (array(CURLE_COULDNT_CONNECT, CURLE_OPERATION_TIMEDOUT, CURLE_SSL_CACERT) as $error) {
        verifyGrafana(GrafanaCalibrationLogic::dnsFallback('http://monitoring.prisma.inaf:3000', $error) === null, 'Only DNS failures trigger fallback');
    }
    putenv('WEBMIN_GRAFANA_IP=192.0.2.10');
    verifyGrafana(GrafanaCalibrationLogic::dnsFallback('https://custom.example', CURLE_COULDNT_RESOLVE_HOST)['resolve'] ===
        'custom.example:443:192.0.2.10', 'Explicit server override and HTTPS port');
    putenv($previousIp === false ? 'WEBMIN_GRAFANA_IP' : 'WEBMIN_GRAFANA_IP=' . $previousIp);
    $errorText = GrafanaCalibrationLogic::connectionError(CURLE_COULDNT_CONNECT, 'http://monitoring.prisma.inaf:3000', array('ip' => '10.8.0.3'));
    verifyGrafana(strpos($errorText, '10.8.0.3') !== false && strpos($errorText, '3000') !== false, 'Actionable fallback connection errors');
    $original = "# Station\r\nDATA_PATH = /freeture/OLD/\r\nSTATION_CODE = ITLO11 # station\r\nSITELAT = 45\r\n";
    file_put_contents($path, $original);
    verifyGrafana(MonthlyAstrometryLogic::stationCode($path) === 'ITLO11', 'Explicit code takes precedence over DATA_PATH');
    foreach (array("DATA_PATH = /freeture/ITLO06/\n" => 'ITLO06', "  STATION_CODE = itlo11\n" => 'ITLO11') as $config => $code) {
        file_put_contents($path, $config);
        verifyGrafana(MonthlyAstrometryLogic::stationCode($path) === $code, 'Legacy path and normalized code');
    }
    foreach (array('', '# STATION_CODE = ITLO11', "STATION_CODE = DEFAULT\n", "DATA_PATH = /freeture/NO_NAME/\n") as $config) {
        file_put_contents($path, $config);
        try { MonthlyAstrometryLogic::stationCode($path); throw new LogicException('Missing station accepted'); }
        catch (RuntimeException $expected) {}
    }
    file_put_contents($path, $original);
    $query = GrafanaCalibrationLogic::query('ITLO11');
    verifyGrafana(strpos($query['queries'][0]['rawSql'], "WHERE camera_code = 'ITLO11'") !== false, 'Station scoped query');
    verifyGrafana(strpos($query['queries'][0]['rawSql'], 'ORDER BY month_start DESC LIMIT 1') !== false, 'Latest monthly solution');
    try { GrafanaCalibrationLogic::query("ITLO11' OR true"); throw new LogicException('Unsafe code accepted'); }
    catch (InvalidArgumentException $expected) {}

    $calls = 0;
    $fetch = function ($payload) use (&$calls) { $calls++; return grafanaFixture(); };
    try { GrafanaCalibrationLogic::import($path, 'ITLO06', $fetch); throw new LogicException('Mismatched confirmation accepted'); }
    catch (RuntimeException $expected) {}
    verifyGrafana($calls === 0, 'No remote query after station identity changed');
    $solution = GrafanaCalibrationLogic::import($path, 'ITLO11', $fetch);
    verifyGrafana($solution === MonthlyAstrometryLogic::read($path), 'Import persisted');
    verifyGrafana(strpos(file_get_contents($path), $original) === 0, 'Other configuration unchanged');
    $solution['fits_rotate'] = 6;
    MonthlyAstrometryLogic::save($path, $solution);
    verifyGrafana(GrafanaCalibrationLogic::import($path, 'ITLO11', $fetch)['fits_rotate'] === 6, 'Saved local rotation preserved');

    $failures = array(
        array('results' => array('A' => array('status' => 200, 'frames' => array()))),
        array('results' => array('A' => array('status' => 200, 'frames' => array(array('schema' => array('fields' => array()), 'data' => array('values' => array())))))),
        array('results' => array('A' => array('status' => 500, 'error' => 'SQL error'))),
        grafanaFixture(array('camera_code' => 'ITLO06')),
        grafanaFixture(array('parameters_json' => '{}')),
        grafanaFixture(array('parameters_json' => '{broken')),
        grafanaFixture(array('month_start' => '2026-13-01')),
        grafanaFixture(array('residual_az' => -1))
    );
    foreach ($failures as $response) {
        $before = file_get_contents($path);
        try {
            GrafanaCalibrationLogic::import($path, 'ITLO11', function () use ($response) { return $response; });
            throw new LogicException('Invalid remote solution accepted');
        } catch (RuntimeException $expected) {}
        verifyGrafana(file_get_contents($path) === $before, 'Remote error preserves existing calibration');
    }
    $before = file_get_contents($path);
    try {
        GrafanaCalibrationLogic::import($path, 'ITLO11', function () { throw new RuntimeException('Network timeout'); });
        throw new LogicException('Transport failure accepted');
    } catch (RuntimeException $expected) {}
    verifyGrafana(file_get_contents($path) === $before, 'Network failure preserves calibration');

    try {
        GrafanaCalibrationLogic::import($path, 'ITLO11', function () use ($path) {
            file_put_contents($path, "STATION_CODE = ITLO06\n");
            return grafanaFixture();
        });
        throw new LogicException('Station changed during network request accepted');
    } catch (RuntimeException $expected) {}
    verifyGrafana(file_get_contents($path) === "STATION_CODE = ITLO06\n", 'Station rechecked inside write lock');
    // Manual edits remain supported after an import, independent of station matching.
    $solution['parameters']['a0'] = 0.123;
    MonthlyAstrometryLogic::save($path, $solution);
    verifyGrafana(MonthlyAstrometryLogic::read($path)['parameters']['a0'] === 0.123, 'Manual override remains available');
    file_put_contents($path, $original);
    foreach (array('ITLO11_202510' => '2025-10-01', '/archive/ITLO11_20261212/' => '2026-12-12',
        'ITLO11_20261200' => '2026-11-30') as $reference => $date) {
        verifyGrafana(GrafanaCalibrationLogic::reference('ITLO11', $reference)['solution_date'] === $date, 'IDL folder date including day 00');
    }
    foreach (array('ITLO06_202510', 'ITLO11_202613', 'ITLO11_20260229', "ITLO11_202510' OR true") as $bad) {
        try { GrafanaCalibrationLogic::queryReference('ITLO11', $bad); throw new LogicException('Invalid reference accepted'); }
        catch (InvalidArgumentException $expected) {}
    }
    $exact = GrafanaCalibrationLogic::import($path, 'ITLO11', function ($payload) {
        $sql = $payload['queries'][0]['rawSql'];
        verifyGrafana(strpos($sql, "month_start = DATE '2025-10-01'") !== false && strpos($sql, 'LIMIT') === false, 'Exact reference query without latest/duplicate hiding');
        return grafanaFixture(array('month_start' => '2025-10-01'));
    }, '/archive/ITLO11_202510');
    verifyGrafana($exact['solution_reference'] === 'ITLO11_202510' && MonthlyAstrometryLogic::read($path) === $exact, 'Reference provenance persisted');
    $daily = GrafanaCalibrationLogic::import($path, 'ITLO11', function ($payload) {
        verifyGrafana(strpos($payload['queries'][0]['rawSql'], "daily_astrometric_calibration WHERE camera_code = 'ITLO11' AND day_code = '20261200'") !== false, 'Day 00 is queried by day_code, not ambiguous observation date');
        return grafanaFixture(array('month_start' => '2026-11-01'));
    }, 'ITLO11_20261200');
    verifyGrafana($daily['solution_date'] === '2026-11-30', 'Day 00 effective date');
    $empty = array('results' => array('A' => array('status' => 200, 'frames' => array(array('schema' => array('fields' => array()), 'data' => array('values' => array()))))));
    $calls = 0;
    $fallback = GrafanaCalibrationLogic::import($path, 'ITLO11', function ($payload) use (&$calls, $empty) {
        $calls++;
        if ($calls === 1) return $empty;
        verifyGrafana(strpos($payload['queries'][0]['rawSql'], 'ORDER BY month_start DESC LIMIT 1') !== false, 'Authorized fallback queries latest monthly');
        return grafanaFixture();
    }, 'ITLO11_202510');
    verifyGrafana($calls === 2 && $fallback['fallback_from_reference'] === 'ITLO11_202510'
        && !isset($fallback['solution_reference']) && $fallback === MonthlyAstrometryLogic::read($path), 'Fallback is clearly marked and never claims exact-reference provenance');
    $before = file_get_contents($path);
    foreach (array(array('results' => array('A' => array('status' => 500, 'error' => 'query failed'))),
        grafanaFixture(array('month_start' => '2026-10-01')), grafanaFixture(array('parameters_json' => '{}'))) as $badResponse) {
        $calls = 0;
        try {
            GrafanaCalibrationLogic::import($path, 'ITLO11', function () use (&$calls, $badResponse) { $calls++; return $badResponse; }, 'ITLO11_202510');
            throw new LogicException('Bad exact-reference response accepted');
        } catch (RuntimeException $expected) {}
        verifyGrafana($calls === 1 && file_get_contents($path) === $before, 'No fallback/write on query error, wrong date or invalid coefficients');
    }
    echo "PASS: station identity, latest and exact monthly/daily references, day 00, explicit missing-reference fallback, guarded writes and manual override\n";
} finally {
    unlink($path);
}
