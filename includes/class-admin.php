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
		foreach ( array( 'test', 'start', 'step', 'resume', 'cancel', 'lookup' ) as $a ) {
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
		add_filter(
			'admin_body_class',
			function ( $c ) {
				return $c . ' lu3g-transfer-page';
			}
		);
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">Apri</a>' );
		return $links;
	}

	public static function assets() {
		wp_enqueue_style( 'lu3g-transfer', LU3G_TR_URL . 'assets/css/admin.css', array(), LU3G_TR_VERSION );
		wp_add_inline_style( 'lu3g-transfer', '@font-face{font-family:"LU3G Manrope";src:url(' . esc_url( LU3G_TR_URL . 'assets/fonts/manrope-latin-wght.woff2' ) . ') format("woff2");font-weight:200 800;font-display:swap}' );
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
		$auth     = LU3G_TR_Auth::status();
		$plesk_ok = 'bridge' === $auth;
		$logo     = (string) file_get_contents( LU3G_TR_PATH . 'assets/lu3g-logo.svg' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$states   = array(
			'bridge'  => array( 'is-ok', 'Bridge collegato' ),
			'dev'     => array( 'is-warn', 'Modalità di prova' ),
			'blocked' => array( 'is-off', 'Bridge non configurato' ),
		);
		$state    = $states[ $auth ] ?? $states['blocked'];
		?>
		<div class="wrap lu3g-transfer"><h1 class="screen-reader-text">LU3G Transfer</h1>
			<header class="lt-hero"><div class="lt-hero__glow" aria-hidden="true"></div>
				<div class="lt-hero__brand"><div class="lt-hero__logo"><?php echo $logo; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- SVG del plugin ?></div><div>
					<p class="lt-hero__eyebrow">LU3G Transfer</p>
					<h2 class="lt-hero__title">Trasferisci il sito</h2>
					<p class="lt-hero__lead">Copia questo sito su un altro spazio: file, database e indirizzi aggiornati, anche nei dati serializzati e in Elementor. Il sito attuale resta com'è.</p>
				</div></div>
				<dl class="lt-stats lt-stats--2">
					<div><dt>Sito di partenza</dt><dd class="lt-stats__url"><?php echo esc_html( home_url() ); ?></dd></div>
					<div><dt>Codici di conferma</dt><dd class="lt-stats__small lt-state <?php echo esc_attr( $state[0] ); ?>"><?php echo esc_html( $state[1] ); ?></dd></div>
				</dl>
			</header>

			<?php if ( is_multisite() ) : ?>
				<div class="lt-alert lt-alert--error" role="status"><strong>I siti multisite non sono ancora supportati.</strong></div>
				</div>
				<?php return; ?>
			<?php endif; ?>

			<?php if ( 'blocked' === $auth ) : ?>
				<div class="lt-alert lt-alert--warn" role="status"><strong>Indirizzo del LU3G Bridge non configurato:</strong> i trasferimenti sono bloccati.</div>
			<?php elseif ( 'dev' === $auth ) : ?>
				<div class="lt-alert lt-alert--warn" role="status"><strong>Modalità di prova attiva</strong> (<code>LU3G_TRANSFER_ALLOW_WITHOUT_BRIDGE</code>): l'hosting libero parte senza codice e i Plesk sono disattivati. Da non usare sui siti dei clienti.</div>
			<?php endif; ?>

			<div class="lt-body">
			<section id="lu3g-tr-progress" class="lt-card lt-progress" hidden>
				<div class="lt-progress__head"><h3 id="lu3g-tr-phase">—</h3></div>
				<div class="lt-bar"><span id="lu3g-tr-bar"></span></div>
				<p id="lu3g-tr-percent" class="lt-msg is-muted"></p>
				<ol id="lu3g-tr-log" class="lt-log"></ol>
				<div class="lt-actions">
					<button type="button" class="lt-btn" id="lu3g-tr-cancel">Annulla trasferimento</button>
					<button type="button" class="lt-btn lt-btn--primary" id="lu3g-tr-resume" hidden>Riprendi</button>
					<button type="button" class="lt-btn" id="lu3g-tr-new" hidden>Nuovo trasferimento</button>
					<a class="lt-btn lt-btn--primary" id="lu3g-tr-open" href="#" target="_blank" rel="noopener" hidden>Apri il nuovo sito</a>
				</div>
				<p class="lt-note">Tieni aperta questa pagina finché il trasferimento non è finito. Se la chiudi, riaprendola puoi riprendere da dove si era fermato.</p>
			</section>

			<form id="lu3g-tr-form" autocomplete="off">
				<section class="lt-card">
					<?php echo self::head( 1, 'Dove trasferire', 'Sui Plesk LU3G il Bridge crea da solo abbonamento, database e FTP. Per un altro hosting servono i suoi accessi.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
					<div class="lt-dest" role="radiogroup" aria-label="Dove trasferire">
						<label class="lt-option<?php echo $plesk_ok ? '' : ' is-disabled'; ?>">
							<input type="radio" name="destination" value="plesk1" <?php checked( $plesk_ok ); ?> <?php disabled( ! $plesk_ok ); ?>>
							<span class="lt-option__name"><span class="lt-radio" aria-hidden="true"></span>Plesk 1</span>
							<span class="lt-option__desc">Server LU3G 5.9.54.220. Abbonamento, database e FTP creati in automatico.</span>
							<?php if ( ! $plesk_ok ) : ?><span class="lt-option__badge">Richiede il LU3G Bridge</span><?php endif; ?>
						</label>
						<label class="lt-option<?php echo $plesk_ok ? '' : ' is-disabled'; ?>">
							<input type="radio" name="destination" value="plesk2" <?php disabled( ! $plesk_ok ); ?>>
							<span class="lt-option__name"><span class="lt-radio" aria-hidden="true"></span>Plesk 2</span>
							<span class="lt-option__desc">Server LU3G 144.76.108.9. Abbonamento, database e FTP creati in automatico.</span>
							<?php if ( ! $plesk_ok ) : ?><span class="lt-option__badge">Richiede il LU3G Bridge</span><?php endif; ?>
						</label>
						<label class="lt-option">
							<input type="radio" name="destination" value="free" <?php checked( ! $plesk_ok ); ?>>
							<span class="lt-option__name"><span class="lt-radio" aria-hidden="true"></span>Hosting libero</span>
							<span class="lt-option__desc">Hosting Shellrent del vostro account: tutto automatico. Altri hosting: servono accessi FTP o SFTP e un database vuoto.</span>
						</label>
					</div>
				</section>

				<section class="lt-card">
					<?php echo self::head( 2, 'Nuovo sito', 'L\'indirizzo che avrà il sito, con https o http e con o senza www, esattamente come dovrà essere.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
					<div class="lt-grid">
						<label class="lt-field"><span>Indirizzo del nuovo sito</span>
							<input type="url" id="lu3g-site-url" name="site_url" class="lt-input" placeholder="https://www.nuovo-dominio.it" required>
							<small>Se il sito di partenza è in una sottocartella, il nuovo può stare direttamente nella radice del dominio.</small></label>
						<label class="lt-field"><span>Indirizzo temporaneo</span>
							<input type="url" id="lu3g-reach-url" name="reach_url" class="lt-input" placeholder="facoltativo">
							<small data-for="free">Solo se il dominio non punta ancora al nuovo spazio: l'indirizzo con cui lo spazio risponde già (es. l'anteprima dell'hosting).</small>
							<small data-for="plesk">Sui Plesk non serve: il nuovo spazio viene raggiunto tramite l'IP del server anche se il dominio non punta ancora lì.</small></label>
					</div>
				</section>

				<section class="lt-card lt-srcheck" id="lu3g-sr-check" data-state="empty" hidden aria-live="polite">
					<span class="lt-srcheck__icon" aria-hidden="true"></span>
					<div><strong id="lu3g-sr-title"></strong><p id="lu3g-sr-desc"></p></div>
				</section>
				<div data-for="free" id="lu3g-manual">
					<section class="lt-card">
						<?php echo self::head( 3, 'Accesso ai file', 'Gli accessi FTP o SFTP del nuovo hosting.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
						<div class="lt-grid lt-grid--3">
							<label class="lt-field"><span>Host</span><input type="text" id="lu3g-host" name="host" class="lt-input" placeholder="ftp.nuovo-dominio.it"></label>
							<label class="lt-field"><span>Protocollo</span><select id="lu3g-protocol" name="protocol">
								<option value="sftp">SFTP (consigliato)</option>
								<option value="ftps">FTPS (FTP con TLS)</option>
								<option value="ftp">FTP (non cifrato)</option>
							</select></label>
							<label class="lt-field"><span>Porta</span><input type="number" name="port" class="lt-input" placeholder="22"></label>
						</div>
						<div class="lt-grid" style="margin-top:18px">
							<label class="lt-field"><span>Utente</span><input type="text" id="lu3g-user" name="user" class="lt-input" autocomplete="off"></label>
							<label class="lt-field"><span>Password</span><input type="password" id="lu3g-pass" name="pass" class="lt-input" autocomplete="new-password"></label>
							<label class="lt-field lt-field--wide"><span>Cartella del sito</span><input type="text" id="lu3g-path" name="path" class="lt-input" placeholder="/httpdocs">
								<small>La cartella che il dominio apre sul server (su Plesk di solito <code>/httpdocs</code>, su cPanel <code>/public_html</code>). Vuota = cartella iniziale dell'utente.</small></label>
						</div>
						<div class="lt-inline"><button type="button" class="lt-btn" id="lu3g-tr-test">Prova la connessione</button> <span id="lu3g-tr-test-result" class="lt-msg is-muted"></span></div>
					</section>

					<section class="lt-card">
						<?php echo self::head( 4, 'Database di destinazione', 'Un database vuoto creato sul nuovo hosting.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
						<div class="lt-grid">
							<label class="lt-field"><span>Host del database</span><input type="text" id="lu3g-db-host" name="db_host" class="lt-input" value="localhost"></label>
							<label class="lt-field"><span>Nome del database</span><input type="text" id="lu3g-db-name" name="db_name" class="lt-input"></label>
							<label class="lt-field"><span>Utente</span><input type="text" id="lu3g-db-user" name="db_user" class="lt-input" autocomplete="off"></label>
							<label class="lt-field"><span>Password</span><input type="password" id="lu3g-db-pass" name="db_pass" class="lt-input" autocomplete="new-password"></label>
						</div>
						<p class="lt-note">Le tabelle con prefisso <code><?php echo esc_html( $wpdb->prefix ); ?></code> eventualmente già presenti nel database verranno sostituite.</p>
					</section>
				</div>

				<section class="lt-card">
					<?php echo self::head( 0, 'Sul nuovo sito', 'Impostazioni applicate a fine trasferimento.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
					<div class="lt-grid">
						<div class="lt-box"><label class="lt-toggle"><input type="checkbox" name="seo" value="1" checked><span class="lt-toggle__ui" aria-hidden="true"></span><span><strong>Visibile ai motori di ricerca</strong><small>Toglie la spunta "Scoraggia i motori di ricerca" (Impostazioni → Lettura), così il sito sul dominio ufficiale può essere indicizzato.</small></span></label></div>
						<div class="lt-box" data-for="plesk" id="lu3g-dns-box"><label class="lt-toggle"><input type="checkbox" name="dns" value="1" checked><span class="lt-toggle__ui" aria-hidden="true"></span><span><strong>DNS su Shellrent</strong><small>Se il dominio è sul nostro account Shellrent, a fine trasferimento il dominio e il www vengono puntati al Plesk scelto (o all'hosting Shellrent). Posta e altri record restano com'erano.</small></span></label></div>
						<div class="lt-box"><label class="lt-toggle"><input type="checkbox" name="maintenance" value="1" checked><span class="lt-toggle__ui" aria-hidden="true"></span><span><strong>Manutenzione attiva</strong><small>Installa e attiva LU3G Manutenzione con la schermata accesa: i visitatori la vedono finché non la spegni da LU3G → Manutenzione.</small></span></label></div>
					</div>
				</section>

				<section class="lt-card">
					<?php echo self::head( 0, 'Conferma', 'Ogni trasferimento va confermato da una persona del team LU3G.' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head() fa l'escape ?>
					<div class="lt-confirm">
						<input type="text" id="lu3g-code" name="code" data-hide-dev="1" class="lt-input lt-code" inputmode="numeric" pattern="[0-9 ]*" maxlength="7" placeholder="000000" aria-label="Codice di conferma">
						<small class="lt-help">Il codice a 6 cifre dell'app di autenticazione (Google Authenticator, Microsoft Authenticator, 1Password) collegata al LU3G Bridge.</small>
					</div>
				</section>

				<p class="lt-msg is-error" id="lu3g-tr-form-error" hidden></p>
				<div class="lt-savebar"><span class="lt-savebar__text">Il sito attuale non viene toccato: si crea una copia sul nuovo spazio.</span><span class="lt-savebar__actions"><button type="submit" class="lt-btn lt-btn--primary" id="lu3g-tr-start" <?php disabled( 'blocked', $auth ); ?>>Avvia il trasferimento</button></span></div>
			</form>
			</div>
			<p class="lt-foot">LU3G Transfer <?php echo esc_html( LU3G_TR_VERSION ); ?></p>
		</div>
		<?php
	}

	/** Titolo di una card, con il numero del passo (0 = senza numero). */
	private static function head( $n, $title, $desc = '' ) {
		return '<div class="lt-card__head"><h3>' . ( $n ? '<span class="lt-step">' . (int) $n . '</span>' : '' ) . esc_html( $title ) . '</h3>' . ( $desc ? '<p>' . esc_html( $desc ) . '</p>' : '' ) . '</div>';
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

	/** Hosting libero: il dominio è un hosting Shellrent? Allora gli accessi li prende il Bridge. */
	public static function ajax_lookup() {
		self::guard();
		$site_url = esc_url_raw( self::field( 'site_url' ), array( 'http', 'https' ) );
		wp_send_json_success( array( 'shellrent' => $site_url ? LU3G_TR_Auth::is_shellrent( $site_url ) : false ) );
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

		// Hosting libero su un hosting Shellrent dell'account: accessi automatici come per i Plesk
		if ( 'free' === $destination && LU3G_TR_Auth::is_shellrent( $site_url ) ) {
			$destination = 'shellrent';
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
		$notes = array();
		if ( 'shellrent' === $destination ) {
			$found = self::shellrent_setup( $transport, $db );
			if ( is_wp_error( $found ) ) {
				wp_send_json_error( array( 'message' => $found->get_error_message() ) );
			}
			$notes = $found;
		}

		// posta: casella smtp@dominio, DKIM e record DNS dal Bridge; LU3G Mail lo configura l'installer
		$smtp = array();
		if ( 'free' !== $destination && ! empty( $auth['provision_id'] ) ) {
			$mail = LU3G_TR_Auth::mail( (string) $auth['provision_id'], (string) ( $auth['token'] ?? '' ) );
			if ( is_wp_error( $mail ) ) {
				$notes[] = 'Posta non configurata: ' . $mail->get_error_message() . '.';
			} else {
				foreach ( (array) ( $mail['notes'] ?? array() ) as $n ) {
					$notes[] = rtrim( (string) $n, '.' ) . '.';
				}
				$smtp = is_array( $mail['smtp'] ?? null ) ? $mail['smtp'] : array();
			}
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
				'notes'        => $notes,
				'smtp'         => $smtp,
				'options'      => array(
					'seo'         => '1' === self::field( 'seo' ),
					'maintenance' => '1' === self::field( 'maintenance' ),
					'dns'         => 'free' !== $destination && '1' === self::field( 'dns' ),
				),
			)
		);
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( LU3G_TR_Job::public_state( $job ) );
	}

	/**
	 * Hosting Shellrent: FTPS se il server lo accetta (altrimenti FTP), cartella del sito e host del database
	 * ricavati dall'hosting stesso. Aggiorna $transport e $db. @return string[]|WP_Error righe per il registro
	 */
	private static function shellrent_setup( array &$transport, array &$db ) {
		$notes = array();
		$t     = LU3G_TR_Transport::make( $transport );
		$ok    = is_wp_error( $t ) ? $t : $t->connect();
		if ( is_wp_error( $ok ) && ! empty( $transport['fallback'] ) ) {
			$transport['protocol'] = $transport['fallback'];
			$t                     = LU3G_TR_Transport::make( $transport );
			$ok                    = is_wp_error( $t ) ? $t : $t->connect();
		}
		if ( is_wp_error( $ok ) ) {
			return new WP_Error( 'lu3g_tr_sr', 'Hosting Shellrent: ' . $ok->get_error_message() );
		}
		$notes[] = 'Hosting Shellrent: accessi presi in automatico (' . strtoupper( $transport['protocol'] ) . ' su ' . $transport['host'] . ', database ' . $db['name'] . ').';
		if ( ! empty( $transport['detect_root'] ) ) {
			$transport['path'] = $t->detect_root();
			$t->set_root( $transport['path'] );
		}
		$notes[] = 'Cartella del sito: ' . ( '' === $transport['path'] ? 'quella iniziale dell\'FTP' : $transport['path'] ) . '.';
		if ( ! empty( $db['detect_host'] ) ) {
			$host = $t->existing_db_host();
			if ( '' !== $host ) {
				$db['host'] = $host;
				$notes[]    = 'Host del database preso dal wp-config.php già presente: ' . $host . '.';
			}
		}
		$t->close();
		unset( $transport['fallback'], $transport['detect_root'], $db['detect_host'] );
		return $notes;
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
