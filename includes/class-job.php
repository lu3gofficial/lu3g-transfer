<?php
/**
 * Regia del trasferimento: un lavoro alla volta, eseguito a passi brevi chiamati dalla pagina (admin-ajax).
 *
 * Fasi, nell'ordine:
 *   prepare  – cartella di lavoro, connessione, invio dell'installer e controllo della destinazione (PHP, database)
 *   db       – esportazione del database
 *   list     – elenco dei file
 *   zip      – archivi a pezzi
 *   upload   – invio di pezzi e database
 *   extract  – estrazione sulla destinazione
 *   import   – import del database
 *   replace  – sostituzione di indirizzo e percorso (anche nei dati serializzati)
 *   config   – wp-config.php con i dati del nuovo database
 *   finish   – pulizia sulla destinazione e verifica che il sito risponda
 *   done
 *
 * Lo stato sta nell'opzione lu3g_transfer_job; le credenziali sono cifrate (LU3G_TR_Vault) e cancellate alla fine.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Job {

	const OPTION = 'lu3g_transfer_job';
	const BUDGET = 12; // secondi di lavoro per passo

	/** Peso di ogni fase nella barra di avanzamento (somma 100). */
	private static $weights = array(
		'prepare' => 3,
		'db'      => 12,
		'list'    => 3,
		'zip'     => 20,
		'upload'  => 32,
		'extract' => 10,
		'import'  => 12,
		'replace' => 5,
		'config'  => 1,
		'finish'  => 2,
	);

	private static $labels = array(
		'prepare' => 'Preparazione e controllo della destinazione',
		'db'      => 'Esportazione del database',
		'list'    => 'Elenco dei file',
		'zip'     => 'Creazione degli archivi',
		'upload'  => 'Invio alla destinazione',
		'extract' => 'Estrazione dei file',
		'import'  => 'Import del database',
		'replace' => 'Aggiornamento degli indirizzi',
		'config'  => 'Configurazione di wp-config.php',
		'finish'  => 'Pulizia e verifica',
		'done'    => 'Trasferimento completato',
		'error'   => 'Trasferimento interrotto',
	);

	public static function get() {
		$job = get_option( self::OPTION );
		return is_array( $job ) ? $job : null;
	}

	private static function save( array $job ) {
		update_option( self::OPTION, $job, false );
	}

	/**
	 * Crea il lavoro (dopo la verifica del codice).
	 *
	 * @param array $input destination, site_url, reach_url, reach_host (Host per raggiungere l'IP del Plesk), member,
	 *                     transport (protocol, host, port, user, pass, path), db (host, name, user, pass),
	 *                     provision_id e token (solo Plesk, per avvisare il Bridge a fine lavoro).
	 * @return array|WP_Error
	 */
	public static function create( array $input ) {
		if ( self::get() && ! in_array( self::get()['phase'], array( 'done', 'error' ), true ) ) {
			return new WP_Error( 'lu3g_tr_busy', 'C\'è già un trasferimento in corso: riprendilo o annullalo.' );
		}
		self::discard();

		$uploads = wp_upload_dir();
		$name    = 'lu3g-transfer-' . strtolower( wp_generate_password( 20, false ) );
		$workdir = trailingslashit( $uploads['basedir'] ) . $name;
		if ( ! wp_mkdir_p( $workdir ) ) {
			return new WP_Error( 'lu3g_tr_workdir', 'Non riesco a creare la cartella di lavoro in wp-content/uploads.' );
		}
		file_put_contents( $workdir . '/.htaccess', "Require all denied\nDeny from all\n" );
		file_put_contents( $workdir . '/index.php', "<?php\n// Silence is golden.\n" );

		$job = array(
			'id'          => wp_generate_uuid4(),
			'created'     => time(),
			'user'        => get_current_user_id(),
			'destination' => $input['destination'],
			'site_url'    => untrailingslashit( $input['site_url'] ),
			'reach_url'   => $input['reach_url'] ? untrailingslashit( $input['reach_url'] ) : '',
			'reach_host'  => $input['reach_host'] ?? '',
			'member'      => $input['member'] ?? '',
			'provision'   => $input['provision_id'] ?? '',
			'options'     => array(
				'seo'         => ! empty( $input['options']['seo'] ),
				'maintenance' => ! empty( $input['options']['maintenance'] ),
				'dns'         => ! empty( $input['options']['dns'] ),
			),
			'secrets'     => LU3G_TR_Vault::seal(
				array(
					'transport' => $input['transport'],
					'db'        => $input['db'],
					'token'     => $input['token'] ?? '',
					'smtp'      => $input['smtp'] ?? array(),
				)
			),
			'workdir'     => $workdir,
			'remote_work' => 'lu3g-transfer-' . strtolower( wp_generate_password( 16, false ) ),
			'installer'   => 'lu3g-installer-' . strtolower( wp_generate_password( 16, false ) ) . '.php',
			'key'         => bin2hex( random_bytes( 32 ) ),
			'phase'       => 'prepare',
			'state'       => array(),
			'stats'       => array(),
			'log'         => array(),
			'error'       => '',
		);
		self::log( $job, sprintf( 'Trasferimento verso %s avviato da %s.', $job['site_url'], $job['member'] ? $job['member'] : 'utente' ) );
		if ( $job['provision'] && 'shellrent' !== $job['destination'] ) {
			self::log( $job, 'Abbonamento, database e FTP creati sul Plesk dal LU3G Bridge.' );
		}
		foreach ( (array) ( $input['notes'] ?? array() ) as $n ) {
			self::log( $job, (string) $n );
		}
		self::save( $job );
		return $job;
	}

	/** Disattivazione del plugin: si butta il lavoro in corso (WordPress passa un booleano "network_wide", da ignorare). */
	public static function on_deactivate() {
		self::discard( false );
	}

	/** Cancella lavoro, cartella locale e credenziali. Prova anche a togliere l'installer dalla destinazione. */
	public static function discard( $remote_cleanup = false ) {
		$job = self::get();
		if ( ! $job ) {
			return;
		}
		if ( $remote_cleanup && 'done' !== $job['phase'] ) {
			$secrets = LU3G_TR_Vault::open( $job['secrets'] );
			if ( ! empty( $secrets['transport'] ) ) {
				$t = LU3G_TR_Transport::make( $secrets['transport'] );
				if ( ! is_wp_error( $t ) && true === $t->connect() ) {
					$t->delete( $t->remote( $job['installer'] ) );
					foreach ( (array) ( $job['state']['files'] ?? array() ) as $f ) {
						$t->delete( $t->remote( $job['remote_work'] . '/' . $f ) );
					}
					$t->close();
				}
			}
			// il Bridge cambia la password FTP: va fatto dopo la pulizia, che la usa ancora
			if ( ! empty( $job['provision'] ) ) {
				LU3G_TR_Auth::complete( $job['provision'], $secrets['token'] ?? '', 'error' === $job['phase'] ? 'failed' : 'cancelled' );
			}
		}
		if ( ! empty( $job['workdir'] ) && false !== strpos( $job['workdir'], 'lu3g-transfer-' ) ) {
			self::rrmdir( $job['workdir'] );
		}
		delete_option( self::OPTION );
	}

	/** Dopo un errore riparte dalla fase che si era fermata (es. dopo aver corretto il database sulla destinazione). */
	public static function resume() {
		$job = self::get();
		if ( ! $job || 'error' !== $job['phase'] || empty( $job['failed'] ) || empty( $job['secrets'] ) ) {
			return new WP_Error( 'lu3g_tr_resume', 'Non c\'è un trasferimento da riprendere.' );
		}
		$job['phase']   = $job['failed'];
		$job['error']   = '';
		$job['retries'] = 0;
		self::log( $job, 'Ripresa del trasferimento.' );
		self::save( $job );
		return self::public_state( $job );
	}

	/** Esegue un passo. @return array stato pubblico per la pagina. */
	public static function step() {
		$job = self::get();
		if ( ! $job ) {
			return array( 'phase' => 'none' );
		}
		if ( in_array( $job['phase'], array( 'done', 'error' ), true ) ) {
			return self::public_state( $job );
		}

		@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		wp_raise_memory_limit( 'admin' );
		$deadline = microtime( true ) + self::BUDGET;

		$method = 'phase_' . $job['phase'];
		try {
			$result = self::$method( $job, $deadline );
		} catch ( \Throwable $e ) {
			$result = new WP_Error( 'lu3g_tr_exception', $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			$job['retries'] = (int) ( $job['retries'] ?? 0 ) + 1;
			// errori di rete passeggeri: si riprova qualche volta prima di fermarsi
			if ( $job['retries'] <= 3 && in_array( $result->get_error_code(), array( 'lu3g_tr_put', 'lu3g_tr_connect', 'lu3g_tr_http' ), true ) ) {
				self::log( $job, $result->get_error_message() . ' Riprovo…' );
				self::save( $job );
				return self::public_state( $job );
			}
			$job['error']  = $result->get_error_message();
			$job['failed'] = $job['phase'];
			$job['phase']  = 'error';
			self::log( $job, 'Errore: ' . $job['error'] );
			self::save( $job );
			return self::public_state( $job );
		}

		$job            = $result;
		$job['retries'] = 0;
		self::save( $job );
		return self::public_state( $job );
	}

	/* ------------------------------------------------------------------ fasi */

	private static function phase_prepare( array $job, $deadline ) {
		$secrets = LU3G_TR_Vault::open( $job['secrets'] );
		$t       = self::transport( $secrets );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$t->mkdir_p( $t->remote( $job['remote_work'] ) );

		$local = $job['workdir'] . '/installer.php';
		$built = LU3G_TR_Installer::build( $job, $secrets['db'], $local, (array) ( $secrets['smtp'] ?? array() ) );
		if ( is_wp_error( $built ) ) {
			$t->close();
			return $built;
		}
		$put = $t->put( $local, $t->remote( $job['installer'] ) );
		$t->close();
		if ( is_wp_error( $put ) ) {
			return $put;
		}

		$check = LU3G_TR_Installer::call( $job, 'check' );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		self::log( $job, sprintf( 'Destinazione pronta: PHP %s, database %s.', $check['php'], $check['mysql'] ) );
		if ( ! empty( $check['db_host'] ) && isset( $secrets['db']['host'] ) && $check['db_host'] !== $secrets['db']['host'] ) {
			self::log( $job, sprintf( 'Database: con "%s" l\'accesso è negato, uso "%s".', $secrets['db']['host'], $check['db_host'] ) );
		}
		if ( ! empty( $check['existing'] ) ) {
			self::log( $job, 'Attenzione: sulla destinazione c\'è già un WordPress, verrà sovrascritto.' );
		}

		$job['phase'] = 'db';
		$job['state'] = array(
			'tables' => LU3G_TR_DB_Export::tables(),
			't'      => 0,
			'offset' => 0,
			'done'   => 0,
		);
		$job['stats']['rows'] = array_sum( wp_list_pluck( $job['state']['tables'], 'rows' ) );
		return $job;
	}

	private static function phase_db( array $job, $deadline ) {
		$state        = LU3G_TR_DB_Export::step( $job['state'], $job['workdir'] . '/' . LU3G_TR_Installer::SQL_NAME, $deadline );
		$job['state'] = $state;
		if ( ! empty( $state['finished'] ) ) {
			$size = filesize( $job['workdir'] . '/' . LU3G_TR_Installer::SQL_NAME );
			self::log( $job, sprintf( 'Database esportato: %d tabelle, %s.', count( $state['tables'] ), size_format( $size ) ) );
			$job['phase'] = 'list';
			$job['state'] = array();
		}
		return $job;
	}

	private static function phase_list( array $job, $deadline ) {
		$list  = $job['workdir'] . '/files.txt';
		$stats = LU3G_TR_Archive::build_list( $list, $job['workdir'] );
		self::log( $job, sprintf( 'File da trasferire: %s (%s).', number_format_i18n( $stats['files'] ), size_format( $stats['bytes'] ) ) );

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $job['workdir'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( false !== $free && $free < $stats['bytes'] * 1.1 ) {
			return new WP_Error( 'lu3g_tr_space', sprintf( 'Spazio su disco insufficiente per gli archivi: servono circa %s, liberi %s.', size_format( $stats['bytes'] * 1.1 ), size_format( $free ) ) );
		}
		$job['stats']['files'] = $stats['files'];
		$job['stats']['bytes'] = $stats['bytes'];
		$job['phase']          = 'zip';
		$job['state']          = array(
			'pos'        => 0,
			'part'       => 0,
			'parts'      => array(),
			'done_files' => 0,
			'done_bytes' => 0,
		);
		return $job;
	}

	private static function phase_zip( array $job, $deadline ) {
		while ( microtime( true ) < $deadline ) {
			$state = LU3G_TR_Archive::step( $job['state'], $job['workdir'] . '/files.txt', $job['workdir'] );
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			$job['state'] = $state;
			if ( ! empty( $state['finished'] ) ) {
				self::log( $job, sprintf( 'Archivi pronti: %d pezzi.', count( $state['parts'] ) ) );
				$job['stats']['parts'] = $state['parts'];
				$job['phase']          = 'upload';
				$files                 = array_merge( $state['parts'], array( LU3G_TR_Installer::SQL_NAME ) );
				$total                 = 0;
				foreach ( $files as $f ) {
					$total += filesize( $job['workdir'] . '/' . $f );
				}
				$job['state'] = array(
					'files' => $files,
					'i'     => 0,
					'k'     => 0,
					'sent'  => 0,
					'total' => $total,
				);
				@unlink( $job['workdir'] . '/files.txt' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				break;
			}
		}
		return $job;
	}

	private static function phase_upload( array $job, $deadline ) {
		$secrets = LU3G_TR_Vault::open( $job['secrets'] );
		$t       = self::transport( $secrets );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$state = $job['state'];
		$slice = LU3G_TR_Installer::SLICE;
		while ( $state['i'] < count( $state['files'] ) && microtime( true ) < $deadline ) {
			$name  = $state['files'][ $state['i'] ];
			$local = $job['workdir'] . '/' . $name;
			$size  = filesize( $local );
			$k     = (int) ( $state['k'] ?? 0 );
			$len   = min( $slice, $size - $k * $slice );
			// fette name.0, name.1, ...: l'installer le ricompone prima di usarle
			$put = $t->put_slice( $local, $k * $slice, $len, $t->remote( $job['remote_work'] . '/' . $name . '.' . $k ) );
			if ( is_wp_error( $put ) ) {
				$t->close();
				return $put;
			}
			$state['sent'] += $len;
			if ( ( $k + 1 ) * $slice >= $size ) {
				$state['i']++;
				$state['k'] = 0;
				@unlink( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- il pezzo locale non serve più: libera spazio
			} else {
				$state['k'] = $k + 1;
			}
		}
		$t->close();
		$job['state'] = $state;
		if ( $state['i'] >= count( $state['files'] ) ) {
			self::log( $job, sprintf( 'Invio completato: %s.', size_format( $state['total'] ) ) );
			$job['phase'] = 'extract';
			$job['state'] = array( 'i' => 0 );
		}
		return $job;
	}

	private static function phase_extract( array $job, $deadline ) {
		$parts = $job['stats']['parts'];
		$i     = (int) $job['state']['i'];
		while ( $i < count( $parts ) && microtime( true ) < $deadline ) {
			$r = LU3G_TR_Installer::call( $job, 'extract', array( 'part' => $parts[ $i ] ) );
			if ( is_wp_error( $r ) ) {
				return $r;
			}
			$i++;
		}
		$job['state']['i'] = $i;
		if ( $i >= count( $parts ) ) {
			self::log( $job, 'File estratti sulla destinazione.' );
			$job['phase'] = 'import';
			$job['state'] = array(
				'pos'   => 0,
				'total' => 0,
			);
		}
		return $job;
	}

	private static function phase_import( array $job, $deadline ) {
		$r = LU3G_TR_Installer::call( $job, 'import', array( 'pos' => (int) $job['state']['pos'] ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$job['state'] = array(
			'pos'   => (int) $r['pos'],
			'total' => (int) $r['total'],
		);
		if ( ! empty( $r['finished'] ) ) {
			self::log( $job, 'Database importato.' );
			$job['phase'] = 'replace';
			$job['state'] = array(
				't'       => 0,
				'offset'  => 0,
				'tables'  => 0,
				'changed' => 0,
			);
		}
		return $job;
	}

	private static function phase_replace( array $job, $deadline ) {
		$s = $job['state'];
		$r = LU3G_TR_Installer::call(
			$job,
			'replace',
			array(
				't'      => (int) $s['t'],
				'offset' => (int) $s['offset'],
			)
		);
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$job['state'] = array(
			't'       => (int) ( $r['t'] ?? 0 ),
			'offset'  => (int) ( $r['offset'] ?? 0 ),
			'tables'  => (int) $r['tables'],
			'changed' => (int) $s['changed'] + (int) $r['changed'],
		);
		if ( ! empty( $r['finished'] ) ) {
			self::log( $job, sprintf( 'Indirizzi aggiornati in %s righe.', number_format_i18n( $job['state']['changed'] ) ) );
			$job['phase'] = 'config';
			$job['state'] = array();
		}
		return $job;
	}

	private static function phase_config( array $job, $deadline ) {
		$r = LU3G_TR_Installer::call( $job, 'config' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		self::log( $job, 'wp-config.php scritto con i dati del nuovo database.' );
		$job['phase'] = 'finish';
		return $job;
	}

	/**
	 * LU3G Mail: chiede al sito nuovo (mu-plugin dell'installer) se WordPress lo vede davvero attivo e configurato.
	 * Il log dice "configurato" solo dopo questa verifica.
	 */
	private static function check_mail( array &$job, $home, array $args ) {
		$secrets = LU3G_TR_Vault::open( $job['secrets'] );
		if ( empty( $secrets['smtp'] ) ) {
			return;
		}
		$smtp  = (array) $secrets['smtp'];
		$token = hash_hmac( 'sha256', 'lu3g-mail-check', (string) $job['key'] );
		$state = null;
		for ( $i = 0; $i < 3 && ! is_array( $state ); $i++ ) {
			if ( $i ) {
				sleep( 3 );
			}
			$resp  = wp_remote_get( add_query_arg( 'lu3g_mail_check', $token, $home ), $args );
			$state = is_wp_error( $resp ) ? null : json_decode( (string) wp_remote_retrieve_body( $resp ), true );
		}
		if ( ! is_array( $state ) ) {
			self::log( $job, 'Attenzione: non riesco a verificare LU3G Mail sul sito nuovo. Controlla in Plugin che sia attivo e in LU3G → Mail che il server sia ' . ( $smtp['host'] ?? '' ) . '.' );
		} elseif ( ! empty( $state['active'] ) && ! empty( $state['configured'] ) ) {
			self::log( $job, 'LU3G Mail attivo e configurato (verificato sul sito): invio da ' . ( $smtp['from'] ?? '' ) . '. Fai una email di prova da LU3G → Mail.' );
		} else {
			self::log(
				$job,
				'Attenzione: LU3G Mail ' . ( empty( $state['active'] ) ? 'non risulta attivo' : 'è attivo ma non risulta configurato' ) .
				( ! empty( $state['error'] ) ? ' (' . $state['error'] . ')' : '' ) . '. Usa "Configura la posta" nel LU3G Bridge e inserisci i dati in LU3G → Mail.'
			);
		}
	}

	private static function phase_finish( array $job, $deadline ) {
		$r = LU3G_TR_Installer::call( $job, 'finish' );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		foreach ( (array) ( $r['notes'] ?? array() ) as $note ) {
			self::log( $job, (string) $note );
		}
		self::log( $job, 'Installer e file temporanei rimossi dalla destinazione.' );

		$home = ( $job['reach_url'] ? $job['reach_url'] : $job['site_url'] ) . '/';
		$args = array(
			'timeout'     => 30,
			'redirection' => 0,
			'sslverify'   => false,
		);
		if ( ! empty( $job['reach_host'] ) ) {
			$args['headers'] = array( 'Host' => $job['reach_host'] );
		}
		$resp = wp_remote_get( $home, $args );
		$code = is_wp_error( $resp ) ? 0 : (int) wp_remote_retrieve_response_code( $resp );
		if ( $code >= 200 && $code < 400 ) {
			self::log( $job, sprintf( 'Il nuovo sito risponde (HTTP %d).', $code ) );
		} elseif ( 503 === $code && ! empty( $job['options']['maintenance'] ) ) {
			self::log( $job, 'Il nuovo sito risponde con la schermata di manutenzione (HTTP 503), come previsto.' );
		} else {
			self::log( $job, sprintf( 'Attenzione: il nuovo sito non risponde ancora come previsto (%s). Controlla dominio e certificato.', $code ? 'HTTP ' . $code : $resp->get_error_message() ) );
		}

		self::check_mail( $job, $home, $args );

		if ( ! empty( $job['provision'] ) ) {
			$secrets = LU3G_TR_Vault::open( $job['secrets'] );
			$done    = LU3G_TR_Auth::complete( $job['provision'], $secrets['token'] ?? '', 'done', ! empty( $job['options']['dns'] ) );
			if ( is_wp_error( $done ) ) {
				self::log( $job, 'Attenzione: il LU3G Bridge non ha confermato la chiusura (' . $done->get_error_message() . '). Cambia la password FTP dell\'abbonamento su Plesk.' );
			} else {
				self::log( $job, 'shellrent' === $job['destination'] ? 'LU3G Bridge avvisato.' : 'LU3G Bridge avvisato: password FTP cambiata.' );
				foreach ( (array) ( $done['notes'] ?? array() ) as $note ) {
					if ( 0 === strpos( (string) $note, 'DNS' ) ) {
						self::log( $job, (string) $note . ( 0 === strpos( (string) $note, 'DNS aggiornati' ) ? '. La propagazione può richiedere da pochi minuti ad alcune ore.' : '.' ) );
					} elseif ( 0 === strpos( (string) $note, 'SSL' ) || false !== strpos( (string) $note, 'certificato SSL' ) ) {
						self::log( $job, rtrim( (string) $note, '.' ) . '.' );
					}
				}
			}
			$ssl_handled = ! is_wp_error( $done ) && (bool) preg_grep( '/^SSL|certificato SSL emesso/', (array) ( $done['notes'] ?? array() ) );
			if ( 0 === strpos( $job['site_url'], 'https://' ) && ! $ssl_handled ) {
				self::log( $job, 'Quando il dominio punta al server, attiva il certificato SSL (Let\'s Encrypt) su Plesk: il sito è configurato in https.' );
			}
		}

		$job['phase']   = 'done';
		$job['secrets'] = '';
		$job['state']   = array();
		$job['ended']   = time();
		self::rrmdir( $job['workdir'] );
		return $job;
	}

	/* --------------------------------------------------------------- utilità */

	private static function transport( array $secrets ) {
		if ( empty( $secrets['transport'] ) ) {
			return new WP_Error( 'lu3g_tr_secrets', 'Credenziali del trasferimento non leggibili (sono cambiati i sali di wp-config.php?). Riavvia il trasferimento.' );
		}
		$t = LU3G_TR_Transport::make( $secrets['transport'] );
		if ( is_wp_error( $t ) ) {
			return $t;
		}
		$ok = $t->connect();
		return is_wp_error( $ok ) ? $ok : $t;
	}

	private static function log( array &$job, $msg ) {
		$job['log'][] = array(
			't'   => time(),
			'msg' => $msg,
		);
		$job['log'] = array_slice( $job['log'], -40 );
	}

	/** Avanzamento della fase corrente, da 0 a 1. */
	private static function phase_fraction( array $job ) {
		$s = $job['state'];
		switch ( $job['phase'] ) {
			case 'db':
				return ! empty( $job['stats']['rows'] ) ? min( 1, $s['done'] / $job['stats']['rows'] ) : 0;
			case 'zip':
				return ! empty( $job['stats']['bytes'] ) ? min( 1, $s['done_bytes'] / $job['stats']['bytes'] ) : 0;
			case 'upload':
				return ! empty( $s['total'] ) ? min( 1, $s['sent'] / $s['total'] ) : 0;
			case 'extract':
				return ! empty( $job['stats']['parts'] ) ? $s['i'] / count( $job['stats']['parts'] ) : 0;
			case 'import':
				return ! empty( $s['total'] ) ? $s['pos'] / $s['total'] : 0;
			case 'replace':
				return ! empty( $s['tables'] ) ? $s['t'] / $s['tables'] : 0;
		}
		return 0;
	}

	public static function public_state( $job ) {
		if ( ! $job ) {
			return array( 'phase' => 'none' );
		}
		$pct     = 0;
		$current = 'error' === $job['phase'] && ! empty( $job['failed'] ) ? $job['failed'] : $job['phase'];
		foreach ( self::$weights as $phase => $w ) {
			if ( $phase === $current ) {
				$pct += $w * self::phase_fraction( $job );
				break;
			}
			$pct += $w;
		}
		if ( 'done' === $job['phase'] ) {
			$pct = 100;
		}
		return array(
			'phase'    => $job['phase'],
			'label'    => self::$labels[ $job['phase'] ] ?? $job['phase'],
			'percent'  => (int) floor( $pct ),
			'site_url' => $job['site_url'],
			'error'    => $job['error'],
			'can_resume' => 'error' === $job['phase'] && ! empty( $job['failed'] ) && ! empty( $job['secrets'] ),
			'log'      => array_map(
				function ( $l ) {
					return array(
						'time' => wp_date( 'H:i:s', $l['t'] ),
						'msg'  => $l['msg'],
					);
				},
				$job['log']
			),
		);
	}

	private static function rrmdir( $dir ) {
		if ( ! $dir || ! is_dir( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}
}
