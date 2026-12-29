<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\MapReport;
use SoftPro\Stagetrace\RedirectMap\MapRow;
use SoftPro\Stagetrace\RedirectMap\MapRun;
use SoftPro\Stagetrace\RedirectMap\MissingPages;
use SoftPro\Stagetrace\RedirectMap\Pace;
use SoftPro\Stagetrace\RedirectMap\Response;
use SoftPro\Stagetrace\RedirectMap\RowChecker;
use SoftPro\Stagetrace\RedirectMap\RowResult;
use SoftPro\Stagetrace\Severity;

final class MapRunTest extends TestCase {

	private const HOME = 'https://example.com';

	/** @return list<MapRow> */
	private static function rows( int $count ): array {
		return array_map( static fn( int $n ): MapRow => new MapRow( $n + 1, self::HOME . "/old-$n/", self::HOME . '/new/', null ), range( 1, $count ) );
	}

	private static function run_on( FakeSite $site ): MapRun {
		$pace = new Pace( 1.0, static fn(): float => 0.0, static function (): void {} );
		return new MapRun( new RowChecker( $site, $pace, self::HOME, MissingPages::Honest ), $pace );
	}

	private static function healthy( int $count ): FakeSite {
		$pages = array( self::HOME . '/new/' => new Response( 200 ) );
		for ( $n = 1; $n <= $count; $n++ ) {
			$pages[ self::HOME . "/old-$n/" ] = new Response( 301, '/new/' );
		}
		return new FakeSite( $pages );
	}

	public function test_checks_every_row_and_saves_on_the_way(): void {
		$saved = array();

		$results = self::run_on( self::healthy( 25 ) )->check(
			self::rows( 25 ),
			array(),
			static function ( array $results ) use ( &$saved ): void {
				$saved[] = count( $results );
			}
		);

		self::assertCount( 25, $results );
		self::assertSame( array( 10, 20, 25 ), $saved );
	}

	public function test_continues_after_an_interruption_and_repeats_unverified_rows(): void {
		$site = self::healthy( 3 );
		$done = array(
			2 => new RowResult(),
			3 => new RowResult( Severity::NotVerified, 'There was no answer' ),
		);

		$results = self::run_on( $site )->check( self::rows( 3 ), $done, static function (): void {} );

		self::assertNotContains( self::HOME . '/old-1/', $site->asked );
		self::assertContains( self::HOME . '/old-2/', $site->asked );
		self::assertSame( array( null, null, null ), array_map( static fn( RowResult $result ): ?Severity => $result->severity, array_values( $results ) ) );
	}

	public function test_stops_when_the_site_keeps_refusing(): void {
		$site = new FakeSite( array(), new Response( 403 ) );

		$results = self::run_on( $site )->check( self::rows( 100 ), array(), static function (): void {} );

		self::assertCount( 5, $site->asked );
		self::assertLessThan( 6, count( $results ) );
	}

	public function test_results_survive_storage(): void {
		$result = new RowResult( Severity::Warning, 'Why' );

		self::assertEquals( $result, RowResult::from_array( $result->to_array() ) );
		self::assertEquals( new RowResult(), RowResult::from_array( ( new RowResult() )->to_array() ) );
	}

	public function test_report_names_faults_one_by_one_and_groups_unverified_rows(): void {
		$results = array(
			2 => new RowResult(),
			3 => new RowResult( Severity::Blocker, 'The target answers 404' ),
			4 => new RowResult( Severity::NotVerified, 'There was no answer' ),
			5 => new RowResult( Severity::NotVerified, 'There was no answer' ),
		);

		$findings = MapReport::findings( self::rows( 6 ), $results, MissingPages::SentToHome );

		$messages = array_map( static fn( $finding ): string => $finding->severity->value . ': ' . $finding->message, $findings );
		self::assertSame(
			array(
				'warning: Missing addresses are sent to the home page, so a lost redirect does not show as a 404',
				'blocker: Line 3, /old-2/: The target answers 404',
				'not-verified: There was no answer: 2 rows (line 4, 5)',
				'not-verified: 2 rows were not checked (line 6, 7). Run the same command again to continue',
			),
			$messages
		);
	}

	public function test_report_of_a_clean_run_is_empty(): void {
		self::assertSame( array(), MapReport::findings( self::rows( 1 ), array( 2 => new RowResult() ), MissingPages::Honest ) );
	}
}
