<?php
require_once __DIR__ . '/../lib/ft/V2/logic/MonthlyAstrometryLogic.php';
require_once __DIR__ . '/../lib/ft/V2/logic/api/FreetureFinalApiLogic.php';

function verify($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

$path = tempnam(__DIR__, 'astrometry_');
if ($path === false) throw new RuntimeException('Cannot create temporary config fixture');
define('_FREETURE_', $path);
$original = "# Station configuration\r\nSTATION_CODE = ITLO06\r\n\r\nSITELAT = 45\r\n# Other comment\r\n";
$solution = array(
    'camera_code' => 'ITLO06', 'month_start' => '2026-11-01',
    'model' => 'proj_rotz_exp1_asym', 'star_count' => '11270',
    'residual_az' => '25.81', 'residual_zd' => '42.56',
    'parameters' => array('a0' => '5.87009', 'xo' => '467.7314', 'yo' => '643.479',
        'xz' => '467.3769', 'yz' => '643.7733', 'v' => '0.002892691',
        's' => '0.003410467', 'd' => '0.008662367', 'j' => '0.0006572593', 'phi' => '4.40044')
);
try {
    file_put_contents($path, $original);
    $originalCount = FreetureFinalApiLogic::countFreetureValues();
    verify(MonthlyAstrometryLogic::read($path) === null, 'Existing config must start unconfigured');
    $saved = MonthlyAstrometryLogic::save($path, $solution);
    verify(MonthlyAstrometryLogic::read($path) === $saved, 'ITLO06 round trip');
    verify($saved['fits_rotate'] === 1, 'Legacy calibration uses documented PRISMA IDL rotation');
    foreach (range(0, 7) as $rotation) {
        $rotated = $solution;
        $rotated['fits_rotate'] = (string) $rotation;
        $rotationSaved = MonthlyAstrometryLogic::save($path, $rotated);
        verify(MonthlyAstrometryLogic::read($path)['fits_rotate'] === $rotation, 'IDL rotation round trip');
    }
    MonthlyAstrometryLogic::save($path, $solution);
    verify(strpos(file_get_contents($path), $original) === 0, 'Unrelated config preserved byte for byte');
    verify(FreetureFinalApiLogic::countFreetureValues() === $originalCount, 'Metadata must not be a Freeture setting');

    $solution['parameters']['a0'] = '0';
    $solution['parameters']['j'] = '-6.572593e-4';
    $solution['star_count'] = '';
    $solution['residual_az'] = '';
    MonthlyAstrometryLogic::save($path, $solution);
    $loaded = MonthlyAstrometryLogic::read($path);
    verify($loaded['parameters']['a0'] === 0.0 && $loaded['parameters']['j'] === -0.0006572593, 'Zero, negative, exponent precision');
    verify($loaded['star_count'] === null && $loaded['residual_az'] === null, 'Optional quality fields');
    verify(substr_count(file_get_contents($path), MonthlyAstrometryLogic::MARKER) === 1, 'Updates must replace metadata');

    $before = file_get_contents($path);
    foreach (array(-1, 8, 1.5, true, 'bad') as $rotation) {
        $bad = $solution;
        $bad['fits_rotate'] = $rotation;
        try {
            MonthlyAstrometryLogic::save($path, $bad);
            throw new RuntimeException('Invalid rotation accepted');
        } catch (InvalidArgumentException $expected) {}
        verify(file_get_contents($path) === $before, 'Invalid rotation preserves calibration');
    }
    $invalid = array();
    foreach (array('month_start' => '2026-13-01', 'model' => "bad\nKEY = value", 'star_count' => '1.5', 'residual_zd' => '-1') as $key => $value) {
        $bad = $solution;
        $bad[$key] = $value;
        $invalid[] = $bad;
    }
    $bad = $solution;
    unset($bad['parameters']['phi']);
    $invalid[] = $bad;
    $bad = $solution;
    $bad['parameters']['a0'] = '1e9999';
    $invalid[] = $bad;
    $bad = $solution;
    $bad['parameters'] = 'invalid';
    $invalid[] = $bad;
    foreach ($invalid as $bad) {
        try {
            MonthlyAstrometryLogic::save($path, $bad);
            throw new RuntimeException('Invalid solution accepted');
        } catch (InvalidArgumentException $expected) {}
        verify(file_get_contents($path) === $before, 'Invalid input must not change config');
    }

    // The existing station/manual settings saver must retain calibration comments.
    $setting = new stdClass();
    $setting->id = (string) FreetureFinalApiLogic::getId('SITELAT');
    $setting->key = 'SITELAT';
    $setting->value = '46';
    FreetureFinalApiLogic::updateValue($setting);
    verify(MonthlyAstrometryLogic::read($path) === $loaded, 'Calibration survives ordinary settings save');
    verify(strpos(file_get_contents($path), 'SITELAT = 46') !== false, 'Ordinary settings still update');

    file_put_contents($path, '# WEBMIN_MONTHLY_ASTROMETRY = {broken}' . "\n");
    try {
        MonthlyAstrometryLogic::read($path);
        throw new LogicException('Corrupt JSON accepted');
    } catch (RuntimeException $expected) {}
    echo "PASS: ITLO06 round trip, replacement, validation, config preservation, legacy saver compatibility, corrupt JSON\n";
} finally {
    unlink($path);
}
