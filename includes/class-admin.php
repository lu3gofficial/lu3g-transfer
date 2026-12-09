<?php
/**
 * Pagina LU3G → Transfer (sotto il menu di LU3G Hub; senza Hub, voce propria "LU3G Transfer") e azioni admin-ajax.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Admin {

	const SLUG  = 'lu3g-transfer';
	const NONCE = 'lu3g_transfer';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 ); // dopo LU3G Hub (priorità 10)
		add_action( 'network_admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_filter( 'plugin_action_links_' . plugin_basename( LU3G_TR_FILE ), array( __CLASS__, 'links' ) );
		foreach ( array( 'test', 'start', 'step', 'resume', 'cancel' ) as $a ) {
			add_action( 'wp_ajax_lu3g_tr_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	public static function url() {
		return add_query_arg( 'page', self::SLUG, is_network_admin() ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' ) );
	}

	/** Sotto il menu "LU3G" di LU3G Hub, come gli altri plugin LU3G; senza Hub, voce propria "LU3G Transfer". */
	public static function menu() {
		global $admin_page_hooks, $pagenow;
		$cap = is_multisite() ? 'manage_network' : 'manage_options';
		if ( isset( $admin_page_hooks['lu3g-hub'] ) ) {
			$hook = add_submenu_page( 'lu3g-hub', 'LU3G Transfer', 'Transfer', $cap, self::SLUG, array( __CLASS__, 'render' ) );
		} else {
			$svg  = (string) file_get_contents( LU3G_TR_PATH . 'assets/lu3g-icon.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$hook = add_menu_page( 'LU3G Transfer', 'LU3G Transfer', $cap, self::SLUG, array( __CLASS__, 'render' ), 'data:image/svg+xml;base64,' . base64_encode( $svg ), 84 ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		add_action( 'load-' . $hook, array( __CLASS__, 'load' ) );

		// Fino alla 0.2.1 la pagina stava in Strumenti → LU3G Transfer: chi ha il vecchio indirizzo arriva qui.
		if ( 'tools.php' === $pagenow && isset( $_GET['page'] ) && self::SLUG === $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo un rinvio
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function load() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Apri</a>' );
		return $links;
	}

	public static function assets() {
		wp_enqueue_style( 'lu3g-transfer', LU3G_TR_URL . 'assets/css/admin.css', array(), LU3G_TR_VERSION );
		wp_enqueue_script( 'lu3g-transfer', LU3G_TR_URL . 'assets/js/admin.js', array(), LU3G_TR_VERSION, true );
		wp_localize_script(
			'lu3g-transfer',
			'LU3G_TR',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( self::NONCE ),
				'job'   => LU3G_TR_Job::public_state( LU3G_TR_Job::get() ),
			)
		);
	}

	public static function render() {
		if ( ! LU3G_TR_Auth::can_manage() ) {
			wp_die( 'Permessi insufficienti.' );
		}
		global $wpdb;
		$auth = LU3G_TR_Auth::status();
		?>
		<div class="wrap lu3g-tr">
			<h1>LU3G Transfer</h1>
			<p class="lu3g-tr-lead">Copia questo sito (<strong><?php echo esc_html( home_url() ); ?></strong>) su un altro spazio: file, database e indirizzi aggiornati. Il sito attuale resta com'è.</p>

			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-error inline"><p>I siti multisite non sono ancora supportati.</p></div>
				<?php return; ?>
			<?php endif; ?>

			<?php if ( 'blocked' === $auth ) : ?>
				<div class="notice notice-warning inline"><p>Indirizzo del LU3G Bridge non configurato: i trasferimenti sono bloccati.</p></div>
			<?php elseif ( 'dev' === $auth ) : ?>
				<div class="notice notice-info inline"><p>Modalità di prova attiva (<code>LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE</code>): l'hosting libero parte senza codice e i Plesk sono disattivati. Da non usare sui siti dei clienti.</p></div>
			<?php endif; ?>

			<div id="lu3g-tr-progress" class="lu3g-tr-card" hidden>
				<h2 id="lu3g-tr-phase">—</h2>
				<div class="lu3g-tr-bar"><span id="lu3g-tr-bar"></span></div>
				<p id="lu3g-tr-percent" class="lu3g-tr-muted"></p>
				<ol id="lu3g-tr-log" class="lu3g-tr-log"></ol>
				<p class="lu3g-tr-actions">
					<button type="button" class="button" id="lu3g-tr-cancel">Annulla trasferimento</button>
					<button type="button" class="button button-primary" id="lu3g-tr-resume" hidden>Riprendi</button>
					<button type="button" class="button" id="lu3g-tr-new" hidden>Nuovo trasferimento</button>
					<a class="button button-primary" id="lu3g-tr-open" href="#" target="_blank" rel="noopener" hidden>Apri il nuovo sito</a>
				</p>
				<p class="lu3g-tr-muted">Tieni aperta questa pagina finché il trasferimento non è finito. Se la chiudi, riaprendola puoi riprendere da dove si era fermato.</p>
			</div>

			<form id="lu3g-tr-form" class="lu3g-tr-card" autocomplete="off">
				<h2>1. Dove trasferire</h2>
				<div class="lu3g-tr-dest">
					<?php $plesk_ok = 'bridge' === $auth; ?>
					<label class="lu3g-tr-option<?php echo $plesk_ok ? '' : ' is-disabled'; ?>">
						<input type="radio" name="destination" value="plesk1" <?php checked( $plesk_ok ); ?> <?php disabled( ! $plesk_ok ); ?>>
						<strong>Plesk 1</strong><span>Server LU3G 5.9.54.220. Abbonamento, database e FTP creati in automatico.</span>
						<?php if ( ! $plesk_ok ) : ?><em>Richiede il LU3G Bridge</em><?php endif; ?>
					</label>
					<label class="lu3g-tr-option<?php echo $plesk_ok ? '' : ' is-disabled'; ?>">
						<input type="radio" name="destination" value="plesk2" <?php disabled( ! $plesk_ok ); ?>>
						<strong>Plesk 2</strong><span>Server LU3G 144.76.108.9. Tutto in automatico.</span>
						<?php if ( ! $plesk_ok ) : ?><em>Richiede il LU3G Bridge</em><?php endif; ?>
					</label>
					<label class="lu3g-tr-option">
						<input type="radio" name="destination" value="free" <?php checked( ! $plesk_ok ); ?>>
						<strong>Hosting libero</strong><span>Qualsiasi hosting: servono accessi FTP o SFTP e un database vuoto.</span>
					</label>
				</div>

				<h2>2. Nuovo sito</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="lu3g-site-url">Indirizzo del nuovo sito</label></th>
						<td><input type="url" id="lu3g-site-url" name="site_url" class="regular-text" placeholder="https://www.nuovo-dominio.it" required>
						<p class="description">Con https o http e con o senza www, esattamente come dovrà essere il sito.</p></td>
					</tr>
					<tr>
						<th><label for="lu3g-reach-url">Indirizzo temporaneo</label></th>
						<td><input type="url" id="lu3g-reach-url" name="reach_url" class="regular-text" placeholder="facoltativo">
						<p class="description" data-for="free">Solo se il dominio non punta ancora al nuovo spazio: l'indirizzo con cui lo spazio risponde già (es. l'anteprima dell'hosting).</p>
						<p class="description" data-for="plesk">Sui Plesk non serve: il nuovo spazio viene raggiunto tramite l'IP del server anche se il dominio non punta ancora lì.</p></td>
					</tr>
				</table>

				<div data-for="free">
					<h2>3. Accesso ai file</h2>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="lu3g-protocol">Protocollo</label></th>
							<td><select id="lu3g-protocol" name="protocol">
								<option value="sftp">SFTP (consigliato)</option>
								<option value="ftps">FTPS (FTP con TLS)</option>
								<option value="ftp">FTP (non cifrato)</option>
							</select></td>
						</tr>
						<tr>
							<th><label for="lu3g-host">Host</label></th>
							<td><input type="text" id="lu3g-host" name="host" class="regular-text" placeholder="ftp.nuovo-dominio.it">
							<label class="lu3g-tr-inline">Porta <input type="number" name="port" class="small-text" placeholder="22"></label></td>
						</tr>
						<tr>
							<th><label for="lu3g-user">Utente</label></th>
							<td><input type="text" id="lu3g-user" name="user" class="regular-text" autocomplete="off"></td>
						</tr>
						<tr>
							<th><label for="lu3g-pass">Password</label></th>
							<td><input type="password" id="lu3g-pass" name="pass" class="regular-text" autocomplete="new-password"></td>
						</tr>
						<tr>
							<th><label for="lu3g-path">Cartella del sito</label></th>
							<td><input type="text" id="lu3g-path" name="path" class="regular-text" placeholder="/httpdocs">
							<p class="description">La cartella che il dominio apre sul server (su Plesk di solito <code>/httpdocs</code>, su cPanel <code>/public_html</code>). Vuota = cartella iniziale dell'utente.</p>
							<p><button type="button" class="button" id="lu3g-tr-test">Prova la connessione</button> <span id="lu3g-tr-test-result" class="lu3g-tr-muted"></span></p></td>
						</tr>
					</table>

					<h2>4. Database di destinazione</h2>
					<p class="lu3g-tr-muted">Un database vuoto creato sul nuovo hosting. Le tabelle con prefisso <code><?php echo esc_html( $wpdb->prefix ); ?></code> eventualmente presenti verranno sostituite.</p>
					<table class="form-table" role="presentation">
						<tr>
							<th><label for="lu3g-db-host">Host del database</label></th>
							<td><input type="text" id="lu3g-db-host" name="db_host" class="regular-text" value="localhost"></td>
						</tr>
						<tr>
							<th><label for="lu3g-db-name">Nome del database</label></th>
							<td><input type="text" id="lu3g-db-name" name="db_name" class="regular-text"></td>
						</tr>
						<tr>
							<th><label for="lu3g-db-user">Utente</label></th>
							<td><input type="text" id="lu3g-db-user" name="db_user" class="regular-text" autocomplete="off"></td>
						</tr>
						<tr>
							<th><label for="lu3g-db-pass">Password</label></th>
							<td><input type="password" id="lu3g-db-pass" name="db_pass" class="regular-text" autocomplete="new-password"></td>
						</tr>
					</table>
				</div>

				<h2>Conferma</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="lu3g-code">Codice di conferma</label></th>
						<td><input type="text" id="lu3g-code" name="code" data-hide-dev="1" class="small-text lu3g-tr-code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" placeholder="000000">
						<p class="description">Il codice a 6 cifre dell'app di autenticazione del team LU3G.</p></td>
					</tr>
				</table>

				<p class="lu3g-tr-error" id="lu3g-tr-form-error" hidden></p>
				<p><button type="submit" class="button button-primary button-hero" id="lu3g-tr-start" <?php disabled( 'blocked', $auth ); ?>>Avvia il trasferimento</button></p>
			</form>
		</div>
		<?php
	}

	/* ------------------------------------------------------------------ ajax */

	private static function guard() {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! LU3G_TR_Auth::can_manage() ) {
			wp_send_json_error( array( 'message' => 'Permessi insufficienti.' ), 403 );
		}
	}

	private static function field( $name ) {
		return isset( $_POST[ $name ] ) ? trim( wp_unslash( $_POST[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security
	}

	private static function transport_input() {
		$protocol = in_array( self::field( 'protocol' ), array( 'sftp', 'ftps', 'ftp' ), true ) ? self::field( 'protocol' ) : 'sftp';
		$port     = (int) self::field( 'port' );
		return array(
			'protocol' => $protocol,
			'host'     => preg_replace( '#^[a-z]+://#i', '', sanitize_text_field( self::field( 'host' ) ) ),
			'port'     => $port ? $port : ( 'sftp' === $protocol ? 22 : 21 ),
			'user'     => self::field( 'user' ),
			'pass'     => self::field( 'pass' ),
			'path'     => '/' === self::field( 'path' ) ? '/' : rtrim( sanitize_text_field( self::field( 'path' ) ), '/' ),
		);
	}

	public static function ajax_test() {
		self::guard();
		$cfg = self::transport_input();
		if ( '' === $cfg['host'] || '' === $cfg['user'] ) {
			wp_send_json_error( array( 'message' => 'Inserisci host e utente.' ) );
		}
		$t = LU3G_TR_Transport::make( $cfg );
		if ( is_wp_error( $t ) ) {
			wp_send_json_error( array( 'message' => $t->get_error_message() ) );
		}
		$ok = $t->test();
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => 'Connessione riuscita, la cartella è scrivibile.' ) );
	}

	public static function ajax_start() {
		self::guard();
		$destination = self::field( 'destination' );
		$site_url    = esc_url_raw( self::field( 'site_url' ), array( 'http', 'https' ) );
		$reach_url   = esc_url_raw( self::field( 'reach_url' ), array( 'http', 'https' ) );

		if ( ! in_array( $destination, array( 'plesk1', 'plesk2', 'free' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Scegli dove trasferire il sito.' ) );
		}
		if ( ! $site_url || ! wp_http_validate_url( $site_url ) && ! preg_match( '#^https?://[^/]+#', $site_url ) ) {
			wp_send_json_error( array( 'message' => 'Indirizzo del nuovo sito non valido.' ) );
		}
		if ( untrailingslashit( $site_url ) === untrailingslashit( home_url() ) && ! $reach_url ) {
			wp_send_json_error( array( 'message' => 'Il nuovo indirizzo è uguale a quello attuale: indica l\'indirizzo temporaneo con cui raggiungere il nuovo spazio.' ) );
		}

		if ( 'free' === $destination ) {
			$transport = self::transport_input();
			$db        = array(
				'host' => sanitize_text_field( self::field( 'db_host' ) ),
				'name' => sanitize_text_field( self::field( 'db_name' ) ),
				'user' => self::field( 'db_user' ),
				'pass' => self::field( 'db_pass' ),
			);
			if ( '' === $transport['host'] || '' === $transport['user'] || '' === $db['name'] || '' === $db['user'] ) {
				wp_send_json_error( array( 'message' => 'Compila accessi FTP/SFTP e dati del database.' ) );
			}
		}

		// Codice di conferma. Per i Plesk il Bridge crea anche abbonamento, database e FTP e restituisce gli accessi.
		$auth = LU3G_TR_Auth::verify( self::field( 'code' ), $destination, $site_url );
		if ( is_wp_error( $auth ) ) {
			wp_send_json_error( array( 'message' => $auth->get_error_message() ) );
		}
		$reach_host = '';
		if ( 'free' !== $destination ) {
			$transport  = $auth['transport'];
			$db         = $auth['db'];
			$reach_url  = $reach_url ? $reach_url : (string) ( $auth['reach_url'] ?? '' );
			$reach_host = $reach_url === (string) ( $auth['reach_url'] ?? '' ) ? (string) ( $auth['reach_host'] ?? '' ) : '';
		}

		$t = LU3G_TR_Transport::make( $transport );
		if ( is_wp_error( $t ) ) {
			wp_send_json_error( array( 'message' => $t->get_error_message() ) );
		}

		$job = LU3G_TR_Job::create(
			array(
				'destination'  => $destination,
				'site_url'     => $site_url,
				'reach_url'    => $reach_url,
				'reach_host'   => $reach_host,
				'member'       => (string) ( $auth['member'] ?? '' ),
				'transport'    => $transport,
				'db'           => $db,
				'provision_id' => (string) ( $auth['provision_id'] ?? '' ),
				'token'        => (string) ( $auth['token'] ?? '' ),
			)
		);
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( LU3G_TR_Job::public_state( $job ) );
	}

	public static function ajax_step() {
		self::guard();
		wp_send_json_success( LU3G_TR_Job::step() );
	}

	public static function ajax_resume() {
		self::guard();
		$r = LU3G_TR_Job::resume();
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( $r );
	}

	public static function ajax_cancel() {
		self::guard();
		LU3G_TR_Job::discard( true );
		wp_send_json_success( array( 'phase' => 'none' ) );
	}
}
