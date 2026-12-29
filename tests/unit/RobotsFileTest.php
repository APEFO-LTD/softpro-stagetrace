<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\State\RobotsFile;

final class RobotsFileTest extends TestCase {

	#[DataProvider( 'files' )]
	public function test_finds_a_file_that_closes_the_whole_site( string $text, bool $closed ): void {
		self::assertSame( $closed, RobotsFile::closes_site( $text ) );
	}

	/** @return array<string,array{string,bool}> */
	public static function files(): array {
		return array(
			'WordPress default'          => array( "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n", false ),
			'everything closed'          => array( "User-agent: *\nDisallow: /\n", true ),
			'other case, comment, CRLF'  => array( "user-agent: * # all\r\ndisallow: / # staging\r\n", true ),
			'wildcard'                   => array( "User-agent: *\nDisallow: /*", true ),
			'BOM'                        => array( "\u{FEFF}User-agent: *\nDisallow: /", true ),
			'only one bot closed'        => array( "User-agent: AhrefsBot\nDisallow: /\n\nUser-agent: *\nDisallow:\n", false ),
			'bot shares the group'       => array( "User-agent: AhrefsBot\nUser-agent: *\nDisallow: /", true ),
			'Google closed by name'      => array( "User-agent: Googlebot\nDisallow: /\n\nUser-agent: *\nDisallow:", true ),
			'Google let in by name'      => array( "User-agent: Googlebot\nDisallow:\n\nUser-agent: *\nDisallow: /", false ),
			'opened again'               => array( "User-agent: *\nDisallow: /\nAllow: /", false ),
			'only a folder opened again' => array( "User-agent: *\nDisallow: /\nAllow: /public/", true ),
			'group split in two'         => array( "User-agent: *\nDisallow: /a/\n\nUser-agent: *\nDisallow: /", true ),
			'sitemap between lines'      => array( "User-agent: *\nSitemap: https://example.com/s.xml\nDisallow: /", true ),
			'empty'                      => array( '', false ),
		);
	}
}
