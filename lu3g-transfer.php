<?php
/**
 * Plugin Name:       LU3G Transfer
 * Description:       Trasferisce il sito (file e database) su un altro spazio: sui Plesk LU3G o su un hosting qualsiasi via FTP/SFTP. Ogni trasferimento richiede il codice di conferma del team LU3G.
 * Version:           0.2.10
 * Plugin URI:        https://github.com/lu3gofficial/lu3g-transfer
 * Update URI:        https://github.com/lu3gofficial/lu3g-transfer
 * Author:            LU3G Agenzia Web
 * Author URI:        https://lu3g.it
 * Text Domain:       lu3g-transfer
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LU3G_TR_VERSION', '0.2.10' );
define( 'LU3G_TR_FILE', __FILE__ );
define( 'LU3G_TR_PATH', plugin_dir_path( __FILE__ ) );
define( 'LU3G_TR_URL', plugin_dir_url( __FILE__ ) );

// Libreria per SFTP (phpseclib), installata da composer nel pacchetto della release.
if ( file_exists( LU3G_TR_PATH . 'vendor/autoload.php' ) ) {
	require_once LU3G_TR_PATH . 'vendor/autoload.php';
}

require_once LU3G_TR_PATH . 'includes/class-auth.php';
require_once LU3G_TR_PATH . 'includes/class-vault.php';
require_once LU3G_TR_PATH . 'includes/class-transport.php';
require_once LU3G_TR_PATH . 'includes/class-db-export.php';
require_once LU3G_TR_PATH . 'includes/class-archive.php';
require_once LU3G_TR_PATH . 'includes/class-installer.php';
require_once LU3G_TR_PATH . 'includes/class-job.php';
require_once LU3G_TR_PATH . 'includes/class-admin.php';

if ( is_admin() ) {
	LU3G_TR_Admin::init();
}

// Pulizia della cartella di lavoro se il plugin viene disattivato a metà di un trasferimento.
register_deactivation_hook( __FILE__, array( 'LU3G_TR_Job', 'on_deactivate' ) );

/**
 * Aggiornamenti automatici dalle release GitHub di https://github.com/lu3gofficial/lu3g-transfer (vedi includes/class-updater.php).
 */
require_once __DIR__ . '/includes/class-updater.php';
LU3G_Transfer_Updater::init( __FILE__ );
