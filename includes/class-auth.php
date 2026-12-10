<?php
/**
 * Chi può avviare un trasferimento.
 *
 * Due controlli, entrambi obbligatori:
 * 1. permessi WordPress: amministratore (super amministratore su multisite);
 * 2. codice di conferma a 6 cifre del team LU3G, verificato dal LU3G Bridge. Ogni persona ha il suo codice.
 *
 * Per Plesk 1 e Plesk 2 il Bridge, dopo aver verificato il codice, crea l'abbonamento con database e FTP e restituisce
 * gli accessi: il plugin non conosce mai le chiavi dei Plesk.
 *
 * Indirizzo del Bridge: DEFAULT_BRIDGE, oppure in wp-config.php define( 'LU3G_TRANSFER_BRIDGE_URL', 'https://...' ).
 * Solo per sviluppo, senza Bridge: define( 'LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE', true ) sblocca l'hosting libero.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Auth {

	const DEFAULT_BRIDGE = 'https://bridge.lu3g.com';

	public static function can_manage() {
		return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
	}

	public static function bridge_url() {
		$url = defined( 'LU3G_TRANSFER_BRIDGE_URL' ) ? (string) LU3G_TRANSFER_BRIDGE_URL : self::DEFAULT_BRIDGE;
		return untrailingslashit( $url );
	}

	public static function dev_bypass() {
		return defined( 'LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE' ) && LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE;
	}

	/** bridge | dev | blocked: serve alla pagina per spiegare cosa manca. */
	public static function status() {
		if ( self::dev_bypass() ) {
			return 'dev';
		}
		return self::bridge_url() ? 'bridge' : 'blocked';
	}

	/**
	 * Verifica il codice (e per i Plesk prepara la destinazione).
	 *
	 * @param string $code        6 cifre.
	 * @param string $destination plesk1 | plesk2 | free.
	 * @param string $site_url    indirizzo del nuovo sito.
	 * @return array|WP_Error member; per i Plesk anche provision_id, token, transport, db, reach_url, reach_host.
	 */
	public static function verify( $code, $destination, $site_url ) {
		if ( ! self::can_manage() ) {
			return new WP_Error( 'lu3g_tr_cap', 'Non hai i permessi per trasferire il sito.' );
		}
		if ( 'dev' === self::status() && 'free' === $destination ) {
			return array( 'member' => 'sviluppo (senza Bridge)' );
		}
		if ( 'blocked' === self::status() ) {
			return new WP_Error( 'lu3g_tr_no_bridge', 'Indirizzo del LU3G Bridge non configurato.' );
		}

		$code = preg_replace( '/\D/', '', (string) $code );
		if ( 6 !== strlen( $code ) ) {
			return new WP_Error( 'lu3g_tr_code', 'Il codice di conferma ha 6 cifre.' );
		}

		$action = 'free' === $destination ? 'verify' : 'provision';
		$data   = self::bridge(
			$action,
			array(
				'code'        => $code,
				'destination' => $destination,
				'site_url'    => $site_url,
				'source'      => home_url(),
			)
		);
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( 'provision' === $action && ( empty( $data['transport'] ) || empty( $data['db'] ) || empty( $data['provision_id'] ) ) ) {
			return new WP_Error( 'lu3g_tr_bridge', 'Risposta incompleta dal LU3G Bridge.' );
		}
		return $data;
	}

	/** Avvisa il Bridge che il trasferimento è finito (cambia la password FTP data al plugin). */
	/** Il dominio di destinazione è un hosting Shellrent dell'account? Se il Bridge non risponde: no (accessi a mano). */
	public static function is_shellrent( $site_url ) {
		if ( 'bridge' !== self::status() ) {
			return false;
		}
		$data = self::bridge( 'lookup', array( 'site_url' => $site_url ), 20 );
		return ! is_wp_error( $data ) && ! empty( $data['shellrent'] );
	}

	/**
	 * Posta del nuovo sito (Plesk e hosting Shellrent): il Bridge crea la casella smtp@dominio, la chiave DKIM e i
	 * record DNS. @return array|WP_Error smtp (o null) e notes
	 */
	public static function mail( $provision_id, $token ) {
		if ( ! $provision_id ) {
			return array( 'smtp' => null, 'notes' => array() );
		}
		return self::bridge(
			'mail',
			array(
				'provision_id' => $provision_id,
				'token'        => $token,
			),
			120
		);
	}

	public static function complete( $provision_id, $token, $status, $dns = false ) {
		if ( ! $provision_id ) {
			return null;
		}
		return self::bridge(
			'complete',
			array(
				'provision_id' => $provision_id,
				'token'        => $token,
				'status'       => $status,
				'dns'          => $dns ? 1 : 0,
			)
		);
	}

	/** @return array|WP_Error */
	private static function bridge( $action, array $body, $timeout = 180 ) {
		$resp = wp_remote_post(
			self::bridge_url() . '/api/' . $action,
			array(
				'timeout' => $timeout, // creare un abbonamento su Plesk può richiedere un minuto
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $resp ) ) {
			return new WP_Error( 'lu3g_tr_bridge', 'LU3G Bridge non raggiungibile: ' . $resp->get_error_message() );
		}
		$data = json_decode( wp_remote_retrieve_body( $resp ), true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'lu3g_tr_bridge', sprintf( 'Risposta non valida dal LU3G Bridge (HTTP %d).', wp_remote_retrieve_response_code( $resp ) ) );
		}
		if ( empty( $data['ok'] ) ) {
			return new WP_Error( 'lu3g_tr_bridge', $data['error'] ?? 'Errore del LU3G Bridge.' );
		}
		return $data;
	}
}
