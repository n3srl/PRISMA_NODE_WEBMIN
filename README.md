# PRISMA_NODE_WEBMIN

## Offline sky annotations

Settings provides independent switches for named stars, galaxies/nebulae/clusters,
constellation figures/names and seasonal meteor-shower radiants on Capture,
Stack and Detection previews. Catalogs and licence notices are bundled under
`data/sky`; rendering needs no online catalog or API key. See
[preview overlays](docs/preview-overlays.md) for coordinates, limitations and tests.

## Monthly calibration import

In Station, **IMPORTA DA GRAFANA** imports and saves the latest monthly solution
after overwrite confirmation. The station code comes from Freeture's
`STATION_CODE` (or `DATA_PATH` for older configurations). Manual editing remains
available; the locally saved FITS rotation is preserved during import.

The PHP server queries `http://monitoring.prisma.inaf:3000` using the station's
Grafana account. Server environment overrides are `WEBMIN_GRAFANA_URL`,
`WEBMIN_GRAFANA_USER`, `WEBMIN_GRAFANA_PASSWORD` and
`WEBMIN_GRAFANA_DATASOURCE_UID`. Credentials are never sent to the browser or
saved in the calibration. Missing or invalid remote data leaves the saved
calibration unchanged.

If the standard hostname cannot be resolved on the node, the Grafana request
retries using VPN IP `10.8.0.3`, keeping the original HTTP Host header. An
explicit `WEBMIN_GRAFANA_IP` overrides this fallback (also for a custom URL).
Authentication, TLS and connection failures do not trigger a DNS fallback.

## Source updates and media settings permissions

After the Git reset, cleanup and fast-forward update, Webmin restores ownership
of `/var/www/html/info-media/info_media.json` to Apache's user/group inside
`prisma-orma` (from `/etc/apache2/envvars`, default `www-data:www-data`), sets
mode `0644`, and verifies read/write access as that user. The update reports an
error if this repair fails. It does not recursively change source permissions.

Ultima immagine Home, incluse le acquisizioni schedulate:
[comportamento e test](docs/home-last-image.md).

Aggiornamento Webmin dalla Manutenzione, versione v1.7.0:
[procedura, effetti della pulizia e test](docs/webmin-source-update.md).

Rosa dei venti e griglia RA/Dec per Capture, Stack e Detection:
[configurazione, formule verificate e test](docs/preview-overlays.md).

## Anteprime FITS

`service/FitsPreviewConverter.php` gestisce le anteprime di Scheduled, Capture,
Stack e Detection, inclusi i fotogrammi dei video. Dipendenze runtime: PHP >= 7.4
con `proc_open` abilitato, `fitspng 1.4`, ImageMagick (`composite`, `convert`) e,
per i video, il gia previsto `ffmpeg`. Non servono Python, astropy o estensioni FITS
per PHP. `tmp-media/` deve essere scrivibile dall'utente del server web.

Su immagini uniformi o con distribuzione degenere, fitspng puo stimare `sense=0`:
il tone mapping divide per zero e puo produrre una PNG nera pur terminando con
successo. Il convertitore esegue `fitspng -v`, controlla codice di uscita e PNG,
e mantiene l'autocontrasto originale quando `thresh` e `sense` sono finiti e il
divisore e positivo. Se i parametri mancano o sono invalidi, usa
`-f linear -fl 0,<riferimento fisico>` (il secondo parametro e un divisore,
non l'estremo superiore di un intervallo generico).

Il riferimento e `SATURATE`, poi `DATAMAX`, se numerici, positivi e rappresentabili
dal convertitore. Questi valori sono gia in unita fisiche: non si applica BZERO
una seconda volta. Senza riferimenti validi, per i formati interi si usa il massimo
rappresentabile trasformato da `BZERO + BSCALE * valore_memorizzato` (BZERO e BSCALE
mancanti valgono rispettivamente 0 e 1). Questo e un limite di memorizzazione,
non una stima della profondita del sensore: senza SATURATE non si puo ricostruire
il massimo nominale MONO12 dal solo BITPIX=16. Per FITS floating point privi di
riferimento si usa `max(1, mediana)`; se neppure questo e determinabile si segnala
un errore. I pixel fisici continuano a essere letti e scalati da CFITSIO/fitspng.

Il nero fisico resta zero. Per ITLO11 il riferimento e 4095: un'immagine uniforme
a 4094 diventa bianca. Un livello fisico al 50% produce circa 188/255 nella PNG,
perche fitspng applica anche la codifica sRGB. BITPIX=8 usa esplicitamente la scala
fisica: fitspng 1.4 salta la stima automatica su quel formato e il divisore predefinito
unitario altrimenti taglierebbe al bianco anche valori intermedi.

Ogni operazione possiede una directory temporanea casuale, eliminata in `finally`.
Anche `itt.dat`, scritto da `fitspng -v` nella directory corrente, resta in quella
directory. I comandi ricevono array di argomenti senza shell. Watermark e nome
del FITS restano nell'anteprima. Gli errori iniziano con `Anteprima FITS:`, i dettagli
del convertitore vanno nel log PHP; le liste DataTables restituiscono `sError`
con righe vuote, senza riciclare PNG precedenti. I video usano fotogrammi numerati
e temporanei per richiesta; la cancellazione e cooperativa tra fotogrammi e non
esegue `killall` su convertitori di altre richieste.

### Verifica

```sh
php tests/fits_preview_test.php
php tests/monthly_astrometry_test.php
```

La suite FITS genera fixture temporanee e verifica i pixel PNG per immagini nere,
quasi sature, intermedie, notturne e non uniformi con normalizzazione degenere;
copre BITPIX 8/16/32/64/-32/-64, BZERO, BSCALE anche negativo, metadati mancanti
o invalidi, errori dei tre convertitori, input inesistenti/troncati/non FITS,
watermark, nome file, argomenti con spazi e metacaratteri, quattro richieste
contemporanee e pulizia dei soli temporanei posseduti. Gli hash delle fixture
confermano che gli originali non cambiano.

Opzioni per verifiche aggiuntive, senza modificare i file indicati:

```sh
# Copia locale del caso ITLO11 specifico: verifica 1324x1324 e tutti i pixel a 255.
FITS_PREVIEW_SAMPLE=/percorso/ITLO11_20261214T101145.660_UT-0.fit php tests/fits_preview_test.php
# Richiede fitspng e ffmpeg nel PATH: genera e decodifica un video di tre fotogrammi.
FITS_PREVIEW_TEST_VIDEO=1 php tests/fits_preview_test.php
```

Per test con eseguibili fuori dal PATH usare `FITSPNG_BINARY`; per ImageMagick 7
su Windows impostare `IMAGEMAGICK_BINARY` al percorso di `magick.exe`. Queste
variabili sono opzioni della suite di test, non della configurazione della camera.
