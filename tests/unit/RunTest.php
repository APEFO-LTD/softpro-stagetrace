<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Acceptances;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Run;
use SoftPro\Stagetrace\Severity;

final class RunTest extends TestCase {

	private const HOME = 'https://example.com/';
	private const TIME = 1_766_620_800; // 2025-12-25 UTC.

	public function test_a_stored_run_gives_the_same_report(): void {
		$run    = self::run_with( new Finding( Severity::Blocker, 'routing', '1 rule is lost', array( 'n' => 1 ), 'rules', 'row 7' ), new Finding( Severity::Blocker, 'traces', 'Not searched', acceptable: false ), new Finding( Severity::Note, 'cache', 'Not checked' ) );
		$stored = Run::from_array( unserialize( serialize( $run->to_array() ) ) );

		self::assertEquals( $run, $stored );
		self::assertSame( $run->report( new Acceptances( self::HOME ) )->json(), $stored->report( new Acceptances( self::HOME ) )->json() );
	}

	public function test_an_acceptance_shows_without_another_run(): void {
		$run         = self::run_with( new Finding( Severity::Blocker, 'traces', 'A link' ) );
		$acceptances = new Acceptances( self::HOME );
		$id          = $run->report( $acceptances )->findings()[0]->id;
		self::assertSame( 'blocker', $run->report( $acceptances )->verdict() );

		$acceptances->accept( array( $id ), 'Dana', 'old', self::TIME );

		self::assertSame( 'pass', $run->report( $acceptances )->verdict() );
	}

	public function test_the_report_says_what_was_compared(): void {
		$about = json_decode( self::run_with()->report( new Acceptances( self::HOME ) )->json(), true );

		self::assertSame( self::HOME, $about['site'] );
		self::assertSame( '2025-12-25T00:00:00+00:00', $about['time'] );
		self::assertSame( '2025-12-24T23:59:00+00:00', $about['baseline'] );
	}

	private static function run_with( Finding ...$findings ): Run {
		return new Run( self::TIME, self::HOME, 'staging.example.com', self::TIME - 60, self::TIME - 30, array_values( $findings ) );
	}
}
