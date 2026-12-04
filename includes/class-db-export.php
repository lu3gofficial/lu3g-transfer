<?php
/**
 * Esportazione del database a passi brevi.
 *
 * Formato del file: un'istruzione SQL per riga (le stringhe sono escapate, quindi non contengono a capo veri).
 * L'installer lo rilegge riga per riga, riprendendo dalla posizione in byte dove si era fermato.
 * Si esportano solo le tabelle con il prefisso di WordPress del sito.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LU3G_TR_DB_Export {

	const ROWS_PER_QUERY = 500;
	const MAX_INSERT     = 524288; // byte per INSERT: sta sotto max_allowed_packet anche sugli hosting più stretti

	/** Tabelle da esportare, con righe stimate (per la barra di avanzamento). */
	public static function tables() {
		global $wpdb;
		$like   = $wpdb->esc_like( $wpdb->prefix ) . '%';
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $like ), ARRAY_A );
		$tables = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $row['Comment'] ) && 'VIEW' === strtoupper( (string) $row['Comment'] ) ) {
				continue;
			}
			$tables[] = array(
				'name' => $row['Name'],
				'rows' => (int) $row['Rows'],
				'size' => (int) $row['Data_length'] + (int) $row['Index_length'],
			);
		}
		return $tables;
	}

	/**
	 * Un passo di esportazione.
	 *
	 * @param array  $state    tables (da tables()), t (indice tabella), offset (riga), done (righe esportate).
	 * @param string $file     file .sql.
	 * @param float  $deadline microtime.
	 * @return array stato aggiornato; 'finished' => true a fine lavoro.
	 */
	public static function step( array $state, $file, $deadline ) {
		global $wpdb;
		$dbh = $wpdb->dbh;
		$fh  = fopen( $file, 'ab' );

		if ( empty( $state['header'] ) ) {
			fwrite( $fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n" );
			$state['header'] = true;
		}

		while ( microtime( true ) < $deadline ) {
			if ( $state['t'] >= count( $state['tables'] ) ) {
				fwrite( $fh, "SET FOREIGN_KEY_CHECKS=1;\n" );
				$state['finished'] = true;
				break;
			}
			$table = $state['tables'][ $state['t'] ]['name'];
			$q     = '`' . str_replace( '`', '``', $table ) . '`';

			if ( 0 === (int) $state['offset'] ) {
				$create = $wpdb->get_row( "SHOW CREATE TABLE $q", ARRAY_N ); // phpcs:ignore WordPress.DB
				if ( ! $create ) {
					$state['t']++;
					continue;
				}
				fwrite( $fh, "DROP TABLE IF EXISTS $q;\n" );
				fwrite( $fh, self::one_line( $create[1] ) . ";\n" );
				$state['order'] = self::order_by( $table );
			}

			$order = $state['order'] ? ' ORDER BY ' . $state['order'] : '';
			$rows  = $wpdb->get_results( sprintf( 'SELECT * FROM %s%s LIMIT %d, %d', $q, $order, (int) $state['offset'], self::ROWS_PER_QUERY ), ARRAY_A ); // phpcs:ignore WordPress.DB

			if ( empty( $rows ) ) {
				$state['t']++;
				$state['offset'] = 0;
				continue;
			}

			$cols   = '(' . implode( ',', array_map( array( __CLASS__, 'col' ), array_keys( $rows[0] ) ) ) . ')';
			$prefix = "INSERT INTO $q $cols VALUES ";
			$buf    = '';
			foreach ( $rows as $row ) {
				$vals = array();
				foreach ( $row as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . mysqli_real_escape_string( $dbh, $v ) . "'";
				}
				$tuple = '(' . implode( ',', $vals ) . ')';
				if ( '' !== $buf && strlen( $buf ) + strlen( $tuple ) > self::MAX_INSERT ) {
					fwrite( $fh, $prefix . $buf . ";\n" );
					$buf = '';
				}
				$buf .= ( '' === $buf ? '' : ',' ) . $tuple;
			}
			if ( '' !== $buf ) {
				fwrite( $fh, $prefix . $buf . ";\n" );
			}

			$n                = count( $rows );
			$state['offset'] += $n;
			$state['done']   += $n;
			if ( $n < self::ROWS_PER_QUERY ) {
				$state['t']++;
				$state['offset'] = 0;
			}
		}
		fclose( $fh );
		return $state;
	}

	/** Ordine stabile tra un passo e l'altro: chiave primaria, se c'è. */
	private static function order_by( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( 'SHOW KEYS FROM `' . str_replace( '`', '``', $table ) . "` WHERE Key_name = 'PRIMARY'", ARRAY_A ); // phpcs:ignore WordPress.DB
		if ( empty( $keys ) ) {
			return '';
		}
		usort(
			$keys,
			function ( $a, $b ) {
				return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
			}
		);
		return implode( ',', array_map( array( __CLASS__, 'col' ), wp_list_pluck( $keys, 'Column_name' ) ) );
	}

	private static function col( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	private static function one_line( $sql ) {
		return preg_replace( '/\s*[\r\n]+\s*/', ' ', $sql );
	}
}
