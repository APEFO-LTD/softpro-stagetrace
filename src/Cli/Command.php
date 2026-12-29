<?php
/**
 * The command line.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Cli;

use Closure;
use SoftPro\Stagetrace\Jobs;
use SoftPro\Stagetrace\Profile;
use SoftPro\Stagetrace\Store;
use SoftPro\Stagetrace\Network;
use DateTimeImmutable;
use Exception;
use InvalidArgumentException;
use SoftPro\Stagetrace\Checker;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\RedirectMap\Credentials;
use SoftPro\Stagetrace\RedirectMap\MapFile;
use SoftPro\Stagetrace\RedirectMap\MapReport;
use SoftPro\Stagetrace\RedirectMap\MapRow;
use SoftPro\Stagetrace\RedirectMap\MapRun;
use SoftPro\Stagetrace\RedirectMap\MapValidator;
use SoftPro\Stagetrace\RedirectMap\MissingPages;
use SoftPro\Stagetrace\RedirectMap\Pace;
use SoftPro\Stagetrace\RedirectMap\RowChecker;
use SoftPro\Stagetrace\RedirectMap\RowResult;
use SoftPro\Stagetrace\RedirectMap\TargetLookup;
use SoftPro\Stagetrace\RedirectMap\Url;
use SoftPro\Stagetrace\RedirectMap\WpFetcher;
use SoftPro\Stagetrace\Report;
use SoftPro\Stagetrace\Routing\PermalinkProbe;
use SoftPro\Stagetrace\Severity;
use WP_CLI;

/**
 * Checks a site before and after a release. Changes nothing but its own options.
 *
 * Exit codes of verify and map: 0 passed, 1 could not run, 2 blocker, 3 warning, 4 not verified.
 * --fail-on chooses the levels that count; the worst one found decides.
 */
final class Command {

	private const MAP_OPTION = 'softpro_stagetrace_map';
	private const MAP_HOURS  = 1;

	/**
	 * Records the state of the site. Run it right before the release.
	 *
	 * ## OPTIONS
	 *
	 * [--environment=<policy>]
	 * : Explicit production or staging policy for this command only.
	 *
	 * [--staging-host=<hosts>]
	 * : Comma-separated staging hosts.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stagetrace baseline --staging-host=staging.example.com
	 *
	 * @param list<string> $args
	 * @param array<string,string> $options
	 */
	public function baseline( array $args = array(), array $options = array() ): void {
		$this->run(
			function () use ( $options ): int {
				$p      = self::scope( $options );
				$report = Jobs::run( 'baseline', $p );
				$code   = $report->exit_code( array( 'blocker', 'not-verified' ) );
				WP_CLI::line( $report->text() );
				if ( $code ) {
					WP_CLI::warning( 'This baseline cannot be used to verify a release. Fix or accept the blockers, complete the unverified checks and record it again.' );
				}
				return $code;
			}
		);
	}

	/**
	 * Checks the site after the release.
	 *
	 * Use the same --staging-host as for the baseline: another scope cannot be compared. Say in Tools > SoftPro
	 * Stagetrace whether this is the public site or a staging copy, or indexing stays not verified.
	 *
	 * ## OPTIONS
	 *
	 * [--environment=<policy>]
	 * : Explicit production or staging policy for this command only.
	 *
	 * [--staging-host=<hosts>]
	 * : Hosts of the staging site to search the database for, separated by commas.
	 *
	 * [--since=<time>]
	 * : Time of the release, such as "2026-12-24 14:00", in the time zone of the site. Default: the end of the baseline.
	 *
	 * [--fail-on=<levels>]
	 * : Levels that make the command fail: blocker, warning, not-verified.
	 * ---
	 * default: blocker,not-verified
	 * ---
	 *
	 * [--format=<format>]
	 * : How to print the result.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp stagetrace verify --staging-host=staging.example.com --fail-on=blocker,not-verified
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $options
	 */
	public function verify( array $args, array $options ): void {
		$this->run(
			function () use ( $options ): int {
				$levels  = self::levels( $options );
				$since   = isset( $options['since'] ) ? self::time( $options['since'] ) : null;
				$profile = self::scope( $options );
				$report  = Jobs::run( 'verify', $profile, '', $since );
				return self::finish( $report, $levels, $options );
			}
		);
	}

	/**
	 * Accepts findings of the last "verify", so that they no longer affect the verdict.
	 *
	 * They stay in the report with the name and the reason. A finding about the content or the settings counts
	 * again when it changes. A finding about routing, the cache or webhooks is accepted until the next baseline.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Use each full finding ID from the report.
	 *
	 * --by=<name>
	 * : Who accepts them.
	 *
	 * --reason=<text>
	 * : Why they are not a problem.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stagetrace accept "$FINDING_ID" --by=Dana --reason="Links in old press releases"
	 *
	 * @param list<string>         $args
	 * @param array<string,string> $options
	 */
	public function accept( array $args, array $options ): void {
		$this->run(
			function () use ( $args, $options ): int {
				foreach ( Store::locked( static fn()=>self::checker()->accept( $args, $options['by'], $options['reason'] ) ) as $message ) {
					WP_CLI::line( "Accepted: $message" );
				}
				return 0;
			}
		);
	}

	/**
	 * Takes acceptances back.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : Use each full finding ID from the report.
	 *
	 * ## EXAMPLES
	 *
	 *     wp stagetrace revoke "$FINDING_ID"
	 *
	 * @param list<string> $args
	 */
	public function revoke( array $args ): void {
		$this->run(
			function () use ( $args ): int {
				Store::locked( static fn()=>self::checker()->revoke( $args ) );
				WP_CLI::line( sprintf( 'Taken back: %s.', implode( ', ', $args ) ) );
				return 0;
			}
		);
	}

	/**
	 * Checks a redirect map: first the file itself, then every row over HTTP, slowly.
	 *
	 * Continues after an interruption when it is run again with the same file.
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : CSV with the columns old_url, expected_url and, if needed, expected_status.
	 *
	 * [--move=<origins>]
	 * : Before a launch: which address answers for which, such as
	 * https://old.example.com=https://staging.example.com. Separate several with commas.
	 *
	 * [--offline]
	 * : Check only the file. Sends no requests.
	 *
	 * [--rate=<number>]
	 * : Requests per second, from 0.2 to 4. The check slows down by itself when the site is slow.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--fail-on=<levels>]
	 * : Levels that make the command fail: blocker, warning, not-verified.
	 * ---
	 * default: blocker,not-verified
	 * ---
	 *
	 * [--format=<format>]
	 * : How to print the result.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp stagetrace map redirects.csv --move=https://example.com=https://staging.example.com
	 *
	 * @param array{string}             $args
	 * @param array<string,string|bool> $options
	 */
	public function map( array $args, array $options ): void {
		$this->run(
			function () use ( $args, $options ): int {
				$levels = self::levels( $options );
				$csv    = ! str_contains( $args[0], '://' ) && is_readable( $args[0] ) && is_file( $args[0] ) ? file_get_contents( $args[0], false, null, 0, 1048577 ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
				if ( false === $csv ) {
					throw new InvalidArgumentException( "$args[0] cannot be read." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
				}
				$moves  = self::moves( (string) ( $options['move'] ?? '' ) );
				$home   = home_url( '/' );
				$public = array_search( Url::origin( $home ), $moves, true );
				$home   = false === $public ? $home : $public . Url::path( $home );
				$file   = MapFile::parse( $csv, $home );
				foreach ( $file->rows as $row ) {
					foreach ( array_filter( array( $row->old, $row->expected ) ) as $url ) {
						if ( strlen( $url ) > 1024 || preg_match( '/[?#\x00-\x20]/', $url ) ) {
							throw new InvalidArgumentException( 'Map URLs must be public, without queries or fragments.' );
						}
					}
				}
				$report = new Report(
					array(
						'site' => home_url( '/' ),
						'time' => gmdate( 'c' ),
						'mode' => isset( $options['offline'] ) ? 'offline' : 'network',
						'rows' => count( $file->rows ) + count( $file->problems ),
					)
				);
				foreach ( $file->problems as $line => $problem ) {
					$report->add( new Finding( Severity::Blocker, 'map', "Line $line cannot be used: $problem", array( 'line' => $line ) ) );
				}
				$lookup = new TargetLookup( new PermalinkProbe() );
				$report->add( ...( new MapValidator( $home, static fn( string $url ) => $lookup->find( Url::move( $url, $moves ) ) ) )->check( $file->rows ) );
				if ( isset( $options['offline'] ) ) {
					$report->add( new Finding( Severity::Note, 'map', 'Only the file was checked. No request was sent, so no redirect is confirmed' ) );
				}
				if ( ! isset( $options['offline'] ) && ! $report->counts()['blocker'] ) {
					$report->add( ...self::request( $file->rows, $home, $moves, (float) ( $options['rate'] ?? 1 ), hash( 'sha256', wp_json_encode( array( $csv, $home, $moves, Profile::current()['origins'] ) ) ) ) );
				}
				return self::finish( $report, $levels, $options );
			}
		);
	}

	/**
	 * @param list<MapRow>         $rows
	 * @param array<string,string> $moves
	 * @return list<Finding>
	 */
	private static function request( array $rows, string $home, array $moves, float $rate, string $key ): array {
		$pace    = new Pace( $rate, static fn(): float => microtime( true ), static fn( float $seconds ) => usleep( (int) ( $seconds * 1_000_000 ) ) );
		$fetcher = new WpFetcher( self::credentials(), array_unique( array_merge( Profile::current()['origins'], array_values( $moves ) ) ) );
		$missing = MissingPages::probe( $fetcher, $pace, Url::move( $home, $moves ), 'stagetrace-' . strtolower( wp_generate_password( 12, false ) ) );
		$stored  = get_option( self::MAP_OPTION );
		$done    = is_array( $stored ) && $key === $stored['key'] && $stored['time'] > time() - self::MAP_HOURS * HOUR_IN_SECONDS ? array_map( RowResult::from_array( ... ), $stored['results'] ) : array();
		$count   = 0;
		$results = ( new MapRun( new RowChecker( $fetcher, $pace, $home, $missing, $moves ), $pace ) )->check(
			$rows,
			$done,
			static fn( array $results ) => update_option(
				self::MAP_OPTION,
				array(
					'key'     => $key,
					'time'    => time(),
					'results' => array_map( static fn( RowResult $result ): array => $result->to_array(), $results ),
				),
				false
			),
			static function () use ( &$count, $rows ): void {
				++$count;
				if ( 0 === $count % 25 ) {
					fwrite( STDERR, sprintf( "%d of %d rows\n", $count, count( $rows ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- progress, kept apart from the result.
				}
			}
		);
		if ( count( $results ) === count( $rows ) ) {
			delete_option( self::MAP_OPTION );
		}
		$reused = count( array_filter( $done, static fn( RowResult $result ): bool => null === $result->severity ) );
		$notes  = $reused ? array( new Finding( Severity::Note, 'map', sprintf( '%d of %d rows were not asked again: they were right in the interrupted run less than an hour ago', $reused, count( $rows ) ) ) ) : array();
		return array_merge( $notes, MapReport::findings( $rows, $results, $missing ) );
	}

	/**
	 * Returns the last job state as JSON.
	 */
	public function status(): void {
		$this->run(
			static function (): int {
				$j = Jobs::current();
				WP_CLI::line( wp_json_encode( array_intersect_key( $j, array_flip( array( 'id', 'phase', 'status', 'coverage', 'beat', 'error', 'verdict' ) ) ) ) );
				return ! $j || ( $j['status'] ?? '' ) !== 'completed' ? 4 : Jobs::report( Store::record( $j['id'] ) )->exit_code( array( 'blocker', 'not-verified' ) );
			}
		);
	}
	/**
	 * @param array<string,string> $options
	 * @return array<string,mixed>
	 */
	private static function scope( array $options ): array {
		$p = Profile::current();
		if ( isset( $options['environment'] ) ) {
			$policy = $options['environment'];
			if ( ! in_array( $policy, array( 'production', 'staging' ), true ) ) {
				throw new InvalidArgumentException( 'Use --environment=production or --environment=staging.' );
			}
			if ( 'unknown' !== $p['environment'] && $policy !== $p['environment'] && $p['pages'] ) {
				throw new InvalidArgumentException( 'Saved page policies use another environment. Review Settings first.' );
			}
			$p['environment'] = $policy;
		}
		if ( isset( $options['staging-host'] ) ) {
			$hosts = $options['staging-host'];
			if ( strlen( $hosts ) > 500 || substr_count( $hosts, ',' ) > 9 ) {
				throw new InvalidArgumentException( 'Use up to ten staging hosts.' );
			}
			$p['hosts'] = implode( ',', ( new \SoftPro\Stagetrace\Traces\HostMatcher( explode( ',', $hosts ) ) )->hosts() );
		}
		return $p;
	}
	/**
	 * Runs a current-state check with no baseline.
	 *
	 * ## OPTIONS
	 *
	 * [--environment=<policy>]
	 * : Explicit production or staging policy for this command only.
	 *
	 * [--staging-host=<hosts>]
	 * : Comma-separated staging hosts.
	 *
	 * @param list<string> $args
	 * @param array<string,string> $options
	 */
	public function quick( array $args = array(), array $options = array() ): void {
		$this->run( static fn() => self::finish( Jobs::run( 'quick', self::scope( $options ) ), array( 'blocker', 'not-verified' ), array( 'format' => 'json' ) ) );
	}
	/**
	 * Runs the active job until it stops.
	 */
	public function resume(): void {
		$this->run(
			static function (): int {
				$j = Jobs::control( 'resume', Jobs::current()['id'] ?? '' );
				while ( in_array( $j['status'], array( 'queued', 'running' ), true ) ) {
					if ( ( $j['wait'] ?? 0 ) > time() ) {
						sleep( max( 0, $j['wait'] - time() ) );
					}
					$j = Jobs::tick( $j['id'] );
				}
				if ( ! in_array( $j['status'], array( 'completed', 'incomplete' ), true ) ) {
					throw new InvalidArgumentException( $j['error'] ?? 'The check did not finish. See "wp stagetrace status".' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
				}
				return self::finish( Jobs::report( Store::record( $j['id'] ) ), array( 'blocker', 'not-verified' ), array( 'format' => 'json' ) );
			}
		);
	}
	/**
	 * Cancels the active job.
	 */
	public function cancel(): void {
		$this->run(
			static function (): int {
				Jobs::control( 'cancel', Jobs::current()['id'] ?? '' );
				return 0;
			}
		);
	}
	private static function checker(): Checker {

		return new Checker();
	}

	/**
	 * A typo must show before a long run, not after it.
	 *
	 * @param array<string,string|bool> $options
	 * @return list<string>
	 */
	private static function levels( array $options ): array {
		$levels = array_map( trim( ... ), explode( ',', (string) ( $options['fail-on'] ?? 'blocker,not-verified' ) ) );
		( new Report() )->exit_code( $levels );
		return $levels;
	}

	/**
	 * @param list<string>              $levels
	 * @param array<string,string|bool> $options
	 */
	private static function finish( Report $report, array $levels, array $options ): int {
		$report->describe( 'fail_on', $levels );
		$report->describe( 'exit_code', $report->exit_code( $levels ) );
		WP_CLI::line( 'json' === ( $options['format'] ?? 'text' ) ? $report->json() : $report->text() );
		return $report->exit_code( $levels );
	}

	/**
	 * Runs a command so that only a finished check can pass.
	 *
	 * @param Closure():int $command Returns the exit code.
	 */
	private function run( Closure $command ): void {
		$guard = new ExitGuard();
		$guard->arm();
		Store::$wait = 15;
		$code        = 1;
		$error       = null;
		try {
			if ( is_multisite() ) {
				throw new InvalidArgumentException( 'Multisite is not supported yet.' );
			}
			if ( WP_CLI::get_config( 'skip-plugins' ) || WP_CLI::get_config( 'skip-themes' ) ) {
				throw new InvalidArgumentException( 'Run it without --skip-plugins and --skip-themes: the check has to see the site as visitors do.' );
			}
			$code = $command();
		} catch ( InvalidArgumentException $exception ) {
			$error = $exception->getMessage();
		}
		$guard->release();
		if ( null !== $error ) {
			WP_CLI::error( $error );
		}
		WP_CLI::halt( $code );
	}

	private static function time( string $time ): int {
		try {
			return ( new DateTimeImmutable( $time, wp_timezone() ) )->getTimestamp();
		} catch ( Exception ) {
			throw new InvalidArgumentException( '--since is not a time, such as "2026-12-24 14:00".' );
		}
	}

	/** @return array<string,string> */
	private static function moves( string $option ): array {
		$moves = array();
		foreach ( '' === $option ? array() : explode( ',', $option ) as $pair ) {
			[ $from, $to ] = array_map( static fn( string $url ): ?string => '' === trim( Url::path( trim( $url ) ), '/' ) ? Url::origin( trim( $url ) ) : null, explode( '=', $pair, 2 ) + array( '', '' ) );
			if ( null === $from || null === $to ) {
				throw new InvalidArgumentException( '--move must look like https://example.com=https://staging.example.com.' );
			}
			$moves[ $from ] = $to;
		}
		return $moves;
	}

	private static function credentials(): ?Credentials {
		$login   = defined( 'SOFTPRO_STAGETRACE_HTTP_AUTH' ) ? (string) constant( 'SOFTPRO_STAGETRACE_HTTP_AUTH' ) : '';
		$origins = defined( 'SOFTPRO_STAGETRACE_HTTP_AUTH_ORIGINS' ) ? (string) constant( 'SOFTPRO_STAGETRACE_HTTP_AUTH_ORIGINS' ) : '';
		return '' === $login && '' === $origins ? null : new Credentials( $login, $origins );
	}
}
