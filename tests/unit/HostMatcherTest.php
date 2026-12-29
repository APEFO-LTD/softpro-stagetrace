<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Traces\HostMatcher;

final class HostMatcherTest extends TestCase {

	#[DataProvider( 'traces' )]
	public function test_counts_the_staging_host( string $value, int $expected ): void {
		self::assertSame( $expected, ( new HostMatcher( array( 'staging.example.com' ) ) )->count( $value ) );
	}

	/** @return array<string,array{string,int}> */
	public static function traces(): array {
		return array(
			'plain link'                       => array( '<a href="https://staging.example.com/a/">x</a>', 1 ),
			'JSON-escaped slashes'             => array( '{"u":"https:\/\/staging.example.com\/a"}', 1 ),
			'JSON unicode-escaped slashes'     => array( '{"u":"https:\u002F\u002Fstaging.example.com\u002Fa"}', 1 ),
			'URL-encoded'                      => array( 'share?u=https%3A%2F%2Fstaging.example.com%2Fa', 1 ),
			'URL-encoded, lower-case'          => array( 'share?u=https%3a%2f%2fstaging.example.com%2fa', 1 ),
			'encoded twice'                    => array( 'https%253A%252F%252Fstaging.example.com%252Fa', 1 ),
			'after an escaped line break'      => array( '"text\nstaging.example.com"', 1 ),
			'serialized array'                 => array( 'a:1:{s:1:"u";s:27:"https://staging.example.com";}', 1 ),
			'upper case'                       => array( 'HTTPS://STAGING.EXAMPLE.COM/', 1 ),
			'subdomain of the staging host'    => array( 'https://cdn.staging.example.com/x.png', 1 ),
			'email address on the host'        => array( 'shop@staging.example.com', 1 ),
			'end of a sentence'                => array( 'See staging.example.com.', 1 ),
			'several'                          => array( 'staging.example.com staging.example.com/b', 2 ),
			'production host'                  => array( 'https://example.com/a/', 0 ),
			'another host with the same end'   => array( 'https://my-staging.example.com/', 0 ),
			'another host with the same end 2' => array( 'https://oldstaging.example.com/', 0 ),
			'another host with the same start' => array( 'https://staging.example.com.au/', 0 ),
			'longer label'                     => array( 'https://staging.example.community/', 0 ),
		);
	}

	public function test_a_port_and_a_path_are_found_in_escaped_forms(): void {
		$matcher = new HostMatcher( array( 'localhost:8080/copy' ) );

		self::assertSame( 1, $matcher->count( 'http://localhost:8080/copy/a/' ) );
		self::assertSame( 1, $matcher->count( 'http:\/\/localhost:8080\/copy\/a' ) );
		self::assertSame( 1, $matcher->count( 'http%3A%2F%2Flocalhost%3A8080%2Fcopy%2Fa' ) );
		self::assertSame( 0, $matcher->count( 'http://localhost:8080/other/' ) );
		self::assertSame( 0, $matcher->count( 'http://localhost:8080/copyright/' ) );
	}

	public function test_several_hosts_are_counted_together_without_counting_one_place_twice(): void {
		$matcher = new HostMatcher( array( 'staging.example.com', 'example.com', 'dev.test' ) );

		self::assertSame( 2, $matcher->count( 'https://staging.example.com and http://dev.test' ) );
	}

	public function test_names_the_host_that_was_found(): void {
		$matcher = new HostMatcher( array( 'staging.example.com', 'example.com', 'localhost:8080/copy' ) );

		self::assertSame(
			array(
				'links'  => array(
					'staging.example.com' => 2,
					'localhost:8080/copy' => 1,
				),
				'emails' => array( 'example.com' => 1 ),
			),
			$matcher->find( 'https://staging.example.com/ http:\/\/STAGING.example.com http%3A%2F%2Flocalhost%3A8080%2Fcopy info@example.com' )
		);
	}

	#[DataProvider( 'email_addresses' )]
	public function test_an_email_address_is_not_a_link( string $value, int $links, int $emails ): void {
		$found = ( new HostMatcher( array( 'staging.example.com' ) ) )->find( $value );

		self::assertSame( array( $links, $emails ), array( array_sum( $found['links'] ), array_sum( $found['emails'] ) ) );
	}

	/** @return array<string,array{string,int,int}> */
	public static function email_addresses(): array {
		return array(
			'plain'                         => array( 'shop@staging.example.com', 0, 1 ),
			'mailto link'                   => array( '<a href="mailto:shop+1@staging.example.com">', 0, 1 ),
			'with a name'                   => array( 'Shop <shop@staging.example.com>', 0, 1 ),
			'on a subdomain'                => array( 'shop@mail.staging.example.com', 0, 1 ),
			'URL-encoded'                   => array( '?to=shop%40staging.example.com', 0, 1 ),
			'in a serialized array'         => array( 's:24:"shop@staging.example.com";', 0, 1 ),
			'login in an address'           => array( 'https://user:secret@staging.example.com/', 1, 0 ),
			'login without a password'      => array( 'https:\/\/user@staging.example.com\/', 1, 0 ),
			'login in an encoded address'   => array( 'https%3A%2F%2Fuser%3Asecret%40staging.example.com', 1, 0 ),
			'handle without a name'         => array( '@staging.example.com', 1, 0 ),
			'link right after an address'   => array( 'shop@example.org https://staging.example.com', 1, 0 ),
			'both'                          => array( 'shop@staging.example.com, https://staging.example.com', 1, 1 ),
			'address in the path of a link' => array( 'https://example.org/?a=shop@staging.example.com', 0, 1 ),
		);
	}

	public function test_accepts_a_full_address_as_the_host(): void {
		$matcher = new HostMatcher( array( ' https://Staging.Example.com/ ' ) );

		self::assertSame( array( 'staging.example.com' ), $matcher->hosts() );
	}

	/** Every form that count() accepts must also pass the cheap SQL filter, or the scanner misses it. */
	#[DataProvider( 'traces' )]
	public function test_search_terms_cover_every_counted_form( string $value, int $expected ): void {
		$found = false;
		foreach ( ( new HostMatcher( array( 'staging.example.com' ) ) )->search_terms() as $term ) {
			$found = $found || str_contains( strtolower( $value ), $term );
		}
		self::assertTrue( $found || 0 === $expected );
	}

	/** A port or a path can be escaped in many mixed ways, so the SQL filter looks for the host name only. */
	public function test_search_terms_leave_out_the_port_and_the_path(): void {
		self::assertSame(
			array( 'localhost', 'example.com' ),
			( new HostMatcher( array( 'localhost:8080/copy', 'example.com/staging', 'example.com/dev' ) ) )->search_terms()
		);
	}

	#[DataProvider( 'bad_hosts' )]
	public function test_refuses_a_value_that_would_match_everywhere( string $host ): void {
		$this->expectException( InvalidArgumentException::class );
		new HostMatcher( array( $host ) );
	}

	/** @return array<string,array{string}> */
	public static function bad_hosts(): array {
		return array(
			'empty'       => array( '' ),
			'only a TLD'  => array( 'com' ),
			'only scheme' => array( 'https://' ),
			'spaces'      => array( 'staging example.com' ),
		);
	}

	public function test_refuses_an_empty_list(): void {
		$this->expectException( InvalidArgumentException::class );
		new HostMatcher( array() );
	}
}
