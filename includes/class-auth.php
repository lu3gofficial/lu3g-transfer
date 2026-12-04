<?php
/**
 * Chi può avviare un trasferimento.
 *
 * Due controlli, entrambi obbligatori:
 * 1. permessi WordPress: amministratore (super amministratore su multisite);
 * 2. codice di conferma a 6 cifre del team LU3G, verificato dal LU3G Bridge (fase 2).
 *
 * Finché il Bridge non esiste il codice non si può verificare, quindi il trasferimento è bloccato.
 * Solo per sviluppo e prove si può sbloccare con, in wp-config.php:
 *   define( 'LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE', true );
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Auth {

	public static function can_manage() {
		return is_multisite() ? is_super_admin() : current_user_can( 'manage_options' );
	}

	/** Il Bridge è configurato? (fase 2: define( 'LU3G_TRANSFER_BRIDGE_URL', 'https://...' ) oppure valore predefinito nel plugin) */
	public static function bridge_url() {
		return defined( 'LU3G_TRANSFER_BRIDGE_URL' ) ? (string) LU3G_TRANSFER_BRIDGE_URL : '';
	}

	public static function dev_bypass() {
		return defined( 'LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE' ) && LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE;
	}

	/** Si può chiedere un trasferimento adesso? Serve alla pagina per spiegare cosa manca. */
	public static function status() {
		if ( self::bridge_url() ) {
			return 'bridge';
		}
		return self::dev_bypass() ? 'dev' : 'blocked';
	}

	/**
	 * Verifica il codice per una destinazione.
	 *
	 * @param string $code        6 cifre.
	 * @param string $destination plesk1 | plesk2 | free.
	 * @param string $site_url    indirizzo del nuovo sito.
	 * @return true|WP_Error
	 */
	public static function verify( $code, $destination, $site_url ) {
		if ( ! self::can_manage() ) {
			return new WP_Error( 'lu3g_tr_cap', 'Non hai i permessi per trasferire il sito.' );
		}

		$status = self::status();
		if ( 'dev' === $status && 'free' === $destination ) {
			return true;
		}
		if ( 'bridge' !== $status ) {
			return new WP_Error(
				'lu3g_tr_no_bridge',
				'Il codice di conferma non si può ancora verificare: il LU3G Bridge arriva nella fase 2. Per le prove di sviluppo vedi il README.'
			);
		}

		$code = preg_replace( '/\D/', '', (string) $code );
		if ( 6 !== strlen( $code ) ) {
			return new WP_Error( 'lu3g_tr_code', 'Il codice di conferma ha 6 cifre.' );
		}

		// Fase 2: chiamata al Bridge (POST /verify con codice, destinazione, sito di partenza e di arrivo).
		return new WP_Error( 'lu3g_tr_bridge_todo', 'Verifica tramite Bridge non ancora implementata.' );
	}
}
