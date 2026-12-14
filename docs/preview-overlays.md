# Overlay astrometrici delle anteprime

Le preferenze di `info-media/info_media.json` controllano separatamente gli overlay:
`previewCompass` (rosa), `previewEquatorialGrid` (griglia RA/Dec), `previewStarNames`
(stelle), `previewDeepSkyNames` (galassie/nebulose/ammassi), `previewConstellations`
(figure e nomi) e `previewMeteorRadiants` (radianti degli sciami).
Chiavi assenti significano overlay disabilitati. Capture, Stack e Detection
le rileggono a ogni anteprima; le acquisizioni Scheduled e i video restano invariati.
Le preferenze sono lette e salvate con lock sul file, conservando gli altri campi.

Il rendering comune aggiunge gli overlay prima di watermark e nome file, usando
gli stessi temporanei privati della conversione FITS. Non modifica FITS originali,
esposizioni o configurazione della camera. Non richiede IDL, GD, Python o astropy
in produzione: usa PHP 7.4 e ImageMagick gia utilizzato dalle anteprime.

## Fonte e corrispondenza dei parametri

La definizione verificata e nel repository `inaf-prisma/prisma-idl`, revisione
`f60f435e23d75ec6b1af25da607cdb826e82d587`, consultata nella copia locale
`D:/RepositoryGITLAB/prisma-idl`. File di riferimento:

- `astrometry/code/PRISMA/functions/astrometry/astro_model_info.pro`, ramo
  `proj_rotz_exp1_asym`: ordine `a0,xo,yo,xz,yz,v,s,d,j,phi`;
- `astrometry/code/PRISMA/functions/astrometry/xy2az.pro`, stesso ramo:
  `K = p[8]`, `phi = p[9]`;
- `astrometry/code/PRISMA/functions/astrometry/az2xy.pro`, proiezione inversa;
- `astrometry/code/PRISMA/calibration/calibration_image.pro` e
  `functions/fits/read_fits.pro`, rotazione delle immagini prima della calibrazione.

Quindi **j e numericamente K**, senza conversione in gradi o sostituzione con
funzioni trigonometriche. Il sorgente applica:

```text
theta = a0 + atan2(y - yo, x - xo)
r = hypot(x - xo, y - yo) * (1 + j * sin(theta - phi))
u = v*r + s*(exp(d*r) - 1)

E = a0 + atan2(yo - yz, xo - xz)
r_eps = hypot(xo - xz, yo - yz) * (1 + j * sin(E - phi))
eps = v*r_eps + s*(exp(d*r_eps) - 1)

b = theta - E
az = E + atan2(sin(b)*sin(u), cos(b)*sin(u)*cos(eps) + cos(u)*sin(eps))
zd = acos(cos(u)*cos(eps) - cos(b)*sin(u)*sin(eps))
```

La correzione asimmetrica si applica anche a `r_eps`. Ignorarla li produrrebbe
una geometria differente da PASCAL. Gli angoli sono in radianti e l'azimut parte
da Nord e cresce verso Est. L'inversa usa bisezione su un intervallo limitato,
anziche Lambert W, evitando overflow e gestendo anche `s=0` o `d=0`.
Sono supportati `proj_exp1`, `proj_rotz_exp1` e `proj_rotz_exp1_asym`.

## Coordinate e prerequisiti

La calibrazione salvata nella scheda Stazione deve corrispondere alla camera e
alla risoluzione dei FITS. `fits_rotate` memorizza la convenzione IDL ROTATE da
0 a 7. Le calibrazioni precedenti usano per compatibilita il valore 1, verificato
nelle configurazioni PRISMA della pipeline; e modificabile nella scheda Stazione.
Non viene cambiata la rotazione della camera o dei FITS.

I pixel della calibrazione IDL hanno origine in basso a sinistra. Il convertitore
annulla ROTATE e applica il ribaltamento verticale gia eseguito da fitspng per
ottenere una PNG con origine in alto a sinistra. Per ROTATE=1 questo equivale a
`x_png=y_cal, y_png=x_cal`. Non viene ruotata o ricampionata l'anteprima.
Le otto trasformazioni sono verificate con esempi della
[tabella IDL ROTATE](https://www.irya.unam.mx/computo/sites/manuales/IDL/Content/Reference%20Material/R/ROTATE.html).

La rosa mostra N, NE, E, SE, S, SW, W, NW nella geometria calibrata. La griglia
traccia RA ogni 2 ore e declinazione ogni 15 gradi. Si usa il tempo UTC del FITS
`DATE-OBS`, oppure il timestamp freeture `YYYYMMDDTHHMMSS[.ffffff]_UT` del nome
quando DATE-OBS manca, piu meta esposizione (`EXPTIME` o `EXPOSURE`, secondi).
Le coordinate `SITELAT` e `SITELONG` devono essere nel FITS, in gradi, con
longitudine positiva a Est. Non viene usato l'orologio o il fuso orario del server.
La griglia e geometrica, in coordinate equatoriali medie di data: non applica
rifrazione atmosferica, nutazione o correzioni di precisione di un catalogo J2000.

Segmenti sotto l'orizzonte, fuori dal campo o separati da discontinuita non vengono
collegati. Senza tempo/posizione validi si omette la sola griglia; la rosa resta
disponibile. Anche i cataloghi richiedono tempo e posizione validi.
Senza calibrazione valida, con camera diversa, calibrazione futura,
centri esterni all'immagine o modello non invertibile si omettono gli overlay,
con motivazione nel log PHP (`FITS overlay omitted` / `FITS RA/Dec grid omitted`).
L'immagine rimane disponibile: non viene inventato un orientamento.

## Cataloghi offline e radianti

I file locali in `data/sky` includono 288 stelle con nome (HYG 4.1, V <=4.5), 88
oggetti del cielo profondo (OpenNGC), 89 figure per le 88 costellazioni IAU
(d3-celestial; Serpens ha due parti) e 53 sciami con dati completi di attivita e
deriva (RMS/GMN). Fonti, revisioni, hash, licenze e script di ricostruzione sono
documentati in [data/sky/README.md](../data/sky/README.md). Nessun fetch di rete
avviene durante il rendering; i dati sono caricati una volta per richiesta PHP.

Le coordinate J2000 vengono precesse alle coordinate medie di data con IAU 1976;
alle stelle si applicano anche i moti propri del catalogo. Non si aggiungono
rifrazione, nutazione o aberrazione. Le linee delle costellazioni sono campionate
su archi di cerchio massimo, interrompendole sotto l'orizzonte o fuori campo.
I nomi italiani sono usati dove presenti; gli altri nomi restano quelli originali.

Le etichette sono posizioni **previste**, non riconoscimenti nell'immagine.
La magnitudine integrata di un oggetto esteso non ne garantisce la visibilita.
Per leggibilita si limitano le stelle a 60 etichette, il cielo profondo a 25
(V <=7, con priorita a M31, M42 e M45) e i radianti a 12 per immagine; i nomi
in collisione o ai bordi sono omessi. I cerchi mantengono la posizione del
catalogo, mentre il testo puo essere spostato per evitare sovrapposizioni.

I radianti geocentrici sono mostrati solo nella finestra di attivita del catalogo,
usando la longitudine solare J2000 dell'istante FITS e la deriva RA/Dec rispetto
al massimo. Il calcolo solare geometrico approssimato (Meeus) e verificato con
valori indipendenti di Astronomy Engine, con tolleranza 0.02 gradi. Le finestre
circolari gestiscono il passaggio a 0 gradi. La croce rosa e il centro del radiante
previsto: non e un centroide misurato dalle detection e non applica attrazione
zenitale o aberrazione diurna. Non predice il tasso meteorico dell'anno corrente.

## Test e diagnostica

Con PHP 7.4, fitspng 1.4 e ImageMagick installati:

```sh
php tests/media_overlay_settings_test.php
php tests/monthly_astrometry_test.php
php tests/sky_catalog_test.php
node tests/sky_settings_ui_test.js
php tests/fits_overlay_test.php
FITS_OVERLAY_TEST_API=1 php tests/fits_overlay_test.php
php tests/fits_preview_test.php
```

La suite overlay controlla vettori numerici derivati dalle equazioni IDL, inversa,
otto rotazioni, riferimento GMST J2000, UTC frazionario e meta esposizione,
preferenze indipendenti, cambiamenti immediati e pixel RGB delle PNG. Controlla
anche etichette, watermark, nome file, metadati insufficienti, calibrazioni errate,
quattro richieste concorrenti, conservazione dell'hash FITS e pulizia dei temporanei.
L'opzione API esercita direttamente Capture, Stack e Detection e verifica che
Scheduled resti invariato; richiede i comandi `fitspng`, `composite`, `convert` nel PATH.

`FITSPNG_BINARY` e `IMAGEMAGICK_BINARY` permettono alla suite di usare eseguibili
fuori dal PATH (per ImageMagick 7: percorso di `magick`).
`FITS_OVERLAY_KEEP_FIXTURES=1` conserva i file del test in una directory temporanea
casuale e ne stampa il percorso per ispezionare le PNG. Le opzioni sono della
suite, non delle impostazioni di produzione.
