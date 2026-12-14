# Aggiornamento Webmin dalla Manutenzione

La versione applicativa passa da `v1.6.0` a `v1.7.0`; la versione degli asset in
`initialize.php` passa da `5.4.3` a `5.4.4`. La release include anche l'ultima
immagine Home con acquisizioni schedulate, descritta in `home-last-image.md`.

Il pulsante Aggiorna sorgente Git invia una POST autenticata a
`/lib/manutenzione/V2/manutenzione/source/update`. Richiede livello amministratore,
token CSRF valido e conferma esplicita. Il browser disabilita i doppi clic e
mostra output ed eventuali errori come testo. Non ricarica automaticamente la pagina.

Il container web usa il collegamento SSH gia previsto dal progetto per eseguire
l'aggiornamento sull'host, come utente `prisma`, esclusivamente nella directory
`/prismadata/orma-src`. Nessun percorso, ramo o comando viene accettato dalla POST.
Dipendenze: PHP 7.4 con estensione ssh2 e chiavi SSH configurate; sull'host Git,
shell POSIX, `timeout` (coreutils) e `flock` (util-linux), oltre all'accesso al remote.

Il processo verifica la radice del repository, l'assenza di modifiche tracciate e
l'esistenza dell'upstream. Esegue `git fetch` e verifica che HEAD sia antenato
dell'upstream. Solo dopo questi controlli esegue `git clean -fdx` e
`git merge --ff-only @{upstream}`. Fetch e merge separati permettono di verificare
la versione scaricata prima della pulizia. Un ramo divergente o avanti rispetto
all'upstream viene rifiutato, senza reset o force.

**La pulizia elimina definitivamente tutti i file non tracciati e ignorati da Git
nella directory del sorgente**, comprese configurazioni e dati locali. La UI
richiede conferma di questo effetto. Tali file vanno conservati fuori dal checkout.
Un errore dopo l'inizio della pulizia non ne annulla gli effetti: non e un deploy
atomico e non offre rollback. La funzione aggiorna i sorgenti, non ricostruisce
immagini Docker e non riavvia container.

Un lock esterno al checkout impedisce aggiornamenti simultanei da questa funzione;
il processo remoto ha timeout di 300 secondi. Le modifiche manuali al checkout
durante un aggiornamento devono essere evitate. Il backend controlla il marcatore
finale del comando: esito mancante, errore SSH, lock occupato e timeout non vengono
segnalati come successo. Su successo invalida OPcache nel container web.

Test senza collegamenti SSH reali o aggiornamenti di nodi:

```sh
node tests/webmin_source_ui_test.js
php -n tests/webmin_source_api_test.php
php tests/webmin_source_update_test.php
```

Il test API usa doppi SSH e verifica login, permessi, CSRF, conferma, errori di
connessione/esecuzione, codici di uscita e output interrotto. Il test UI controlla
annullamento, doppi clic, payload e gestione degli errori. Il test Git crea remote
e checkout temporanei, esegue lo script reale e verifica aggiornamento, pulizia,
conservazione delle modifiche in caso di errore, divergenza e upstream mancante.
Richiede Git e `/bin/sh`; su Windows usa Git Bash oppure `SH_BINARY`.
I test Git non eseguono il wrapper SSH/timeout/flock del nodo.
