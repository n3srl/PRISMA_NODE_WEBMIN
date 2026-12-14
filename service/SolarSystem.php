<?php
require_once __DIR__ . '/AstrometricProjection.php';

// Fixed namespace and local files only. No Composer installation/network needed on a node.
spl_autoload_register(function ($class) {
    $prefix = 'Andrmoel\\AstronomyBundle\\';
    if (strpos($class, $prefix) !== 0) return;
    $relative = substr($class, strlen($prefix));
    if (!preg_match('/^[A-Za-z0-9_\\\\]+$/D', $relative)) return;
    $path = __DIR__ . '/../vendor/astronomy-bundle/src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) require_once $path;
});

/** Offline apparent, topocentric centres; no refraction or image/source mutation. */
class SolarSystem {
    public static function positions($time, $latitude, $longitude, $elevation = 0) {
        foreach (array($time, $latitude, $longitude, $elevation) as $value) {
            if (!is_numeric($value) || !is_finite((float) $value)) throw new InvalidArgumentException('Dati effemeridi non validi');
        }
        $year = (int) gmdate('Y', (int) $time);
        if ($year < 1900 || $year > 2100 || abs($latitude) > 90 || abs($longitude) > 180
            || $elevation < -500 || $elevation > 10000) throw new InvalidArgumentException('Dati fuori intervallo effemeridi (1900-2100)');
        $jd = $time / 86400 + 2440587.5;
        $deltaT = \Andrmoel\AstronomyBundle\Calculations\TimeCalc::getDeltaT($year, (int) gmdate('n', (int) $time));
        $toi = \Andrmoel\AstronomyBundle\TimeOfInterest::createFromJulianDay($jd + $deltaT / 86400);
        // Rotation uses UT (UTC as UT1), orbital positions use TT. Apparent RA needs GAST.
        $sidereal = deg2rad(\Andrmoel\AstronomyBundle\Calculations\TimeCalc::getGreenwichApparentSiderealTime(($jd - 2451545) / 36525) + $longitude);
        $lat = deg2rad($latitude);
        $u = atan2(.99664719 * sin($lat), cos($lat));
        $rhoXY = cos($u) + $elevation / 6378140 * cos($lat);
        $rhoZ = .99664719 * sin($u) + $elevation / 6378140 * sin($lat);
        $earthRadiusAu = 6378.14 / 149597870.7;
        $result = array();
        foreach (array('Sun' => 'Sole', 'Moon' => 'Luna', 'Mercury' => 'Mercurio', 'Venus' => 'Venere',
            'Mars' => 'Marte', 'Jupiter' => 'Giove', 'Saturn' => 'Saturno', 'Uranus' => 'Urano', 'Neptune' => 'Nettuno') as $id => $name) {
            $class = 'Andrmoel\\AstronomyBundle\\AstronomicalObjects\\' . (in_array($id, array('Sun', 'Moon'), true) ? '' : 'Planets\\') . $id;
            $body = $class::create($toi);
            $coordinates = $body->getGeocentricEquatorialSphericalCoordinates();
            $ra = deg2rad($coordinates->getRightAscension());
            $dec = deg2rad($coordinates->getDeclination());
            $distance = $coordinates->getRadiusVector();
            // Subtract WGS84 observer vector in the same apparent equatorial frame.
            $x = $distance * cos($dec) * cos($ra) - $earthRadiusAu * $rhoXY * cos($sidereal);
            $y = $distance * cos($dec) * sin($ra) - $earthRadiusAu * $rhoXY * sin($sidereal);
            $z = $distance * sin($dec) - $earthRadiusAu * $rhoZ;
            $horizontal = AstrometricProjection::equatorialToHorizontal(atan2($y, $x), atan2($z, hypot($x, $y)), $lat, $sidereal);
            $result[] = array_merge(array('id' => $id, 'name' => $name), $horizontal);
        }
        return $result;
    }
}
