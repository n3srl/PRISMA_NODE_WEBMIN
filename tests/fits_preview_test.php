<?php
// Integration tests: real fitspng 1.4 and ImageMagick, no GD/Python/astropy required.
require_once __DIR__ . '/../lib/core/v1/model/Exception.php';
require_once __DIR__ . '/../service/FitsPreviewConverter.php';
require_once __DIR__ . '/../lib/scheduled/V2/logic/api/ScheduledApiLogic.php';
require_once __DIR__ . '/../lib/capture/V2/logic/api/CaptureApiLogic.php';
require_once __DIR__ . '/../lib/stack/V2/logic/api/StackApiLogic.php';
require_once __DIR__ . '/../lib/detection/V2/logic/api/DetectionApiLogic.php';

function verifyFits($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
}

function previewCommands() {
    $magick = getenv('IMAGEMAGICK_BINARY');
    return array('fitspng' => array(getenv('FITSPNG_BINARY') ?: 'fitspng'),
        'convert' => $magick ? array($magick, 'convert') : array('convert'),
        'composite' => $magick ? array($magick, 'composite') : array('composite'));
}

function writeFitsFixture($path, $values, array $metadata = array(), $bitpix = 16) {
    $header = '';
    $keys = array('SIMPLE' => 'T', 'BITPIX' => $bitpix, 'NAXIS' => 2,
        'NAXIS1' => 320, 'NAXIS2' => 240) + $metadata;
    foreach ($keys as $key => $value) $header .= str_pad(str_pad($key, 8) . '= ' . str_pad($value, 20, ' ', STR_PAD_LEFT), 80);
    $header .= str_pad('END', 80);
    $header = str_pad($header, (int) ceil(strlen($header) / 2880) * 2880);
    $data = '';
    for ($i = 0; $i < 320 * 240; $i++) {
        $physical = is_array($values) ? $values[$i % count($values)] : $values;
        $raw = ($physical - ($metadata['BZERO'] ?? 0)) / ($metadata['BSCALE'] ?? 1);
        switch ($bitpix) {
            case 8: $data .= pack('C', $raw); break;
            case 16: $data .= pack('n', $raw & 0xffff); break;
            case 32: $data .= pack('N', $raw & 0xffffffff); break;
            case 64: $data .= pack('J', $raw); break;
            case -32: $data .= pack('G', $raw); break;
            case -64: $data .= pack('E', $raw); break;
        }
    }
    file_put_contents($path, $header . str_pad($data, (int) ceil(strlen($data) / 2880) * 2880, "\0"));
}

function readGrayBytes($png, $directory, $converter, $commands) {
    $raw = $directory . '/pixels.gray';
    $converter->runCommand(array_merge($commands['convert'], array($png, '-depth', '8', 'gray:' . $raw)), $directory);
    $pixels = file_get_contents($raw);
    unlink($raw);
    return $pixels;
}

function readGrayPixels($png, $directory, $converter, $commands) {
    return array_values(unpack('C*', readGrayBytes($png, $directory, $converter, $commands)));
}

function expectPreviewError($callback, $message) {
    try { $callback(); } catch (ApiException $error) {
        verifyFits(strpos($error->message, 'Anteprima FITS:') === 0, 'Recognizable error: ' . $message);
        return;
    }
    throw new RuntimeException('Expected preview failure: ' . $message);
}

function removeFitsFixtures($directory) {
    foreach (scandir($directory) as $file) {
        if ($file === '.' || $file === '..') continue;
        $path = $directory . '/' . $file;
        if (is_dir($path) && !is_link($path)) removeFitsFixtures($path);
        else unlink($path);
    }
    rmdir($directory);
}

// Subprocess mode exercises concurrent requests with the same FITS basename.
if (($argv[1] ?? '') === '--worker') {
    $converter = new FitsPreviewConverter($argv[4], previewCommands());
    $uri = $converter->renderBase64($argv[2], $argv[5]);
    file_put_contents($argv[3], base64_decode(substr($uri, strpos($uri, ',') + 1)));
    exit(0);
}

$commands = previewCommands();
$root = sys_get_temp_dir() . '/fits preview tests ' . bin2hex(random_bytes(6));
mkdir($root);
$converter = new FitsPreviewConverter($root, $commands);
$checks = 0;
try {
    foreach (array('thresh=4094 sense=0', 'thresh=nan sense=1', 'thresh=0 sense=nan',
        'thresh=0 sense=inf', 'thresh=0 sense=-1', 'thresh=0 sense=0', '') as $invalid) {
        verifyFits(!FitsPreviewConverter::hasValidNormalization($invalid), 'Invalid normalization: ' . $invalid);
        $checks++;
    }
    verifyFits(FitsPreviewConverter::hasValidNormalization('thresh=-1.25e2 sense=0.25'), 'Valid normalization');
    $checks++;

    define('_WEBROOTDIR_', $root . '/');
    mkdir($root . '/tmp-media');
    foreach (array('Scheduled', 'Capture', 'Stack') as $module) {
        expectPreviewError(function () use ($module, $root) {
            call_user_func(array($module . 'ApiLogic', 'process' . $module), 'missing.fit', $root);
        }, $module . ' API');
        $checks++;
    }
    expectPreviewError(function () use ($root) { DetectionApiLogic::processDetection('missing', $root); }, 'Detection API');
    $checks++;
    $error = FitsPreviewConverter::datatableError(new ApiException(ApiException::$Generic, 'Anteprima FITS: test'));
    verifyFits($error['aaData'] === array() && $error['sError'] === 'Anteprima FITS: test', 'DataTables clears rows and reports error');
    rmdir($root . '/tmp-media');
    $checks++;

    $cases = array(
        array('black', 0, array('BZERO' => 32768, 'SATURATE' => 4095), 16, 0),
        array('ITLO11 near saturation', 4094, array('BZERO' => 32768, 'SATURATE' => 4095), 16, 255),
        array('middle', 2048, array('BZERO' => 32768, 'SATURATE' => 4095), 16, 188),
        array('scaled signed', 2048, array('BZERO' => 32768, 'BSCALE' => 2, 'SATURATE' => 4095), 16, 188),
        array('negative scale', 2048, array('BZERO' => 32768, 'BSCALE' => -2, 'SATURATE' => 4095), 16, 188),
        array('scaled storage reference', 49152, array('BZERO' => 32768, 'BSCALE' => 2), 16, 188),
        array('no saturation', 32768, array('BZERO' => 32768), 16, 188),
        array('no optional metadata', 0, array(), 16, 0),
        array('signed middle', 16384, array(), 16, 188),
        array('DATAMAX reference', 2048, array('DATAMAX' => 4095), 16, 188),
        array('invalid saturation', 16384, array('SATURATE' => 'NaN'), 16, 188),
        array('zero saturation', 16384, array('SATURATE' => 0), 16, 188),
        array('negative saturation', 16384, array('SATURATE' => -1), 16, 188),
        array('float physical', 0.5, array('SATURATE' => 1), -32, 188),
        array('double physical', 2048, array('SATURATE' => '4.095D3'), -64, 188),
        array('float no reference', 0.5, array(), -32, 188),
        array('int32 physical', 2048, array('SATURATE' => 4095), 32, 188),
        array('int64 physical', 2048, array('SATURATE' => 4095), 64, 188),
        array('byte black', 0, array(), 8, 0),
        array('byte middle', 128, array(), 8, 188),
        array('byte white', 255, array(), 8, 255)
    );
    foreach ($cases as $case) {
        list($name, $value, $metadata, $bitpix, $expected) = $case;
        $source = $root . '/' . $name . '.fit';
        writeFitsFixture($source, $value, $metadata, $bitpix);
        $hash = hash_file('sha256', $source);
        $png = $root . '/result.png';
        $converter->convertToPng($source, $png);
        $pixels = readGrayPixels($png, $root, $converter, $commands);
        verifyFits(count($pixels) === 320 * 240, $name . ': PNG dimensions');
        verifyFits(abs(min($pixels) - $expected) <= 1 && abs(max($pixels) - $expected) <= 1,
            $name . ': expected ' . $expected . ', got ' . min($pixels) . '..' . max($pixels));
        verifyFits(hash_file('sha256', $source) === $hash, $name . ': original unchanged');
        echo 'PASS ' . $name . ': pixels ' . min($pixels) . '..' . max($pixels) . PHP_EOL;
        $checks++;
    }

    // Both sparse stars (MAD can be zero) and a normal noisy night image.
    foreach (array('night sky' => range(90, 160),
        'sparse stars' => array_merge(array_fill(0, 100, 100), array(500, 3000)),
        'degenerate dark outliers' => array_merge(array_fill(0, 1000, 2048), array(0))) as $name => $values) {
        $source = $root . '/' . $name . '.fit';
        writeFitsFixture($source, $values, array('BZERO' => 32768, 'SATURATE' => 4095));
        $converter->convertToPng($source, $root . '/result.png');
        $pixels = readGrayPixels($root . '/result.png', $root, $converter, $commands);
        verifyFits(max($pixels) > min($pixels), $name . ': preserve detail');
        $diagnostics = $converter->runCommand(array_merge($commands['fitspng'], array('-v', '-o', $root . '/baseline.png', $source)), $root);
        if (FitsPreviewConverter::hasValidNormalization($diagnostics)) {
            verifyFits($pixels === readGrayPixels($root . '/baseline.png', $root, $converter, $commands), 'Normal autocontrast unchanged');
        } else {
            verifyFits($name !== 'night sky', 'Night sky must use autocontrast');
            verifyFits($name !== 'degenerate dark outliers' || (min($pixels) === 0 && max($pixels) === 188),
                'Nonuniform degenerate image uses physical fallback');
        }
        echo 'PASS ' . $name . ': pixels ' . min($pixels) . '..' . max($pixels) . PHP_EOL;
        $checks++;
    }
    // fitspng 1.4 skips byte estimation: explicitly preserve the physical range.
    writeFitsFixture($root . '/byte.fit', range(0, 255), array(), 8);
    $converter->convertToPng($root . '/byte.fit', $root . '/result.png');
    $converter->runCommand(array_merge($commands['fitspng'], array('-f', 'linear', '-fl', '0,255', '-o', $root . '/baseline.png', $root . '/byte.fit')), $root);
    verifyFits(readGrayPixels($root . '/result.png', $root, $converter, $commands)
        === readGrayPixels($root . '/baseline.png', $root, $converter, $commands), '8-bit physical scale');
    $checks++;

    foreach (array('missing.fit', 'invalid.fit', 'truncated.fit') as $bad) {
        if ($bad === 'invalid.fit') file_put_contents($root . '/' . $bad, 'not a FITS file');
        if ($bad === 'truncated.fit') file_put_contents($root . '/' . $bad, substr(file_get_contents($root . '/black.fit'), 0, 3000));
        copy($root . '/baseline.png', $root . '/stale.png');
        expectPreviewError(function () use ($converter, $root, $bad) {
            $converter->convertToPng($root . '/' . $bad, $root . '/stale.png');
        }, $bad);
        verifyFits(!file_exists($root . '/stale.png'), 'Never return stale PNG');
        $checks++;
    }
    foreach (array('exit(9);', 'exit(0);', 'file_put_contents($argv[array_search("-o", $argv, true) + 1], "bad png");') as $code) {
        $broken = new FitsPreviewConverter($root, array('fitspng' => array(PHP_BINARY, '-r', $code, '--')) + $commands);
        expectPreviewError(function () use ($broken, $root) {
            $broken->convertToPng($root . '/black.fit', $root . '/stale.png');
        }, 'converter failure or invalid PNG');
        $checks++;
    }

    // Filename with shell metacharacters, a watermark and filename annotation.
    $name = PHP_OS_FAMILY === 'Windows' ? 'name & percent %.fit' : 'name $(touch INJECTED) "quote" %.fit';
    $source = $root . '/' . $name;
    writeFitsFixture($source, 0, array('SATURATE' => 4095));
    $watermark = $root . '/watermark.png';
    $converter->runCommand(array_merge($commands['convert'], array('-size', '20x20', 'xc:white', $watermark)), $root);
    foreach (array('composite', 'convert') as $stage) {
        $broken = new FitsPreviewConverter($root,
            array($stage => array(PHP_BINARY, '-r', 'exit(9);', '--')) + $commands);
        expectPreviewError(function () use ($broken, $source, $watermark) {
            $broken->renderBase64($source, $watermark);
        }, $stage . ' failure');
        $checks++;
    }
    $uri = $converter->renderBase64($source, $watermark);
    file_put_contents($root . '/decorated.png', base64_decode(substr($uri, strpos($uri, ',') + 1)));
    $pixels = readGrayPixels($root . '/decorated.png', $root, $converter, $commands);
    verifyFits($pixels[239 * 320 + 319] === 255, 'Watermark retained at southeast');
    verifyFits(max(array_slice($pixels, 0, 320 * 40)) > 0, 'Filename annotation retained');
    verifyFits(!file_exists('INJECTED'), 'Filename cannot execute shell');
    $checks++;

    // Concurrent operations must also enter the degenerate-normalization fallback.
    writeFitsFixture($source, 2048, array('SATURATE' => 4095));
    $uri = $converter->renderBase64($source, $watermark);
    file_put_contents($root . '/decorated.png', base64_decode(substr($uri, strpos($uri, ',') + 1)));
    $pixels = readGrayPixels($root . '/decorated.png', $root, $converter, $commands);
    $unrelated = $root . '/unrelated.png';
    copy($watermark, $unrelated);
    $workers = array();
    for ($i = 0; $i < 4; $i++) {
        $process = proc_open(array(PHP_BINARY, __FILE__, '--worker', $source, $root . '/worker-' . $i . '.png', $root, $watermark),
            array(0 => array('pipe', 'r'), 1 => array('file', $root . '/worker-' . $i . '.log', 'w'),
                2 => array('redirect', 1)), $pipes, null, null, array('bypass_shell' => true));
        fclose($pipes[0]);
        $workers[] = $process;
    }
    foreach ($workers as $i => $worker) {
        verifyFits(proc_close($worker) === 0, 'Concurrent worker ' . $i);
        verifyFits(readGrayPixels($root . '/worker-' . $i . '.png', $root, $converter, $commands) === $pixels,
            'Concurrent preview pixels ' . $i);
    }
    verifyFits(is_file($unrelated), 'Unrelated PNG preserved');
    verifyFits(count(glob($root . '/fits-*')) === 0, 'Request workspaces cleaned, including failures');
    $checks++;
    echo 'PASS overlays, argv, failures, cleanup and four concurrent requests' . PHP_EOL;

    if (getenv('FITS_PREVIEW_TEST_VIDEO')) {
        mkdir($root . '/tmp-media');
        mkdir($root . '/img');
        mkdir($root . '/fits2D');
        copy($watermark, $root . '/img/watermark.png');
        foreach (array(0, 4094, 2048) as $index => $level) {
            writeFitsFixture($root . '/fits2D/' . $index . '.fit', $level, array('BZERO' => 32768, 'SATURATE' => 4095));
        }
        $_SESSION['cancel_video'] = false;
        $video = DetectionApiLogic::makeVideo($root . '/', 'test video');
        $decoded = $root . '/video.gray';
        $converter->runCommand(array('ffmpeg', '-y', '-i', $root . '/tmp-media/' . $video,
            '-f', 'rawvideo', '-pix_fmt', 'gray', $decoded), $root);
        $bytes = file_get_contents($decoded);
        verifyFits(strlen($bytes) === 3 * 320 * 240, 'Video frame count and dimensions');
        foreach (array(0, 255, 188) as $index => $level) {
            verifyFits(abs(ord($bytes[$index * 320 * 240 + 120 * 320 + 160]) - $level) <= 3,
                'Detection video physical frame brightness ' . $index);
        }
        // The video watermark retains the existing five-pixel edge margin.
        verifyFits(ord($bytes[225 * 320 + 305]) > 240, 'Detection video watermark retained');
        DetectionApiLogic::cancelVideos();
        verifyFits(DetectionApiLogic::makeVideo($root . '/', 'cancelled video') === null, 'Cooperative cancellation');
        verifyFits(count(glob($root . '/tmp-media/fits-*')) === 0, 'Video workspace cleanup');
        echo 'PASS detection video: 3 frames, physical brightness, watermark and cancellation cleanup' . PHP_EOL;
        $checks++;
    }

    // Optional read-only copy of the exact ITLO11 regression file.
    $sample = getenv('FITS_PREVIEW_SAMPLE');
    if ($sample) {
        $hash = hash_file('sha256', $sample);
        $converter->convertToPng($sample, $root . '/sample.png');
        $size = getimagesize($root . '/sample.png');
        $bytes = readGrayBytes($root . '/sample.png', $root, $converter, $commands);
        verifyFits($size[0] === 1324 && $size[1] === 1324 && strlen($bytes) === 1752976, 'ITLO11 dimensions');
        verifyFits(count_chars($bytes, 1) === array(255 => 1752976), 'ITLO11 all pixels white');
        verifyFits(hash_file('sha256', $sample) === $hash, 'ITLO11 original unchanged');
        echo 'PASS real ITLO11: 1324x1324, all 1752976 pixels = 255, SHA256 unchanged' . PHP_EOL;
        $checks++;
    }
    echo 'OK: ' . $checks . ' checks' . PHP_EOL;
} finally {
    // The test owns this unique directory only.
    removeFitsFixtures($root);
}
