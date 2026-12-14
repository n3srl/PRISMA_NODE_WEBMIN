<?php
require_once __DIR__ . '/AstrometricProjection.php';
require_once __DIR__ . '/../lib/ft/V2/logic/MediaOverlayLogic.php';
require_once __DIR__ . '/../lib/ft/V2/logic/MonthlyAstrometryLogic.php';

/** Build a trusted, self-contained SVG; no FITS data or user text becomes SVG code. */
class FitsPreviewOverlay {
    private $projection;
    private $width;
    private $height;
    private $rotation;
    private $elements = array();
    private $labelBoxes = array();

    public function __construct(array $calibration, $width, $height) {
        $this->width = $width;
        $this->height = $height;
        $this->rotation = $calibration['fits_rotate'];
        $swap = in_array($this->rotation, array(1, 3, 4, 6), true);
        $cw = $swap ? $height : $width;
        $ch = $swap ? $width : $height;
        foreach (array('xo', 'xz') as $key) {
            if ($calibration['parameters'][$key] < 0 || $calibration['parameters'][$key] > $cw - 1) {
                throw new InvalidArgumentException('Centro X fuori dalle dimensioni FITS');
            }
        }
        foreach (array('yo', 'yz') as $key) {
            if ($calibration['parameters'][$key] < 0 || $calibration['parameters'][$key] > $ch - 1) {
                throw new InvalidArgumentException('Centro Y fuori dalle dimensioni FITS');
            }
        }
        $this->projection = new AstrometricProjection($calibration, $cw, $ch);
    }

    /** Preferences are read for each preview: changes take effect without restarting PHP. */
    public static function forSource(array $header, $source, $settingsPath, $configurationPath) {
        try {
            $preferences = MediaOverlayLogic::read($settingsPath);
            if (!$preferences['previewCompass'] && !$preferences['previewEquatorialGrid']) return '';
            $calibration = MonthlyAstrometryLogic::read($configurationPath);
            if ($calibration === null) throw new InvalidArgumentException('Calibrazione mensile assente');
            // Capture filenames use station codes; detection filenames may use station names.
            $configuration = file_get_contents($configurationPath);
            preg_match('/^\s*STATION_CODE\s*=\s*([^\s#]+)/m', $configuration, $station);
            if (isset($station[1]) && strtoupper($station[1]) !== $calibration['camera_code']) {
                throw new InvalidArgumentException('Calibrazione di una camera diversa');
            }
            if (preg_match('/^([A-Z]{4}\d{2})_/i', basename($source), $station)
                && strtoupper($station[1]) !== $calibration['camera_code']) {
                throw new InvalidArgumentException('FITS di una camera diversa');
            }
            $time = self::observationTime($header, $source);
            $validFrom = new DateTimeImmutable($calibration['month_start'], new DateTimeZone('UTC'));
            if ($time !== null && $time < $validFrom->getTimestamp()) {
                throw new InvalidArgumentException('Calibrazione successiva al FITS');
            }
            $drawing = new self($calibration, (int) $header['NAXIS1'], (int) $header['NAXIS2']);
            return $drawing->svg($preferences, $header, $time);
        } catch (RuntimeException | InvalidArgumentException $error) {
            // A missing solution must not invent a north direction or obscure the image.
            error_log('FITS overlay omitted for ' . basename($source) . ': ' . $error->getMessage());
            return '';
        }
    }

    public function svg(array $preferences, array $header, $time) {
        $this->elements = array();
        $this->labelBoxes = array();
        // Reserve compass labels first so the denser grid cannot obscure them.
        if ($preferences['previewCompass']) $this->compass();
        $compass = $this->elements;
        $this->elements = array();
        if ($preferences['previewEquatorialGrid']) {
            $lat = self::number($header['SITELAT'] ?? null);
            $lon = self::number($header['SITELONG'] ?? null);
            $timesys = self::text($header['TIMESYS'] ?? 'UTC');
            if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180 || $time === null || $timesys !== 'UTC') {
                error_log('FITS RA/Dec grid omitted: valid SITELAT/SITELONG and UTC observation time required');
            } else {
                $this->equatorialGrid(deg2rad($lat), AstrometricProjection::siderealTime($time, $lon));
            }
        }
        $this->elements = array_merge($this->elements, $compass);
        if (!$this->elements) return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $this->width . '" height="' . $this->height
            . '" viewBox="0 0 ' . $this->width . ' ' . $this->height . '">' . implode('', $this->elements) . '</svg>';
    }

    private function point($azimuth, $altitude) {
        $point = $this->projection->horizontalToPixel($azimuth, $altitude);
        if ($point === null) return null;
        $point = AstrometricProjection::calibrationToPng($point[0], $point[1], $this->width, $this->height, $this->rotation);
        if (!is_finite($point[0]) || !is_finite($point[1]) || $point[0] < 1 || $point[1] < 1
            || $point[0] > $this->width - 2 || $point[1] > $this->height - 2) return null;
        return $point;
    }

    private function compass() {
        foreach (array('N', 'NE', 'E', 'SE', 'S', 'SW', 'W', 'NW') as $index => $label) {
            $azimuth = $index * M_PI / 4;
            $points = array();
            for ($alt = 12; $alt <= 20; $alt += 2) $points[] = $this->point($azimuth, deg2rad($alt));
            $this->curve($points, '#ffd34e');
            $point = $this->point($azimuth, deg2rad(25));
            if ($point !== null) $this->label($point, $label, '#ffd34e');
        }
    }

    private function equatorialGrid($latitude, $siderealTime) {
        // RA every 2h, declination every 15 degrees. Only above-horizon samples survive.
        for ($ra = 0; $ra < 360; $ra += 30) {
            $points = array();
            for ($dec = -89; $dec <= 89; $dec += 2) {
                $sky = AstrometricProjection::equatorialToHorizontal(deg2rad($ra), deg2rad($dec), $latitude, $siderealTime);
                $points[] = $this->point($sky['azimuth'], $sky['altitude']);
            }
            $this->curve($points, '#54e1ff');
            $this->curveLabel($points, 'RA ' . ($ra / 15) . 'h');
        }
        for ($dec = -75; $dec <= 75; $dec += 15) {
            $points = array();
            for ($ra = 0; $ra <= 360; $ra += 2) {
                $sky = AstrometricProjection::equatorialToHorizontal(deg2rad($ra), deg2rad($dec), $latitude, $siderealTime);
                $points[] = $this->point($sky['azimuth'], $sky['altitude']);
            }
            $this->curve($points, '#54e1ff');
            $this->curveLabel($points, 'Dec ' . ($dec > 0 ? '+' : '') . $dec);
        }
    }

    /** Break at horizon/FOV gaps instead of connecting unrelated ends of a curve. */
    private function curve(array $points, $color) {
        $segment = array();
        $previous = null;
        foreach (array_merge($points, array(null)) as $point) {
            $jump = $point !== null && $previous !== null
                && hypot($point[0] - $previous[0], $point[1] - $previous[1]) > hypot($this->width, $this->height) / 5;
            if ($point === null || $jump) {
                if (count($segment) > 1) $this->elements[] = '<polyline fill="none" stroke="' . $color
                    . '" stroke-width="1" stroke-opacity="0.7" points="' . implode(' ', $segment) . '"/>';
                $segment = array();
            }
            if ($point !== null) $segment[] = self::coordinate($point);
            $previous = $point;
        }
    }

    private function curveLabel(array $points, $text) {
        $visible = array_values(array_filter($points, function ($point) {
            return $point !== null && $point[0] > 45 && $point[0] < $this->width - 45
                && $point[1] > 40 && $point[1] < $this->height - 40;
        }));
        if ($visible) $this->label($visible[(int) (count($visible) / 2)], $text, '#54e1ff');
    }

    private function label(array $point, $text, $color) {
        // Text is fixed labels plus integers, not any value taken from a FITS header.
        $fontSize = max(11, min(18, (int) ($this->width / 65)));
        $halfWidth = strlen($text) * $fontSize * 0.32 + 3;
        $box = array($point[0] - $halfWidth, $point[1] - $fontSize,
            $point[0] + $halfWidth, $point[1] + 4);
        foreach ($this->labelBoxes as $occupied) {
            if ($box[0] < $occupied[2] && $box[2] > $occupied[0]
                && $box[1] < $occupied[3] && $box[3] > $occupied[1]) return;
        }
        $this->labelBoxes[] = $box;
        $this->elements[] = '<text x="' . number_format($point[0], 2, '.', '') . '" y="'
            . number_format($point[1], 2, '.', '') . '" font-family="sans-serif" font-size="'
            . $fontSize . '" text-anchor="middle" fill="' . $color
            . '" stroke="#111111" stroke-width="0.4">' . $text . '</text>';
    }

    private static function coordinate(array $point) {
        return number_format($point[0], 2, '.', '') . ',' . number_format($point[1], 2, '.', '');
    }

    private static function text($value) {
        return trim((string) $value, " '\t\r\n");
    }

    private static function number($value) {
        $value = str_ireplace('D', 'E', self::text($value));
        return is_numeric($value) && is_finite((float) $value) ? (float) $value : null;
    }

    /** DATE-OBS is preferred; a freeture UTC filename is the fallback when absent. */
    public static function observationTime(array $header, $source) {
        if (isset($header['DATE-OBS'])) {
            $value = self::text($header['DATE-OBS']);
        } elseif (preg_match('/(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(\.\d{1,6})?_UT/', basename($source), $m)) {
            $value = "$m[1]-$m[2]-$m[3]T$m[4]:$m[5]:$m[6]" . ($m[7] ?? '');
        } else return null;
        if (!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})?$/D', $value, $m)) return null;
        $value = $m[1] . '.' . str_pad($m[2] ?? '', 6, '0') . (($m[3] ?? 'Z') === 'Z' ? '+00:00' : $m[3]);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (!$date || ($errors && ($errors['warning_count'] || $errors['error_count']))) return null;
        $exposure = self::number($header['EXPTIME'] ?? $header['EXPOSURE'] ?? 0);
        return (float) $date->format('U.u') + ($exposure !== null && $exposure > 0 ? $exposure / 2 : 0);
    }
}
