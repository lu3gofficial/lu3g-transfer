<?php
/**
 * Invio dei file alla destinazione: FTP, FTPS (FTP su TLS esplicito) o SFTP.
 *
 * I file grandi viaggiano a fette (put_slice, qualche MB l'una) che l'installer ricompone sulla destinazione: ogni
 * invio dura poco, e se uno si interrompe si rimanda solo quella fetta. Non serve che il server FTP sappia riprendere.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class LU3G_TR_Transport {

	/** @var array host, port, user, pass, path */
	protected $cfg;

	public function __construct( array $cfg ) {
		$this->cfg = $cfg;
	}

	/**
	 * @param array $cfg protocol (ftp|ftps|sftp), host, port, user, pass, path.
	 * @return LU3G_TR_Transport|WP_Error
	 */
	public static function make( array $cfg ) {
		switch ( $cfg['protocol'] ?? '' ) {
			case 'sftp':
				if ( ! class_exists( '\phpseclib3\Net\SFTP' ) ) {
					return new WP_Error( 'lu3g_tr_sftp', 'SFTP non disponibile: manca la libreria phpseclib nel pacchetto del plugin.' );
				}
				return new LU3G_TR_Transport_SFTP( $cfg );
			case 'ftp':
			case 'ftps':
				if ( ! function_exists( 'ftp_connect' ) ) {
					return new WP_Error( 'lu3g_tr_ftp', 'Su questo server PHP non ha l\'estensione FTP: usa SFTP.' );
				}
				if ( 'ftps' === $cfg['protocol'] && ! function_exists( 'ftp_ssl_connect' ) ) {
					return new WP_Error( 'lu3g_tr_ftps', 'Su questo server PHP non supporta FTPS: usa SFTP o FTP.' );
				}
				return new LU3G_TR_Transport_FTP( $cfg );
		}
		return new WP_Error( 'lu3g_tr_protocol', 'Protocollo non valido.' );
	}

	/** Cartella del sito sul server, senza barra finale ("" = cartella iniziale dell'utente). */
	public function root() {
		return rtrim( (string) ( $this->cfg['path'] ?? '' ), '/' );
	}

	public function remote( $name ) {
		$root = $this->root();
		return ( '' === $root ? '' : $root . '/' ) . ltrim( $name, '/' );
	}

	/** @return true|WP_Error */
	abstract public function connect();

	/**
	 * Invia un file intero (piccolo: installer, file di prova).
	 *
	 * @return true|WP_Error
	 */
	public function put( $local, $remote ) {
		$size = filesize( $local );
		return $this->put_slice( $local, 0, $size, $remote );
	}

	/**
	 * Invia $length byte di $local a partire da $offset come file remoto $remote (sovrascritto se c'è).
	 *
	 * @return true|WP_Error
	 */
	abstract public function put_slice( $local, $offset, $length, $remote );

	abstract public function size( $remote );

	abstract public function delete( $remote );

	abstract public function mkdir_p( $dir );

	abstract public function close();

	/** Nomi dei file e delle cartelle in $dir ("" = cartella iniziale). @return string[] */
	abstract public function names( $dir );

	/** Contenuto di un file remoto piccolo, o null. */
	abstract public function contents( $remote );

	/** La cartella esiste? */
	abstract public function is_dir( $dir );

	/**
	 * Cerca la cartella pubblica del sito quando non la si conosce (hosting Shellrent): una delle cartelle tipiche,
	 * altrimenti quella iniziale. @return string
	 */
	public function detect_root() {
		$names = array_map( 'strtolower', array_map( 'basename', $this->names( '' ) ) );
		if ( in_array( 'wp-config.php', $names, true ) ) {
			return '';
		}
		foreach ( array( 'www', 'web', 'httpdocs', 'public_html', 'htdocs', 'html' ) as $d ) {
			// relativa alla cartella iniziale: funziona con e senza chroot dell'utente FTP
			if ( in_array( $d, $names, true ) && $this->is_dir( $d ) ) {
				return $d;
			}
		}
		return '';
	}

	/** DB_HOST del wp-config.php già presente nella cartella del sito, se c'è. */
	public function existing_db_host() {
		$cfg = $this->contents( $this->remote( 'wp-config.php' ) );
		if ( $cfg && preg_match( "/define\\s*\\(\\s*['\"]DB_HOST['\"]\\s*,\\s*['\"]([^'\"]+)['\"]/", $cfg, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function set_root( $path ) {
		$this->cfg['path'] = $path;
	}

	/** Prova di connessione e scrittura nella cartella del sito. @return true|WP_Error */
	public function test() {
		$ok = $this->connect();
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$probe = tempnam( get_temp_dir(), 'lu3g' );
		file_put_contents( $probe, 'lu3g-transfer ' . gmdate( 'c' ) );
		$remote = $this->remote( 'lu3g-transfer-probe-' . wp_generate_password( 8, false ) . '.txt' );
		$put    = $this->put( $probe, $remote );
		@unlink( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( true !== $put ) {
			$this->close();
			return is_wp_error( $put ) ? $put : new WP_Error( 'lu3g_tr_probe', 'Connessione riuscita, ma non riesco a scrivere nella cartella del sito.' );
		}
		$this->delete( $remote );
		$this->close();
		return true;
	}
}

final class LU3G_TR_Transport_FTP extends LU3G_TR_Transport {

	private $conn;

	public function connect() {
		$host = (string) $this->cfg['host'];
		$port = (int) ( $this->cfg['port'] ?? 21 ) ?: 21;
		$conn = 'ftps' === $this->cfg['protocol'] ? @ftp_ssl_connect( $host, $port, 20 ) : @ftp_connect( $host, $port, 20 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $conn ) {
			return new WP_Error( 'lu3g_tr_connect', sprintf( 'Non riesco a collegarmi a %s:%d.', $host, $port ) );
		}
		if ( ! @ftp_login( $conn, (string) $this->cfg['user'], (string) $this->cfg['pass'] ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			ftp_close( $conn );
			return new WP_Error( 'lu3g_tr_login', 'Utente o password FTP non accettati.' );
		}
		ftp_pasv( $conn, true );
		// Alcuni server dietro NAT annunciano un IP privato in modalità passiva: si usa quello del server.
		if ( defined( 'FTP_USEPASVADDRESS' ) ) {
			@ftp_set_option( $conn, FTP_USEPASVADDRESS, false ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		$this->conn = $conn;
		$root       = $this->root();
		if ( '' !== $root && ! @ftp_chdir( $conn, $root ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return new WP_Error( 'lu3g_tr_path', sprintf( 'La cartella "%s" non esiste sul server.', $root ) );
		}
		if ( '' !== $root ) {
			ftp_chdir( $conn, '/' );
		}
		return true;
	}

	public function put_slice( $local, $offset, $length, $remote ) {
		$fh  = fopen( $local, 'rb' );
		$tmp = fopen( 'php://temp/maxmemory:' . ( 16 * MB_IN_BYTES ), 'w+b' );
		stream_copy_to_stream( $fh, $tmp, $length, $offset );
		fclose( $fh );
		rewind( $tmp );
		$ok = @ftp_fput( $this->conn, $remote, $tmp, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		fclose( $tmp );
		return $ok ? true : new WP_Error( 'lu3g_tr_put', sprintf( 'Invio di %s non riuscito.', basename( $remote ) ) );
	}

	public function size( $remote ) {
		return (int) @ftp_size( $this->conn, $remote ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	public function delete( $remote ) {
		return @ftp_delete( $this->conn, $remote ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	public function mkdir_p( $dir ) {
		$path = '' === $dir || '/' !== $dir[0] ? '' : '/';
		foreach ( array_filter( explode( '/', $dir ), 'strlen' ) as $part ) {
			$path .= $part;
			@ftp_mkdir( $this->conn, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$path .= '/';
		}
		return true;
	}

	public function close() {
		if ( $this->conn ) {
			@ftp_close( $this->conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$this->conn = null;
		}
	}

	public function names( $dir ) {
		$list = @ftp_nlist( $this->conn, '' === $dir ? '.' : $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return is_array( $list ) ? $list : array();
	}

	public function contents( $remote ) {
		$tmp = fopen( 'php://temp', 'w+b' );
		$ok  = @ftp_fget( $this->conn, $tmp, $remote, FTP_BINARY ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		rewind( $tmp );
		$data = $ok ? stream_get_contents( $tmp, 1048576 ) : null;
		fclose( $tmp );
		return $data;
	}

	public function is_dir( $dir ) {
		$here = @ftp_pwd( $this->conn ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! @ftp_chdir( $this->conn, $dir ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
			return false;
		}
		@ftp_chdir( $this->conn, $here ? $here : '/' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		return true;
	}
}

final class LU3G_TR_Transport_SFTP extends LU3G_TR_Transport {

	/** @var \phpseclib3\Net\SFTP */
	private $sftp;

	public function connect() {
		$host = (string) $this->cfg['host'];
		$port = (int) ( $this->cfg['port'] ?? 22 ) ?: 22;
		try {
			$sftp = new \phpseclib3\Net\SFTP( $host, $port, 20 );
			if ( ! $sftp->login( (string) $this->cfg['user'], (string) $this->cfg['pass'] ) ) {
				return new WP_Error( 'lu3g_tr_login', 'Utente o password SFTP non accettati.' );
			}
		} catch ( \Throwable $e ) {
			return new WP_Error( 'lu3g_tr_connect', sprintf( 'Non riesco a collegarmi a %s:%d (%s).', $host, $port, $e->getMessage() ) );
		}
		$this->sftp = $sftp;
		$root       = $this->root();
		if ( '' !== $root && ! $sftp->is_dir( $root ) ) {
			return new WP_Error( 'lu3g_tr_path', sprintf( 'La cartella "%s" non esiste sul server.', $root ) );
		}
		return true;
	}

	public function put_slice( $local, $offset, $length, $remote ) {
		$data = (string) file_get_contents( $local, false, null, $offset, $length );
		try {
			$ok = $this->sftp->put( $remote, $data, \phpseclib3\Net\SFTP::SOURCE_STRING );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'lu3g_tr_put', sprintf( 'Invio di %s non riuscito (%s).', basename( $remote ), $e->getMessage() ) );
		}
		return $ok ? true : new WP_Error( 'lu3g_tr_put', sprintf( 'Invio di %s non riuscito.', basename( $remote ) ) );
	}

	public function size( $remote ) {
		$size = $this->sftp->filesize( $remote );
		return false === $size ? -1 : (int) $size;
	}

	public function delete( $remote ) {
		return $this->sftp->delete( $remote, false );
	}

	public function mkdir_p( $dir ) {
		return $this->sftp->is_dir( $dir ) || $this->sftp->mkdir( $dir, -1, true );
	}

	public function close() {
		if ( $this->sftp ) {
			$this->sftp->disconnect();
			$this->sftp = null;
		}
	}

	public function names( $dir ) {
		$list = $this->sftp->nlist( '' === $dir ? '.' : $dir );
		return is_array( $list ) ? array_values( array_diff( $list, array( '.', '..' ) ) ) : array();
	}

	public function contents( $remote ) {
		$data = $this->sftp->get( $remote );
		return false === $data ? null : (string) $data;
	}

	public function is_dir( $dir ) {
		return $this->sftp->is_dir( $dir );
	}
}
