<?php
require_once __DIR__ . '/../service/FreeturePrometheusMetrics.php';
require_once __DIR__ . '/../lib/ft/V2/logic/api/FreetureFinalApiLogic.php';
require_once __DIR__ . '/../lib/ft/V2/logic/MonthlyAstrometryLogic.php';
require_once __DIR__ . '/../lib/scheduled/V2/logic/api/ScheduledApiLogic.php';

function verifyMetric($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}
function readConfigMetric() { return file_get_contents(_WEBROOTDIR_ . 'freeture_config.prom'); }
function readMaskMetric() { return file_get_contents(_WEBROOTDIR_ . 'freeture_mask.prom'); }

$root = sys_get_temp_dir() . '/freeture metrics ' . bin2hex(random_bytes(6));
mkdir($root);
define('_WEBROOTDIR_', $root . '/');
define('_FREETURE_', $root . '/configuration.cfg');
// Small, valid 1x1 24-bit BMP; no GD dependency.
$bitmap = 'BM' . pack('VvvV', 58, 0, 0, 54) . pack('V3v2V6', 40, 1, 1, 1, 24, 0, 4, 0, 0, 0, 0) . "\x00\x00\x00\x00";
try {
    file_put_contents($root . '/mask #1.bmp', $bitmap);
    file_put_contents(_FREETURE_, "# comment\r\nSTATION_CODE = ITLO06\r\nACQ_FPS = 30\r\n" .
        "ACQ_DAY_GAIN = -2.5e-2 # inline comment\r\nACQ_MASK_ENABLED = true\r\nDET_DEBUG = false\r\n" .
        "ACQ_MASK_PATH = \"mask #1.bmp\" # relative path\r\n" .
        'COMMENT = hello "world" \\ path' . "\r\n" .
        "EMPTY = \r\nDUPLICATE = 1\r\nDUPLICATE = 2\r\n" .
        "MAIL_SMTP_PASSWORD = secret-password\r\nMAIL_RECIPIENT = secret-email\r\n" .
        "API_TOKEN = secret-token\r\nCAMERA_PASSWORD = secret-camera\r\n" .
        "INPUT_VIDEO_PATH = rtsp://user:secret-url@camera/stream\r\n");
    touch(_FREETURE_, 1700000000);
    touch($root . '/mask #1.bmp', 1600000000);
    $result = FreeturePrometheusMetrics::generate(_FREETURE_, _WEBROOTDIR_);
    verifyMetric($result['configurationModified'] === 1700000000, 'Actual configuration mtime');
    $config = readConfigMetric();
    $mask = readMaskMetric();
    foreach (array('freeture_config_modified_timestamp_seconds 1700000000',
        'freeture_config_value{key="ACQ_FPS"} 30.0', 'freeture_config_value{key="ACQ_DAY_GAIN"} -0.025',
        'freeture_config_value{key="ACQ_MASK_ENABLED"} 1', 'freeture_config_value{key="DET_DEBUG"} 0',
        'freeture_config_info{key="STATION_CODE",value="ITLO06"} 1',
        'freeture_config_info{key="COMMENT",value="hello \\"world\\" \\\\ path"} 1',
        'freeture_config_info{key="EMPTY",value=""} 1') as $expected) {
        verifyMetric(strpos($config, $expected . "\n") !== false, 'Missing metric: ' . $expected);
    }
    verifyMetric(substr_count($config, 'key="DUPLICATE"') === 1 && strpos($config, 'key="DUPLICATE"} 2.0') !== false, 'Duplicate settings export only effective value');
    verifyMetric(strpos($config, 'secret-') === false && strpos($config, 'MAIL_') === false, 'Credentials and mail omitted');
    foreach (array('freeture_mask_present 1', 'freeture_mask_enabled 1', 'freeture_mask_readable 1',
        'freeture_mask_info{sha256="' . hash('sha256', $bitmap) . '"} 1',
        'freeture_mask_size_bytes 58', 'freeture_mask_modified_timestamp_seconds 1600000000',
        'freeture_mask_width_pixels 1', 'freeture_mask_height_pixels 1') as $expected) {
        verifyMetric(strpos($mask, $expected . "\n") !== false, 'Missing mask metric: ' . $expected);
    }
    // Validate sample syntax independently: finite values, escaped labels, unique series.
    $series = array();
    foreach (explode("\n", $config . $mask) as $line) {
        if ($line === '' || $line[0] === '#') continue;
        verifyMetric(preg_match('/^([a-zA-Z_:][a-zA-Z0-9_:]*(?:\{(?:[a-zA-Z_][a-zA-Z0-9_]*="(?:[^"\\\\\r\n]|\\\\[\\\\"n])*"(?:,|(?=\})))*\})?) (-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)$/D', $line, $match) === 1, 'Invalid Prometheus sample: ' . $line);
        verifyMetric(!isset($series[$match[1]]), 'Duplicate series');
        $series[$match[1]] = true;
    }
    $before = $config;
    FreeturePrometheusMetrics::generate(_FREETURE_, _WEBROOTDIR_);
    verifyMetric(readConfigMetric() === $before, 'Regeneration preserves config timestamp and output');
    verifyMetric(count(glob($root . '/*.prom')) === 2 && glob($root . '/.freeture_metrics_*') === array(), 'Only completed prom files are published');

    // Real configuration save hooks: parameter editor, schedule, monthly calibration.
    $setting = (object) array('id' => '1', 'key' => 'ACQ_FPS', 'value' => '45');
    verifyMetric(FreetureFinalApiLogic::updateValue($setting), 'Parameter save succeeds');
    verifyMetric(strpos(readConfigMetric(), 'key="ACQ_FPS"} 45.0') !== false, 'Parameter save refreshes metrics');
    $method = new ReflectionMethod('ScheduledApiLogic', 'setConfigValues');
    $method->setAccessible(true);
    verifyMetric($method->invoke(null, array('ACQ_FPS' => '50')) === array(), 'Schedule config write succeeds');
    verifyMetric(strpos(readConfigMetric(), 'key="ACQ_FPS"} 50.0') !== false, 'Schedule write refreshes metrics');
    MonthlyAstrometryLogic::save(_FREETURE_, array(
        'camera_code' => 'ITLO06', 'month_start' => '2026-11-01', 'model' => 'test',
        'parameters' => array_fill_keys(array('a0', 'xo', 'yo', 'xz', 'yz', 'v', 's', 'd', 'j', 'phi'), '1')
    ));
    clearstatcache(true, _FREETURE_);
    verifyMetric(strpos(readConfigMetric(), 'freeture_config_modified_timestamp_seconds ' . filemtime(_FREETURE_) . "\n") !== false, 'Monthly calibration refreshes modification time');

    file_put_contents($root . '/mask #1.bmp', $bitmap . 'changed');
    FreeturePrometheusMetrics::generate(_FREETURE_, _WEBROOTDIR_);
    verifyMetric(strpos(readMaskMetric(), hash('sha256', $bitmap . 'changed')) !== false, 'Changed mask hash refreshed');
    unlink($root . '/mask #1.bmp');
    FreeturePrometheusMetrics::generate(_FREETURE_, _WEBROOTDIR_);
    verifyMetric(strpos(readMaskMetric(), "freeture_mask_present 0\n") !== false && strpos(readMaskMetric(), 'sha256=') === false, 'Missing mask drops old identity');
    $before = readConfigMetric();
    try { FreeturePrometheusMetrics::generate($root . '/missing.cfg', _WEBROOTDIR_); throw new LogicException('Expected read failure'); }
    catch (RuntimeException $expected) {}
    verifyMetric(readConfigMetric() === $before, 'Failed generation preserves previous metrics');
    // A generation error must never prevent an existing successful config write.
    unlink($root . '/.freeture_metrics.lock');
    mkdir($root . '/.freeture_metrics.lock');
    $setting->value = '60';
    verifyMetric(FreetureFinalApiLogic::updateValue($setting), 'Monitoring failure leaves save successful');
    verifyMetric(strpos(file_get_contents(_FREETURE_), 'ACQ_FPS = 60') !== false, 'Config retained after monitoring failure');
    rmdir($root . '/.freeture_metrics.lock');
    echo "PASS: metric syntax, mtime, values, secrets, mask metadata/hash, atomic output, save hooks and failures\n";
} finally {
    foreach (glob($root . '/*') as $path) if (is_file($path)) unlink($path);
    foreach (glob($root . '/.freeture_metrics*') as $path) { if (is_dir($path)) rmdir($path); else unlink($path); }
    rmdir($root);
}
