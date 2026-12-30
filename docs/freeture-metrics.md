# Metriche della configurazione Freeture

In **Manutenzione**, gli amministratori possono premere **Genera metriche
Freeture** per creare nella web root (`/var/www/html/` nel container):

- `freeture_config.prom`: impostazioni numeriche e booleane come
  `freeture_config_value{key="ACQ_FPS"}` e stringhe come
  `freeture_config_info{key="STATION_CODE",value="ITLO06"} 1`.
  `freeture_config_modified_timestamp_seconds` contiene il timestamp Unix
  dell'ultima modifica del file `configuration.cfg`, non della generazione.
- `freeture_mask.prom`: abilitazione, presenza e leggibilita della maschera
  indicata da `ACQ_MASK_PATH`, hash SHA-256, dimensione in byte, ultima modifica
  come timestamp Unix e dimensioni immagine in pixel, se riconoscibili.
  Per un percorso relativo, la base e la cartella di `configuration.cfg`.
  Il contenuto binario non viene esportato.

I file vengono rigenerati dopo il salvataggio dei parametri, il caricamento
di una configurazione, il caricamento della maschera, le modifiche della
schedulazione e il salvataggio della calibrazione mensile dall'interfaccia.
La generazione manuale non modifica la configurazione e non riavvia Freeture.
Modifiche esterne all'interfaccia richiedono una rigenerazione manuale.

Le impostazioni `MAIL_*`, le chiavi riconoscibili come credenziali e gli URL
con credenziali sono esclusi. Le altre stringhe possono essere visibili ai
lettori delle metriche: non inserire segreti nei campi descrittivi.

La web root deve essere scrivibile dall'utente PHP/Apache. I file `.prom`
sono pubblicati con permessi `0644` tramite sostituzione atomica, dopo aver
preparato entrambi i contenuti. Un lock serializza le generazioni concorrenti.
In caso di errore nel monitoraggio, il salvataggio della configurazione resta
valido e l'errore viene registrato nel log PHP con prefisso `[Freeture metrics]`.
Il pulsante manuale mostra gli errori nell'interfaccia.

I due `.prom`, il lock e i file temporanei sono ignorati da Git e protetti
anche dalla pulizia `git clean -fdx` della funzione di aggiornamento Webmin.
Non vengono creati collegamenti simbolici ne modificati servizi o collector:
i collegamenti nella cartella gia letta da `node_exporter` sono a cura
dell'amministratore. Il destinatario del collegamento deve essere raggiungibile
dal nodo host (per esempio attraverso la cartella che contiene la web root).
