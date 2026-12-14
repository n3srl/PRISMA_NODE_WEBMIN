# Ultima immagine nella Home

La Home confronta le ultime anteprime di Stack, Capture e acquisizioni schedulate
e mostra quella con data/ora UTC piu recente. A parita di secondo conserva la
priorita Stack, Capture, Scheduled. Il confronto non usa il fuso orario del browser.

Ogni richiesta ha un timeout di 30 secondi. Una sorgente assente o in errore non
impedisce di mostrare le altre; se nessuna e disponibile si elimina l'anteprima
precedente. Risposte con esito negativo, date non valide o anteprima PNG assente
non partecipano al confronto. Le risposte di caricamenti precedenti non possono
sovrascrivere quello corrente.

La pagina include la data di modifica di `home.js` nell'URL per invalidare la cache.

Verifica senza server o dipendenze npm:

```sh
node tests/home_last_image_test.js
```

Il test esegue il codice Home con risposte AJAX controllate: ordine di completamento,
schedulate piu recenti, cambio giorno, parita, errori, date non valide, eliminazione
della vecchia anteprima e caricamenti sovrapposti.
