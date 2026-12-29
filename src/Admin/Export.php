<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Admin;

final class Export {
	public static function cell( string $v ): string {
		$v = preg_replace( '/[\x00-\x1f]+/', ' ', $v );
		return preg_match( '/^\s*[=+@-]/u', $v ) ? "'" . $v : $v;
	}
	public static function clean( string $s ): string {
		if ( ! preg_match( '//u', $s ) ) {
			return '[unreadable]';
		}
		// The place that the database check names is no address. Without it nobody can find the link.
		if ( preg_match( '/^([a-z0-9_]+\.[a-z0-9_]+)( · \d+ (?:host|email) references? · .*)$/Dsi', $s, $trace ) ) {
			return $trace[1] . self::clean( $trace[2] );
		}
		$s = preg_replace( '/(?:\. Accepted by |\. An earlier acceptance).*$/su', '', $s );
		$s = preg_replace( '~(?:https?:)?//[^\s]+~iu', '[URL]', $s );
		$s = preg_replace( '~[^\s@]+@[^\s@]+~u', '[email]', $s );
		$s = preg_replace( '~\?[^\s]*~u', '[query]', $s );
		$s = preg_replace( '~(?<![a-f0-9:])\[?(?=[a-f0-9:]*:[a-f0-9:]*:)[a-f0-9:]{2,}\]?(?::\d+)?~i', '[IP]', $s );
		$s = preg_replace( '~\b(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?::[0-9]+)?\b~', '[IP]', $s );
		return (string) preg_replace_callback(
			'~(?<![\pL\pN_-])(?:[\pL\pN_-]+\.)+[\pL\pN_-]{2,}(?::[0-9]+)?(?:/[^\s]*)?~u',
			static function ( $matched ) {
				return in_array( strtolower( $matched[0] ), array( 'robots.txt', 'sitemap.xml', 'wp-sitemap.xml', 'index.php', 'wp-config.php', 'posts.post_content', 'posts.post_excerpt', 'posts.post_title', 'postmeta.meta_value', 'options.option_value' ), true ) ? $matched[0] : '[host]';
			},
			$s
		);
	}

	/**
	 * @param array<string,mixed> $item
	 * @param array<string,mixed> $report
	 */
	public static function send( array $item, array $report, string $format ): never {
		$types = array(
			'csv'  => 'text/csv',
			'json' => 'application/json',
		);
		if ( defined( 'SOFTPRO_STAGETRACE_PRO_READY' ) ) {
			$types['html'] = 'text/html';
		}
		if ( ! isset( $types[ $format ] ) ) {
			wp_die( esc_html__( 'Unsupported export format.', 'softpro-stagetrace' ) );
		}
		$rows = array();
		foreach ( $report['findings'] as $f ) {
			$rows[] = array(
				'severity' => $f['severity'],
				'check'    => $f['check'],
				'message'  => self::clean( $f['message'] ),
			);
		}
		$map = array();
		foreach ( $item['snapshot']['map'] ?? array() as $m ) {
			$map[] = array(
				'line'     => $m['line'],
				'status'   => $m['status'],
				'observed' => $m['observed'],
			);
		}
		$data = array(
			'map'      => $map,
			'schema'   => 2,
			'time'     => $report['time'],
			'mode'     => $report['mode'],
			'verdict'  => $report['verdict'],
			'status'   => $report['status'],
			'coverage' => $report['coverage'],
			'findings' => $rows,
		);
		if ( 'comparison' !== $report['mode'] && ! empty( $item['requirements'] ) ) {
			foreach ( $item['requirements'] as $number => $rule ) {
				$data['requirements'][] = array(
					'rule'   => (int) $number,
					'kind'   => sanitize_key( $rule['kind'] ),
					'result' => sanitize_key( $rule['result'] ),
				);
			}
		}
		header( 'Content-Type: ' . $types[ $format ] . '; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Security-Policy: default-src \'none\'; style-src \'unsafe-inline\'' );
		header( 'Content-Disposition: attachment; filename="stagetrace-' . gmdate( 'Ymd-His', $item['started'] ) . '.' . $format . '"' );
		if ( 'json' === $format ) {
			echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG );
		} elseif ( 'csv' === $format ) {
			$stream = fopen( 'php://output', 'wb' );
			fputcsv( $stream, array( 'time', 'mode', 'result', 'severity', 'check', 'message' ), ',', '"', '' );
			foreach ( $rows ? $rows : array( array( '', '', '' ) ) as $row ) {
				fputcsv( $stream, array_map( array( self::class, 'cell' ), array( $report['time'], $report['mode'], $report['verdict'], ...array_values( $row ) ) ), ',', '"', '' );
			}
			foreach ( $data['requirements'] ?? array() as $rule ) {
				fputcsv( $stream, array( $report['time'], $report['mode'], $report['verdict'], $rule['result'], 'requirements', 'Rule ' . $rule['rule'] . ' / ' . $rule['kind'] ), ',', '"', '' );
			}
			foreach ( $map as $m ) {
				fputcsv( $stream, array( $report['time'], $report['mode'], $report['verdict'], $m['status'], 'map', 'Line ' . $m['line'] . ' HTTP ' . implode( ' > ', $m['observed'] ) ), ',', '"', '' );
			}
			fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output is the HTTP response, not a local file.
		} else {
			do_action( 'softpro_stagetrace_html', $data );
		}
		exit;
	}
}
