# Offline astronomy sources

Unmodified PHP sources from [andrmoel/astronomy-bundle-php](https://github.com/andrmoel/astronomy-bundle-php),
revision `71c3d14355d5c1d65f1b8520b8209c53cb7187f9`, MIT license (included).
The upstream `src/` is included without `Resources/` (unrelated eclipse catalogues).
Production does not download data or install Composer packages.

Webmin uses only the coordinate and VSOP87/Meeus calculations through
`service/SolarSystem.php`. Other library features, notably eclipse resources,
are not exposed or supported by Webmin. PHP 7.4 compatible.

The adapter supplies TT for orbital calculations, UT for Earth rotation, and
subtracts the WGS84 station vector to obtain topocentric coordinates, including
lunar parallax. It does not use the library's geocentric horizontal shortcut.
No refraction is applied. Offline reference tests compare the results with
independent Astronomy Engine coordinates at multiple epochs and locations.
