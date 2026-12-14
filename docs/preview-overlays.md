# Overlay astrometrici delle anteprime

Le preferenze di `info-media/info_media.json` controllano separatamente gli overlay:
`previewCompass` (rosa), `previewEquatorialGrid` (griglia RA/Dec), `previewStarNames`
(stelle), `previewDeepSkyNames` (galassie/nebulose/ammassi), `previewConstellations`
(figure e nomi), `previewMeteorRadiants` (radianti degli sciami) e
`previewSolarSystem` (Sole, Luna e pianeti).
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
Se e salvata una soluzione singola, viene applicata anche alle immagini precedenti
alla sua data. Con uno storico sincronizzato viene scelta localmente la soluzione
del periodo dell'immagine, come descritto sotto. Non esiste un blocco temporale
delle anteprime. La posizione di griglia, stelle, sciami,
Sole, Luna e pianeti continua a dipendere dall'istante del FITS, non da tali date.
Senza calibrazione valida, con camera diversa,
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

### Sole, Luna e pianeti offline

L'interruttore separato `previewSolarSystem`, disabilitato se assente, mostra i
centri topocentrici previsti di Sole, Luna, Mercurio, Venere, Marte, Giove,
Saturno, Urano e Nettuno. Le etichette arancioni sono posizioni calcolate, non
identificazioni di sorgenti misurate. Oggetti sotto l'orizzonte o fuori campo
sono omessi; i nomi rispettano le collisioni degli altri overlay.

Il codice e i coefficienti VSOP87/Meeus sono locali in
`vendor/astronomy-bundle`, con licenza MIT e revisione fissata nel README.
Il calcolo usa data UTC e meta esposizione del FITS, latitudine/longitudine
`SITELAT`/`SITELONG` e quota `SITEELEV` in metri. Senza questi metadati il livello
e omesso; non si inventano posizione, quota o data corrente. Intervallo
supportato: 1900-2100. UTC approssima UT1; Delta-T e stimato per le effemeridi TT.
Le coordinate apparenti includono nutazione e parallasse dell'osservatore
WGS84, particolarmente importante per la Luna; non si applica rifrazione.
Griglia e cataloghi fissi mantengono le proprie convenzioni descritte sopra.

`tests/solar_system_test.php` confronta tutti i corpi con valori indipendenti
di Astronomy Engine a quattro epoche/posizioni, con tolleranza 0.05 gradi,
e verifica Sole/Luna di giorno, esclusione dei corpi sotto l'orizzonte,
metadati mancanti e indipendenza dell'interruttore. L'hash della sorgente FITS
e controllato anche nella suite dei cataloghi, con tutti gli overlay attivi.
Il nuovo livello passa sempre dalla stessa composizione PNG/SVG temporanea:
nessuna apertura in scrittura, rotazione o modifica dei FITS originali.

### Soluzione usata dalla pipeline IDL

Verifica dei sorgenti locali `D:/RepositoryGITLAB/prisma-idl`:

- `functions/configuration/config_path_filename.pro` indica il file globale
  `/astrometry/workspace/settings/configuration.ini`;
- `get_config.pro` legge fra gli altri `dir_configurations` e `dir_solutions`;
- `get_par.pro` e `camera_par.pro` selezionano il `.ini` della camera valido per
  la data dell'evento, contenente geometria FITS, rotazione e impostazioni;
- `event/detection_astrometry.pro:668` chiama invece
  `get_solution(par, julian_date[0])` per i coefficienti effettivamente applicati;
- `get_solution.pro` cerca cartelle `CAMERA_AAAAMM` e `CAMERA_AAAAMMGG` in
  `dir_solutions/CAMERA`, ordina le date e usa l'ultima non successiva al target
  secondo `target_jd` e `value_locate`. Se il target precede tutte le soluzioni,
  IDL sceglie la prima. Non equivale necessariamente al mese dell'immagine;
- `detection_astrometry.pro:789` registra `solution = CARTELLA` nel report.

La sezione Stazione permette di incollare il valore dopo `solution =` e
importare quella camera/data tramite Grafana. Riferimenti a sei cifre interrogano
`monthly_astrometric_calibration.month_start`; quelli a otto interrogano
`daily_astrometric_calibration.day_code`. Il giorno 00 resta distinto dal giorno
di calendario, evitando ambiguita di `observed_on`. Righe multiple, camera/data
errate e coefficienti incompleti vengono rifiutati.

Come richiesto, solo se la query del riferimento non restituisce righe si usa
l'ultima mensile disponibile della stessa camera. Il ripiego e mostrato a video
e conservato come `fallback_from_reference` nel commento JSON Freeture. Errori
di rete/autenticazione/query non attivano il ripiego e non cambiano la config.
Il riferimento preciso e conservato come `solution_reference`/`solution_date`
quando presente; una modifica manuale dal form rimuove questa provenienza.
L'importazione di una detection sostituisce l'eventuale storico con quella
soluzione singola; la conferma informa della sovrascrittura.

Limite verificato: `camera.configurations` e `camera.solutions` nel datasource
contengono riferimenti a file, non il testo del `.ini` o del file soluzione.
Per ITLO06, alla verifica del 14 dicembre 2026, i riferimenti alle soluzioni
arrivavano a ottobre 2025, mentre le righe mensili arrivavano a novembre 2026.
Per questo non si presenta il catalogo dei percorsi come prova della configurazione
in uso: il report della detection e il riferimento effettivo, e i coefficienti
importati sono quelli indicizzati per quella data nel database (non un confronto
byte per byte col file IDL). Rotazione e geometria non sono importabili da quei
soli percorsi e rimangono configurabili a mano.

### Sincronizzazione dello storico locale

Il pulsante **SINCRONIZZA SOLUZIONI DA GRAFANA** legge l'indice `camera.solutions`
per il codice stazione salvato in Freeture. I riferimenti sono ricavati dai percorsi
dei file `CAMERA_AAAAMM[GG]_astro_solution.txt`, senza scaricare o eseguire quei file.
Una seconda query SQL recupera tutti i coefficienti delle sole soluzioni indicizzate
dalle tabelle mensili/giornaliere, in un'unica risposta. Non si aggiungono mesi
presenti nella tabella delle calibrazioni ma assenti nell'indice delle soluzioni.

Modello, coefficienti, qualita, riferimenti, date e rotazione vengono conservati
nello stesso commento JSON `WEBMIN_MONTHLY_ASTROMETRY` del file di configurazione
Freeture. Il campo `history` contiene le soluzioni ordinate per data; i campi
principali mostrati nel form corrispondono alla piu recente. Non serve un database
locale. L'interfaccia mostra numero, intervallo delle date ed elenco dei riferimenti.

Le preview di Capture, Stack e Detection leggono **soltanto la configurazione
locale**: non chiamano Grafana, non aggiornano lo storico e non richiedono rete.
La selezione usa la data UTC del FITS (con la gestione di tempo/esposizione gia
descritta): ogni soluzione vale dalla propria data, inclusa, fino alla successiva,
esclusa. Nei mesi mancanti resta quella precedente; dopo l'ultima resta l'ultima.
Prima della prima soluzione si usa la prima disponibile, coerentemente al ripiego
del selettore IDL. Il giorno 00 conserva la propria identita e decorre dall'ultimo
giorno del mese precedente. Nessun campo data viene sostituito con la data della
calibrazione per calcolare stelle, griglia, radianti o corpi del Sistema Solare.

Se l'indice e vuoto/assente, si importa e salva soltanto l'ultima mensile disponibile,
applicata a tutte le immagini, come nel comportamento precedente. Se manca anche
quella, il salvataggio fallisce lasciando intatta la configurazione. Un indice
malformato, errori di rete/query, duplicati o coefficienti mancanti per un riferimento
non vuoto interrompono la sincronizzazione: non viene salvato uno storico parziale
e non viene assegnata una mensile diversa a un riferimento mancante.

Si validano al massimo 512 soluzioni, tutte della stessa stazione con date univoche;
il codice stazione e ricontrollato dentro il lock di scrittura. La rotazione FITS
locale e mantenuta in ogni soluzione. Il salvataggio manuale rimane disponibile:
con conferma sostituisce lo storico con una soluzione singola. Tutte le operazioni
preservano le altre impostazioni Freeture e non scrivono mai i FITS originali.

Verificato il 14 dicembre 2026 con configurazioni temporanee: ITTO09 sincronizza
23 soluzioni, ITLO06 20, ITSI09 6. Per la capture ITSI09 del 21 settembre 2026
viene selezionata `ITSI09_202609`. Questi conteggi riguardano l'indice archivio,
non il totale delle calibrazioni mensili prodotte.

Con PHP 7.4, fitspng 1.4 e ImageMagick installati:

```sh
php tests/media_overlay_settings_test.php
php tests/monthly_astrometry_test.php
php tests/sky_catalog_test.php
php tests/solar_system_test.php
php tests/grafana_calibration_test.php
php tests/astrometry_history_test.php
node tests/station_astrometry_import_test.js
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
