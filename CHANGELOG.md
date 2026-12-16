# Changelog

## 0.2.11
- LU3G Mail: oltre a scrivere le opzioni nel database, l'installer lascia un mu-plugin che attiva il plugin e salva le
  impostazioni con le funzioni di WordPress al primo caricamento del sito. A fine trasferimento LU3G Transfer chiede al
  sito se LU3G Mail è davvero attivo e configurato: il log dice "verificato sul sito" oppure avvisa. Il mu-plugin si
  cancella dopo il controllo (al più tardi dopo 7 giorni).

## 0.2.10
- Database di destinazione: se l'host indicato rifiuta l'accesso (es. IP dell'hosting Shellrent con utente abilitato
  solo da localhost) l'installer prova localhost e 127.0.0.1, usa quello che risponde anche nel wp-config.php e lo
  scrive nel log.

## 0.2.9
- Posta automatica verso Plesk e hosting Shellrent: il LU3G Bridge crea la casella smtp@dominio sul server della posta LU3G,
  la chiave DKIM e i record SPF/DMARC/DKIM su Shellrent; l'installer installa LU3G Mail e lo configura
  (pro-smtp.lu3g.com, 587 TLS, mittente smtp@dominio). Gli hosting esterni restano esclusi. Richiede LU3G Bridge 1.0.13.

## 0.2.8
- Hosting libero: i campi manuali compaiono solo dopo il controllo su Shellrent, con lo stato in vista ("Controllo su
  Shellrent…", "Hosting Shellrent trovato", "Hosting esterno"). Il controllo parte mentre si scrive l'indirizzo e il
  pulsante di avvio aspetta la risposta.

## 0.2.7
- Hosting libero: se il dominio è un hosting Shellrent del vostro account, il LU3G Bridge prende accessi FTP e crea un
  database nuovo; il plugin trova da solo la cartella del sito (www, web, httpdocs…) e l'host del database. A fine
  trasferimento DNS e certificato Let's Encrypt su Shellrent. Se non si può creare un database nuovo si ferma prima di
  toccare l'hosting. Per gli altri hosting restano i campi manuali. Richiede LU3G Bridge 1.0.11.

## 0.2.6
- Il registro del trasferimento mostra cosa ha fatto il LU3G Bridge con il certificato SSL (emesso subito, oppure in coda finché
  i DNS non puntano al server). Richiede LU3G Bridge 1.0.9.

## 0.2.5
- Nuovo interruttore "DNS su Shellrent" (solo Plesk, attivo di default): a fine trasferimento il LU3G Bridge cerca il dominio
  sull'account Shellrent e punta dominio e www al Plesk scelto. Il registro dice cosa è stato fatto o cosa fare a mano.
  Richiede LU3G Bridge 1.0.5 con gli accessi Shellrent.

## 0.2.4
- Nuova sezione "Sul nuovo sito", con due opzioni attive di default:
  - Visibile ai motori di ricerca: sul nuovo sito viene tolta la spunta "Scoraggia i motori di ricerca" (blog_public = 1).
  - Manutenzione attiva: LU3G Manutenzione viene installato (dall'ultima release su GitHub, se non c'è già), attivato e acceso.
- Il controllo finale considera normale la risposta 503 della schermata di manutenzione.

## 0.2.3
- Grafica uguale a LU3G Manutenzione: intestazione scura con logo LU3G e stato del Bridge, card bianche numerate,
  destinazioni a riquadri, campi e pulsanti LU3G, font Manrope, barra in basso con "Avvia il trasferimento",
  avanzamento con registro su sfondo scuro. Nessun cambiamento al funzionamento.

## 0.2.2
- La pagina passa da Strumenti → LU3G Transfer al menu **LU3G → Transfer**, sotto LU3G Hub come gli altri plugin LU3G
  (senza Hub: voce "LU3G Transfer" con il logo LU3G). Il vecchio indirizzo in Strumenti rimanda alla nuova pagina.
- Link "Apri" nella pagina Plugin.

## 0.2.1
- Sito di partenza in una sottocartella (es. testing.lu3g.com/i-pomi → ipomilu3g.it): oltre agli indirizzi completi ora
  vengono corretti i link relativi ("/i-pomi/...", anche in Elementor e nei menu) e il .htaccess (RewriteBase).
- Sostituito anche l'indirizzo dei file di WordPress quando è diverso da quello del sito.

## 0.2.0
- Plesk 1 (5.9.54.220) e Plesk 2 (144.76.108.9) attivi: dopo il codice il LU3G Bridge crea un abbonamento nuovo con database e
  FTP, il plugin trasferisce il sito e alla fine il Bridge cambia la password FTP.
- Il codice di conferma è verificato dal Bridge per tutte le destinazioni; il registro del trasferimento dice chi l'ha avviato.
- Sui Plesk l'installer viene chiamato sull'IP del server con il nome a dominio, quindi il DNS può puntare ancora al vecchio hosting.
- Annullare un trasferimento verso Plesk avvisa il Bridge, che invalida gli accessi FTP.

## 0.1.0
- Prima versione: pagina Strumenti → LU3G Transfer con le tre destinazioni (Plesk 1 e 2 in arrivo con il LU3G Bridge).
- Hosting libero: accessi FTP, FTPS o SFTP con prova della connessione, dati del database di destinazione.
- Trasferimento a passi: export del database, archivi da 20 MB, invio a fette da 4 MB, installer temporaneo sulla destinazione
  che estrae, importa, sostituisce gli indirizzi (anche serializzati e Elementor), scrive wp-config.php e si cancella.
- Codice di conferma obbligatorio: senza LU3G Bridge il trasferimento è bloccato (sblocco solo per sviluppo con
  `LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE`).
