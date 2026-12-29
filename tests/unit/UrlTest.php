<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\Url;

final class UrlTest extends TestCase {

	#[DataProvider( 'pairs' )]
	public function test_same_ignores_only_what_does_not_change_the_page( string $a, string $b, bool $same ): void {
		self::assertSame( $same, Url::same( $a, $b ) );
	}

	/** @return array<string,array{string,string,bool}> */
	public static function pairs(): array {
		return array(
			'host case and default port' => array( 'HTTPS://Example.com:443/a/', 'https://example.com/a/', true ),
			'trailing slash'             => array( 'https://example.com/a', 'https://example.com/a/', true ),
			'no path'                    => array( 'https://example.com', 'https://example.com/', true ),
			'fragment'                   => array( 'https://example.com/a/#top', 'https://example.com/a/', true ),
			'percent-encoding case'      => array( 'https://example.com/%d0%b0/', 'https://example.com/%D0%B0/', true ),
			'raw and encoded letters'    => array( 'https://example.com/а/', 'https://example.com/%D0%B0/', true ),
			'needless encoding'          => array( 'https://example.com/%61/', 'https://example.com/a/', true ),
			'scheme'                     => array( 'http://example.com/a/', 'https://example.com/a/', false ),
			'www'                        => array( 'https://www.example.com/a/', 'https://example.com/a/', false ),
			'path case'                  => array( 'https://example.com/A/', 'https://example.com/a/', false ),
			'query'                      => array( 'https://example.com/a/?p=1', 'https://example.com/a/', false ),
			'encoded slash'              => array( 'https://example.com/a%2Fb/', 'https://example.com/a/b/', false ),
		);
	}

	#[DataProvider( 'locations' )]
	public function test_resolves_a_location_header( string $location, string $expected ): void {
		self::assertSame( $expected, Url::resolve( 'https://example.com/dir/page/?q=1', $location ) );
	}

	/** @return array<string,array{string,string}> */
	public static function locations(): array {
		return array(
			'absolute'        => array( 'https://other.test/x', 'https://other.test/x' ),
			'without scheme'  => array( '//other.test/x', 'https://other.test/x' ),
			'from the root'   => array( '/x/?a=1', 'https://example.com/x/?a=1' ),
			'relative'        => array( 'x', 'https://example.com/dir/page/x' ),
			'one level up'    => array( '../x', 'https://example.com/dir/x' ),
			'query only'      => array( '?z=2', 'https://example.com/dir/page/?z=2' ),
		);
	}

	public function test_knows_an_origin(): void {
		self::assertSame( 'https://example.com', Url::origin( 'https://Example.com:443/a' ) );
		self::assertSame( 'http://localhost:8080', Url::origin( 'http://localhost:8080/a' ) );
		self::assertNull( Url::origin( 'ftp://example.com/' ) );
		self::assertNull( Url::origin( '/a' ) );
		self::assertNull( Url::origin( 'https://user:secret@example.com/' ) );
	}

	public function test_moves_a_url_to_another_origin(): void {
		$moves = array( 'https://old.example.com' => 'https://staging.example.com' );

		self::assertSame( 'https://staging.example.com/a/?b=1', Url::move( 'https://old.example.com/a/?b=1', $moves ) );
		self::assertSame( 'https://example.com/a/', Url::move( 'https://example.com/a/', $moves ) );
	}
}
