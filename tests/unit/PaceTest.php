<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\Pace;

final class PaceTest extends TestCase {

	private float $now = 1000.0;

	private function pace( float $rate = 1.0 ): Pace {
		return new Pace(
			$rate,
			fn(): float => $this->now,
			function ( float $seconds ): void {
				$this->now += $seconds;
			}
		);
	}

	/** @return float Seconds that passed between the starts of two requests. */
	private function gap( Pace $pace, float $answer_time ): float {
		$pace->wait();
		$start      = $this->now;
		$this->now += $answer_time;
		$pace->answered( $answer_time );
		$pace->wait();
		return round( $this->now - $start, 3 );
	}

	public function test_first_request_does_not_wait(): void {
		$this->pace()->wait();
		self::assertSame( 1000.0, $this->now );
	}

	public function test_requests_start_one_second_apart_by_default(): void {
		self::assertSame( 1.0, $this->gap( $this->pace(), 0.2 ) );
	}

	public function test_a_slow_answer_is_not_followed_by_an_extra_wait(): void {
		self::assertSame( 1.4, $this->gap( $this->pace(), 1.4 ) );
	}

	public function test_a_slow_site_halves_the_rate_down_to_the_floor(): void {
		$pace = $this->pace();
		for ( $i = 0; $i < 10; $i++ ) {
			$pace->answered( 1.6 );
		}
		self::assertSame( 2.0, $this->gap( $pace, 1.6 ) );

		for ( $i = 0; $i < 100; $i++ ) {
			$pace->answered( 1.6 );
		}
		self::assertSame( 5.0, $this->gap( $pace, 1.6 ) );
	}

	public function test_one_slow_answer_changes_nothing(): void {
		$pace = $this->pace();
		$pace->answered( 9.0 );
		for ( $i = 0; $i < 9; $i++ ) {
			$pace->answered( 0.2 );
		}
		self::assertSame( 1.0, $this->gap( $pace, 0.2 ) );
	}

	public function test_backs_off_longer_after_each_refusal(): void {
		$pace  = $this->pace();
		$waits = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$before = $this->now;
			$pace->refused( null );
			$waits[] = $this->now - $before;
		}
		self::assertSame( array( 30.0, 60.0, 120.0 ), $waits );
	}

	public function test_honours_retry_after_up_to_five_minutes(): void {
		$pace = $this->pace();
		$pace->refused( 45 );
		self::assertSame( 1045.0, $this->now );
		$pace->refused( 86400 );
		self::assertSame( 1345.0, $this->now );
	}

	public function test_pauses_after_five_refusals_in_a_row(): void {
		$pace = $this->pace();
		for ( $i = 0; $i < 4; $i++ ) {
			$pace->refused( 1 );
		}
		self::assertFalse( $pace->must_stop() );
		$before = $this->now;
		$pace->refused( 1 );
		self::assertTrue( $pace->must_stop() );
		self::assertSame( $before, $this->now, 'No point in waiting when the run stops.' );
	}

	public function test_an_answer_resets_the_refusals(): void {
		$pace = $this->pace();
		for ( $i = 0; $i < 4; $i++ ) {
			$pace->refused( 1 );
		}
		$pace->answered( 0.1 );
		$pace->refused( 1 );
		self::assertFalse( $pace->must_stop() );
	}

	#[DataProvider( 'bad_rates' )]
	public function test_refuses_a_rate_that_could_hurt_the_site( float $rate ): void {
		$this->expectException( InvalidArgumentException::class );
		$this->pace( $rate );
	}

	/** @return array<string,array{float}> */
	public static function bad_rates(): array {
		return array(
			'zero'     => array( 0.0 ),
			'too slow' => array( 0.1 ),
			'too fast' => array( 5.0 ),
		);
	}
}
