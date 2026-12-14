"""Build compact offline catalogs from locally downloaded, pinned source files.

Usage: python tools/build_sky_catalog.py SOURCE_DIRECTORY
No network access is performed. See data/sky/README.md for provenance/licences.
"""
import csv
import hashlib
import json
import math
import shutil
import sys
from pathlib import Path

source = Path(sys.argv[1])
output = Path(__file__).resolve().parents[1] / 'data' / 'sky'
output.mkdir(parents=True, exist_ok=True)

def load(name):
    return json.loads((source / name).read_text(encoding='utf-8'))

def write(name, data):
    (output / name).write_text(json.dumps(data, ensure_ascii=False, separators=(',', ':'), allow_nan=False) + '\n', encoding='utf-8')

stars = []
with (source / 'hyg-hyg-CURRENT-hygdata_v41.csv').open(encoding='utf-8') as file:
    for row in csv.DictReader(file):
        if row['id'] == '0' or not row['proper'] or float(row['mag']) > 4.5:
            continue
        stars.append(dict(id='HIP' + row['hip'] if row['hip'] else 'HYG' + row['id'], name=row['proper'],
            ra=round(float(row['ra']) * 15, 6), dec=round(float(row['dec']), 6), mag=float(row['mag']),
            pm_ra=round(math.degrees(float(row['pmrarad'] or 0)), 10),
            pm_dec=round(math.degrees(float(row['pmdecrad'] or 0)), 10)))
stars.sort(key=lambda row: row['mag'])
write('stars.json', stars)

def angle(value, hours=False):
    sign = -1 if value.startswith('-') else 1
    parts = [float(p) for p in value.lstrip('+-').split(':')]
    return round(sign * (parts[0] + parts[1] / 60 + parts[2] / 3600) * (15 if hours else 1), 6)

italian = {'M31': 'Galassia di Andromeda', 'M42': 'Nebulosa di Orione', 'M45': 'Pleiadi',
           'M44': 'Presepe', 'M8': 'Nebulosa Laguna', 'M20': 'Nebulosa Trifida', 'M13': 'Ammasso di Ercole',
           'M27': 'Nebulosa Manubrio', 'M57': 'Nebulosa Anello', 'M33': 'Galassia del Triangolo'}
dsos = []
for name in ['openngc-database_files-NGC.csv', 'openngc-database_files-addendum.csv']:
    with (source / name).open(encoding='utf-8') as file:
        for row in csv.DictReader(file, delimiter=';'):
            if not row.get('RA') or not row.get('Dec') or row['Type'] not in ['G', 'OCl', 'GCl', 'Cl+N', 'HII', 'Neb', 'EmN', 'RfN', 'SNR', 'PN', '*Ass']:
                continue
            magnitude = float(row['V-Mag']) if row.get('V-Mag') else None
            ident = 'M' + str(int(row['M'])) if row.get('M') else row['Name']
            if magnitude is None or magnitude > 8.5 or (not row.get('M') and (magnitude > 6 or not row.get('Common names'))):
                continue
            dsos.append(dict(id=ident, name=row.get('Common names', '').split(',')[0], name_it=italian.get(ident, ''),
                type=row['Type'], ra=angle(row['RA'], True), dec=angle(row['Dec']), mag=magnitude))
dsos.sort(key=lambda row: row['mag'])
write('deep-sky.json', dsos)

names = {f['id']: f for f in load('data-constellations.json')['features']}
constellations = []
for item in load('data-constellations.lines.json')['features']:
    label = names[item['id']]
    constellations.append(dict(id=item['id'], name=label['properties']['name'],
        name_it=label['properties'].get('it', '').replace('\u2005', ' '),
        center=label['geometry']['coordinates'], lines=item['geometry']['coordinates']))
write('constellations.json', constellations)

showers = []
with (source / 'rms-established_showers.csv').open(encoding='utf-8') as file:
    for line in file:
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        fields = [v.strip() for v in line.split('|')]
        try:
            numbers = [float(v) for v in fields[3:10]]
        except ValueError:
            continue  # No invented activity window/drift for incomplete entries.
        if not all(math.isfinite(v) for v in numbers):
            continue
        showers.append(dict(iau=int(fields[0]), code=fields[1], name=fields[2],
            start=numbers[0], peak=numbers[1], end=numbers[2], ra=numbers[3], dra=numbers[4],
            dec=numbers[5], ddec=numbers[6], reference=fields[12]))
write('meteor-showers.json', showers)

shutil.copyfile(source / 'LICENSE', output / 'LICENSE-d3-celestial.txt')
shutil.copyfile(source / 'openngc-LICENSES-CC-BY-SA-4.0.txt', output / 'LICENSE-CC-BY-SA-4.0.txt')
shutil.copyfile(source / 'rms-LICENSE', output / 'LICENSE-RMS-GPL-3.0.txt')
inputs = ['hyg-hyg-CURRENT-hygdata_v41.csv', 'openngc-database_files-NGC.csv', 'openngc-database_files-addendum.csv',
          'data-constellations.json', 'data-constellations.lines.json', 'rms-established_showers.csv']
write('manifest.json', dict(frame='J2000', downloaded='2026-12-14',
    revisions={name: (source / (name + '-revision.txt')).read_text().strip() for name in ['hyg', 'openngc', 'd3', 'rms']},
    inputs={name: hashlib.sha256((source / name).read_bytes()).hexdigest() for name in inputs},
    counts=dict(stars=len(stars), deep_sky=len(dsos), constellations=len(constellations), showers=len(showers))))
print('Offline catalog:', len(stars), 'stars,', len(dsos), 'DSOs,', len(constellations), 'constellations,', len(showers), 'showers')
