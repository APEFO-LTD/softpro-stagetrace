<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Admin;

use SoftPro\Stagetrace\{Jobs, Store, Checker, Profile};
use InvalidArgumentException;
use Throwable;

final class Request {
	public const FIELD = 'softpro_stagetrace';
	public static function handle(): never {

		if ( is_multisite() || sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) !== 'post' || ! current_user_can( Page::CAPABILITY ) || ! isset( $_POST['_wpnonce'] ) || ! is_string( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), self::FIELD ) ) {
			wp_die( esc_html__( 'Access denied or expired form. Reload the page.', 'softpro-stagetrace' ), '', array( 'response' => 403 ) );
		}
		nocache_headers();
		$raw    = wp_unslash( $_POST[ self::FIELD ] ?? array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate the flat scalar shape and individual field types below.
		$in     = array();
		$tab    = 'overview';
		$notice = '';
		$level  = ob_get_level();
		ob_start();
		try {
			if ( ! is_array( $raw ) || count( $raw ) > 40 ) {
				throw new InvalidArgumentException( 'Malformed input.' );
			}
			foreach ( $raw as $key => $value ) {
				if ( ! is_string( $value ) || strlen( $value ) > 32000 || str_contains( $value, "\0" ) ) {
					throw new InvalidArgumentException( 'Invalid or oversized field.' );
				}
				$in[ $key ] = trim( wp_check_invalid_utf8( $value ) );
			}
			$action = $in['action'] ?? '';
			$id     = $in['id'] ?? '';
			$user   = get_current_user_id();
			if ( 'tick' === $action ) {
				$j = Jobs::tick( $id );
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				wp_send_json_success(
					array(
						'status'   => $j['status'],
						'phase'    => $j['phase'],
						'rows'     => $j['db']['rows'] ?? 0,
						'requests' => $j['requests'] ?? 0,
						'coverage' => $j['coverage'],
						'wait'     => max( 0, ( $j['wait'] ?? 0 ) - time() ),
					)
				);
			} elseif ( in_array( $action, array( 'pause', 'resume', 'cancel' ), true ) ) {
				Jobs::control( $action, $id );
			} elseif ( 'settings' === $action ) {
				$profile = Profile::parse( $in );
				Store::locked(
					static function () use ( $profile ) {
						Store::put( 'settings', $profile );
						do_action( 'softpro_stagetrace_profile_saved', $profile );
						Store::prune();
					}
				);
				$notice = 'saved';
			} elseif ( in_array( $action, array( 'baseline', 'quick', 'verify' ), true ) ) {
				Jobs::start( $action, Profile::current(), $in['label'] ?? '', $in['base'] ?? '' );
			} elseif ( in_array( $action, array( 'accept', 'revoke' ), true ) ) {
				Store::locked(
					static function () use ( $action, $id, $in, $user ) {
						if ( array_key_first( Store::history() ) !== $id ) {
							throw new InvalidArgumentException( 'Reload the most recent report.' );
						}
						$checker = new Checker();
						$ids     = array( $in['finding'] ?? '' );
						if ( 'accept' === $action ) {
							$checker->accept( $ids, 'User ' . $user, sanitize_text_field( $in['reason'] ?? '' ) );
						} else {
							$checker->revoke( $ids );
						}
					}
				);
			} elseif ( 'export' === $action ) {
				$item   = Store::record( $id );
				$report = Jobs::report( $item, array_key_first( Store::history() ) === $id );
				while ( ob_get_level() > $level ) {
					ob_end_clean();
				}
				Export::send( $item, json_decode( $report->json(), true ), $in['format'] ?? '' );
			} elseif ( 'reset' === $action ) {
				if ( ( $in['confirm'] ?? '' ) !== 'DELETE' ) {
					throw new InvalidArgumentException( 'Type DELETE to clear Stagetrace data.' );
				}
				Store::locked( static fn() => Store::reset() );
			} else {
				$tab = apply_filters( 'softpro_stagetrace_action', null, $action, $in );
				if ( ! $tab ) {
					throw new InvalidArgumentException( 'Unknown action.' );
				}
			}
		} catch ( Throwable $e ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$error = $e instanceof InvalidArgumentException ? $e->getMessage() : 'Operation failed. Check the latest job and site configuration.';
			if ( ( $action ?? '' ) === 'tick' ) {
				wp_send_json_error( array( 'message' => $error ), 409 );
			}
			wp_die(
				esc_html( $error ),
				'',
				array(
					'response'  => 400,
					'back_link' => true,
				)
			);
		}
		while ( ob_get_level() > $level ) {
			ob_end_clean();
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'tab'    => $tab,
					'notice' => $notice,
				),
				Page::url()
			),
			303
		);
		exit;
	}
}
