<?php
require_once __DIR__ . '/AstrometricProjection.php';

/** Small bundled catalogs: no HTTP requests or database required at runtime. */
class SkyCatalog {
    public static function load($kind) {
        static $cache = array();
        if (!in_array($kind, array('stars', 'deep-sky', 'constellations', 'meteor-showers'), true)) {
            throw new InvalidArgumentException('Catalogo astronomico non valido');
        }
        if (!isset($cache[$kind])) {
            $contents = @file_get_contents(__DIR__ . '/../data/sky/' . $kind . '.json');
            $data = $contents === false ? null : json_decode($contents, true);
            if (!is_array($data)) {
                error_log('Offline sky catalog unavailable: ' . $kind);
                $data = array();
            }
            $cache[$kind] = $data;
        }
        return $cache[$kind];
    }

    /** IAU 1976 mean precession J2000 <-> date (Meeus, Astronomical Algorithms). */
    public static function precess($ra, $dec, $time, $inverse = false) {
        $t = ($time / 86400 + 2440587.5 - 2451545.0) / 36525;
        $zeta = deg2rad((2306.2181 * $t + .30188 * $t * $t + .017998 * $t * $t * $t) / 3600);
        $z = deg2rad((2306.2181 * $t + 1.09468 * $t * $t + .018203 * $t * $t * $t) / 3600);
        $theta = deg2rad((2004.3109 * $t - .42665 * $t * $t - .041833 * $t * $t * $t) / 3600);
        if ($inverse) {
            $a = cos($dec) * sin($ra - $z);
            $b = cos($theta) * cos($dec) * cos($ra - $z) + sin($theta) * sin($dec);
            $c = -sin($theta) * cos($dec) * cos($ra - $z) + cos($theta) * sin($dec);
            $ra = atan2($a, $b) - $zeta;
        } else {
            $a = cos($dec) * sin($ra + $zeta);
            $b = cos($theta) * cos($dec) * cos($ra + $zeta) - sin($theta) * sin($dec);
            $c = sin($theta) * cos($dec) * cos($ra + $zeta) + cos($theta) * sin($dec);
            $ra = atan2($a, $b) + $z;
        }
        return array(AstrometricProjection::wrap($ra), asin(max(-1, min(1, $c))));
    }

    /** Catalog proper motions are degrees/year, already corrected for cos(dec). */
    public static function ofDate(array $object, $time) {
        $years = ($time - 946728000) / (86400 * 365.25);
        return self::precess(deg2rad($object['ra'] + ($object['pm_ra'] ?? 0) * $years),
            deg2rad(max(-90, min(90, $object['dec'] + ($object['pm_dec'] ?? 0) * $years))), $time);
    }

    /** Geometric solar longitude in the J2000 ecliptic; ~0.02 deg in 2000-2050. */
    public static function solarLongitude($time) {
        $t = ($time / 86400 + 2440587.5 - 2451545.0) / 36525;
        $mean = deg2rad(fmod(280.46646 + 36000.76983 * $t + .0003032 * $t * $t, 360));
        $anomaly = deg2rad(fmod(357.52911 + 35999.05029 * $t - .0001537 * $t * $t, 360));
        $center = deg2rad((1.914602 - .004817 * $t - .000014 * $t * $t) * sin($anomaly)
            + (.019993 - .000101 * $t) * sin(2 * $anomaly) + .000289 * sin(3 * $anomaly));
        $lon = $mean + $center;
        $obliquity = deg2rad(23.439291 - .013004167 * $t);
        $equatorial = self::precess(atan2(cos($obliquity) * sin($lon), cos($lon)),
            asin(sin($obliquity) * sin($lon)), $time, true);
        $ra = $equatorial[0]; $dec = $equatorial[1];
        $epsilon = deg2rad(23.439291);
        return rad2deg(AstrometricProjection::wrap(atan2(sin($ra) * cos($dec) * cos($epsilon)
            + sin($dec) * sin($epsilon), cos($ra) * cos($dec))));
    }

    /** Activity and drift follow the RMS table, per degree of solar longitude. */
    public static function activeShowers($time, $catalog = null) {
        $longitude = self::solarLongitude($time);
        $showers = array();
        foreach ($catalog ?? self::load('meteor-showers') as $shower) {
            $span = fmod($shower['end'] - $shower['start'] + 360, 360);
            $elapsed = fmod($longitude - $shower['start'] + 360, 360);
            if ($elapsed > $span) continue;
            $delta = fmod($longitude - $shower['peak'] + 540, 360) - 180;
            $shower['ra'] = fmod($shower['ra'] + $delta * $shower['dra'] + 360, 360);
            $shower['dec'] += $delta * $shower['ddec'];
            if (abs($shower['dec']) <= 90) $showers[] = $shower;
        }
        $major = array('GEM', 'PER', 'QUA', 'ORI', 'LEO', 'ETA', 'SDA', 'LYR', 'DRA', 'URS', 'NTA', 'STA');
        usort($showers, function ($a, $b) use ($major) {
            $pa = array_search($a['code'], $major, true);
            $pb = array_search($b['code'], $major, true);
            return ($pa === false ? 100 : $pa) <=> ($pb === false ? 100 : $pb);
        });
        return $showers;
    }

    /** Great-circle samples in J2000 degrees, including the 0/360 RA seam. */
    public static function arc(array $from, array $to) {
        $vector = function ($p) { return array(cos(deg2rad($p[1])) * cos(deg2rad($p[0])),
            cos(deg2rad($p[1])) * sin(deg2rad($p[0])), sin(deg2rad($p[1]))); };
        $a = $vector($from); $b = $vector($to);
        $angle = acos(max(-1, min(1, $a[0] * $b[0] + $a[1] * $b[1] + $a[2] * $b[2])));
        $steps = max(1, (int) ceil(rad2deg($angle) / 2));
        if ($angle > M_PI - 1e-6) return array();
        $points = array();
        for ($i = 0; $i <= $steps; $i++) {
            $t = $i / $steps;
            $wa = $angle < 1e-8 ? 1 - $t : sin((1 - $t) * $angle) / sin($angle);
            $wb = $angle < 1e-8 ? $t : sin($t * $angle) / sin($angle);
            $x = $wa * $a[0] + $wb * $b[0]; $y = $wa * $a[1] + $wb * $b[1]; $z = $wa * $a[2] + $wb * $b[2];
            $points[] = array(rad2deg(atan2($y, $x)), rad2deg(atan2($z, hypot($x, $y))));
        }
        return $points;
    }
}
