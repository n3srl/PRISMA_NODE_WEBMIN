<?php
require_once __DIR__ . '/AstrometricProjection.php';
require_once __DIR__ . '/SkyCatalog.php';
require_once __DIR__ . '/SolarSystem.php';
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
            if (!in_array(true, $preferences, true)) return '';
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
            $validFrom = new DateTimeImmutable($calibration['solution_date'] ?? $calibration['month_start'], new DateTimeZone('UTC'));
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
        if (!empty($preferences['previewCompass'])) $this->compass();
        $compass = $this->elements;
        $this->elements = array();
        $catalogsEnabled = !empty($preferences['previewStarNames']) || !empty($preferences['previewDeepSkyNames'])
            || !empty($preferences['previewConstellations']) || !empty($preferences['previewMeteorRadiants']);
        if (!empty($preferences['previewEquatorialGrid']) || $catalogsEnabled || !empty($preferences['previewSolarSystem'])) {
            $lat = self::number($header['SITELAT'] ?? null);
            $lon = self::number($header['SITELONG'] ?? null);
            $timesys = self::text($header['TIMESYS'] ?? 'UTC');
            if ($lat === null || $lon === null || abs($lat) > 90 || abs($lon) > 180 || $time === null || $timesys !== 'UTC') {
                error_log('FITS RA/Dec grid/catalogs omitted: valid SITELAT/SITELONG and UTC observation time required');
            } else {
                $latitude = deg2rad($lat);
                $sidereal = AstrometricProjection::siderealTime($time, $lon);
                // Reserve these nine labels before the denser fixed catalogues.
                if (!empty($preferences['previewSolarSystem'])) {
                    $height = self::number($header['SITEELEV'] ?? null);
                    if ($height !== null) {
                        try {
                            $this->group('solar-system', function () use ($time, $lat, $lon, $height) {
                                foreach (SolarSystem::positions($time, $lat, $lon, $height) as $body) {
                                    $point = $this->point($body['azimuth'], $body['altitude']);
                                    if ($point !== null) $this->objectLabel($point, $body['name'], '#ffbd80', 'solar-system');
                                }
                            });
                        } catch (InvalidArgumentException $error) { error_log('FITS solar system omitted: ' . $error->getMessage()); }
                    } else error_log('FITS solar system omitted: SITEELEV required for observer parallax');
                }
                if ($catalogsEnabled) $this->catalogs($preferences, $latitude, $sidereal, $time);
                $objects = $this->elements;
                $this->elements = array();
                if (!empty($preferences['previewEquatorialGrid'])) $this->equatorialGrid($latitude, $sidereal);
                // Grid geometry lies behind the catalogue markers and names.
                $this->elements = array_merge($this->elements, $objects);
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

    private function catalogPoint(array $object, $latitude, $sidereal, $time) {
        $equatorial = SkyCatalog::ofDate($object, $time);
        $horizontal = AstrometricProjection::equatorialToHorizontal($equatorial[0], $equatorial[1], $latitude, $sidereal);
        return $this->point($horizontal['azimuth'], $horizontal['altitude']);
    }

    private function group($name, $draw) {
        $start = count($this->elements);
        $draw();
        if (count($this->elements) > $start) {
            array_splice($this->elements, $start, 0, array('<g data-layer="' . $name . '">'));
            $this->elements[] = '</g>';
        }
    }

    private function catalogs(array $preferences, $latitude, $sidereal, $time) {
        $constellations = !empty($preferences['previewConstellations']) ? SkyCatalog::load('constellations') : array();
        $this->group('constellation-lines', function () use ($constellations, $latitude, $sidereal, $time) {
            foreach ($constellations as $constellation) {
                foreach ($constellation['lines'] as $line) {
                    for ($i = 1; $i < count($line); $i++) {
                        $points = array();
                        foreach (SkyCatalog::arc($line[$i - 1], $line[$i]) as $sample) {
                            $points[] = $this->catalogPoint(array('ra' => $sample[0], 'dec' => $sample[1]), $latitude, $sidereal, $time);
                        }
                        $this->curve($points, '#9ca7ff', .45);
                    }
                }
            }
        });
        // Reserve the best-known showpieces before dense stellar fields.
        if (!empty($preferences['previewDeepSkyNames'])) {
            $this->group('deep-sky', function () use ($latitude, $sidereal, $time) {
                foreach (SkyCatalog::load('deep-sky') as $object) {
                    if (!in_array($object['id'], array('M31', 'M42', 'M45'), true)) continue;
                    $point = $this->catalogPoint($object, $latitude, $sidereal, $time);
                    if ($point !== null) $this->objectLabel($point, $this->deepSkyText($object), '#91ffb5', 'deep-sky');
                }
            });
        }
        if (!empty($preferences['previewMeteorRadiants'])) {
            $this->group('meteor-radiants', function () use ($latitude, $sidereal, $time) {
                $names = array('GEM' => 'Geminidi', 'PER' => 'Perseidi', 'QUA' => 'Quadrantidi', 'ORI' => 'Orionidi',
                    'LEO' => 'Leonidi', 'ETA' => 'Eta Aquaridi', 'LYR' => 'Liridi', 'DRA' => 'Draconidi', 'URS' => 'Ursidi',
                    'NTA' => 'Tauridi N', 'STA' => 'Tauridi S', 'SDA' => 'Delta Aquaridi S');
                $count = 0;
                foreach (SkyCatalog::activeShowers($time) as $shower) {
                    $point = $this->catalogPoint($shower, $latitude, $sidereal, $time);
                    $name = ($names[$shower['code']] ?? $shower['code']) . ' (rad.)';
                    if ($point !== null && $this->objectLabel($point, $name, '#ff91d0', 'radiant')) $count++;
                    if ($count >= 12) break;
                }
            });
        }
        if (!empty($preferences['previewStarNames'])) {
            $this->group('stars', function () use ($latitude, $sidereal, $time) {
                $count = 0;
                foreach (SkyCatalog::load('stars') as $star) {
                    $point = $this->catalogPoint($star, $latitude, $sidereal, $time);
                    if ($point !== null && $this->objectLabel($point, $star['name'], '#fff2c6', 'star')) $count++;
                    if ($count >= 60) break;
                }
            });
        }
        if (!empty($preferences['previewDeepSkyNames'])) {
            $this->group('deep-sky', function () use ($latitude, $sidereal, $time) {
                $count = 0;
                foreach (SkyCatalog::load('deep-sky') as $object) {
                    // Integrated magnitude does not imply detection of an extended object.
                    if ($object['mag'] > 7 || in_array($object['id'], array('M31', 'M42', 'M45'), true)) continue;
                    $point = $this->catalogPoint($object, $latitude, $sidereal, $time);
                    if ($point !== null && $this->objectLabel($point, $this->deepSkyText($object), '#91ffb5', 'deep-sky')) $count++;
                    if ($count >= 22) break;
                }
            });
        }
        $this->group('constellation-names', function () use ($constellations, $latitude, $sidereal, $time) {
            foreach ($constellations as $constellation) {
                $point = $this->catalogPoint(array('ra' => $constellation['center'][0], 'dec' => $constellation['center'][1]), $latitude, $sidereal, $time);
                if ($point === null) continue;
                foreach (array(array(0, 0), array(0, -24), array(0, 24), array(35, -24), array(-35, 24)) as $shift) {
                    if ($this->label(array($point[0] + $shift[0], $point[1] + $shift[1]),
                        $constellation['name_it'] ?: $constellation['name'], '#bbc2ff')) break;
                }
            }
        });
    }

    private function deepSkyText(array $object) {
        $name = $object['name_it'] ?: $object['name'];
        $name = preg_replace('/^(Galassia di |Nebulosa di |Nebulosa |Ammasso di )/u', '', $name);
        return $object['id'] . ($name !== '' ? ' ' . $name : '');
    }

    /** Labels are displaced from their catalog position; the marker stays exact. */
    private function objectLabel(array $point, $text, $color, $kind) {
        $offset = $this->textHalfWidth($text) + 10;
        foreach (array(array($offset, -5), array(-$offset, -5), array($offset, 18), array(-$offset, 18),
            array(0, -20), array(0, 30), array($offset, -28), array(-$offset, -28)) as $shift) {
            if (!$this->label(array($point[0] + $shift[0], $point[1] + $shift[1]), $text, $color)) continue;
            $radius = $kind === 'radiant' ? 10 : ($kind === 'deep-sky' ? 6 : 3);
            $this->elements[] = '<circle cx="' . number_format($point[0], 2, '.', '') . '" cy="'
                . number_format($point[1], 2, '.', '') . '" r="' . $radius . '" fill="none" stroke="' . $color . '"/>';
            if ($kind === 'radiant') {
                $this->elements[] = '<path fill="none" stroke="' . $color . '" d="M '
                    . self::coordinate(array($point[0] - 14, $point[1])) . ' L ' . self::coordinate(array($point[0] + 14, $point[1]))
                    . ' M ' . self::coordinate(array($point[0], $point[1] - 14)) . ' L ' . self::coordinate(array($point[0], $point[1] + 14)) . '"/>';
            }
            return true;
        }
        return false;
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
    private function curve(array $points, $color, $opacity = .7) {
        $segment = array();
        $previous = null;
        foreach (array_merge($points, array(null)) as $point) {
            $jump = $point !== null && $previous !== null
                && hypot($point[0] - $previous[0], $point[1] - $previous[1]) > hypot($this->width, $this->height) / 5;
            if ($point === null || $jump) {
                if (count($segment) > 1) $this->elements[] = '<polyline fill="none" stroke="' . $color
                    . '" stroke-width="1" stroke-opacity="' . $opacity . '" points="' . implode(' ', $segment) . '"/>';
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
        $fontSize = max(11, min(18, (int) ($this->width / 65)));
        $halfWidth = $this->textHalfWidth($text);
        $box = array($point[0] - $halfWidth, $point[1] - $fontSize,
            $point[0] + $halfWidth, $point[1] + 4);
        if ($box[0] < 2 || $box[1] < 2 || $box[2] > $this->width - 2 || $box[3] > $this->height - 2) return false;
        foreach ($this->labelBoxes as $occupied) {
            if ($box[0] < $occupied[2] && $box[2] > $occupied[0]
                && $box[1] < $occupied[3] && $box[3] > $occupied[1]) return false;
        }
        $this->labelBoxes[] = $box;
        $this->elements[] = '<text x="' . number_format($point[0], 2, '.', '') . '" y="'
            . number_format($point[1], 2, '.', '') . '" font-family="sans-serif" font-size="'
            . $fontSize . '" text-anchor="middle" fill="' . $color
            . '" stroke="#111111" stroke-width="0.4">' . htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8') . '</text>';
        return true;
    }

    private function textHalfWidth($text) {
        $length = preg_match_all('/./us', $text, $unused);
        $fontSize = max(11, min(18, (int) ($this->width / 65)));
        return ($length === false ? strlen($text) : $length) * $fontSize * .32 + 3;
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
