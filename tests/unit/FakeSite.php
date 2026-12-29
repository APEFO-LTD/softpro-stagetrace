<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use SoftPro\Stagetrace\RedirectMap\Fetcher;
use SoftPro\Stagetrace\RedirectMap\Response;

/** Answers from a table and records what was asked, like a small web site. */
final class FakeSite implements Fetcher {

	/** @var list<string> */
	public array $asked = array();

	/**
	 * @param array<string,Response|list<Response>> $pages   Answer by address; a list answers in turn, the last one repeats.
	 * @param Response                              $default Answer for any other address.
	 */
	public function __construct( private array $pages, private Response $default = new Response( 404 ) ) {}

	public function get( string $url ): Response {
		$this->asked[] = $url;
		$answer        = $this->pages[ $url ] ?? $this->default;
		if ( is_array( $answer ) ) {
			$answer = count( $answer ) > 1 ? array_shift( $this->pages[ $url ] ) : $answer[0];
		}
		return $answer;
	}
}
