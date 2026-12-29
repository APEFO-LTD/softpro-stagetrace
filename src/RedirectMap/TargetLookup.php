<?php
/**
 * Asks WordPress about the target of a redirect.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use SoftPro\Stagetrace\Routing\PermalinkProbe;

final class TargetLookup {

	private const HIDDEN = array( 'draft', 'pending', 'private', 'future', 'trash' );

	/** @var array<string,string>|null */
	private ?array $rules = null;

	public function __construct( private PermalinkProbe $probe ) {}

	public function find( string $url ): Target {
		$this->rules ??= $this->probe->active_rules();
		if ( '404' !== $this->probe->answers( array( $url ), $this->rules )[ $url ] || $this->is_file( $url ) ) {
			return Target::Found;
		}
		return $this->is_unpublished( $url ) ? Target::Unpublished : Target::Unknown;
	}

	private function is_file( string $url ): bool {
		$root = realpath( ABSPATH );
		$file = realpath( ABSPATH . rawurldecode( explode( '?', Url::path( $url ), 2 )[0] ) );
		return false !== $root && false !== $file && str_starts_with( $file, $root . DIRECTORY_SEPARATOR ) && is_file( $file );
	}

	/** Whether publishing a hidden item would give it this address. */
	private function is_unpublished( string $url ): bool {
		$name  = sanitize_title( basename( rawurldecode( explode( '?', Url::path( $url ), 2 )[0] ) ) );
		$posts = '' === $name ? array() : get_posts(
			array(
				'post_name__in' => array( $name, $name . '__trashed' ),
				'post_type'     => array_values( get_post_types( array( 'publicly_queryable' => true ) ) + array( 'page' => 'page' ) ),
				'post_status'   => self::HIDDEN,
				'numberposts'   => 20,
			)
		);
		foreach ( $posts as $post ) {
			$published              = clone $post;
			$published->post_status = 'publish';
			$published->post_name   = $name;
			if ( Url::same( (string) get_permalink( $published ), $url ) ) {
				return true;
			}
		}
		return false;
	}
}
