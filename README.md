# LU3G Transfer

Trasferisce un sito WordPress (file e database) su un altro spazio, con gli indirizzi aggiornati, dalla pagina
**Strumenti → LU3G Transfer**. Il sito di partenza resta com'è.

Requisiti: PHP 7.4+, WordPress 6.0+, estensione PHP `zip`. Sulla destinazione: PHP 7.4+, `zip`, `mysqli`.
Multisite non supportato.

## Destinazioni
| Destinazione | Cosa chiede | Stato |
| --- | --- | --- |
| Plesk 1, Plesk 2 | Indirizzo del nuovo sito e codice di conferma. Dominio, database e FTP li prepara il LU3G Bridge | Fase 2 |
| Hosting libero | Indirizzo, accessi FTP/FTPS/SFTP, cartella del sito, database vuoto e codice di conferma | Fase 1 (questa versione) |

## Sicurezza
- Serve essere amministratore (super amministratore su multisite) **e** avere il codice a 6 cifre del team LU3G,
  verificato dal LU3G Bridge. Le chiavi dei Plesk stanno solo sul Bridge, mai nel plugin.
- Finché il Bridge non esiste il trasferimento è bloccato. Solo per prove di sviluppo, in `wp-config.php`:
  `define( 'LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE', true );` (sblocca l'hosting libero senza codice; da non lasciare sui siti dei clienti).
- Le credenziali inserite restano nel database solo durante il trasferimento, cifrate con i sali di `wp-config.php`, e vengono cancellate alla fine.
- L'installer caricato sulla destinazione ha un nome casuale, risponde solo con una chiave di 64 caratteri, scade dopo 6 ore e si cancella da solo.

## Come funziona
1. **Preparazione**: invia l'installer alla destinazione e controlla PHP e accesso al database, prima di fare qualsiasi altra cosa.
2. **Database**: esportato a passi in `database.sql` (un'istruzione per riga), solo le tabelle con il prefisso del sito.
3. **File**: elenco dei file (escluse cache, backup di altri plugin, `.git`) e archivi `part-N.zip` da 20 MB.
4. **Invio**: a fette da 4 MB (FTP, FTPS o SFTP); una fetta fallita si rimanda da sola fino a 3 volte. I pezzi locali si cancellano man mano.
5. **Destinazione**: l'installer ricompone le fette, estrae i file, importa il database (con le collation MySQL 8 adattate a MariaDB),
   sostituisce vecchio indirizzo e percorso anche nei dati serializzati e nel JSON di Elementor (non nei GUID), scrive `wp-config.php`
   con i nuovi dati del database, svuota transient e CSS di Elementor, mette da parte un `index.html` predefinito dell'hosting e si cancella.
6. **Verifica**: controlla che la home del nuovo sito risponda.

Ogni passo dura al massimo una dozzina di secondi, quindi regge i limiti degli hosting condivisi. La pagina va tenuta aperta;
se si chiude, riaprendola si riprende. Dopo un errore (es. password del database sbagliata, corretta sulla destinazione) c'è **Riprendi**.

**Indirizzo temporaneo**: se il dominio non punta ancora al nuovo spazio, si indica l'indirizzo con cui lo spazio risponde già
(anteprima dell'hosting): l'installer viene chiamato lì, mentre il sito viene configurato con l'indirizzo definitivo.

## Struttura
- `lu3g-transfer.php` – intestazione e avvio.
- `includes/class-admin.php` – pagina e azioni admin-ajax (`test`, `start`, `step`, `resume`, `cancel`).
- `includes/class-auth.php` – permessi e codice di conferma (Bridge: fase 2).
- `includes/class-job.php` – regia del trasferimento a fasi.
- `includes/class-db-export.php`, `includes/class-archive.php` – database e archivi a pezzi.
- `includes/class-transport.php` – FTP/FTPS (estensione PHP) e SFTP (phpseclib).
- `includes/class-installer.php` + `assets/installer/installer.php` – installer temporaneo e chiamate HTTP.
- `includes/class-vault.php` – cifratura delle credenziali.
- `includes/class-updater.php` – aggiornamenti dalle release (generato da lu3g-updater).

## Sviluppo
`composer install` scarica phpseclib in `vendor/` (non versionato: lo aggiunge `bin/build.sh` al pacchetto).

## Pubblicare una nuova versione
1. Aumenta la versione in `lu3g-transfer.php` (`Version:` e `LU3G_TR_VERSION`) e `Stable tag` in `readme.txt`.
2. Aggiungi la sezione in `CHANGELOG.md` (diventa la nota della release).
3. Da GitHub: Actions → Release → Run workflow su `main`, oppure `git tag vX.Y.Z && git push --tags`.

Per comparire in LU3G Hub il repository deve essere pubblico, con la proprietà `Plugin_Wordpress` = `yes`.
Va reso pubblico solo quando il Bridge è pronto.
