=== LU3G Transfer ===
Contributors: lu3g
Tags: migration, transfer, ftp, sftp, plesk
Requires at least: 6.0
Requires PHP: 7.4
Stable tag: 0.2.11
License: GPLv2 or later

Trasferisce il sito (file e database) su un altro spazio: sui Plesk LU3G o su un hosting qualsiasi via FTP/SFTP.

== Descrizione ==
Da LU3G → Transfer (o "LU3G Transfer" nel menu, se LU3G Hub non c'è) si sceglie la destinazione, si inseriscono i dati e il codice di conferma del team LU3G,
e il plugin trasferisce file e database aggiornando gli indirizzi. Il sito di partenza resta com'è.

* Hosting libero: accessi FTP, FTPS o SFTP e dati di un database vuoto.
* Plesk 1 e Plesk 2: abbonamento, database e FTP preparati in automatico dal LU3G Bridge.
* Trasferimento a passi brevi con ripresa dopo un errore; indirizzi sostituiti anche nei dati serializzati e in Elementor.

== Aggiornamenti ==
Il plugin si aggiorna da solo dalle release di https://github.com/lu3gofficial/lu3g-transfer.

== Changelog ==

= 0.2.11 =
* LU3G Mail attivato e configurato da WordPress stesso e verificato prima di scriverlo nel log.

= 0.2.10 =
* Database: se l'host indicato rifiuta l'accesso, prova localhost.

= 0.2.9 =
* Posta SMTP automatica con LU3G Mail su Plesk e hosting Shellrent.

= 0.2.8 =
* Hosting libero: campi manuali solo dopo il controllo su Shellrent.

= 0.2.7 =
* Hosting libero su Shellrent: accessi, database, DNS e SSL in automatico.

= 0.2.6 =
* Registro: esito del certificato SSL chiesto dal LU3G Bridge.

= 0.2.5 =
* Plesk: a fine trasferimento il LU3G Bridge può puntare i DNS del dominio al server, se il dominio è su Shellrent.

= 0.2.4 =
* Sul nuovo sito, attive di default: via la spunta "Scoraggia i motori di ricerca" e LU3G Manutenzione installato e acceso.

= 0.2.3 =
* Nuova grafica, uguale a LU3G Manutenzione: intestazione scura con logo, card, scelta della destinazione a riquadri, barra in basso con Avvia.

= 0.2.2 =
* La pagina passa da Strumenti al menu LU3G, sotto LU3G Hub come gli altri plugin LU3G. Il vecchio indirizzo porta alla nuova pagina.

= 0.2.1 =
* Siti in una sottocartella (es. testing.lu3g.com/i-pomi) portati alla radice del nuovo dominio: corretti anche i link relativi e il .htaccess.

= 0.2.0 =
* Plesk 1 e Plesk 2 attivi: il LU3G Bridge verifica il codice, crea abbonamento, database e FTP e a fine trasferimento cambia la password FTP.
* Codice di conferma verificato dal Bridge anche per l'hosting libero; ogni trasferimento registra chi l'ha avviato.
* Il nuovo spazio sui Plesk si raggiunge dall'IP del server anche se il dominio non punta ancora lì.

= 0.1.0 =
* Prima versione: trasferimento verso hosting libero (FTP, FTPS, SFTP). Plesk 1 e 2 arrivano con il LU3G Bridge.
