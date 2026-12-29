<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Report;
use SoftPro\Stagetrace\Severity;

final class ReportTest extends TestCase {

	/**
	 * @param list<Severity> $severities
	 * @param list<string>   $fail_on
	 */
	#[DataProvider( 'outcomes' )]
	public function test_verdict_and_exit_code( array $severities, array $fail_on, string $verdict, int $code ): void {
		$report = self::report( $severities );

		self::assertSame( $verdict, $report->verdict() );
		self::assertSame( $code, $report->exit_code( $fail_on ) );
	}

	/** @return array<string,array{list<Severity>,list<string>,string,int}> */
	public static function outcomes(): array {
		$all = array( 'blocker', 'warning', 'not-verified' );
		return array(
			'nothing found'                      => array( array(), $all, 'pass', 0 ),
			'only a note'                        => array( array( Severity::Note ), $all, 'pass', 0 ),
			'blocker'                            => array( array( Severity::Warning, Severity::Blocker ), array( 'blocker' ), 'blocker', 2 ),
			'warning, not asked to fail'         => array( array( Severity::Warning ), array( 'blocker' ), 'warning', 0 ),
			'warning, asked to fail'             => array( array( Severity::Warning ), $all, 'warning', 3 ),
			'not verified never reads as a pass' => array( array( Severity::NotVerified ), array( 'blocker' ), 'not-verified', 0 ),
			'not verified, asked to fail'        => array( array( Severity::NotVerified ), $all, 'not-verified', 4 ),
			'blocker first'                      => array( array( Severity::NotVerified, Severity::Warning, Severity::Blocker ), $all, 'blocker', 2 ),
			'unknown coverage precedes warnings'      => array( array( Severity::NotVerified, Severity::Warning ), array( 'not-verified' ), 'not-verified', 4 ),
			'only accepted findings'             => array( array( Severity::Accepted, Severity::Note ), $all, 'pass', 0 ),
			'an accepted one hides nothing else' => array( array( Severity::Accepted, Severity::Warning ), $all, 'warning', 3 ),
			'blocker, told never to fail'        => array( array( Severity::Blocker ), array(), 'blocker', 0 ),
		);
	}

	#[DataProvider( 'no_levels' )]
	public function test_refuses_an_unknown_level( string $level ): void {
		$this->expectException( InvalidArgumentException::class );
		self::report( array() )->exit_code( array( $level ) );
	}

	/** @return array<string,array{string}> */
	public static function no_levels(): array {
		return array(
			'a typo'           => array( 'bloker' ),
			'a note'           => array( 'note' ),
			'accepted already' => array( 'accepted' ),
		);
	}

	public function test_text_lists_the_worst_first_and_counts_every_level(): void {
		$text = self::report( array( Severity::Note, Severity::Accepted, Severity::NotVerified, Severity::Blocker, Severity::Warning ) )->text();

		self::assertMatchesRegularExpression( '~BLOCKER.*WARNING.*NOT VERIFIED.*ACCEPTED.*NOTE~s', $text );
		self::assertStringContainsString( 'Verdict: BLOCKER (1 blocker, 1 warning, 1 not verified, 1 accepted, 1 note)', $text );
	}

	public function test_a_check_of_the_map_file_alone_is_no_plain_pass(): void {
		$report = new Report( array( 'mode' => 'offline' ) );

		self::assertSame( 'PASS · FILE ONLY', $report->label() );
		self::assertStringContainsString( 'Verdict: PASS · FILE ONLY (', $report->text() );
		self::assertSame( 0, $report->exit_code( array( 'blocker', 'warning', 'not-verified' ) ) );
	}

	public function test_counts_every_level(): void {
		$counts = self::report( array( Severity::Warning, Severity::Warning, Severity::Note ) )->counts();

		self::assertSame( array( 'blocker' => 0, 'warning' => 2, 'not-verified' => 0, 'accepted' => 0, 'note' => 1 ), $counts );
	}

	public function test_text_shows_the_id_that_accepts_a_finding(): void {
		$report = self::report( array() );
		$report->add( new Finding( Severity::Blocker, 'test', 'Message', id: '0a1b2c3d' ) );

		self::assertStringContainsString( 'test       0a1b2c3d  Message', $report->text() );
	}

	public function test_json_holds_the_same_findings(): void {
		$data = json_decode( self::report( array( Severity::Warning ) )->json(), true );

		self::assertSame( 'warning', $data['verdict'] );
		self::assertSame(
			array(
				'severity' => 'warning',
				'check'    => 'test',
				'id'       => '',
				'message'  => 'Message 0',
				'details'  => array( 'n' => 0 ),
			),
			$data['findings'][0]
		);
		self::assertSame( 'https://example.com', $data['site'] );
	}

	/** @param list<Severity> $severities */
	private static function report( array $severities ): Report {
		$report = new Report( array( 'site' => 'https://example.com' ) );
		foreach ( $severities as $n => $severity ) {
			$report->add( new Finding( $severity, 'test', "Message $n", array( 'n' => $n ) ) );
		}
		return $report;
	}
}
