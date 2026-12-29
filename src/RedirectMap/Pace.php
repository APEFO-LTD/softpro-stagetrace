<?php
/**
 * Keeps the check from loading the site.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use Closure;
use InvalidArgumentException;

/** One request at a time. Slower when the site is slow, and stops when the site keeps refusing. */
final class Pace {

	public const SLOWEST = 0.2;
	public const FASTEST = 4.0;

	private const SLOW_ANSWER    = 1.5;
	private const SAMPLE         = 10;
	private const FIRST_BACKOFF  = 30;
	private const LAST_BACKOFF   = 600;
	private const MAX_ASKED_WAIT = 300;
	private const REFUSALS       = 5;

	private ?float $started = null;

	/** @var list<float> */
	private array $times  = array();
	private int $refusals = 0;

	/**
	 * @param float                $rate  Requests per second.
	 * @param Closure():float      $clock Seconds.
	 * @param Closure(float):mixed $sleep Waits that many seconds.
	 * @throws InvalidArgumentException When the rate is outside the safe range.
	 */
	public function __construct( private float $rate, private Closure $clock, private Closure $sleep ) {
		if ( $rate < self::SLOWEST || $rate > self::FASTEST ) {
			throw new InvalidArgumentException( sprintf( 'The rate must be between %s and %s requests per second.', self::SLOWEST, self::FASTEST ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- escaped where it is shown.
		}
	}

	/** Call before each request. */
	public function wait(): void {
		if ( null !== $this->started ) {
			$left = $this->started + 1 / $this->rate - ( $this->clock )();
			if ( $left > 0 ) {
				( $this->sleep )( $left );
			}
		}
		$this->started = ( $this->clock )();
	}

	/** Call after an answer that is not a refusal. */
	public function answered( float $seconds ): void {
		$this->refusals = 0;
		$this->times[]  = $seconds;
		if ( count( $this->times ) < self::SAMPLE ) {
			return;
		}
		sort( $this->times );
		if ( $this->times[ intdiv( self::SAMPLE, 2 ) ] > self::SLOW_ANSWER ) {
			$this->rate = max( self::SLOWEST, $this->rate / 2 );
		}
		$this->times = array();
	}

	/** Call after a refusal. Waits, unless the run has to stop. */
	public function refused( ?int $retry_after ): void {
		++$this->refusals;
		if ( ! $this->must_stop() ) {
			$backoff = min( self::LAST_BACKOFF, self::FIRST_BACKOFF * 2 ** ( $this->refusals - 1 ) );
			( $this->sleep )( (float) ( null === $retry_after ? $backoff : min( self::MAX_ASKED_WAIT, max( 1, $retry_after ) ) ) );
		}
	}

	public function must_stop(): bool {
		return $this->refusals >= self::REFUSALS;
	}
}
