<?php
/**
 * Prepara l'installer temporaneo da caricare sulla destinazione e ci parla via HTTP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Installer {

	const LIFETIME = 6 * HOUR_IN_SECONDS;
	const SQL_NAME = 'database.sql';
	const SLICE    = 4194304; // 4 MB per invio

	/**
	 * Scrive l'installer nella cartella di lavoro con la configurazione del trasferimento.
	 *
	 * @param array  $job  stato del lavoro.
	 * @param array  $db   host, name, user, pass del database di destinazione.
	 * @param string $dest file da scrivere.
	 * @return true|WP_Error
	 */
	public static function build( array $job, array $db, $dest, array $smtp = array() ) {
		global $wpdb;
		$tpl = file_get_contents( LU3G_TR_PATH . 'assets/installer/installer.php' );
		if ( ! $tpl ) {
			return new WP_Error( 'lu3g_tr_tpl', 'Modello dell\'installer mancante.' );
		}
		$cfg = array(
			'key'                   => $job['key'],
			'expires'               => time() + self::LIFETIME,
			'db'                    => array(
				'host' => (string) $db['host'],
				'name' => (string) $db['name'],
				'user' => (string) $db['user'],
				'pass' => (string) $db['pass'],
			),
			'prefix'                => $wpdb->prefix,
			'old_url'               => untrailingslashit( home_url() ),
			'old_site_url'          => untrailingslashit( site_url() ),
			'new_url'               => untrailingslashit( $job['site_url'] ),
			'old_path'              => LU3G_TR_Archive::root(),
			'work'                  => $job['remote_work'],
			'sql'                   => self::SQL_NAME,
			'source_has_index_html' => file_exists( ABSPATH . 'index.html' ),
			'seo'                   => ! empty( $job['options']['seo'] ),
			'maintenance'           => ! empty( $job['options']['maintenance'] ),
			'maintenance_zip'       => 'https://github.com/lu3gofficial/lu3g-manutenzione/releases/latest/download/lu3g-manutenzione.zip',
			// accesso SMTP preparato dal LU3G Bridge (casella smtp@dominio): LU3G Mail installato e configurato
			'smtp'                  => $smtp ? array(
				'host'       => (string) $smtp['host'],
				'port'       => (int) $smtp['port'],
				'encryption' => (string) ( $smtp['encryption'] ?? 'tls' ),
				'user'       => (string) $smtp['user'],
				'pass'       => (string) $smtp['pass'],
				'from'       => (string) ( $smtp['from'] ?? $smtp['user'] ),
			) : null,
			'mail_zip'              => 'https://github.com/lu3gofficial/lu3g-mail/releases/latest/download/lu3g-mail.zip',
		);
		$php = str_replace( '__LU3G_CONFIG__', base64_encode( wp_json_encode( $cfg ) ), $tpl );
		return false === file_put_contents( $dest, $php ) ? new WP_Error( 'lu3g_tr_write', 'Non riesco a scrivere nella cartella di lavoro.' ) : true;
	}

	/** Indirizzo dell'installer sulla destinazione. */
	public static function url( array $job ) {
		$base = $job['reach_url'] ? $job['reach_url'] : $job['site_url'];
		return trailingslashit( $base ) . $job['installer'];
	}

	/**
	 * Chiama un'azione dell'installer.
	 *
	 * @return array|WP_Error risposta JSON decodificata (con ok = true).
	 */
	public static function call( array $job, $action, array $args = array() ) {
		$url  = self::url( $job );
		$resp = wp_remote_post(
			$url,
			array(
				'timeout'     => 90,
				'redirection' => 0, // un redirect trasformerebbe il POST in GET e perderebbe la chiave
				// via IP del Plesk il certificato non può corrispondere al dominio
				'sslverify'   => empty( $job['reach_host'] ) ? apply_filters( 'lu3g_transfer_sslverify', true ) : false,
				'headers'     => empty( $job['reach_host'] ) ? array() : array( 'Host' => $job['reach_host'] ),
				'body'        => array_merge(
					$args,
					array(
						'key'    => $job['key'],
						'action' => $action,
					)
				),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'lu3g_tr_http', sprintf( 'L\'installer su %s non risponde: %s', $url, $resp->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $resp );
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( $code >= 300 && $code < 400 ) {
			$to = wp_remote_retrieve_header( $resp, 'location' );
			return new WP_Error( 'lu3g_tr_redirect', sprintf( 'L\'indirizzo %s rimanda a %s: inserisci direttamente quello (es. con https o con www).', $url, $to ) );
		}
		if ( ! is_array( $data ) ) {
			if ( 404 === $code ) {
				return new WP_Error( 'lu3g_tr_404', sprintf( 'L\'installer non si trova su %s. Controlla che l\'indirizzo punti a questo spazio e che la cartella FTP sia quella del sito.', $url ) );
			}
			return new WP_Error( 'lu3g_tr_bad', sprintf( 'Risposta inattesa dall\'installer (HTTP %d) su %s.', $code, $url ) );
		}
		if ( empty( $data['ok'] ) ) {
			return new WP_Error( 'lu3g_tr_remote', 'Destinazione: ' . ( $data['error'] ?? 'errore sconosciuto' ) );
		}
		return $data;
	}
}
