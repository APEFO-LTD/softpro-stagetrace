<?php
/**
 * Decides how serious a stored staging address is.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Traces;

use SoftPro\Stagetrace\Severity;

/** A blocker is text that visitors get now. Copies, history and settings of unknown use are warnings. */
final class TraceClassifier {

	/** Statuses that visitors see now or on a set date. */
	private const LIVE_STATUSES = array( 'publish', 'future' );

	/** Stored as published posts, but never shown. */
	private const INTERNAL_TYPES = array( 'revision', 'oembed_cache', 'customize_changeset', 'user_request', 'scheduled-action' );

	private const LIVE_OPTIONS = '~^(?:siteurl|home|blogname|blogdescription|upload_url_path|sidebars_widgets|widget_.*|theme_mods_.*)$~';

	/** Post fields that are caches or history. */
	private const DERIVED_META = '~^(?:_oembed_|_wp_old_|_transient_|_edit_)~';

	/**
	 * Plugin tables whose rows send visitors or orders somewhere: table => column that switches a row on, and its value.
	 * Any other plugin table is a warning.
	 */
	private const ROUTING_TABLES = array(
		'redirection_items'      => array( 'status', 'enabled' ),
		'rank_math_redirections' => array( 'status', 'active' ),
		'prli_links'             => array( 'link_status', 'enabled' ),
		'wc_webhooks'            => array( 'status', 'active' ),
	);

	/** Yoast SEO prints these stored addresses as the canonical and the sharing images. */
	private const YOAST_OUTPUT = array( 'permalink', 'canonical', 'open_graph_image', 'open_graph_image_meta', 'twitter_image' );

	/** @return list<string> Extra columns that classify() needs from a plugin table. */
	public static function context_columns( string $table ): array {
		return match ( true ) {
			isset( self::ROUTING_TABLES[ $table ] ) => array( self::ROUTING_TABLES[ $table ][0] ),
			'yoast_indexable' === $table             => array( 'post_status' ),
			default                                  => array(),
		};
	}

	/**
	 * @param string                    $table  Table name without the site's prefix.
	 * @param string                    $column Column that holds the address.
	 * @param array<string,string|null> $row    Facts about the row: status, type, key or option name.
	 */
	public function classify( string $table, string $column, array $row ): Severity {
		if ( 'posts' === $table && 'guid' === $column ) {
			return Severity::Note;
		}
		$live = match ( $table ) {
			'posts'                               => 'pinged' !== $column && 'to_ping' !== $column && self::is_live_post( $row ),
			'postmeta'                            => self::is_live_post( $row ) && ! preg_match( self::DERIVED_META, $row['meta_key'] ?? '' ),
			'terms', 'term_taxonomy', 'termmeta'  => true,
			'options'                             => 1 === preg_match( self::LIVE_OPTIONS, $row['option_name'] ?? '' ),
			'yoast_indexable'                     => in_array( $column, self::YOAST_OUTPUT, true ) && in_array( $row['post_status'] ?? 'publish', self::LIVE_STATUSES, true ),
			default                               => isset( self::ROUTING_TABLES[ $table ] ) && ( $row[ self::ROUTING_TABLES[ $table ][0] ] ?? '' ) === self::ROUTING_TABLES[ $table ][1],
		};
		return $live ? Severity::Blocker : Severity::Warning;
	}

	/**
	 * A type that no plugin registers any more is not shown.
	 *
	 * @param array<string,string|null> $row
	 */
	private static function is_live_post( array $row ): bool {
		return '' !== ( $row['type_registered'] ?? '1' ) && in_array( $row['post_status'] ?? '', self::LIVE_STATUSES, true ) && ! in_array( $row['post_type'] ?? '', self::INTERNAL_TYPES, true );
	}
}
