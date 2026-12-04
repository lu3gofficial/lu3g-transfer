<?php
/**
 * Archivio dei file del sito, diviso in pezzi (part-1.zip, part-2.zip, ...).
 *
 * Pezzi piccoli = ogni passo dura poco anche sugli hosting condivisi, e se l'invio si interrompe si riprende dal pezzo
 * a cui si era arrivati. Un pezzo si chiude a PART_BYTES di file (non compressi) o a PART_FILES file; un file più grande
 * finisce da solo in un pezzo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_Archive {

	const PART_BYTES = 20971520; // 20 MB
	const PART_FILES = 3000;

	/** Nome con cui wp-config.php del sito di partenza viaggia nell'archivio (l'installer lo riscrive). */
	const CONFIG_NAME = 'lu3g-transfer-wp-config-source.php';

	/** Cartelle (relative alla radice del sito) che non si trasferiscono: cache, backup di altri plugin, aggiornamenti a metà. */
	public static function excluded_dirs() {
		$dirs = array(
			'.git',
			'wp-content/cache',
			'wp-content/upgrade',
			'wp-content/upgrade-temp-backup',
			'wp-content/updraft',
			'wp-content/ai1wm-backups',
			'wp-content/backups-dup-lite',
			'wp-content/backups-dup-pro',
			'wp-content/wpvivid_backup',
			'wp-content/et-cache',
			'wp-content/litespeed',
			'wp-content/uploads/backwpup',
		);
		return apply_filters( 'lu3g_transfer_excluded_dirs', $dirs );
	}

	private static $stored_ext = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'zip', 'gz', 'tgz', 'bz2', '7z', 'rar', 'mp4', 'm4v', 'mov', 'webm', 'mp3', 'm4a', 'ogg', 'woff', 'woff2', 'pdf' );

	public static function root() {
		return untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	public static function config_file() {
		if ( file_exists( ABSPATH . 'wp-config.php' ) ) {
			return ABSPATH . 'wp-config.php';
		}
		$up = dirname( ABSPATH ) . '/wp-config.php';
		return ( file_exists( $up ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) ? $up : '';
	}

	/**
	 * Elenco dei file: una riga "percorso relativo<TAB>byte" per file.
	 *
	 * @param string $list    file dell'elenco.
	 * @param string $workdir cartella di lavoro del trasferimento (esclusa).
	 * @return array files, bytes.
	 */
	public static function build_list( $list, $workdir ) {
		$root     = self::root();
		$skip     = array();
		foreach ( self::excluded_dirs() as $d ) {
			$skip[ $root . '/' . trim( $d, '/' ) ] = true;
		}
		$skip[ untrailingslashit( wp_normalize_path( $workdir ) ) ] = true;
		$config = wp_normalize_path( self::config_file() );

		$dir_it = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS );
		$filter = new RecursiveCallbackFilterIterator(
			$dir_it,
			function ( $current ) use ( $skip ) {
				if ( $current->isLink() && $current->isDir() ) {
					return false; // non si seguono i collegamenti a cartelle
				}
				return ! ( $current->isDir() && isset( $skip[ wp_normalize_path( $current->getPathname() ) ] ) );
			}
		);
		$it = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );

		$fh    = fopen( $list, 'wb' );
		$files = 0;
		$bytes = 0;
		foreach ( $it as $file ) {
			if ( ! $file->isFile() || ! $file->isReadable() ) {
				continue;
			}
			$path = wp_normalize_path( $file->getPathname() );
			if ( $path === $config ) {
				continue; // viaggia a parte con CONFIG_NAME
			}
			$rel = substr( $path, strlen( $root ) + 1 );
			if ( false !== strpos( $rel, "\t" ) || false !== strpos( $rel, "\n" ) ) {
				continue;
			}
			$size = (int) $file->getSize();
			fwrite( $fh, $rel . "\t" . $size . "\n" );
			$files++;
			$bytes += $size;
		}
		fclose( $fh );
		return array(
			'files' => $files,
			'bytes' => $bytes,
		);
	}

	/**
	 * Crea il pezzo successivo leggendo l'elenco dalla posizione $state['pos'].
	 *
	 * @param array  $state   pos (byte nell'elenco), part (numero dell'ultimo pezzo), done_bytes, done_files, parts (nomi).
	 * @param string $list    file dell'elenco.
	 * @param string $workdir cartella dove scrivere i pezzi.
	 * @return array|WP_Error stato aggiornato; 'finished' => true quando l'elenco è finito.
	 */
	public static function step( array $state, $list, $workdir ) {
		$root = self::root();
		$lh   = fopen( $list, 'rb' );
		fseek( $lh, (int) $state['pos'] );

		$num  = (int) $state['part'] + 1;
		$name = 'part-' . $num . '.zip';
		$zip  = new ZipArchive();
		if ( true !== $zip->open( trailingslashit( $workdir ) . $name, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			fclose( $lh );
			return new WP_Error( 'lu3g_tr_zip', 'Non riesco a creare l\'archivio nella cartella di lavoro.' );
		}

		$count = 0;
		$bytes = 0;
		if ( 1 === $num && self::config_file() ) {
			$zip->addFile( self::config_file(), self::CONFIG_NAME );
			$count++;
		}

		while ( $count < self::PART_FILES && ( 0 === $bytes || $bytes < self::PART_BYTES ) ) {
			$line_start = ftell( $lh );
			$line       = fgets( $lh );
			if ( false === $line ) {
				break;
			}
			list( $rel, $size ) = explode( "\t", rtrim( $line, "\n" ) );
			$size               = (int) $size;
			if ( $bytes > 0 && $bytes + $size > self::PART_BYTES ) {
				fseek( $lh, $line_start ); // non ci sta: va nel pezzo successivo
				break;
			}
			$abs = $root . '/' . $rel;
			if ( is_readable( $abs ) && $zip->addFile( $abs, $rel ) ) {
				$ext = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
				if ( in_array( $ext, self::$stored_ext, true ) ) {
					$zip->setCompressionName( $rel, ZipArchive::CM_STORE );
				}
				$count++;
				$bytes += $size;
			}
			$state['done_files']++;
			$state['done_bytes'] += $size;
		}

		$state['pos'] = ftell( $lh );
		$at_end       = false === fgets( $lh );
		fclose( $lh );

		if ( $count > 0 ) {
			if ( ! $zip->close() ) {
				return new WP_Error( 'lu3g_tr_zip', sprintf( 'Errore nel chiudere %s (spazio su disco finito?).', $name ) );
			}
			$state['part']    = $num;
			$state['parts'][] = $name;
		} else {
			$zip->close();
			@unlink( trailingslashit( $workdir ) . $name ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( $at_end ) {
			$state['finished'] = true;
		}
		return $state;
	}
}
