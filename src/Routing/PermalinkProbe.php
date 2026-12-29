<?php
/**
 * Asks WordPress what an address opens, without a request.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Routing;

use SoftPro\Stagetrace\RedirectMap\Url;
use WP;
use WP_Post;
use WP_Post_Type;
use WP_Query;
use WP_Term;
use WP_User;

/** Runs WordPress's own request parser and main query, so plugins that change either are respected. */
final class PermalinkProbe {

	/** Rules that match nothing. An empty list would make WordPress generate and save new ones. */
	private const NO_RULES = array( '^stagetrace-matches-nothing$' => 'index.php' );

	/** @return array<string,string> Rules that visitors get: the saved ones, or new ones when nothing is saved. */
	public function active_rules(): array {
		$rules = get_option( 'rewrite_rules' );
		return is_array( $rules ) && array() !== $rules ? $rules : $this->generated_rules();
	}

	/** @return array<string,string> Rules that WordPress would save now. Nothing is saved. */
	public function generated_rules(): array {
		global $wp_rewrite;
		$rules               = $wp_rewrite->rules;
		$matches             = $wp_rewrite->matches;
		$wp_rewrite->matches = 'matches';
		try {
			$generated = $wp_rewrite->rewrite_rules(); } finally {
			$wp_rewrite->rules   = $rules;
			$wp_rewrite->matches = $matches; }
			return is_array( $generated ) ? $generated : array();
	}

	/**
	 * @param list<string>         $urls
	 * @param array<string,string> $rules
	 * @return array<string,string> Answer by address: "post 12", "term 5", "archive product", "home" or "404".
	 */
	public function answers( array $urls, array $rules ): array {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- put back below, nothing is submitted.
		$saved  = array( $_SERVER, $_GET, $_POST, $_REQUEST, $GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['wp_rewrite']->rules, $GLOBALS['wp_rewrite']->matches );
		$filter = static fn(): array => array() === $rules ? self::NO_RULES : $rules;
		add_filter( 'pre_option_rewrite_rules', $filter, PHP_INT_MAX );
		try {
			$answers = array();
			foreach ( $urls as $url ) {
				$answers[ $url ] = $this->answer( $url );
			}
			return $answers;
		} finally {
			remove_filter( 'pre_option_rewrite_rules', $filter, PHP_INT_MAX );
			[ $_SERVER, $_GET, $_POST, $_REQUEST, $GLOBALS['wp'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query'], $GLOBALS['wp_rewrite']->rules, $GLOBALS['wp_rewrite']->matches ] = $saved;
			wp_reset_postdata();
		}
		// phpcs:enable
	}

	private function answer( string $url ): string {
		// phpcs:disable WordPress.WP.GlobalVariablesOverride -- answers() puts them back.
		$path  = Url::path( $url );
		$query = explode( '?', $path, 2 )[1] ?? '';
		$get   = array();
		parse_str( $query, $get );
		$_GET     = $get;
		$_REQUEST = $get;
		$_POST    = array();

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI']    = $path;
		$_SERVER['QUERY_STRING']   = $query;
		$_SERVER['PHP_SELF']       = '/index.php';
		unset( $_SERVER['PATH_INFO'] );

		$wp   = clone $GLOBALS['wp'];
		$main = new WP_Query();

		// WordPress parses one request in its life: what the last one matched would count for this one.
		$wp->matched_rule  = null;
		$wp->matched_query = '';
		$wp->request       = '';
		$wp->query_vars    = array();

		$GLOBALS['wp']           = $wp;
		$GLOBALS['wp_the_query'] = $main;
		$GLOBALS['wp_query']     = $main;
		// phpcs:enable
		$wp->parse_request();
		$main->query( $wp->query_vars );
		return self::name( $main );
	}

	private static function name( WP_Query $query ): string {
		if ( $query->is_404() ) {
			return '404';
		}
		$object = $query->get_queried_object();
		return match ( true ) {
			$object instanceof WP_Post      => $query->is_singular() && ! $query->have_posts() ? '404' : "post $object->ID",
			$object instanceof WP_Term      => "term $object->term_id",
			$object instanceof WP_Post_Type => "archive $object->name",
			$object instanceof WP_User      => "author $object->ID",
			$query->is_home()               => 'home',
			$query->have_posts()            => 'list',
			default                         => '404',
		};
	}
}
