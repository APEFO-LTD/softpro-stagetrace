<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Severity;
use SoftPro\Stagetrace\State\CacheCheck;
use SoftPro\Stagetrace\State\WebhookCheck;

final class StateCheckTest extends TestCase {

	/**
	 * @param array{old:int,fresh:int} $desktop
	 * @param array{old:int,fresh:int} $mobile
	 */
	#[DataProvider( 'caches' )]
	public function test_compares_the_desktop_and_mobile_cache( array $desktop, array $mobile, ?Severity $severity, string $words = '' ): void {
		$findings = CacheCheck::judge( $desktop, $mobile );

		self::assertSame( null === $severity ? array() : array( $severity ), array_column( $findings, 'severity' ) );
		self::assertStringContainsString( $words, $findings[0]->message ?? '' );
	}

	/** @return array<string,array{0:array{old:int,fresh:int},1:array{old:int,fresh:int},2:?Severity,3?:string}> */
	public static function caches(): array {
		$set = static fn( int $old, int $fresh ): array => array(
			'old'   => $old,
			'fresh' => $fresh,
		);
		return array(
			'empty'                                => array( $set( 0, 0 ), $set( 0, 0 ), null ),
			'both purged'                          => array( $set( 0, 9 ), $set( 0, 2 ), null ),
			'only desktop purged'                  => array( $set( 0, 9 ), $set( 5, 0 ), Severity::Blocker, 'mobile' ),
			'only mobile purged'                   => array( $set( 7, 0 ), $set( 0, 3 ), Severity::Blocker, 'desktop' ),
			'nothing purged'                       => array( $set( 7, 1 ), $set( 5, 1 ), Severity::Warning, '12' ),
			'nothing purged, no mobile visits'     => array( $set( 7, 1 ), $set( 0, 0 ), Severity::Warning, '7' ),
		);
	}

	/**
	 * @param array<int,string> $before
	 * @param array<int,string> $now
	 */
	#[DataProvider( 'webhooks' )]
	public function test_finds_webhooks_that_stopped( array $before, array $now, ?Severity $severity ): void {
		$findings = WebhookCheck::judge( $before, $now );

		self::assertSame( null === $severity ? array() : array( $severity ), array_column( $findings, 'severity' ) );
	}

	/** @return array<string,array{array<int,string>,array<int,string>,?Severity}> */
	public static function webhooks(): array {
		return array(
			'same'              => array( array( 1 => 'active' ), array( 1 => 'active' ), null ),
			'disabled'          => array( array( 1 => 'active' ), array( 1 => 'disabled' ), Severity::Blocker ),
			'paused'            => array( array( 1 => 'active' ), array( 1 => 'paused' ), Severity::Warning ),
			'deleted'           => array( array( 1 => 'active' ), array(), Severity::Warning ),
			'disabled earlier'  => array( array( 1 => 'disabled' ), array( 1 => 'disabled' ), null ),
			'new, not active'   => array( array(), array( 2 => 'paused' ), null ),
			'activated'         => array( array( 1 => 'paused' ), array( 1 => 'active' ), null ),
		);
	}
}
