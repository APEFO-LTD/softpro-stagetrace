<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Routing\RouteCheck;
use SoftPro\Stagetrace\Routing\RouteState;
use SoftPro\Stagetrace\Severity;

final class RouteCheckTest extends TestCase {

	private static function state( ?string $before, string $stored, string $generated, bool $registered = true, ?string $url_now = 'https://example.com/a/' ): RouteState {
		return new RouteState( 'post type "review"', 'https://example.com/a/', 'post 1', $before, $stored, $generated, $registered, $url_now );
	}

	#[DataProvider( 'states' )]
	public function test_judges_one_address( RouteState $state, ?Severity $severity, string $words = '' ): void {
		$findings = RouteCheck::findings( array( $state ) );

		self::assertCount( null === $severity ? 0 : 1, $findings );
		if ( null !== $severity ) {
			self::assertSame( $severity, $findings[0]->severity, $findings[0]->message );
			self::assertStringContainsString( $words, $findings[0]->message );
			self::assertStringContainsString( 'post type "review"', $findings[0]->message );
		}
	}

	/** @return array<string,array{0:RouteState,1:?Severity,2?:string}> */
	public static function states(): array {
		return array(
			'works'                                  => array( self::state( null, 'post 1', 'post 1' ), null ),
			'works as before'                        => array( self::state( 'post 1', 'post 1', 'post 1' ), null ),
			'rules not flushed, no baseline'         => array( self::state( null, '404', 'post 1' ), Severity::Blocker, 'out of date' ),
			'rules not flushed, another page opens'  => array( self::state( null, 'post 7', 'post 1' ), Severity::Blocker, 'out of date' ),
			'worked before, no rule fits now'        => array( self::state( 'post 1', '404', '404' ), Severity::Blocker, 'worked in the baseline' ),
			'worked before, another page opens now'  => array( self::state( 'post 1', 'post 7', 'post 7' ), Severity::Blocker, 'worked in the baseline' ),
			'missing, no baseline'                   => array( self::state( null, '404', '404' ), Severity::Warning, 'do not open' ),
			'missing already in the baseline'        => array( self::state( '404', '404', '404' ), Severity::Warning, 'do not open' ),
			'a plugin answers for it, no baseline'   => array( self::state( null, 'archive product', 'archive product' ), null ),
			'a plugin answers for it, as before'     => array( self::state( 'archive product', 'archive product', 'archive product' ), null ),
			'deleted or unpublished since'           => array( self::state( 'post 1', '404', '404', true, null ), null ),
			'new address since'                      => array( self::state( 'post 1', '404', '404', true, 'https://example.com/b/' ), Severity::Warning, 'changed' ),
			'new address, the old one still answers' => array( self::state( 'post 1', 'post 1', 'post 1', true, 'https://example.com/b/' ), null ),
			'type no longer registered'              => array( self::state( 'post 1', '404', '404', false, null ), Severity::Blocker, 'No longer registered' ),
			'saved rules work, new ones will not'    => array( self::state( null, 'post 1', '404' ), Severity::Warning, 'next time' ),
		);
	}

	public function test_one_cause_is_one_finding(): void {
		$other = new RouteState( 'taxonomy "genre"', 'https://example.com/g/', 'term 5', null, '404', 'term 5', true, 'https://example.com/g/' );

		$findings = RouteCheck::findings( array( self::state( null, '404', 'post 1' ), self::state( null, '404', 'post 1' ), $other, self::state( null, 'post 1', '404' ) ) );

		self::assertSame( array( Severity::Blocker, Severity::Warning ), array_column( $findings, 'severity' ) );
		self::assertStringContainsString( 'the post type "review", the taxonomy "genre":', $findings[0]->message );
		self::assertStringContainsString( '3 in the sample, such as https://example.com/a/', $findings[0]->message );
		self::assertSame(
			array(
				'post type "review"' => array( 'https://example.com/a/', 'https://example.com/a/' ),
				'taxonomy "genre"'   => array( 'https://example.com/g/' ),
			),
			$findings[0]->details['urls']
		);
	}

	public function test_a_long_list_of_types_is_cut(): void {
		$states = array();
		foreach ( range( 1, 7 ) as $n ) {
			$states[] = new RouteState( "taxonomy \"t$n\"", "https://example.com/t$n/", "term $n", null, '404', "term $n", true, "https://example.com/t$n/" );
		}

		$findings = RouteCheck::findings( $states );

		self::assertStringContainsString( 'the taxonomy "t5" and 2 more:', $findings[0]->message );
		self::assertStringNotContainsString( '"t6"', $findings[0]->message );
		self::assertCount( 7, $findings[0]->details['urls'] );
	}
}
