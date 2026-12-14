# Offline sky catalogs

These files are bundled with Webmin. PHP reads them locally when generating a
preview; no remote catalog request, API key, Python runtime or database is used.
The download/build date is 2026-12-14. `manifest.json` pins upstream revisions,
source SHA-256 hashes and entry counts.

| File | Source and modifications | Data licence |
| --- | --- | --- |
| `stars.json` | [HYG 4.1](https://github.com/astronexus/HYG-Database), David Nash / Astronexus. 288 named stars with V magnitude <=4.5; excludes the Sun. RA converted from hours to degrees, positions rounded to 6 decimals, proper motions from `pmrarad`/`pmdecrad` converted to degrees/year. | CC BY-SA 4.0 |
| `deep-sky.json` | [OpenNGC](https://github.com/mattiaverga/OpenNGC), Mattia Verga and contributors. 88 bright Messier/NGC/IC objects from `NGC.csv` and `addendum.csv`; selected object types, V magnitude <=8.5, named non-Messier objects <=6. Sexagesimal coordinates converted to degrees; selected Italian common names added. | CC BY-SA 4.0 |
| `constellations.json` | [d3-celestial](https://github.com/ofrohn/d3-celestial), Olaf Frohn. Line geometries and label positions/names retained; unused languages/properties removed. The 88 IAU constellations have 89 figure records because Serpens has two parts. Upstream credits the IAU and Wikipedia for constellation names and positions, with line/position edits by Olaf Frohn. | BSD-3-Clause, upstream notices retained |
| `meteor-showers.json` | [RMS established shower table](https://github.com/CroatianMeteorNetwork/RMS/blob/master/share/established_showers.csv), Global Meteor Network / RMS contributors. 53 rows with finite activity window, peak, radiant and drift; incomplete rows omitted. Retains each row's GMN/literature reference. No RMS executable source is copied. | GPL-3.0, upstream licence retained for this data derivative |

Licence texts are included alongside the catalogs. HYG and OpenNGC derivatives
remain CC BY-SA 4.0; the RMS table derivative remains GPL-3.0. These data notices
do not replace the licence terms of unrelated application files.

All input positions are equatorial J2000. Proper motions apply to the stars;
precession to the exposure date is performed at rendering time. RA and Dec in
the JSON are **degrees**, not hours or radians.

The RMS source applies the tabulated `dra`/`ddec` per degree of J2000 solar
longitude relative to the peak. These are **predicted geocentric radiants**,
not centroids measured from station detections. No zenith-attraction correction,
diurnal aberration or meteor association is performed. Activity windows describe
the annual season, not a forecast of the actual rate in a particular year.

To reproduce the files, download the source files at the revisions in the
manifest into a staging directory with the filenames listed under `inputs`.
Also include `hyg-revision.txt`, `openngc-revision.txt`, `d3-revision.txt` and
`rms-revision.txt`, containing the respective SHAs, plus the upstream licence
files named `LICENSE` (d3), `openngc-LICENSES-CC-BY-SA-4.0.txt` and `rms-LICENSE`.
Then run:

```sh
python tools/build_sky_catalog.py /path/to/staging
```

The builder has no network operations. Source fields and filters are explicit in
the script; update the download date and manifest deliberately when refreshing.
