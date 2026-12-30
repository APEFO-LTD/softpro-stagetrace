<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Network;
use SoftPro\Stagetrace\RedirectMap\MapRow;
use SoftPro\Stagetrace\RedirectMap\MissingPages;
use SoftPro\Stagetrace\RedirectMap\Pace;
use SoftPro\Stagetrace\RedirectMap\Response;
use SoftPro\Stagetrace\RedirectMap\RowChecker;
use SoftPro\Stagetrace\Severity;

final class RowCheckerTest extends TestCase {

	private const HOME = 'https://example.com';

	/**
	 * @param array<string,Response|list<Response>> $pages Answers by path.
	 * @param array<string,string>                  $moves
	 * @param-out FakeSite                          $site
	 */
	private static function checker( array $pages, MissingPages $missing = MissingPages::Honest, array $moves = array(), ?FakeSite &$site = null ): RowChecker {
		$answers = array();
		foreach ( $pages as $path => $answer ) {
			$answers[ str_starts_with( $path, '/' ) ? self::HOME . $path : $path ] = $answer;
		}
		$site = new FakeSite( $answers );
		return new RowChecker( $site, new Pace( 1.0, static fn(): float => 0.0, static function (): void {} ), self::HOME, $missing, $moves );
	}

	private static function row( string $old, ?string $expected, ?int $status = null ): MapRow {
		return new MapRow( 2, self::HOME . $old, null === $expected ? null : self::HOME . $expected, $status );
	}

	/** @param array<string,Response|list<Response>> $pages */
	#[DataProvider( 'rows' )]
	public function test_result_of_a_row( array $pages, MapRow $row, ?Severity $severity, string $words, MissingPages $missing = MissingPages::Honest ): void {
		$result = self::checker( $pages, $missing )->check( $row );

		self::assertSame( $severity, $result->severity, $result->reason );
		self::assertStringContainsString( $words, $result->reason );
	}

	/** @return array<string,array{0:array<string,Response|list<Response>>,1:MapRow,2:?Severity,3:string,4?:MissingPages}> */
	public static function rows(): array {
		$page    = new Response( 200 );
		$unread  = new Response( 200, error: 'The page is larger than 2 MiB.' );
		$to      = static fn( string $path, int $status = 301 ): Response => new Response( $status, $path );
		$blocker = Severity::Blocker;
		$warning = Severity::Warning;
		$unknown = Severity::NotVerified;
		return array(
			'right'                                  => array( array( '/a/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/b/' ), null, '' ),
			'right, 308 instead of 301'              => array( array( '/a/' => $to( '/b/', 308 ), '/b/' => $page ), self::row( '/a/', '/b/', 301 ), null, '' ),
			'no redirect'                            => array( array( '/a/' => $page ), self::row( '/a/', '/b/' ), $blocker, 'does not redirect' ),
			'leads outside the confirmed scope'      => array( array( '/a/' => new Response( 0, error: Network::OUTSIDE ) ), self::row( '/a/', '/b/' ), $unknown, 'outside the confirmed scope' ),
			'missing'                                => array( array(), self::row( '/a/', '/b/' ), $blocker, '404' ),
			'target missing'                         => array( array( '/a/' => $to( '/b/' ) ), self::row( '/a/', '/b/' ), $blocker, '404' ),
			'target broken'                          => array( array( '/a/' => $to( '/b/' ), '/b/' => new Response( 500 ) ), self::row( '/a/', '/b/' ), $blocker, '500' ),
			'wrong page'                             => array( array( '/a/' => $to( '/c/' ), '/c/' => $page ), self::row( '/a/', '/b/' ), $blocker, '/c/' ),
			'sent to the home page'                  => array( array( '/a/' => $to( '/' ), '/' => $page ), self::row( '/a/', '/b/' ), $blocker, 'home page' ),
			'temporary'                              => array( array( '/a/' => $to( '/b/', 302 ), '/b/' => $page ), self::row( '/a/', '/b/' ), $warning, '302' ),
			'temporary, as expected'                 => array( array( '/a/' => $to( '/b/', 302 ), '/b/' => $page ), self::row( '/a/', '/b/', 302 ), null, '' ),
			'permanent, but temporary expected'      => array( array( '/a/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/b/', 302 ), $warning, '301' ),
			'two steps are normal'                   => array( array( '/a/' => $to( '/a2/' ), '/a2/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/b/' ), null, '' ),
			'three steps'                            => array( array( '/a/' => $to( '/1/' ), '/1/' => $to( '/2/' ), '/2/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/b/' ), $warning, '3 redirects' ),
			'loop'                                   => array( array( '/a/' => $to( '/c/' ), '/c/' => $to( '/a/' ) ), self::row( '/a/', '/b/' ), $blocker, 'loop' ),
			'redirect without an address'            => array( array( '/a/' => new Response( 301 ) ), self::row( '/a/', '/b/' ), $blocker, 'without an address' ),
			'removed, as expected'                   => array( array( '/a/' => new Response( 410 ) ), self::row( '/a/', null, 410 ), null, '' ),
			'removed, 404 instead of 410'            => array( array(), self::row( '/a/', null, 410 ), $warning, '404' ),
			'should be removed, but answers'         => array( array( '/a/' => $page ), self::row( '/a/', null, 410 ), $blocker, '200' ),
			'should be removed, but redirects'       => array( array( '/a/' => $to( '/' ), '/' => $page ), self::row( '/a/', null, 404 ), $blocker, '301' ),
			'kept'                                   => array( array( '/a/' => $page ), self::row( '/a/', '/a/', 200 ), null, '' ),
			'should be kept, but redirects'          => array( array( '/a/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/a/', 200 ), $blocker, '/b/' ),
			'refused'                                => array( array( '/a/' => new Response( 403 ) ), self::row( '/a/', '/b/' ), $unknown, '403' ),
			'target refused'                         => array( array( '/a/' => $to( '/b/' ), '/b/' => new Response( 401 ) ), self::row( '/a/', '/b/' ), $unknown, '401' ),
			'no answer twice'                        => array( array( '/a/' => new Response( 0 ) ), self::row( '/a/', '/b/' ), $unknown, 'no answer' ),
			'no answer once'                         => array( array( '/a/' => array( new Response( 0 ), $to( '/b/' ) ), '/b/' => $page ), self::row( '/a/', '/b/' ), null, '' ),
			'too fast once'                          => array( array( '/a/' => array( new Response( 429, retry_after: 5 ), $to( '/b/' ) ), '/b/' => $page ), self::row( '/a/', '/b/' ), null, '' ),
			'bot challenge'                          => array( array( '/a/' => new Response( 200, challenge: true ) ), self::row( '/a/', '/b/' ), $unknown, 'challenge' ),
			'leaves for a host outside the map'      => array( array( '/a/' => $to( 'https://other.test/x' ) ), self::row( '/a/', '/b/' ), $blocker, 'other.test' ),
			'canonical names another page'           => array( array( '/a/' => $to( '/b/' ), '/b/' => new Response( 200, canonical: self::HOME . '/c/' ) ), self::row( '/a/', '/b/' ), $warning, 'canonical' ),
			'relative canonical of the page itself'  => array( array( '/a/' => $to( '/b/' ), '/b/' => new Response( 200, canonical: '/b/' ) ), self::row( '/a/', '/b/' ), null, '' ),
			'target that was not read'               => array( array( '/a/' => $to( '/b/' ), '/b/' => $unread ), self::row( '/a/', '/b/' ), $unknown, 'larger than 2 MiB' ),
			'wrong page that was not read'           => array( array( '/a/' => $to( '/c/' ), '/c/' => $unread ), self::row( '/a/', '/b/' ), $blocker, '/c/' ),
			'should be removed, but was not read'    => array( array( '/a/' => $unread ), self::row( '/a/', null, 410 ), $blocker, '200' ),
			'home expected, but 404s go there too'   => array( array( '/a/' => $to( '/' ), '/' => $page ), self::row( '/a/', '/' ), $unknown, 'missing address', MissingPages::SentToHome ),
			'home expected'                          => array( array( '/a/' => $to( '/' ), '/' => $page ), self::row( '/a/', '/' ), null, '' ),
			'200 proves nothing, no canonical'       => array( array( '/a/' => $to( '/b/' ), '/b/' => $page ), self::row( '/a/', '/b/' ), $unknown, 'missing address', MissingPages::AnswerOk ),
			'200 proves nothing, canonical confirms' => array( array( '/a/' => $to( '/b/' ), '/b/' => new Response( 200, canonical: self::HOME . '/b/' ) ), self::row( '/a/', '/b/' ), null, '', MissingPages::AnswerOk ),
		);
	}

	public function test_never_requests_a_host_outside_the_map(): void {
		$site    = null;
		$checker = self::checker( array( '/a/' => new Response( 301, 'http://169.254.169.254/latest/' ) ), site: $site );
		$checker->check( self::row( '/a/', '/b/' ) );

		self::assertSame( array( self::HOME . '/a/' ), $site->asked );
	}

	public function test_requests_a_target_on_another_host_named_in_the_row(): void {
		$site    = null;
		$checker = self::checker( array( '/a/' => new Response( 301, 'https://shop.test/b/' ), 'https://shop.test/b/' => new Response( 200 ) ), site: $site );

		self::assertNull( $checker->check( new MapRow( 2, self::HOME . '/a/', 'https://shop.test/b/', null ) )->severity );
	}

	public function test_runs_against_staging_before_the_launch(): void {
		$staging = 'https://staging.test';
		$site    = null;
		$checker = self::checker(
			array(
				"$staging/a/" => new Response( 301, "$staging/b/" ),
				"$staging/b/" => new Response( 200, canonical: self::HOME . '/b/' ),
			),
			moves: array( self::HOME => $staging ),
			site: $site
		);

		$result = $checker->check( self::row( '/a/', '/b/' ) );

		self::assertNull( $result->severity, $result->reason );
		self::assertSame( array( "$staging/a/", "$staging/b/" ), $site->asked );
	}

	public function test_same_path_on_a_new_domain_waits_for_the_launch(): void {
		$moves = array(
			'https://old.test' => 'https://staging.test',
			self::HOME         => 'https://staging.test',
		);
		$row   = new MapRow( 2, 'https://old.test/a/', self::HOME . '/a/', 301 );

		$opens = self::checker( array( 'https://staging.test/a/' => new Response( 200 ) ), moves: $moves )->check( $row );
		self::assertSame( Severity::NotVerified, $opens->severity );
		self::assertStringContainsString( 'after the launch', $opens->reason );

		self::assertSame( Severity::Blocker, self::checker( array(), moves: $moves )->check( $row )->severity );
	}

	public function test_a_redirect_from_staging_to_production_is_a_fault(): void {
		$checker = self::checker( array( 'https://staging.test/a/' => new Response( 301, self::HOME . '/b/' ) ), moves: array( self::HOME => 'https://staging.test' ) );

		self::assertSame( Severity::Blocker, $checker->check( self::row( '/a/', '/b/' ) )->severity );
	}

	#[DataProvider( 'missing_page_answers' )]
	public function test_learns_how_the_site_answers_for_a_missing_page( Response $answer, MissingPages $expected ): void {
		$site = new FakeSite( array( self::HOME . '/' => new Response( 200 ) ), $answer );
		$pace = new Pace( 1.0, static fn(): float => 0.0, static function (): void {} );

		self::assertSame( $expected, MissingPages::probe( $site, $pace, self::HOME, 'random' ) );
		self::assertSame( self::HOME . '/random/', $site->asked[0] );
	}

	/** @return array<string,array{Response,MissingPages}> */
	public static function missing_page_answers(): array {
		return array(
			'missing'                => array( new Response( 404 ), MissingPages::Honest ),
			'removed'                => array( new Response( 410 ), MissingPages::Honest ),
			'redirect to the home'   => array( new Response( 301, self::HOME . '/' ), MissingPages::SentToHome ),
			'temporary, no slash'    => array( new Response( 302, self::HOME ), MissingPages::SentToHome ),
			'any page answers 200'   => array( new Response( 200 ), MissingPages::AnswerOk ),
			'redirect to a 404 page' => array( new Response( 301, '/not-found/' ), MissingPages::AnswerOk ),
			'refused'                => array( new Response( 403 ), MissingPages::Unknown ),
		);
	}
}
