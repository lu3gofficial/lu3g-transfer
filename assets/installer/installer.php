<?php
/**
 * LU3G Transfer – installer temporaneo.
 *
 * Questo file viene caricato sul nuovo spazio dal plugin LU3G Transfer, risponde solo con la chiave del trasferimento,
 * scade dopo poche ore e si cancella da solo a fine lavoro. Non contiene WordPress: usa solo PHP, ZipArchive e mysqli.
 *
 * Azioni (POST, con "key"): check, extract, import, replace, config, finish.
 */

error_reporting( E_ALL & ~E_DEPRECATED & ~E_NOTICE );
ini_set( 'display_errors', '0' );
@set_time_limit( 300 );
header( 'Content-Type: application/json; charset=utf-8' );
header( 'X-Robots-Tag: noindex, nofollow' );
header( 'Cache-Control: no-store' );

$cfg = json_decode( base64_decode( '__LU3G_CONFIG__' ), true );

function lu3g_out( $data, $code = 200 ) {
	http_response_code( $code );
	echo json_encode( $data );
	exit;
}

function lu3g_fail( $msg, $code = 200 ) {
	lu3g_out( array( 'ok' => false, 'error' => $msg ), $code );
}

if ( ! is_array( $cfg ) || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
	lu3g_fail( 'not found', 404 );
}
if ( ! hash_equals( (string) $cfg['key'], (string) ( $_POST['key'] ?? '' ) ) ) {
	lu3g_fail( 'not found', 404 );
}
if ( time() > (int) $cfg['expires'] ) {
	@unlink( __FILE__ );
	lu3g_fail( 'Installer scaduto: riavvia il trasferimento.', 410 );
}

define( 'LU3G_ROOT', str_replace( '\\', '/', __DIR__ ) );
define( 'LU3G_WORK', LU3G_ROOT . '/' . $cfg['work'] );
define( 'LU3G_DEADLINE', microtime( true ) + 15 );

/* ------------------------------------------------------------------ database */

function lu3g_db() {
	global $cfg;
	static $db = null;
	if ( $db ) {
		return $db;
	}
	$host   = (string) $cfg['db']['host'];
	$port   = null;
	$socket = null;
	if ( preg_match( '/^(.+):(\d+)$/', $host, $m ) ) {
		$host = $m[1];
		$port = (int) $m[2];
	} elseif ( preg_match( '/^(.+):(\/.+)$/', $host, $m ) ) {
		$host   = $m[1];
		$socket = $m[2];
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$db = mysqli_init();
	if ( ! @$db->real_connect( $host, $cfg['db']['user'], $cfg['db']['pass'], $cfg['db']['name'], $port, $socket ) ) {
		lu3g_fail( 'Database non raggiungibile: ' . mysqli_connect_error() );
	}
	$db->set_charset( 'utf8mb4' );
	$db->query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
	return $db;
}

/** Collation di MySQL 8 che MariaDB e MySQL 5.7 non conoscono. */
function lu3g_fix_collation( $sql ) {
	return preg_replace( '/utf8mb4_0900_\w+/', 'utf8mb4_unicode_520_ci', $sql );
}

/* ------------------------------------------------------------- sostituzioni */

function lu3g_pairs() {
	global $cfg;
	static $pairs = null;
	if ( null !== $pairs ) {
		return $pairs;
	}
	$old    = rtrim( $cfg['old_url'], '/' );
	$new    = rtrim( $cfg['new_url'], '/' );
	$old_hp = preg_replace( '#^https?://#i', '', $old );
	$new_hp = preg_replace( '#^https?://#i', '', $new );
	$esc    = function ( $s ) {
		return str_replace( '/', '\\/', $s );
	};
	$pairs = array(
		'http://' . $old_hp           => $new,
		'https://' . $old_hp          => $new,
		'//' . $old_hp                => '//' . $new_hp,
		$esc( 'http://' . $old_hp )   => $esc( $new ),
		$esc( 'https://' . $old_hp )  => $esc( $new ),
		$esc( '//' . $old_hp )        => $esc( '//' . $new_hp ),
		'http%3A%2F%2F' . rawurlencode( $old_hp )  => rawurlencode( $new ),
		'https%3A%2F%2F' . rawurlencode( $old_hp ) => rawurlencode( $new ),
	);
	// indirizzo dei file di WordPress, se diverso da quello del sito (es. WordPress in /wp)
	if ( ! empty( $cfg['old_site_url'] ) ) {
		$os = preg_replace( '#^https?://#i', '', rtrim( $cfg['old_site_url'], '/' ) );
		if ( 0 === strpos( $os, $old_hp . '/' ) ) {
			// stessa base: le coppie sopra bastano
		} elseif ( $os !== $old_hp ) {
			$pairs[ 'http://' . $os ]  = $new;
			$pairs[ 'https://' . $os ] = $new;
			$pairs[ $esc( 'http://' . $os ) ]  = $esc( $new );
			$pairs[ $esc( 'https://' . $os ) ] = $esc( $new );
		}
	}
	// sito in una sottocartella (es. testing.lu3g.com/i-pomi → ipomilu3g.it): anche i link relativi
	// "/i-pomi/..." vanno riportati alla nuova cartella. Solo dopo virgolette, parentesi o "=",
	// cioè dove inizia un link, per non toccare testi che contengono la stessa parola.
	list( $old_rel, $new_rel ) = lu3g_rel();
	if ( '' !== $old_rel ) {
		foreach ( array( '"', "'", '(', '=', '\\"' ) as $q ) {
			$pairs[ $q . $old_rel . '/' ]              = $q . $new_rel . '/';
			$pairs[ $q . $esc( $old_rel . '/' ) ]      = $q . $esc( $new_rel . '/' );
			$pairs[ $q . $old_rel . $q[ strlen( $q ) - 1 ] ] = $q . ( '' === $new_rel ? '/' : $new_rel ) . $q[ strlen( $q ) - 1 ];
		}
		$pairs[ '"' . $esc( $old_rel ) . '"' ] = '"' . ( '' === $new_rel ? '\\/' : $esc( $new_rel ) ) . '"';
		unset( $pairs[ '(' . $old_rel . '(' ], $pairs[ '=' . $old_rel . '=' ] );
	}
	$old_path = rtrim( (string) $cfg['old_path'], '/' );
	if ( '' !== $old_path && $old_path !== LU3G_ROOT ) {
		$pairs[ $old_path . '/' ]       = LU3G_ROOT . '/';
		$pairs[ $esc( $old_path . '/' ) ] = $esc( LU3G_ROOT . '/' );
	}
	foreach ( $pairs as $k => $v ) {
		if ( $k === $v ) {
			unset( $pairs[ $k ] );
		}
	}
	return $pairs;
}

/** .htaccess di WordPress scritto per la sottocartella di partenza (RewriteBase /i-pomi/ ecc.). */
function lu3g_fix_htaccess() {
	global $cfg;
	$f = LU3G_ROOT . '/.htaccess';
	if ( ! is_file( $f ) ) {
		return;
	}
	list( $old_rel, $new_rel ) = lu3g_rel();
	if ( '' === $old_rel ) {
		return;
	}
	$h   = file_get_contents( $f );
	$out = preg_replace( '#(^|\s)' . preg_quote( $old_rel, '#' ) . '/#m', '$1' . $new_rel . '/', $h );
	$out = strtr( $out, lu3g_pairs() );
	if ( $out !== $h ) {
		file_put_contents( $f, $out );
	}
}

/** Testi che, se assenti, rendono inutile ogni sostituzione nel valore (controllo veloce). */
function lu3g_needles() {
	$n = array();
	foreach ( array_keys( lu3g_pairs() ) as $k ) {
		$n[ preg_replace( '#^(https?:)?(\\\\?/){2}|^https?%3A%2F%2F#i', '', $k ) ] = true;
	}
	list( $old_rel ) = lu3g_rel();
	if ( '' !== $old_rel ) {
		$n[ $old_rel ] = true;
	}
	return array_keys( $n );
}

function lu3g_has_needle( $s ) {
	foreach ( lu3g_needles() as $n ) {
		if ( '' !== $n && false !== strpos( $s, $n ) ) {
			return true;
		}
	}
	return false;
}

function lu3g_is_serialized( $s ) {
	$s = trim( $s );
	if ( strlen( $s ) < 4 || ':' !== $s[1] ) {
		return false;
	}
	return (bool) preg_match( '/^(a:\d+:\{.*\}|O:\d+:".*\}|s:\d+:".*";|[bid]:[^;]+;|N;)$/s', $s );
}

/** Sostituisce in un valore qualsiasi, rispettando le lunghezze dei dati serializzati (anche annidati). */
function lu3g_replace_value( $s ) {
	if ( ! lu3g_has_needle( $s ) ) {
		return $s;
	}
	if ( lu3g_is_serialized( $s ) ) {
		try {
			$i   = 0;
			$out = lu3g_walk( $s, $i );
			if ( $i === strlen( $s ) ) {
				return $out;
			}
		} catch ( Exception $e ) {
			// non è un serializzato valido: meglio lasciarlo com'è che romperlo
		}
		return $s;
	}
	list( $old_rel, $new_rel ) = lu3g_rel();
	if ( '' !== $old_rel ) {
		// valore che è tutto un link relativo (es. voce di menu "/i-pomi/contatti/")
		if ( $s === $old_rel ) {
			return '' === $new_rel ? '/' : $new_rel;
		}
		if ( 0 === strpos( $s, $old_rel . '/' ) ) {
			return $new_rel . '/' . strtr( substr( $s, strlen( $old_rel ) + 1 ), lu3g_pairs() );
		}
	}
	return strtr( $s, lu3g_pairs() );
}

/** Cartella del sito di partenza e di arrivo nell'indirizzo ("/i-pomi" e ""), se diverse. */
function lu3g_rel() {
	global $cfg;
	$old_rel = rtrim( (string) parse_url( $cfg['old_url'], PHP_URL_PATH ), '/' );
	$new_rel = rtrim( (string) parse_url( $cfg['new_url'], PHP_URL_PATH ), '/' );
	return $old_rel === $new_rel ? array( '', '' ) : array( $old_rel, $new_rel );
}

/** Rilegge un valore serializzato a partire da $i e lo riscrive con le stringhe sostituite. */
function lu3g_walk( $s, &$i ) {
	$t = $s[ $i ] ?? '';
	switch ( $t ) {
		case 'N':
			lu3g_expect( $s, $i, 'N;' );
			$i += 2;
			return 'N;';
		case 'b':
		case 'i':
		case 'd':
		case 'r':
		case 'R':
			$end = strpos( $s, ';', $i );
			if ( false === $end ) {
				throw new Exception( 'scalar' );
			}
			$out = substr( $s, $i, $end - $i + 1 );
			$i   = $end + 1;
			return $out;
		case 's':
			list( $len, $start ) = lu3g_len( $s, $i );
			$str                 = substr( $s, $start, $len );
			lu3g_expect( $s, $start + $len, '";' );
			$i   = $start + $len + 2;
			$new = lu3g_replace_value( $str );
			return 's:' . strlen( $new ) . ':"' . $new . '";';
		case 'a':
			$colon = strpos( $s, ':', $i + 2 );
			$n     = (int) substr( $s, $i + 2, $colon - $i - 2 );
			lu3g_expect( $s, $colon, ':{' );
			$i   = $colon + 2;
			$out = 'a:' . $n . ':{';
			for ( $k = 0; $k < 2 * $n; $k++ ) {
				$out .= lu3g_walk( $s, $i );
			}
			lu3g_expect( $s, $i, '}' );
			$i++;
			return $out . '}';
		case 'O':
			list( $len, $start ) = lu3g_len( $s, $i );
			$class               = substr( $s, $start, $len );
			lu3g_expect( $s, $start + $len, '":' );
			$j     = $start + $len + 2;
			$colon = strpos( $s, ':', $j );
			$n     = (int) substr( $s, $j, $colon - $j );
			lu3g_expect( $s, $colon, ':{' );
			$i   = $colon + 2;
			$out = 'O:' . strlen( $class ) . ':"' . $class . '":' . $n . ':{';
			for ( $k = 0; $k < 2 * $n; $k++ ) {
				$out .= lu3g_walk( $s, $i );
			}
			lu3g_expect( $s, $i, '}' );
			$i++;
			return $out . '}';
		case 'C':
			// serializzazione personalizzata: si copia così com'è
			list( $len, $start ) = lu3g_len( $s, $i );
			$j                   = $start + $len + 2;
			$colon               = strpos( $s, ':', $j );
			$dlen                = (int) substr( $s, $j, $colon - $j );
			$end                 = $colon + 2 + $dlen;
			lu3g_expect( $s, $end, '}' );
			$out = substr( $s, $i, $end + 1 - $i );
			$i   = $end + 1;
			return $out;
		case 'E':
			list( $len, $start ) = lu3g_len( $s, $i );
			lu3g_expect( $s, $start + $len, '";' );
			$out = substr( $s, $i, $start + $len + 2 - $i );
			$i   = $start + $len + 2;
			return $out;
	}
	throw new Exception( 'type' );
}

/** Legge "X:<len>:"" e restituisce lunghezza e posizione del primo byte della stringa. */
function lu3g_len( $s, $i ) {
	$colon = strpos( $s, ':', $i + 2 );
	if ( false === $colon || ':"' !== substr( $s, $colon, 2 ) ) {
		throw new Exception( 'len' );
	}
	return array( (int) substr( $s, $i + 2, $colon - $i - 2 ), $colon + 2 );
}

function lu3g_expect( $s, $pos, $what ) {
	if ( substr( $s, $pos, strlen( $what ) ) !== $what ) {
		throw new Exception( 'expect' );
	}
}

/* ------------------------------------------------------------------- fette */

/** Ricompone name.0, name.1, ... in name (se non è già stato fatto) e cancella le fette. */
function lu3g_join( $name ) {
	$file = LU3G_WORK . '/' . $name;
	if ( ! is_file( $file . '.0' ) ) {
		return is_file( $file );
	}
	$out = fopen( $file, 'wb' );
	for ( $k = 0; is_file( $file . '.' . $k ); $k++ ) {
		$in = fopen( $file . '.' . $k, 'rb' );
		stream_copy_to_stream( $in, $out );
		fclose( $in );
	}
	fclose( $out );
	for ( $j = 0; $j < $k; $j++ ) {
		@unlink( $file . '.' . $j );
	}
	return true;
}

/* ------------------------------------------------------------------- azioni */

$action = (string) ( $_POST['action'] ?? '' );

switch ( $action ) {

	case 'check':
		$problems = array();
		if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
			$problems[] = 'PHP ' . PHP_VERSION . ' troppo vecchio (serve 7.4 o più).';
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			$problems[] = 'Manca l\'estensione PHP zip.';
		}
		if ( ! class_exists( 'mysqli' ) ) {
			$problems[] = 'Manca l\'estensione PHP mysqli.';
		}
		if ( ! is_writable( LU3G_ROOT ) ) {
			$problems[] = 'PHP non può scrivere nella cartella del sito.';
		}
		if ( $problems ) {
			lu3g_fail( implode( ' ', $problems ) );
		}
		$db = lu3g_db();
		lu3g_out(
			array(
				'ok'       => true,
				'php'      => PHP_VERSION,
				'mysql'    => $db->server_info,
				'existing' => file_exists( LU3G_ROOT . '/wp-config.php' ),
				'free'     => function_exists( 'disk_free_space' ) ? @disk_free_space( LU3G_ROOT ) : null,
			)
		);

	case 'extract':
		$name = (string) ( $_POST['part'] ?? '' );
		$file = LU3G_WORK . '/' . $name;
		if ( ! preg_match( '/^part-\d+\.zip$/', $name ) || ! lu3g_join( $name ) ) {
			lu3g_fail( 'Pezzo dell\'archivio non trovato: ' . $name );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file ) ) {
			lu3g_fail( 'Pezzo dell\'archivio danneggiato: ' . $name );
		}
		if ( ! $zip->extractTo( LU3G_ROOT ) ) {
			$zip->close();
			lu3g_fail( 'Estrazione non riuscita (' . $name . '): spazio o permessi.' );
		}
		$zip->close();
		@unlink( $file );
		lu3g_out( array( 'ok' => true ) );

	case 'import':
		$file = LU3G_WORK . '/' . $cfg['sql'];
		lu3g_join( $cfg['sql'] );
		clearstatcache();
		$total = (int) @filesize( $file );
		if ( ! $total ) {
			lu3g_fail( 'File del database non trovato.' );
		}
		$db  = lu3g_db();
		$pos = (int) ( $_POST['pos'] ?? 0 );
		$fh  = fopen( $file, 'rb' );
		fseek( $fh, $pos );
		while ( microtime( true ) < LU3G_DEADLINE ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			$sql = rtrim( $line, "\r\n" );
			if ( '' === $sql ) {
				continue;
			}
			if ( ! $db->query( $sql ) ) {
				$err = $db->errno;
				if ( 1273 === $err || 1115 === $err ) { // collation o charset sconosciuti
					$sql = lu3g_fix_collation( $sql );
					if ( $db->query( $sql ) ) {
						continue;
					}
				}
				fclose( $fh );
				lu3g_fail( 'Errore SQL ' . $db->errno . ': ' . $db->error . ' — ' . substr( $sql, 0, 120 ) );
			}
		}
		$pos = ftell( $fh );
		fclose( $fh );
		lu3g_out( array( 'ok' => true, 'pos' => $pos, 'total' => $total, 'finished' => $pos >= $total ) );

	case 'replace':
		$db     = lu3g_db();
		$tables = array();
		$res    = $db->query( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" );
		while ( $row = $res->fetch_row() ) {
			if ( 0 === strpos( $row[0], $cfg['prefix'] ) ) {
				$tables[] = $row[0];
			}
		}
		sort( $tables );
		$t       = (int) ( $_POST['t'] ?? 0 );
		$offset  = (int) ( $_POST['offset'] ?? 0 );
		$changed = 0;
		if ( ! lu3g_pairs() ) {
			lu3g_out( array( 'ok' => true, 'finished' => true, 'changed' => 0, 'tables' => count( $tables ) ) );
		}
		while ( $t < count( $tables ) && microtime( true ) < LU3G_DEADLINE ) {
			$table = $tables[ $t ];
			$q     = '`' . str_replace( '`', '``', $table ) . '`';
			$pk    = array();
			$keys  = $db->query( "SHOW KEYS FROM $q WHERE Key_name = 'PRIMARY'" );
			while ( $k = $keys->fetch_assoc() ) {
				$pk[ (int) $k['Seq_in_index'] ] = $k['Column_name'];
			}
			ksort( $pk );
			if ( ! $pk ) {
				$t++;
				$offset = 0;
				continue; // senza chiave primaria non si può aggiornare riga per riga
			}
			$order = implode( ',', array_map( function ( $c ) { return '`' . str_replace( '`', '``', $c ) . '`'; }, $pk ) );
			$rows  = $db->query( "SELECT * FROM $q ORDER BY $order LIMIT $offset, 200" );
			$n     = 0;
			while ( $row = $rows->fetch_assoc() ) {
				$n++;
				$set = array();
				foreach ( $row as $col => $val ) {
					if ( null === $val || 'guid' === $col || in_array( $col, $pk, true ) ) {
						continue;
					}
					$new = lu3g_replace_value( $val );
					if ( $new !== $val ) {
						$set[] = '`' . str_replace( '`', '``', $col ) . "` = '" . $db->real_escape_string( $new ) . "'";
					}
				}
				if ( $set ) {
					$where = array();
					foreach ( $pk as $c ) {
						$where[] = '`' . str_replace( '`', '``', $c ) . "` = '" . $db->real_escape_string( $row[ $c ] ) . "'";
					}
					$db->query( "UPDATE $q SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) );
					$changed++;
				}
			}
			if ( $n < 200 ) {
				$t++;
				$offset = 0;
			} else {
				$offset += 200;
			}
		}
		lu3g_out( array( 'ok' => true, 't' => $t, 'offset' => $offset, 'tables' => count( $tables ), 'changed' => $changed, 'finished' => $t >= count( $tables ) ) );

	case 'config':
		$src = LU3G_ROOT . '/lu3g-transfer-wp-config-source.php';
		$php = is_file( $src ) ? file_get_contents( $src ) : '';
		if ( '' === $php ) {
			if ( ! is_file( LU3G_ROOT . '/wp-config-sample.php' ) ) {
				lu3g_fail( 'wp-config.php del sito di partenza non trovato nell\'archivio.' );
			}
			$php = file_get_contents( LU3G_ROOT . '/wp-config-sample.php' );
		}
		$set = function ( $php, $name, $value ) {
			$re   = '/define\s*\(\s*([\'"])' . preg_quote( $name, '/' ) . '\1\s*,\s*(?:\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[^)]*?)\s*\)\s*;/';
			$line = "define( '" . $name . "', '" . addcslashes( $value, "'\\" ) . "' );";
			$out  = preg_replace_callback(
				$re,
				function () use ( $line ) {
					return $line;
				},
				$php,
				1,
				$count
			);
			return $count ? $out : preg_replace( '/<\?php/', "<?php\n" . $line, $php, 1 );
		};
		foreach ( array( 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASSWORD' => 'pass', 'DB_HOST' => 'host' ) as $const => $k ) {
			$php = $set( $php, $const, (string) $cfg['db'][ $k ] );
		}
		$php = preg_replace( '/\$table_prefix\s*=\s*[\'"][^\'"]*[\'"]\s*;/', "\$table_prefix = '" . addcslashes( $cfg['prefix'], "'\\" ) . "';", $php, 1 );
		// URL o percorsi scritti a mano in wp-config.php (WP_HOME, WP_SITEURL, WP_CONTENT_DIR...)
		$php = strtr( $php, lu3g_pairs() );
		if ( false === file_put_contents( LU3G_ROOT . '/wp-config.php', $php ) ) {
			lu3g_fail( 'Non riesco a scrivere wp-config.php.' );
		}
		@unlink( $src );
		lu3g_fix_htaccess();
		lu3g_out( array( 'ok' => true ) );

	case 'finish':
		$db = lu3g_db();
		$p  = '`' . str_replace( '`', '``', $cfg['prefix'] . 'options' ) . '`';
		// cache che contengono ancora il vecchio indirizzo o percorso
		$db->query( "DELETE FROM $p WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%' OR option_name = 'rewrite_rules'" );
		$elementor_css = LU3G_ROOT . '/wp-content/uploads/elementor/css';
		if ( is_dir( $elementor_css ) ) {
			foreach ( glob( $elementor_css . '/*.css' ) ?: array() as $f ) {
				@unlink( $f );
			}
			$db->query( "DELETE FROM `" . str_replace( '`', '``', $cfg['prefix'] . 'postmeta' ) . "` WHERE meta_key = '_elementor_css'" );
			$db->query( "DELETE FROM $p WHERE option_name = '_elementor_global_css'" );
		}
		// pagina predefinita dell'hosting (es. index.html di Plesk) che passerebbe davanti a WordPress
		if ( empty( $cfg['source_has_index_html'] ) && is_file( LU3G_ROOT . '/index.html' ) ) {
			@rename( LU3G_ROOT . '/index.html', LU3G_ROOT . '/index.html.lu3g-old' );
		}
		// pulizia
		foreach ( glob( LU3G_WORK . '/*' ) ?: array() as $f ) {
			@unlink( $f );
		}
		@rmdir( LU3G_WORK );
		@unlink( __FILE__ );
		lu3g_out( array( 'ok' => true ) );
}

lu3g_fail( 'not found', 404 );
