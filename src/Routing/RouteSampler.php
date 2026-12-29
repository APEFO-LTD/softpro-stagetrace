<?php
/**
 * Chooses the addresses to check.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Routing;

use WP_Term;

/**
 * Takes a few items of every public post type and taxonomy: a lost rule breaks all of them alike.
 *
 * @phpstan-type Route array{kind:string,type:string,id:int,url:string,answer?:string}
 */
final class RouteSampler {

	private const PER_TYPE = 3;

	/** @return list<Route> */
	public function sample(): array {
		$routes = array();
		foreach ( get_post_types( array(), 'objects' ) as $type ) {
			if ( ! is_post_type_viewable( $type ) ) {
				continue;
			}
			foreach ( $this->posts( $type->name ) as $id ) {
				$routes[] = $this->route( 'post', $type->name, $id );
			}
			if ( $type->has_archive ) {
				$routes[] = $this->route( 'archive', $type->name, 0 );
			}
		}
		foreach ( get_taxonomies( array(), 'objects' ) as $taxonomy ) {
			if ( is_taxonomy_viewable( $taxonomy ) ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $taxonomy->name,
						'hide_empty' => true,
						'orderby'    => 'count',
						'order'      => 'DESC',
						'number'     => self::PER_TYPE,
						'fields'     => 'ids',
					)
				);
				if ( is_wp_error( $terms ) ) {
					throw new \RuntimeException( 'Term sample failed.' );
				}
				foreach ( is_array( $terms ) ? $terms : array() as $id ) {
					$routes[] = $this->route( 'term', $taxonomy->name, (int) $id );
				}
			}
		}
		if ( count( $routes ) > 200 ) {
			throw new \RuntimeException( 'Sample exceeds 200 routes.' );
		}
		return array_values( array_filter( $routes, static fn( array $route ): bool => '' !== $route['url'] ) );
	}

	/** @param Route $route */
	public function is_registered( array $route ): bool {
		return 'term' === $route['kind'] ? is_taxonomy_viewable( $route['type'] ) : is_post_type_viewable( $route['type'] );
	}

	/**
	 * @param Route $route
	 * @return string|null Null when visitors can no longer open the item.
	 */
	public function url_now( array $route ): ?string {
		$url = match ( $route['kind'] ) {
			'post'    => 'publish' === get_post_status( $route['id'] ) ? get_permalink( $route['id'] ) : false,
			'archive' => get_post_type_archive_link( $route['type'] ),
			default   => $this->term_url( $route ),
		};
		return is_string( $url ) ? $url : null;
	}

	/** @param Route $route */
	public function is_stored( array $route ): bool {
		return 'post' !== $route['kind'] || 'publish' === get_post_status( $route['id'] );
	}

	/** @param Route $route */
	public function label( array $route ): string {
		return match ( $route['kind'] ) {
			'post'    => "post type \"{$route['type']}\"",
			'archive' => "archive of \"{$route['type']}\"",
			default   => "taxonomy \"{$route['type']}\"",
		};
	}

	/** @param Route $route */
	public function expected( array $route ): string {
		return 'archive' === $route['kind'] ? "archive {$route['type']}" : "{$route['kind']} {$route['id']}";
	}

	/** @return list<int> The newest items and the oldest one. */
	private function posts( string $type ): array {
		$query  = array(
			'post_type'    => $type,
			'post_status'  => 'publish',
			'has_password' => false,
			'fields'       => 'ids',
			'orderby'      => 'date',
		);
		$newest = get_posts(
			$query + array(
				'numberposts' => self::PER_TYPE - 1,
				'order'       => 'DESC',
			)
		);
		$oldest = get_posts(
			$query + array(
				'numberposts' => 1,
				'order'       => 'ASC',
			)
		);
		return array_values( array_unique( array( ...$newest, ...$oldest ) ) );
	}

	/** @return Route */
	private function route( string $kind, string $type, int $id ): array {
		$route        = array(
			'kind' => $kind,
			'type' => $type,
			'id'   => $id,
			'url'  => '',
		);
		$route['url'] = (string) $this->url_now( $route );
		return $route;
	}

	/** @param Route $route */
	private function term_url( array $route ): ?string {
		$term = get_term( $route['id'], $route['type'] );
		$url  = $term instanceof WP_Term ? get_term_link( $term ) : null;
		return is_string( $url ) ? $url : null;
	}
}
