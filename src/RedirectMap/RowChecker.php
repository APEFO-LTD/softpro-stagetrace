<?php
/**
 * Follows one row of a redirect map over HTTP.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use SoftPro\Stagetrace\Network;
use SoftPro\Stagetrace\Severity;

/** Asks only the site and the hosts named in the row, whatever a redirect says. */
final class RowChecker {

	private const MAX_STEPS    = 10;
	private const NORMAL_STEPS = 2;

	private string $home;

	/**
	 * @param string               $home  Public address of the site.
	 * @param array<string,string> $moves Public origin => origin that answers for it before a launch.
	 */
	public function __construct( private Fetcher $fetcher, private Pace $pace, string $home, private MissingPages $missing, private array $moves = array() ) {
		$this->home = Url::move( $home, $moves );
	}

	public function check( MapRow $row ): RowResult {
		$url      = Url::move( $row->old, $this->moves );
		$expected = null === $row->expected ? null : Url::move( $row->expected, $this->moves );
		$allowed  = array_filter( array( Url::origin( $this->home ), Url::origin( $url ), Url::origin( (string) $expected ) ) );
		$first    = null;
		$seen     = array();
		$steps    = 0;
		while ( true ) {
			if ( ! in_array( Url::origin( $url ), $allowed, true ) ) {
				return self::blocker( "Leads to $url, which is not in the map" );
			}
			$seen[]   = $url;
			$response = $this->ask( $url );
			if ( $response->is_refusal() ) {
				return new RowResult( Severity::NotVerified, self::refusal( $response ) );
			}
			$first ??= $response;
			if ( ! $response->is_redirect() || ! $row->is_redirect() ) {
				break;
			}
			if ( null === $response->location || '' === $response->location ) {
				return self::blocker( "Answers $response->status without an address" );
			}
			$url = Url::resolve( $url, $response->location );
			if ( in_array( $url, $seen, true ) || ++$steps > self::MAX_STEPS ) {
				return self::blocker( 'Redirect loop' );
			}
		}
		if ( $row->is_removed() ) {
			return self::removed( $row, $response );
		}
		if ( null === $expected || ! $row->is_redirect() ) {
			return $this->kept( $url, $response );
		}
		if ( 0 === $steps && array() !== $this->moves && Url::same( $url, $expected ) ) {
			$page = $this->kept( $url, $response );
			return null === $page->severity ? new RowResult( Severity::NotVerified, 'The page opens; the redirect from the old domain can be checked only after the launch' ) : $page;
		}
		return $this->redirected( $row, $expected, $url, $first, $response, $steps );
	}

	/** Repeats a refused request once, after the wait that the pace decides on. */
	private function ask( string $url ): Response {
		$response = $this->request( $url );
		if ( 0 === $response->status && '' !== $response->error ) {
			return $response;
		}
		$again = 0 === $response->status || 429 === $response->status || 503 === $response->status;
		return $again && ! $this->pace->must_stop() ? $this->request( $url ) : $response;
	}

	private function request( string $url ): Response {
		$this->pace->wait();
		$response = $this->fetcher->get( $url );
		if ( $response->is_refusal() && ( 0 !== $response->status || '' === $response->error ) ) {
			$this->pace->refused( $response->retry_after );
		} else {
			$this->pace->answered( $response->seconds );
		}
		return $response;
	}

	private static function removed( MapRow $row, Response $response ): RowResult {
		if ( $response->status === $row->status ) {
			return new RowResult();
		}
		$gone = 404 === $response->status || 410 === $response->status;
		return new RowResult( $gone ? Severity::Warning : Severity::Blocker, "Should answer $row->status, answers $response->status" );
	}

	private function kept( string $url, Response $response ): RowResult {
		if ( $response->is_redirect() ) {
			return self::blocker( "Should open, but answers $response->status and leads to " . Url::resolve( $url, (string) $response->location ) );
		}
		return 200 === $response->status ? $this->page( $url, $response ) : self::blocker( "Should open, but answers $response->status" );
	}

	private function redirected( MapRow $row, string $expected, string $url, Response $first, Response $last, int $steps ): RowResult {
		if ( 0 === $steps ) {
			return self::blocker( "The address does not redirect: it answers $last->status" );
		}
		if ( ! Url::same( $url, $expected ) ) {
			return self::blocker( Url::same( $url, $this->home ) ? "Leads to the home page instead of $expected" : "Leads to $url instead of $expected" );
		}
		if ( 200 !== $last->status ) {
			return self::blocker( "The target answers $last->status" );
		}
		$page = $this->page( $url, $last );
		if ( null !== $page->severity ) {
			return $page;
		}
		$permanent = null === $row->status || 301 === $row->status || 308 === $row->status;
		if ( $first->is_permanent() !== $permanent ) {
			return new RowResult( Severity::Warning, sprintf( 'Answers %d, should be a %s redirect', $first->status, $permanent ? 'permanent' : 'temporary' ) );
		}
		return $steps > self::NORMAL_STEPS ? new RowResult( Severity::Warning, "$steps redirects in a row" ) : new RowResult();
	}

	/** A page that answers 200 is right only when a missing address would look different. */
	private function page( string $url, Response $response ): RowResult {
		if ( '' !== $response->error ) {
			return new RowResult( Severity::NotVerified, $response->error );
		}
		$canonical = null === $response->canonical ? null : Url::move( Url::resolve( $url, $response->canonical ), $this->moves );
		if ( null !== $canonical && ! Url::same( $canonical, $url ) ) {
			return new RowResult( Severity::Warning, "The canonical of the page names $canonical" );
		}
		$hidden = match ( $this->missing ) {
			MissingPages::Honest, MissingPages::Unknown => false,
			MissingPages::SentToHome                    => Url::same( $url, $this->home ),
			MissingPages::AnswerOk                      => null === $canonical,
		};
		return $hidden ? new RowResult( Severity::NotVerified, 'The site answers the same way for a missing address' ) : new RowResult();
	}

	private static function refusal( Response $response ): string {
		return match ( true ) {
			$response->challenge                  => 'A bot challenge answered instead of the page',
			Network::OUTSIDE === $response->error => Network::OUTSIDE,
			0 === $response->status               => 'There was no answer' . ( '' === $response->error ? '' : " ($response->error)" ),
			default                               => "The request was refused: $response->status",
		};
	}

	private static function blocker( string $reason ): RowResult {
		return new RowResult( Severity::Blocker, $reason );
	}
}
