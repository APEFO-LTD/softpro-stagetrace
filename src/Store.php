<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use InvalidArgumentException;
use RuntimeException;

/** Short connection-scoped mutex with automatic release on worker termination. */
final class Store {
	private const PREFIX = 'softpro_stagetrace_';
	/** Seconds to wait for another worker. The command line can wait, a page request cannot. */
	public static int $wait = 0;
	public static function get( string $key, mixed $fallback = array() ): mixed {
		return get_option( self::PREFIX . $key, $fallback );
	}
	public static function put( string $key, mixed $value ): void {
		if ( strlen( (string) maybe_serialize( $value ) ) > 1800000 ) {
			throw new RuntimeException( 'Storage budget exceeded.' );
		}
		if ( ! update_option( self::PREFIX . $key, $value, false ) && self::get( $key, null ) !== $value ) {
			throw new RuntimeException( 'Persistence failed.' );
		}
	}
	public static function remove( string $key ): void {
		delete_option( self::PREFIX . $key );
	}
	public static function locked( callable $callback ): mixed {
		global $wpdb;
		if ( is_multisite() ) {
			throw new InvalidArgumentException( 'Multisite is unsupported.' );
		}
		$key = 'stagetrace_' . substr( hash( 'sha256', constant( 'DB_NAME' ) . $wpdb->prefix ), 0, 40 );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- GET_LOCK belongs to the current DB connection and must never be cached.
		$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,%d)', $key, self::$wait ) );
		if ( '1' !== (string) $lock ) {
			throw new InvalidArgumentException( 'Worker busy or database locks unavailable. Retry shortly.' );
		}
		try {
			foreach ( array( 'job', 'index', 'settings', 'accepted', 'run', 'baseline', 'scope', 'history', 'profiles', 'audit' ) as $name ) {
				wp_cache_delete( self::PREFIX . $name, 'options' );
			}
			wp_cache_delete( 'notoptions', 'options' );
			return $callback();
		} finally {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release this connection's mutex even after exceptions.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}
	/**
	 * @return array<string,mixed>
	 */
	public static function history(): array {
		return array_filter( self::get( 'index' ), static fn( $r ) => home_url( '/' ) === $r['home'] );
	}
	/**
	 * @return array<string,mixed>
	 */
	public static function record( string $id ): array {
		if ( ! isset( self::history()[ $id ] ) ) {
			throw new InvalidArgumentException( 'No report for this site.' );
		}
		$data = self::get( 'item_' . $id );
		if ( ! $data || home_url( '/' ) !== $data['home'] ) {
			throw new InvalidArgumentException( 'Report unavailable.' );
		}
		return $data;
	}
	/**
	 * @param array<string,mixed> $item
	 */
	public static function save( array $item ): void {
		$index  = self::get( 'index' );
		$id     = $item['id'];
		$index  = array( $id => array_intersect_key( $item, array_flip( array( 'id', 'home', 'mode', 'started', 'label', 'verdict', 'profile', 'status', 'pro' ) ) ) ) + $index;
		$stored = self::get( 'item_' . $id, null );
		self::put( 'item_' . $id, $item );
		try {
			self::put( 'index', $index );
		} catch ( RuntimeException $error ) {
			if ( null === $stored ) {
				self::remove( 'item_' . $id );
			} else {
				self::put( 'item_' . $id, $stored );
			}
			throw $error;
		}
		self::prune();
	}
	public static function prune( bool $all = false ): void {
		$index    = self::get( 'index' );
		$n        = 0;
		$settings = self::get( 'settings' );
		$max      = apply_filters( 'softpro_stagetrace_history_limit', 10 );
		$age      = time() - 86400 * ( $settings['retention'] ?? 30 );
		$keep     = array();
		foreach ( $index as $id => $row ) {
			if ( count( $keep ) < 15 && 'baseline' === $row['mode'] && 'completed' === $row['status'] ) {
				$keep[ $row['home'] . '|' . $row['profile'] ] ??= $id;
			}
		}
		foreach ( $index as $id => $row ) {
			if ( $all || $row['started'] < $age || ( ++$n > $max && ! in_array( $id, $keep, true ) ) ) {
				self::remove( 'item_' . $id );
				unset( $index[ $id ] );
			}
		}
		self::put( 'index', $index );
		$decisions = array_filter( self::get( 'audit' ), static fn( $item ) => $item['time'] >= $age );
		self::put( 'audit', array_slice( $decisions, 0, 100 ) );
		self::put( 'accepted', array_filter( self::get( 'accepted' ), static fn( $a ) => ( $a['expires'] ?? 0 ) > time() && $a['time'] >= $age ) );
		$job = self::get( 'job' );
		if ( ( $job['beat'] ?? PHP_INT_MAX ) < $age ) {
			self::remove( 'job' );
		}
		if ( ( self::get( 'preview' )['time'] ?? PHP_INT_MAX ) < time() - HOUR_IN_SECONDS ) {
			self::remove( 'preview' );
		}
		foreach ( array( 'run', 'baseline', 'map' ) as $name ) {
			if ( ( self::get( $name )['time'] ?? PHP_INT_MAX ) < $age ) {
				self::remove( $name );
			}
		}
	}
	/**
	 * @param list<string> $ids
	 */
	public static function audit( string $action, array $ids, string $actor, string $reason ): void {
		$log = self::get( 'audit' );
		array_unshift(
			$log,
			array(
				'action' => $action,
				'ids'    => $ids,
				'actor'  => $actor,
				'reason' => $reason,
				'time'   => time(),
			)
		);
		self::put( 'audit', array_slice( $log, 0, 100 ) );
	}
	public static function reset(): void {
		self::prune( true );
		foreach ( array( 'job', 'settings', 'scope', 'accepted', 'run', 'baseline', 'map', 'audit', 'index', 'profiles', 'preview', 'events', 'schedule', 'notify' ) as $name ) {
			self::remove( $name );
		}
		wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
		do_action( 'softpro_stagetrace_reset' );
	}
}
