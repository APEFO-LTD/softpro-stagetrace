<?php
/**
 * Combines the sample, the baseline and the answers of WordPress.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Routing;

/** @phpstan-import-type Route from RouteSampler */
final class RouteReader {

	public function __construct( private RouteSampler $sampler, private PermalinkProbe $probe ) {}

	/** @return list<Route> The sample with what each address opens now. */
	public function record(): array {
		$routes  = $this->sampler->sample();
		$answers = $this->probe->answers( array_column( $routes, 'url' ), $this->probe->active_rules() );
		return array_map( static fn( array $route ): array => array( 'answer' => $answers[ $route['url'] ] ) + $route, $routes );
	}

	/**
	 * @param list<Route> $before Routes of the baseline.
	 * @return list<RouteState>
	 */
	public function compare( array $before ): array {
		$routes = array();
		foreach ( array( ...$before, ...$this->sampler->sample() ) as $route ) {
			$routes[ $route['url'] ] ??= $route;
		}
		$urls   = array_map( strval( ... ), array_keys( $routes ) );
		$later  = $this->probe->answers( $urls, $this->probe->generated_rules() );
		$now    = $this->probe->answers( $urls, $this->probe->active_rules() );
		$states = array();
		foreach ( $routes as $url => $route ) {
			$states[] = new RouteState(
				$this->sampler->label( $route ),
				(string) $url,
				$this->sampler->expected( $route ),
				$route['answer'] ?? null,
				$now[ $url ],
				$later[ $url ],
				$this->sampler->is_registered( $route ) || ! $this->sampler->is_stored( $route ),
				$this->sampler->url_now( $route )
			);
		}
		return $states;
	}
}
