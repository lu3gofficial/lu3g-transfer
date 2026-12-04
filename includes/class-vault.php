<?php
/**
 * Cifra le credenziali (FTP, database) mentre il trasferimento è in corso, così nel database del sito non restano
 * in chiaro. La chiave deriva dai sali di wp-config.php; tutto viene cancellato a fine trasferimento.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Vault {

	private static function key() {
		$salt = ( defined( 'AUTH_KEY' ) ? AUTH_KEY : '' ) . ( defined( 'SECURE_AUTH_SALT' ) ? SECURE_AUTH_SALT : '' ) . wp_salt( 'auth' );
		return hash( 'sha256', 'lu3g-transfer|' . $salt, true ); // 32 byte = SODIUM_CRYPTO_SECRETBOX_KEYBYTES
	}

	public static function seal( array $data ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( wp_json_encode( $data ), $nonce, self::key() );
		return base64_encode( $nonce . $box );
	}

	public static function open( $sealed ) {
		$raw = base64_decode( (string) $sealed, true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return array();
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$json  = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
		if ( false === $json ) {
			return array();
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : array();
	}
}
