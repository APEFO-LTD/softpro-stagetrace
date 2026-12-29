<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\RedirectMap\Credentials;

final class CredentialsTest extends TestCase {

	#[DataProvider( 'addresses' )]
	public function test_sends_the_login_only_to_the_named_origins( string $url, bool $sent ): void {
		$credentials = new Credentials( 'user:pa:ss', 'https://staging.test, https://other.test:8443' );

		self::assertSame( $sent ? 'Basic ' . base64_encode( 'user:pa:ss' ) : null, $credentials->header_for( $url ) );
	}

	/** @return array<string,array{string,bool}> */
	public static function addresses(): array {
		return array(
			'named'             => array( 'https://staging.test/a/', true ),
			'other case'        => array( 'https://Staging.test/a/', true ),
			'named with port'   => array( 'https://other.test:8443/', true ),
			'other port'        => array( 'https://other.test/', false ),
			'plain http'        => array( 'http://staging.test/', false ),
			'subdomain'         => array( 'https://a.staging.test/', false ),
			'lookalike'         => array( 'https://staging.test.evil.test/', false ),
			'host in user info' => array( 'https://staging.test@evil.test/', false ),
		);
	}

	#[DataProvider( 'mistakes' )]
	public function test_refuses_unsafe_settings_without_repeating_the_login( string $login, string $origins ): void {
		try {
			new Credentials( $login, $origins );
			self::fail( 'Accepted.' );
		} catch ( InvalidArgumentException $error ) {
			self::assertStringNotContainsString( 'secret', $error->getMessage() );
		}
	}

	/** @return array<string,array{string,string}> */
	public static function mistakes(): array {
		return array(
			'no password part'     => array( 'secret', 'https://staging.test' ),
			'line break'           => array( "user:secret\r\nX-Header: 1", 'https://staging.test' ),
			'no origin'            => array( 'user:secret', '' ),
			'plain http'           => array( 'user:secret', 'http://staging.test' ),
			'one of two is http'   => array( 'user:secret', 'https://staging.test,http://other.test' ),
			'path'                 => array( 'user:secret', 'https://staging.test/shop' ),
			'login in the address' => array( 'user:secret', 'https://user:secret@staging.test' ),
			'host only'            => array( 'user:secret', 'staging.test' ),
		);
	}
}
