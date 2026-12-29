<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\RedirectMap\MapFile;
use SoftPro\Stagetrace\RedirectMap\MapValidator;
use SoftPro\Stagetrace\RedirectMap\Target;

final class MapValidatorTest extends TestCase {

	private const HOME = 'https://example.com';

	/**
	 * @param list<string>       $rows
	 * @param list<list<mixed>>  $expected Severity, words in the message, lines.
	 */
	#[DataProvider( 'maps' )]
	public function test_finds_faults_before_any_request( array $rows, array $expected ): void {
		$targets   = array(
			'/draft/' => Target::Unpublished,
			'/none/'  => Target::Unknown,
		);
		$validator = new MapValidator( self::HOME, static fn( string $url ): Target => $targets[ substr( $url, strlen( self::HOME ) ) ] ?? Target::Found );
		$map       = MapFile::parse( "old_url,expected_url,expected_status\n" . implode( "\n", $rows ), self::HOME );
		$findings  = $validator->check( $map->rows );

		self::assertSame( array_column( $expected, 0 ), array_map( static fn( Finding $f ): string => $f->severity->value, $findings ) );
		foreach ( $expected as $n => [, $words, $lines ] ) {
			self::assertStringContainsString( $words, $findings[ $n ]->message );
			self::assertSame( $lines, $findings[ $n ]->details['lines'] );
		}
	}

	/** @return array<string,array{list<string>,list<list<mixed>>}> */
	public static function maps(): array {
		return array(
			'clean map'                        => array( array( '/a/,/x/,', '/b/,/x/,301', '/gone/,,410', '/kept/,,200' ), array() ),
			'same address, two targets'        => array( array( '/a/,/x/,', '/a,/y/,' ), array( array( 'blocker', 'different targets', array( 2, 3 ) ) ) ),
			'same row twice'                   => array( array( '/a/,/x/,', '/a/,/x/,' ), array( array( 'warning', 'more than once', array( 2, 3 ) ) ) ),
			'points to itself'                 => array( array( '/a/,/a/,' ), array( array( 'blocker', 'loop', array( 2 ) ) ) ),
			'loop over three rows'             => array( array( '/a/,/b/,', '/b/,/c/,', '/c/,/a/,' ), array( array( 'blocker', 'loop', array( 2, 3, 4 ) ) ) ),
			'chain'                            => array( array( '/a/,/b/,', '/b/,/c/,' ), array( array( 'warning', 'another redirect', array( 2 ) ) ) ),
			'target is kept, not a chain'      => array( array( '/a/,/b/,', '/b/,,200' ), array() ),
			'target is removed in the map'     => array( array( '/a/,/b/,', '/b/,,410' ), array( array( 'blocker', 'removed', array( 2 ) ) ) ),
			'sent to the home page'            => array( array( '/a/,/,', '/b/,/,' ), array( array( 'warning', 'home page', array( 2, 3 ) ) ) ),
			'old names of the home page'       => array( array( '/index.php,/,', '/home/,/,', '/index.html,/,' ), array() ),
			'http to https is not a loop'      => array( array( 'http://example.com/a/,/a/,' ), array() ),
			'target is not published'          => array( array( '/a/,/draft/,' ), array( array( 'blocker', 'not published', array( 2 ) ) ) ),
			'WordPress does not know the page' => array( array( '/a/,/none/,' ), array( array( 'warning', 'does not know', array( 2 ) ) ) ),
			'another site is not looked up'    => array( array( '/a/,https://other.test/none/,' ), array() ),
		);
	}
}
