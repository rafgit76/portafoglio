# Fineco Importa senza browser (2.11.3)

## Prima attivazione su Aruba

1. Fai il backup del database e di `config/config.local.php`. Verifica in phpMyAdmin di aver selezionato il database giusto. Applica **solo** `sql/migration_2_11_3_fineco_batch_import.sql`: crea la tabella delle ricevute, non ricalcola o aggiorna lo storico. Se disponibile, fai prima la prova sulla copia di collaudo; non usare un export reale per provare gli errori in produzione.
2. Nel pubblicatore locale registra la verifica della migrazione con `Verifica Migrazioni.cmd`, poi fai l'anteprima e pubblica con WinSCP. Include `.htaccess`, `fineco_import_api.php`, le librerie, config/changelog e VERSION. Test, strumenti Windows, SQL e configurazione privata non vanno caricati nel sito. Senza chiave configurata l'API risponde 503, ma l'import manuale funziona come prima.
3. Sul PC, genera la chiave:

   ```powershell
   powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "C:\PROGETTI_CODEX\portafoglio\tools\Fineco-Importa.ps1" -ConfigureKey
   ```

   La chiave resta cifrata con DPAPI per l'utente Windows corrente in `%LOCALAPPDATA%\PortafoglioFineco\import-key.dpapi`. Compare solo l'impronta SHA-256. Aggiungi nella struttura restituita da **config/config.local.php** su Aruba, senza sostituire le altre impostazioni:

   ```php
   'fineco_import' => ['key_sha256' => 'IMPRONTA_SHA256_STAMPATA_DAL_COMANDO'],
   ```

   In alternativa, puoi impostare `PORTFOLIO_FINECO_IMPORT_KEY_SHA256` come variabile d'ambiente del server se supportata. Non mettere chiave o impronta nei file Git. Non inserire mai la chiave nella URL o nei log: non configurare il server per registrare header Authorization o corpo delle richieste. Per revocare, rimuovi l'impronta da configurazione ed ambiente. Per ruotare, usa `-ConfigureKey -RotateKey` e sostituisci l'impronta lato server.
4. Verifica che Aruba inoltri Authorization a PHP, senza XLS, senza database e senza Chrome:

   ```powershell
   powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "C:\PROGETTI_CODEX\portafoglio\tools\Fineco-Importa.ps1" -CheckAccess
   ```

   Se risponde 401, verifica l'impronta e l'inoltro di Authorization (la regola in `.htaccess` e limitata all'endpoint). Se hosting/PHP non lo inoltra, chiedi ad Aruba di verificare la configurazione CGI/FCGI; non usare parametri URL o disabilitare HTTPS. Se risponde 503 all'import, verifica migrazione e tabelle InnoDB. La prova senza file non certifica la scrittura SQL.

## Comando quotidiano

```powershell
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "C:\PROGETTI_CODEX\portafoglio\tools\Fineco-Importa.ps1"
```

Nel collegamento Windows puoi inserire la stessa riga come destinazione. Per tenere visibile l'esito anche da doppio clic, puoi puntare a `C:\PROGETTI_CODEX\portafoglio\tools\Fineco-Importa.cmd`. Nella chat Investimenti Finanza, il comando **Fineco Importa** deve eseguire la riga PowerShell e riportare esito e percorso PNG, senza aprire Chrome, rifare il download o invocare un modello per elaborare il report.

Si usa l'ultima cartella della giornata Europe/Rome nella cartella Download effettiva di Windows. Si verifica il manifest `ready` e l'impronta dei tre XLS rinominati. Se la cartella piu recente e incompleta, alterata o contiene altri file, il comando non ripiega su un'altra. Il PNG viene conservato in Documenti, sotto `ChatGPT\Investimenti Finanza\Fineco_Report\AAAA-MM-GG\Export_Fineco_...\`. Soltanto dopo la conferma 3/3 e la verifica del PNG si eliminano i quattro file convalidati e la loro cartella; la pulizia non e ricorsiva.

## Contratto API

`POST https://www.raffimac.it/apps/portafoglio/fineco_import_api.php` con `Authorization: Bearer <chiave>`, `multipart/form-data`, campo `snapshot_date` (AAAA-MM-GG), file `principale`, `credit_lombard`, `patrimonio` (XLS binari originali, massimo 2 MiB l'uno) e campo testo JSON `manifest` quando disponibile. Senza manifest i due dossier devono essere dichiarati in modo non ambiguo nei rispettivi fogli, e il Patrimonio deve attestare la data. Il manifest validato e un'attestazione della selezione UI, non una firma Fineco. Un'intestazione esplicita incompatibile prevale sul nome e blocca l'import.

- **201** nuovo import; **200** reinvio identico con `replayed: true`, esito originale e controllo che lo stato salvato non sia cambiato.
- **409** data gia occupata con altri dati, import manuale senza ricevuta o modifica/rimozione successiva. Non sovrascrive e non completa snapshot parziali.
- **422** date, struttura o dossier non validi; **401** chiave errata; **503** API disabilitata o prerequisiti mancanti. Una risposta non valida o un timeout non autorizzano la pulizia: ripetere gli stessi file e sicuro.

La ricevuta riporta ID, data, esito e SHA-256 per ruolo, totali riletti e verifiche. Le anomalie contabili sono separate dagli errori di import: ad esempio operazioni in corso o differenze tra il portafoglio del prospetto e i due export non significano scrittura fallita. Un PNE non attendibile resta N/D. L'app non interroga Fineco, Gemini o altri servizi durante l'import.

## Prova locale

`tests/fineco_batch_e2e.ps1` richiede un'istanza MySQL locale **usa e getta** (non quella operativa), il percorso a `mysql.exe` e la porta. Il test costruisce XLS fittizi, usa il database separato e simula HTTPS solo nel router PHP locale. Verifica richiesta multipart, autenticazione, dossier, tutti i casi di transazione e pulizia. Non certifica il passaggio dell'header sul server Aruba: per quello usa `-CheckAccess` dopo la pubblicazione.
