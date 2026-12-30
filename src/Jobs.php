<?php
/**
 * Release verification.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use SoftPro\Stagetrace\RedirectMap\Url;
use SoftPro\Stagetrace\Routing\{PermalinkProbe, RouteReader, RouteSampler, RouteCheck};
use SoftPro\Stagetrace\State\{SiteState, WebhookCheck, RobotsFile};
use SoftPro\Stagetrace\Traces\{DatabaseScanner, HostMatcher, TraceClassifier};
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/** One running job per site, with a checkpoint at every worker boundary. */
final class Jobs {
	public const ACTIVE = array( 'queued', 'running', 'paused', 'failed' );
	/** Seconds without progress after which collected evidence says nothing about the site any more. */
	private const STALE = 3600;
	/**
	 * @return array<string,mixed>
	 */
	public static function current(): array {
		$j = Store::get( 'job' );
		return ( $j['home'] ?? '' ) === home_url( '/' ) ? $j : array();
	}
	/**
	 * @param array<string,mixed> $p
	 * @param array<string,mixed> $extra
	 * @return array<string,mixed>
	 */
	public static function start( string $mode, array $p, string $label = '', string $base = '', ?int $since = null, array $extra = array() ): array {
		return Store::locked(
			static function () use ( $mode, $p, $label, $base, $since, $extra ) {
				if ( in_array( self::current()['status'] ?? '', self::ACTIVE, true ) ) {
					throw new InvalidArgumentException( 'Resume or cancel the current job first.' );
				}
				if ( ! in_array( $mode, array( 'baseline', 'quick', 'verify', 'map', 'offline' ), true ) ) {
					throw new InvalidArgumentException( 'Unknown run type.' );
				}
				if ( in_array( $mode, array( 'map', 'offline' ), true ) && empty( $extra['map'] ) ) {
					throw new InvalidArgumentException( 'Validate a map first.' );
				}
				if ( home_url( '/' ) !== $p['home'] ) {
					throw new InvalidArgumentException( 'Profile belongs to another site.' );
				}
				$id = wp_generate_uuid4();
				$j  = array(
					'id'       => $id,
					'home'     => $p['home'],
					'profile'  => $p['profile'],
					'mode'     => $mode,
					'status'   => 'queued',
					'phase'    => 'local',
					'started'  => time(),
					'beat'     => time(),
					'label'    => mb_substr( sanitize_text_field( $label ), 0, 100 ),
					'base'     => '',
					'since'    => $since,
					'config'   => $p,
					'hash'     => Profile::fingerprint( $p ),
					'pro'      => $p['advanced'] || isset( $extra['map'] ),
					'evidence' => array(),
					'facts'    => array(),
					'coverage' => array(),
					'checks'   => array(),
					'db'       => array(),
					'requests' => 0,
					'queue'    => array(),
					'version'  => VERSION,
					'actor'    => get_current_user_id(),
				) + $extra;
				if ( 'verify' === $mode ) {
					if ( ! $base ) {
						foreach ( Store::history() as $key => $ref ) {
							if ( 'baseline' === $ref['mode'] && $ref['profile'] === $p['profile'] && 'completed' === $ref['status'] ) {
								$base = $key;
								break;
							}
						}
					}
					if ( $base ) {
						$old = Store::record( $base );
						if ( VERSION === ( $old['version'] ?? '' ) && 'baseline' === $old['mode'] && 'completed' === $old['status'] && $old['hash'] === $j['hash'] && $old['started'] >= time() - 86400 * $p['age'] ) {
							$j['base']   = $base;
							$j['before'] = $old['snapshot'];
							// The requests of the baseline fill page caches. Those copies are from before the release too.
							$j['since'] ??= $old['ended'] + 1;
						}
					}
					if ( ! $j['base'] ) {
						self::issue( $j, 'not-verified', 'baseline', 'No usable baseline. Record one with this plugin version, site and scope, within the allowed age. One that ends with a blocker or an unverified check does not count.' );
					}
				}
				if ( isset( $j['map'] ) ) {
					$j['evidence'] = $extra['evidence'] ?? array();
					$j['phase']    = 'extension';
				}
				Store::put( 'job', $j );
				self::schedule();
				return $j;
			}
		);
	}
	public static function schedule(): void {
		if ( ! wp_next_scheduled( 'softpro_stagetrace_tick' ) ) {
			wp_schedule_single_event( time() + 15, 'softpro_stagetrace_tick' );
		}
	}
	/**
	 * @return array<string,mixed>
	 */
	public static function control( string $action, string $id ): array {
		return Store::locked(
			static function () use ( $action, $id ) {
				$j = self::current();
				if ( ! $j || $j['id'] !== $id || ! in_array( $j['status'], self::ACTIVE, true ) ) {
					throw new InvalidArgumentException( 'This run has ended or changed.' );
				}
				if ( 'resume' === $action && self::stale( $j ) ) {
					throw new InvalidArgumentException( 'This check stopped more than an hour ago. Cancel it and start again.' );
				}
				$j['status'] = match ( $action ) {
					'pause'=>'paused','resume'=>'queued','cancel'=>'cancelled',default=>throw new InvalidArgumentException( 'Unknown control.' )};
				$j['beat'] = time();
				unset( $j['error'] );
				if ( 'resume' === $action ) {
					$j['attempts'] = 0;
					self::schedule();
				}
				if ( 'cancel' === $action ) {
					$j = array_intersect_key( $j, array_flip( array( 'id', 'home', 'status', 'beat', 'started', 'phase', 'mode', 'profile', 'label', 'pro' ) ) );
					wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
				}
				Store::put( 'job', $j );
				return $j;
			}
		);
	}
	/**
	 * @param array<string,mixed> $j
	 */
	private static function stale( array $j ): bool {
		return isset( $j['snapshot'] ) && $j['beat'] < time() - self::STALE;
	}
	/**
	 * @param array<string,mixed> $j
	 * @param array<string,mixed> $details
	 */
	public static function issue( array &$j, string $level, string $check, string $message, array $details = array(), bool $allow = false ): void {
		self::add( $j, new Finding( Severity::from( $level ), $check, $message, $details, acceptable:$allow ) );
	}
	/**
	 * @param array<string,mixed> $j
	 */
	public static function add( array &$j, Finding ...$findings ): void {
		foreach ( $findings as $f ) {
			if ( count( $j['evidence'] ) >= 300 ) {
				$j['evidence'][300] = array(
					'severity'   => 'not-verified',
					'check'      => 'budget',
					'message'    => 'More than 300 findings. Narrow the scope before repeating.',
					'acceptable' => false,
				);
				if ( Severity::Blocker === $f->severity ) {
					$j['evidence'][301] = array(
						'severity'   => 'blocker',
						'check'      => 'budget',
						'message'    => 'Additional blockers outside the evidence limit.',
						'acceptable' => false,
					);
				}
				continue;
			}
			$j['evidence'][] = array( 'severity' => $f->severity->value ) + get_object_vars( $f );
		}
	}
	/**
	 * @return array<string,mixed>
	 */
	public static function tick( string $id = '' ): array {
		return Store::locked(
			static function () use ( $id ) {
				$j = self::current();
				if ( ! $j || ( '' !== $id && $id !== $j['id'] ) ) {
					throw new InvalidArgumentException( 'Run ID has changed.' );
				}
				if ( ! in_array( $j['status'], array( 'queued', 'running' ), true ) ) {
					return $j;
				}
				if ( ( $j['wait'] ?? 0 ) > time() ) {
					self::schedule();
					return $j;
				}
				if ( self::stale( $j ) ) {
					$j['status'] = 'failed';
					$j['error']  = 'No progress for more than an hour. Cancel and start again.';
					Store::put( 'job', $j );
					wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
					return $j;
				}
				$j['status']   = 'running';
				$j['beat']     = time();
				$j['attempts'] = ( $j['attempts'] ?? 0 ) + 1;
				if ( $j['attempts'] > 3 ) {
					$j['status'] = 'failed';
					$j['error']  = 'Repeated worker interruption. Cancel and reduce the scope.';
					Store::put( 'job', $j );
					return $j;
				}
				Store::put( 'job', $j );
				self::schedule();
				$actor = get_current_user_id();
				try {
					if ( ! empty( $j['actor'] ) && ! user_can( $j['actor'], 'manage_options' ) ) {
						throw new RuntimeException( 'Requesting administrator is no longer authorised.' );
					}
					if ( VERSION !== $j['version'] || ( $j['pro'] && ! defined( 'SOFTPRO_STAGETRACE_PRO_READY' ) ) ) {
						throw new RuntimeException( 'Incompatible worker.' );
					}
					wp_set_current_user( 0 );
					$phase = $j['phase'];
					if ( 'local' === $phase ) {
						self::local( $j );
					} elseif ( 'database' === $phase ) {
						self::database( $j );
					} elseif ( 'web' === $phase ) {
						self::web( $j );
					} elseif ( 'extension' === $phase ) {
						$j = apply_filters( 'softpro_stagetrace_extension_step', $j );
					} elseif ( 'finish' === $phase ) {
						self::finish( $j );
					} else {
						throw new RuntimeException( 'Invalid phase.' );
					}
					$j['attempts'] = 0;
				} catch ( Throwable $e ) {
					$j           = self::current() + array(
						'id'    => $j['id'],
						'phase' => $j['phase'],
					);
					$j['status'] = 'failed';
					$j['error']  = match ( $e->getMessage() ) {
						'Storage budget exceeded.' => 'Checkpoint too large. Cancel and reduce your page or field list.',
						'Persistence failed.', 'Run persistence failed.', 'Baseline write failed.' => 'Could not save this step. Check database writes before retrying.',
						'Requesting administrator is no longer authorised.' => 'The initiating user no longer has permission. Cancel and start a new check.',
						'Incompatible worker.' => 'Plugin version or extensions changed. Cancel and start a new check.',
						default => 'Could not complete ' . $j['phase'] . '. Check site compatibility, storage and scope. Retry or cancel.',
					};
					$j['attempts'] = 0;
					do_action( 'softpro_stagetrace_worker_error', $j['id'], get_class( $e ), basename( $e->getFile() ), $e->getLine() );
				} finally {
					wp_set_current_user( $actor );
				}
				$j['beat'] = time();
				if ( strlen( maybe_serialize( $j ) ) > 1750000 ) {
					$j           = self::current();
					$j['status'] = 'failed';
					$j['error']  = 'Checkpoint too large. Cancel and split the scope.';
				}
				Store::put( 'job', $j );
				if ( 'running' !== $j['status'] ) {
					wp_clear_scheduled_hook( 'softpro_stagetrace_tick' );
				}
				if ( in_array( $j['status'], array( 'completed', 'incomplete' ), true ) ) {
					do_action( 'softpro_stagetrace_completed', $j['id'] );
				}
				return $j;
			}
		);
	}
	/**
	 * @param array<string,mixed> $j
	 */
	private static function local( array &$j ): void {
		global $wpdb, $wp_version;
		$p             = $j['config'];
		$state         = new SiteState( $wpdb );
		$j['snapshot'] = array(
			'wp'     => $wp_version,
			'php'    => PHP_VERSION,
			'theme'  => get_stylesheet(),
			'routes' => array(),
			'hooks'  => array(),
			'pages'  => array(),
		);
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$plugins                   = get_plugins();
		$j['snapshot']['versions'] = array();
		foreach ( array_slice( (array) get_option( 'active_plugins', array() ), 0, 100 ) as $plugin ) {
			$j['snapshot']['versions'][ $plugin ] = $plugins[ $plugin ]['Version'] ?? 'unknown';
		}
		ksort( $j['snapshot']['versions'] );
		foreach ( array( 'wp', 'php', 'theme', 'versions' ) as $name ) {
			if ( isset( $j['before'][ $name ] ) && $j['snapshot'][ $name ] !== $j['before'][ $name ] ) {
				self::issue( $j, 'note', 'versions', 'Changed since baseline — ' . $name );
			}
		}
		try {
			$reader                   = new RouteReader( new RouteSampler(), new PermalinkProbe() );
			$routes                   = $reader->record();
			$j['snapshot']['routes']  = $routes;
			$j['coverage']['routing'] = count( $routes ) . ' internal samples';
			if ( ! $routes ) {
				self::issue( $j, 'not-verified', 'routing', 'No sample routes available.' );
			}
			if ( 'baseline' !== $j['mode'] ) {
				self::add( $j, ...RouteCheck::findings( $reader->compare( $j['before']['routes'] ?? array() ) ) );
			}
		} catch ( Throwable ) {
			self::issue( $j, 'not-verified', 'routing', 'Could not resolve the WordPress route sample.' );
		}
		try {
			$j['coverage']['indexing'] = 'Local settings and robots rules';
			self::add( $j, ...$state->indexing( $p['environment'] ) );
		} catch ( Throwable ) {
			self::issue( $j, 'not-verified', 'indexing', 'Local indexing settings unavailable.' );
		}
		try {
			$hooks                     = $state->webhooks();
			$j['coverage']['webhooks'] = class_exists( 'WooCommerce' ) || $hooks ? count( $hooks ) . ' webhook statuses' : 'Not applicable';
			$j['snapshot']['hooks']    = $hooks;
			$j['snapshot']['woo']      = class_exists( 'WooCommerce' );
			if ( ! $j['snapshot']['woo'] && ! empty( $j['before']['woo'] ) ) {
				self::issue( $j, 'blocker', 'webhooks', 'WooCommerce was active in the baseline and is no longer loaded.' );
			}
			if ( ! $j['snapshot']['woo'] && $hooks ) {
				$j['coverage']['webhooks'] = 'Stored statuses only. WooCommerce inactive';
			}
			self::add( $j, ...WebhookCheck::judge( $j['before']['hooks'] ?? array(), $hooks ) );
		} catch ( Throwable ) {
			self::issue( $j, 'not-verified', 'webhooks', 'Webhook inventory could not be verified.' );
		}
		$j['coverage']['cache'] = 'Not applicable';
		if ( ! defined( 'WP_ROCKET_CACHE_PATH' ) && defined( 'WP_CACHE' ) && WP_CACHE ) {
			$j['coverage']['cache'] = 'Page cache on · its files cannot be read';
			if ( 'baseline' !== $j['mode'] ) {
				self::issue( $j, 'warning', 'cache', 'A page cache is on (WP_CACHE) and Stagetrace cannot tell the age of its pages. Purge it after the release, repeat the check and then accept this finding.', array(), true );
			}
		}
		if ( defined( 'WP_ROCKET_CACHE_PATH' ) && 'baseline' !== $j['mode'] ) {
			$j['coverage']['cache'] = $j['since'] ? 'Local cache age' : 'Not compared. No release time';
			try {
				if ( ! $j['since'] && 'quick' !== $j['mode'] ) {
					self::issue( $j, 'not-verified', 'cache', 'Set a release time or record a baseline to compare cache files.' );
				} else {
					self::add( $j, ...$state->cache( $j['since'] ) );
				}
			} catch ( Throwable ) {
				self::issue( $j, 'not-verified', 'cache', 'Local cache inventory incomplete.' );
			}
		}
		$j['phase'] = 'database';
	}
	/**
	 * @param array<string,mixed> $j
	 */
	private static function database( array &$j ): void {
		global $wpdb;
		$p = $j['config'];
		if ( ! $p['hosts'] ) {
			$j['coverage']['traces'] = 'No hosts configured';
			self::issue( $j, 'not-verified', 'traces', 'No staging host configured. Database traces not checked.' );
		} else {
			$matcher = new HostMatcher( explode( ',', $p['hosts'] ) );
			if ( $matcher->count( $p['home'] ) || $matcher->count( site_url( '/' ) ) ) {
				$j['coverage']['traces'] = 'Current host matches';
				self::issue( $j, 'production' === $p['environment'] ? 'blocker' : 'not-verified', 'traces', 'This site matches a staging host. Database trace check skipped.' );
			} else {
				$scan = new DatabaseScanner( $wpdb, $matcher, new TraceClassifier() );
				$end  = microtime( true ) + 3;
				for ( $b = 0;$b < $p['batch']; $b++ ) {
					if ( $b > 0 && microtime( true ) >= $end ) {
						break;
					}
					if ( $scan->step( $j['db'], $p['skip_tables'], $p['custom'] ) ) {
						$done = true;
						break;
					}
				}
				$db                      = $j['db'];
				$j['coverage']['traces'] = sprintf( '%d/%d tables · %d rows · %d batches · %d outside scope', $db['index'], count( $db['tables'] ), $db['rows'], $db['batches'], $db['excluded'] );
				if ( empty( $done ) ) {
					return;
				}
				self::add( $j, ...DatabaseScanner::results( $db ) );
				foreach ( array_diff( $j['before']['tables'] ?? array(), $db['tables'] ) as $name ) {
					if ( ! isset( $db['unknown'][ $name ] ) ) {
						self::issue( $j, 'warning', 'traces', "$name — Table from the baseline no longer exists.", array( 'table' => $name ), true );
					}
				}
				$j['snapshot']['tables'] = $db['tables'];
				unset( $j['db']['groups'], $j['db']['withheld'], $j['db']['large'] );
			}
		}
		$j['phase']            = 'finish';
		$j['coverage']['http'] = 'Disabled';
		if ( ! $p['http'] && ( $p['pages'] || $p['sitemap'] || ! empty( $p['checks'] ) ) ) {
			$j['coverage']['http'] = 'Disabled. Configured pages were not requested';
			self::issue( $j, 'not-verified', 'http', 'Enable HTTP for approved public targets or remove the key pages, sitemap and rules from this local profile.' );
		}
		if ( $p['http'] ) {
			$j['phase'] = 'web';
			if ( $p['robots'] ) {
				$j['queue'][] = array(
					'kind' => 'robots',
					'url'  => Url::origin( $p['home'] ) . '/robots.txt',
				);
			}
			foreach ( $p['pages'] as $url => $policy ) {
				$j['queue'][] = array(
					'kind' => 'page',
					'url'  => $url,
				) + $policy;
			}
			if ( $p['sitemap'] ) {
				$j['queue'][] = array(
					'kind'  => 'sitemap',
					'url'   => $p['sitemap'],
					'depth' => 0,
				);
			}
			if ( ! $j['queue'] ) {
				self::issue( $j, 'not-verified', 'http', 'HTTP enabled without any destinations.' );
			}
		}
	}
	/**
	 * @param array<string,mixed> $j
	 */
	private static function web( array &$j ): void {
		$p = $j['config'];
		if ( $j['queue'] && ( $j['refusals'] ?? 0 ) >= 3 ) {
			self::issue( $j, 'not-verified', 'http', 'Stopped after three consecutive refusals. Check the server response and retry later.' );
			$j['queue'] = array();
		}
		if ( ! $j['queue'] || $j['requests'] >= 150 ) {
			if ( $j['queue'] ) {
				self::issue( $j, 'not-verified', 'http', 'Request limit reached.' );
			}
			$j['coverage']['http'] = $j['requests'] . ' requests · ' . count( $j['snapshot']['pages'] ) . ' page samples';
			if ( $p['advanced'] ) {
				$j = apply_filters( 'softpro_stagetrace_seo_finish', $j );
			}
			foreach ( $j['before']['pages'] ?? array() as $url => $old ) {
				if ( ! isset( $j['snapshot']['pages'][ $url ] ) ) {
					self::issue( $j, 'not-verified', 'http', 'Baseline URL missing from new sample.', array( 'url' => $url ) );
				}
			}
			$j['phase'] = 'finish';
			return;
		}
		$task    = array_shift( $j['queue'] );
		$url     = $task['url'];
		$current = $task['current'] ?? $url;
		$r       = Network::fetch( $current, $p['origins'] );
		++$j['requests'];
		$j['refusals'] = Network::refused( $r ) ? ( $j['refusals'] ?? 0 ) + 1 : 0;
		$j['wait']     = time() + max( 1, $r['retry'] ?? 0 );
		if ( in_array( $r['status'], array( 429, 503 ), true ) && empty( $task['retried'] ) ) {
			$task['retried'] = true;
			$j['wait']       = max( $j['wait'], time() + 10 );
			array_unshift( $j['queue'], $task );
			return;
		}
		$moved = in_array( $r['status'], array( 301, 302, 303, 307, 308 ), true ) && ! empty( $r['location'] );
		if ( 'baseline' !== $j['mode'] && $j['since'] && ! Network::refused( $r ) ) {
			$copies = array();
			if ( ! empty( $r['age'] ) && $r['age'] > time() - $j['since'] ) {
				$copies[] = 'CDN or proxy';
			}
			// WP Rocket keeps no redirects.
			if ( ! $moved && SiteState::outdated( $current, $j['since'] ) ) {
				$copies[] = 'WP Rocket';
			}
			if ( array_diff( $copies, $task['copies'] ?? array() ) ) {
				$task['copies'] = $copies;
				$details        = array(
					'url'   => $url,
					'cache' => $copies,
				);
				if ( $current !== $url ) {
					$details['address'] = $current;
				}
				self::issue( $j, 'not-verified', 'cache', 'A cache still holds this page from before the release. Purge it and repeat the check.', $details );
			}
		}
		if ( $moved ) {
			$task['hops'][]  = $current;
			$task['current'] = Url::resolve( $current, $r['location'] );
			if ( count( $task['hops'] ) > 10 || in_array( $task['current'], $task['hops'], true ) ) {
				self::issue( $j, 'blocker', 'http', 'Redirect loop or hop limit.', array( 'url' => $url ) );
			} else {
				array_unshift( $j['queue'], $task );
			}
			return;
		}
		if ( 'sitemap' === $task['kind'] ) {
			$j = apply_filters( 'softpro_stagetrace_sitemap', $j, $r, $task );
			return;
		}
		if ( 'robots' === $task['kind'] ) {
			$j['coverage']['robots'] = 'HTTP ' . $r['status'];
			if ( 200 === $r['status'] && ! $r['truncated'] && ! $r['challenge'] && str_contains( $r['type'], 'text/plain' ) ) {
				if ( RobotsFile::closes_site( $r['body'] ) && 'production' === $p['environment'] ) {
					self::issue( $j, 'blocker', 'robots', 'Public robots rules disallow the root. Review specific allow rules.' );
				}
			} elseif ( ! in_array( $r['status'], array( 404, 410 ), true ) ) {
				self::issue( $j, 'not-verified', 'robots', 'Public robots file unavailable or incomplete.' );
			}
			return;
		}
		$facts                          = Network::inspect( $current, $r, $p['checks'][ $url ] ?? array() ) + array(
			'final' => $current,
			'hops'  => count( $task['hops'] ?? array() ),
		);
		$j['snapshot']['pages'][ $url ] = $facts;
		if ( ! empty( $p['checks'][ $url ] ) ) {
			$j = apply_filters( 'softpro_stagetrace_page_review', $j, $url, $facts );
		}
		$context = array(
			'url'    => $url,
			'status' => $facts['status'],
		);
		// A page that could not be read still has a status, an address and a header.
		$unread = $facts['error'] ?? '';
		if ( '' !== $unread && ( 200 !== $facts['status'] || ! empty( $r['challenge'] ) ) ) {
			self::issue( $j, 'not-verified', 'http', $unread, $context );
			return;
		}
		$expected = is_numeric( $task['expect'] ) ? (int) $task['expect'] : 200;
		if ( $facts['status'] !== $expected ) {
			self::issue( $j, 'blocker', 'http', "Expected HTTP $expected, received " . $facts['status'], $context );
		}
		if ( $facts['hops'] ) {
			self::issue( $j, 'warning', 'http', 'Key URL redirected to ' . $current, $context, true );
		}
		if ( 200 !== $expected || 200 !== $facts['status'] ) {
			return;
		}
		if ( 'index' === $task['expect'] && ( $facts['noindex'] ?? $facts['header_noindex'] ) ) {
			self::issue( $j, 'blocker', 'indexing', 'Expected an indexable page, found noindex.', $context );
		}
		if ( '' !== $unread ) {
			self::issue( $j, 'not-verified', 'http', $unread, $context );
			return;
		}
		$old = $j['before']['pages'][ $url ] ?? null;
		if ( ! $facts['complete'] && ! empty( $old['complete'] ) ) {
			self::issue( $j, 'blocker', 'http', 'The page breaks off before its end. It did not in the baseline. Look for a PHP error.', $context );
		} elseif ( ! $facts['complete'] ) {
			self::issue( $j, 'warning', 'http', 'The page has no closing html tag. A PHP error may have cut it off.', $context, true );
		}
		if ( $p['hosts'] && ! $p['advanced'] && 'production' === $p['environment'] && ( new HostMatcher( explode( ',', $p['hosts'] ) ) )->count( implode( ' ', $facts['canonical'] ) ) ) {
			self::issue( $j, 'blocker', 'canonical', 'Staging host in the canonical URL.', $context );
		}
		if ( 'noindex' === $task['expect'] && ! $facts['noindex'] ) {
			self::issue( $j, 'warning', 'indexing', 'Expected noindex is missing.', $context, true );
		}
		$canonical = $task['canonical'] ? $task['canonical'] : $current;
		if ( 'index' === $task['expect'] || $task['canonical'] ) {
			if ( 1 !== $facts['canonical_count'] || ! Url::same( $canonical, $facts['canonical'][0] ?? '' ) ) {
				self::issue( $j, 'warning', 'canonical', 'Expected a single canonical pointing to ' . $canonical, $context + array( 'observed' => $facts['canonical'] ), true );
			}
		}
		if ( $old ) {
			$changed = array_keys( array_filter( $facts, static fn( $value, $key ) => 'complete' !== $key && ( $old[ $key ] ?? null ) !== $value, ARRAY_FILTER_USE_BOTH ) );
			if ( $changed ) {
				self::issue( $j, 'warning', 'snapshot', 'Changed since baseline — ' . implode( ', ', $changed ), $context + array( 'fields' => $changed ), true );
			}
		}
	}
	/**
	 * @param array<string,mixed> $item
	 */
	public static function report( array $item, bool $live = true ): Report {
		$run    = Run::from_array( $item['run'] );
		$report = $run->report( $live ? Acceptances::load( $run->home ) : new Acceptances( $run->home ) );
		foreach ( array( 'id', 'mode', 'status', 'coverage', 'profile', 'base', 'version', 'started', 'ended' ) as $key ) {
			$report->describe( $key, $item[ $key ] ?? '' );
		}
		$report->describe( 'schema_version', 2 );
		return $report;
	}
	/**
	 * @param array<string,mixed> $j
	 */
	private static function finish( array &$j ): void {
		$findings              = array_map( static fn( $f ) => new Finding( ...( array( 'severity' => Severity::from( $f['severity'] ) ) + $f ) ), $j['evidence'] );
		$run                   = new Run( time(), $j['home'], $j['config']['hosts'], $j['before']['time'] ?? null, $j['since'], $findings );
		$j['run']              = $run->to_array();
		$j['ended']            = time();
		$j['status']           = 'completed';
		$j['snapshot']['time'] = $j['started'];
		$scope                 = $j['hash'] . '|' . ( $j['base'] ? $j['base'] : $j['mode'] );
		Store::put( 'scope', $scope );
		$report       = self::report( $j );
		$j['verdict'] = $report->verdict();
		if ( 'baseline' === $j['mode'] ) {
			if ( $report->counts()['not-verified'] || $report->counts()['blocker'] ) {
				$j['status'] = 'incomplete';
			} elseif ( ! ( new Baseline( $j['started'], $j['home'], $j['snapshot']['routes'], $j['snapshot']['hooks'] ) )->save() ) {
				throw new RuntimeException( 'Baseline write failed.' );
			}
		}
		$j['summary'] = $report->counts();
		$j['scope']   = $scope;
		unset( $j['before'], $j['evidence'], $j['queue'], $j['map'], $j['config'], $j['facts'] );
		Store::save( $j );
		$run->save();
		$j = array_intersect_key( $j, array_flip( array( 'id', 'home', 'started', 'ended', 'beat', 'phase', 'mode', 'status', 'requests', 'coverage', 'profile', 'label', 'pro', 'verdict' ) ) );
	}
	/**
	 * @param array<string,mixed> $p
	 */
	public static function run( string $mode, array $p, string $base = '', ?int $since = null ): Report {
		$j = self::start( $mode, $p, 'CLI', $base, $since );
		while ( in_array( $j['status'], array( 'queued', 'running' ), true ) ) {
			if ( ( $j['wait'] ?? 0 ) > time() ) {
				sleep( min( 300, $j['wait'] - time() ) );
			}
			$j = self::tick( $j['id'] );
		}
		if ( ! in_array( $j['status'], array( 'completed', 'incomplete' ), true ) ) {
			throw new InvalidArgumentException( $j['error'] ?? 'Run did not complete. Check status and resume or cancel.' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
		}
		return self::report( Store::record( $j['id'] ) );
	}
}
