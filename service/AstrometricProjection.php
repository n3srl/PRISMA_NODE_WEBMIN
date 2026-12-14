<?php

/**
 * PRISMA xy2az.pro / az2xy.pro, proj_rotz_exp1_asym (also the symmetric models).
 * Angles are radians, pixels are zero-based in the rotated IDL calibration frame.
 * Parameter j is exactly K=p[8], including in the optical-axis tilt correction.
 * See docs/preview-overlays.md for the source revision and coordinate conventions.
 */
class AstrometricProjection {
    private $p;
    private $orientation;
    private $tilt;
    private $radiusLimit;

    public function __construct(array $calibration, $width, $height) {
        $model = $calibration['model'];
        if (!in_array($model, array('proj_exp1', 'proj_rotz_exp1', 'proj_rotz_exp1_asym'), true)) {
            throw new InvalidArgumentException('Modello astrometrico non supportato: ' . $model);
        }
        $this->p = $calibration['parameters'];
        if ($model !== 'proj_rotz_exp1_asym') $this->p['j'] = 0.0;
        if ($model === 'proj_exp1') {
            $this->p['xz'] = $this->p['xo'];
            $this->p['yz'] = $this->p['yo'];
        }
        $p = $this->p;
        if (abs($p['j']) >= 1 || $width < 2 || $height < 2) {
            throw new InvalidArgumentException('Geometria astrometrica non valida');
        }
        $this->radiusLimit = hypot(max(abs($p['xo']), abs($width - 1 - $p['xo'])),
            max(abs($p['yo']), abs($height - 1 - $p['yo']))) * (1 + abs($p['j']));
        foreach (array(0, $this->radiusLimit) as $radius) {
            $derivative = $p['v'] + $p['s'] * $p['d'] * exp($p['d'] * $radius);
            if (!is_finite($derivative) || $derivative <= 0 || !is_finite($this->radialAngle($radius))) {
                throw new InvalidArgumentException('Proiezione radiale non invertibile');
            }
        }
        // The same asymmetric radius is essential here: using an uncorrected tilt
        // gives a different model even when all other parameters match PASCAL.
        $this->orientation = $p['a0'] + atan2($p['yo'] - $p['yz'], $p['xo'] - $p['xz']);
        $radius = hypot($p['xo'] - $p['xz'], $p['yo'] - $p['yz'])
            * $this->asymmetry($this->orientation);
        $this->tilt = $this->radialAngle($radius);
        if (!is_finite($this->tilt) || abs($this->tilt) > M_PI / 2) {
            throw new InvalidArgumentException('Inclinazione ottica non valida');
        }
    }

    private function asymmetry($theta) {
        return 1 + $this->p['j'] * sin($theta - $this->p['phi']);
    }

    private function radialAngle($radius) {
        return $this->p['v'] * $radius + $this->p['s'] * expm1($this->p['d'] * $radius);
    }

    /** Bounded bisection avoids Lambert W overflow and handles S=0 or D=0. */
    private function radialDistance($angle) {
        if ($angle > $this->radialAngle($this->radiusLimit) + 1e-12) return null;
        $low = 0.0;
        $high = $this->radiusLimit;
        for ($i = 0; $i < 55; $i++) {
            $middle = ($low + $high) / 2;
            if ($this->radialAngle($middle) < $angle) $low = $middle;
            else $high = $middle;
        }
        return ($low + $high) / 2;
    }

    private static function clamp($value) {
        return max(-1, min(1, $value));
    }

    public function pixelToHorizontal($x, $y) {
        $p = $this->p;
        $theta = $p['a0'] + atan2($y - $p['yo'], $x - $p['xo']);
        $radius = hypot($x - $p['xo'], $y - $p['yo']) * $this->asymmetry($theta);
        $u = $this->radialAngle($radius);
        $b = $theta - $this->orientation;
        $e = $this->tilt;
        $azimuth = $this->orientation + atan2(sin($b) * sin($u),
            cos($b) * sin($u) * cos($e) + cos($u) * sin($e));
        $zd = acos(self::clamp(cos($u) * cos($e) - cos($b) * sin($u) * sin($e)));
        return array('azimuth' => self::wrap($azimuth), 'altitude' => M_PI / 2 - $zd);
    }

    /** North=0, East=pi/2; return null for below-horizon or unreachable points. */
    public function horizontalToPixel($azimuth, $altitude) {
        if (!is_finite($azimuth) || !is_finite($altitude) || $altitude < 0 || $altitude > M_PI / 2) return null;
        $zd = M_PI / 2 - $altitude;
        $e = $this->tilt;
        $a = $azimuth - $this->orientation;
        $u = acos(self::clamp(cos($zd) * cos($e) + cos($a) * sin($zd) * sin($e)));
        $b = atan2(sin($a) * sin($zd), cos($a) * sin($zd) * cos($e) - cos($zd) * sin($e));
        $radius = $this->radialDistance($u);
        if ($radius === null) return null;
        $theta = $b + $this->orientation;
        $radius /= $this->asymmetry($theta);
        return array($this->p['xo'] + $radius * cos($theta - $this->p['a0']),
            $this->p['yo'] + $radius * sin($theta - $this->p['a0']));
    }

    public static function wrap($angle) {
        $angle = fmod($angle, 2 * M_PI);
        return $angle < 0 ? $angle + 2 * M_PI : $angle;
    }

    /** Geometric equatorial coordinates of date; longitude is east-positive. */
    public static function equatorialToHorizontal($ra, $dec, $latitude, $siderealTime) {
        $hourAngle = $siderealTime - $ra;
        $east = -cos($dec) * sin($hourAngle);
        $north = sin($dec) * cos($latitude) - cos($dec) * cos($hourAngle) * sin($latitude);
        $up = sin($dec) * sin($latitude) + cos($dec) * cos($hourAngle) * cos($latitude);
        return array('azimuth' => self::wrap(atan2($east, $north)),
            'altitude' => asin(self::clamp($up)));
    }

    public static function siderealTime($unixTime, $longitudeDegrees) {
        $jd = $unixTime / 86400 + 2440587.5;
        $t = ($jd - 2451545.0) / 36525;
        $degrees = 280.46061837 + 360.98564736629 * ($jd - 2451545.0)
            + 0.000387933 * $t * $t - $t * $t * $t / 38710000 + $longitudeDegrees;
        return self::wrap(deg2rad(fmod($degrees, 360)));
    }

    /** Inverse IDL ROTATE followed by fitspng's bottom-left -> top-left flip. */
    public static function calibrationToPng($x, $y, $width, $height, $rotation) {
        switch ($rotation) {
            case 0: return array($x, $height - 1 - $y);
            case 1: return array($y, $x);
            case 2: return array($width - 1 - $x, $y);
            case 3: return array($width - 1 - $y, $height - 1 - $x);
            case 4: return array($y, $height - 1 - $x);
            case 5: return array($width - 1 - $x, $height - 1 - $y);
            case 6: return array($width - 1 - $y, $x);
            case 7: return array($x, $y);
        }
        throw new InvalidArgumentException('Rotazione IDL non valida');
    }
}
