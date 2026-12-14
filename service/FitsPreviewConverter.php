<?php

/**
 * FITS previews for PHP 7.4 and fitspng 1.4. Originals are always read-only.
 * Keep fitspng's night-sky contrast unless its reported normalization is invalid.
 * Commands use argv arrays (no shell); each operation owns its temporary directory.
 */
class FitsPreviewConverter {
    private $temporaryRoot;
    private $commands;

    public function __construct($temporaryRoot, array $commands = array()) {
        $this->temporaryRoot = $temporaryRoot;
        $this->commands = $commands + array(
            'fitspng' => array('fitspng'),
            'composite' => array('composite'),
            'convert' => array('convert')
        );
    }

    /** Shared entry point used by the four API modules. */
    public static function preview($source, $applyOverlays = false) {
        $converter = new self(_WEBROOTDIR_ . 'tmp-media');
        return $converter->renderBase64($source, _WEBROOTDIR_ . 'img/watermark.png', $applyOverlays);
    }

    /** DataTables displays sError and replaces its previous rows with this empty list. */
    public static function datatableError(ApiException $error) {
        return array('sEcho' => (int) ($_GET['sEcho'] ?? 0), 'pageToShow' => 0,
            'iTotalRecords' => 0, 'iTotalDisplayRecords' => 0, 'aaData' => array(),
            'sError' => $error->message);
    }

    public function renderBase64($source, $watermark, $applyOverlays = false) {
        $directory = $this->createWorkspace();
        try {
            $raw = $directory . '/raw.png';
            $marked = $directory . '/marked.png';
            $named = $directory . '/named.png';
            $header = $this->convertImage($source, $raw, $directory);
            if ($applyOverlays) {
                require_once __DIR__ . '/FitsPreviewOverlay.php';
                $svg = FitsPreviewOverlay::forSource($header, $source,
                    _WEBROOTDIR_ . 'info-media/info_media.json', defined('_FREETURE_') ? _FREETURE_ : '');
                if ($svg !== '') {
                    $overlay = $directory . '/sky.svg';
                    $overlaid = $directory . '/sky.png';
                    if (file_put_contents($overlay, $svg) === false) $this->fail('Cannot save sky overlay');
                    // fitspng emits grayscale PNGs. Promote the canvas explicitly,
                    // and give the SVG a transparent background before compositing.
                    $this->run('convert', array($raw, '-colorspace', 'sRGB', '-background', 'none',
                        $overlay, '-compose', 'over', '-composite', 'PNG32:' . $overlaid), $directory);
                    $this->validatePng($overlaid);
                    $raw = $overlaid;
                }
            }
            $this->run('composite', array('-gravity', 'SouthEast', $watermark, $raw, $marked), $directory);
            $this->validatePng($marked);
            $stamp = pathinfo($source, PATHINFO_FILENAME);
            // ImageMagick interprets percent escapes and leading @ as indirect text.
            $stamp = str_replace('%', '%%', $stamp);
            if (isset($stamp[0]) && $stamp[0] === '@') $stamp = ' ' . $stamp;
            $this->run('convert', array($marked, '-gravity', 'NorthWest', '-pointsize', '22',
                '-fill', 'white', '-annotate', '0', $stamp, $named), $directory);
            $this->validatePng($named);
            return 'data:image/png;base64,' . base64_encode(file_get_contents($named));
        } finally {
            $this->removeWorkspace($directory);
        }
    }

    /** Also used for detection video frames; never leave an older output on failure. */
    public function convertToPng($source, $destination) {
        if (is_file($destination) && !unlink($destination)) $this->fail('Cannot remove previous PNG');
        $directory = $this->createWorkspace();
        try {
            $png = $directory . '/raw.png';
            $this->convertImage($source, $png, $directory);
            if (!copy($png, $destination)) $this->fail('Cannot save PNG');
        } finally {
            $this->removeWorkspace($directory);
        }
    }

    private function convertImage($source, $png, $directory) {
        $source = realpath($source);
        if ($source === false || !is_file($source) || !is_readable($source)) {
            $this->fail('FITS missing or unreadable');
        }
        $header = $this->readHeader($source);
        $diagnostics = $this->run('fitspng', array('-v', '-o', $png, $source), $directory);
        // 1.4 skips estimation entirely for BITPIX=8 and uses a unit divisor.
        // Use the physical range there too, or even a middle-gray byte clips white.
        if (($header['BITPIX'] ?? null) == 8 || !self::hasValidNormalization($diagnostics)) {
            $width = $this->fallbackWidth($header, $diagnostics);
            error_log('FITS preview: physical linear fallback for ' . $source . ' (width=' . $width . ')');
            if (is_file($png)) unlink($png);
            $this->run('fitspng', array('-f', 'linear', '-fl', '0,' . $width, '-o', $png, $source), $directory);
        }
        $this->validatePng($png);
        return $header;
    }

    /** Missing, NaN, infinite, zero or negative divisors cannot normalize an image. */
    public static function hasValidNormalization($diagnostics) {
        if (!preg_match('/thresh=(\S+)\s+sense=(\S+)/', $diagnostics, $match)) return false;
        return self::finiteNumber($match[1]) !== null
            && self::finiteNumber($match[2]) !== null && (float) $match[2] > 0;
    }

    private static function finiteNumber($value) {
        $value = str_replace(array('D', 'd'), 'E', trim($value));
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /**
     * FITS numeric keywords are physical except storage encoding BZERO/BSCALE.
     * SATURATE wins; DATAMAX is a secondary reference. Without either we only know
     * the representable storage range, NOT the camera ADC depth. Floating-point
     * files have no finite storage white: use the reported median (at least 1).
     * Physical zero is black, including signed storage and offset encodings.
     */
    private function fallbackWidth(array $header, $diagnostics) {
        foreach (array('SATURATE', 'DATAMAX') as $key) {
            if (isset($header[$key]) && ($value = self::finiteNumber($header[$key])) !== null
                && $value >= 1.1754944e-38 && $value <= 3.4028234e38) {
                return self::formatWidth($value);
            }
        }
        $bitpix = isset($header['BITPIX']) ? (int) $header['BITPIX'] : 0;
        $zero = isset($header['BZERO']) ? self::finiteNumber($header['BZERO']) : 0.0;
        $scale = isset($header['BSCALE']) ? self::finiteNumber($header['BSCALE']) : 1.0;
        if ($zero === null || $scale === null || $scale == 0) $this->fail('Invalid FITS BZERO/BSCALE');
        if (in_array($bitpix, array(8, 16, 32, 64), true)) {
            $low = $bitpix === 8 ? 0 : -pow(2, $bitpix - 1);
            $high = $bitpix === 8 ? 255 : pow(2, $bitpix - 1) - 1;
            return self::formatWidth(max(1, $zero + $scale * $low, $zero + $scale * $high));
        }
        if (in_array($bitpix, array(-32, -64), true)) {
            preg_match('/Median=(\S+)/', $diagnostics, $match);
            $median = isset($match[1]) ? self::finiteNumber($match[1]) : null;
            if ($median !== null) return self::formatWidth(max(1, $median));
        }
        $this->fail('Cannot determine a finite physical scale for FITS');
    }

    private static function formatWidth($width) {
        // fitspng uses float internally; reject values that overflow its divisor.
        if (!is_finite($width) || $width <= 0 || $width > 3.4028234e38 || $width < 1.1754944e-38) {
            throw new ApiException(ApiException::$Generic, 'Anteprima FITS: invalid physical scale');
        }
        return str_replace(',', '.', sprintf('%.9g', $width));
    }

    /** Read only the primary header, in bounded 2880-byte blocks. CFITSIO reads pixels. */
    private function readHeader($source) {
        $handle = fopen($source, 'rb');
        if (!$handle) $this->fail('Cannot read FITS header');
        $header = array();
        try {
            for ($block = 0; $block < 1024; $block++) {
                $data = fread($handle, 2880);
                if (strlen($data) !== 2880) $this->fail('Truncated FITS header');
                for ($offset = 0; $offset < 2880; $offset += 80) {
                    $card = substr($data, $offset, 80);
                    $key = trim(substr($card, 0, 8));
                    if ($key === 'END') return $header;
                    if (substr($card, 8, 2) === '= ') {
                        $header[$key] = trim(explode('/', substr($card, 10), 2)[0]);
                    }
                }
            }
            $this->fail('FITS header exceeds preview limit');
        } finally {
            fclose($handle);
        }
    }

    private function run($command, array $arguments, $directory) {
        return $this->runCommand(array_merge($this->commands[$command], $arguments), $directory);
    }

    /** Checked argv execution, also used by the detection video encoder. */
    public function runCommand(array $arguments, $directory) {
        $log = $directory . '/command.log';
        $environment = getenv();
        $environment['LC_ALL'] = 'C';
        // Verbose fitspng 1.4 also writes itt.dat in its working directory.
        // Keep that diagnostic owned by this request, just like the PNGs.
        $process = @proc_open($arguments, array(
            0 => array('pipe', 'r'), 1 => array('file', $log, 'w'), 2 => array('redirect', 1)
        ), $pipes, $directory, $environment, array('bypass_shell' => true));
        $command = basename($arguments[0]);
        if (!is_resource($process)) $this->fail('Cannot start ' . $command);
        fclose($pipes[0]);
        $status = proc_close($process);
        $diagnostics = file_get_contents($log);
        if ($status !== 0) {
            error_log('FITS preview ' . $command . ': ' . $diagnostics);
            $this->fail($command . ' failed (exit ' . $status . ')');
        }
        return $diagnostics;
    }

    private function validatePng($path) {
        $size = @getimagesize($path);
        if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] < 1 || $size[1] < 1) {
            $this->fail('Converter did not produce a valid PNG');
        }
    }

    public function createWorkspace() {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $directory = rtrim($this->temporaryRoot, '/\\') . '/fits-' . bin2hex(random_bytes(12));
            if (@mkdir($directory, 0700)) return $directory;
            if (!is_dir($directory)) $this->fail('Cannot create preview temporary directory');
        }
        $this->fail('Cannot allocate preview temporary directory');
    }

    /** Only direct children of this private directory; never shared globs. */
    public function removeWorkspace($directory) {
        foreach (scandir($directory) as $file) {
            if ($file !== '.' && $file !== '..' && is_file($directory . '/' . $file)) unlink($directory . '/' . $file);
        }
        rmdir($directory);
    }

    private function fail($message) {
        throw new ApiException(ApiException::$Generic, 'Anteprima FITS: ' . $message);
    }
}
