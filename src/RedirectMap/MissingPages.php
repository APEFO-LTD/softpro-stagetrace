<?php
/**
 * How the site answers for an address that does not exist.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

/** Plugins that hide 404s make every address look fine, so this is asked first. */
enum MissingPages {
	case Honest;
	case SentToHome;
	case AnswerOk;
	case Unknown;

	/**
	 * @param string $home Address that answers for the site, without a trailing slash.
	 * @param string $name A name that no page has.
	 */
	public static function probe( Fetcher $fetcher, Pace $pace, string $home, string $name ): self {
		$url = rtrim( $home, '/' ) . "/$name/";
		$pace->wait();
		$response = $fetcher->get( $url );
		if ( $response->is_refusal() ) {
			return self::Unknown;
		}
		$pace->answered( $response->seconds );
		if ( $response->is_redirect() ) {
			return Url::same( Url::resolve( $url, (string) $response->location ), $home ) ? self::SentToHome : self::AnswerOk;
		}
		return $response->status >= 400 ? self::Honest : self::AnswerOk;
	}
}
