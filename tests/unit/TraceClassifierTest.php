<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Severity;
use SoftPro\Stagetrace\Traces\TraceClassifier;

final class TraceClassifierTest extends TestCase {

	/** @param array<string,string|null> $row */
	#[DataProvider( 'places' )]
	public function test_severity_depends_on_whether_visitors_get_the_text( string $table, string $column, array $row, Severity $expected ): void {
		self::assertSame( $expected, ( new TraceClassifier() )->classify( $table, $column, $row ) );
	}

	/** @return array<string,array{string,string,array<string,string|null>,Severity}> */
	public static function places(): array {
		$live     = array(
			'post_type'   => 'page',
			'post_status' => 'publish',
		);
		$revision = array(
			'post_type'   => 'revision',
			'post_status' => 'inherit',
		);
		return array(
			'published page'                     => array( 'posts', 'post_content', $live, Severity::Blocker ),
			'scheduled post'                     => array( 'posts', 'post_content', array( 'post_status' => 'future' ) + $live, Severity::Blocker ),
			'menu item'                          => array( 'posts', 'post_title', array( 'post_type' => 'nav_menu_item' ) + $live, Severity::Blocker ),
			'draft'                              => array( 'posts', 'post_content', array( 'post_status' => 'draft' ) + $live, Severity::Warning ),
			'form of a switched-off plugin'      => array( 'posts', 'post_content', array( 'post_type' => 'old_form', 'type_registered' => '' ) + $live, Severity::Warning ),
			'field of a switched-off plugin'     => array( 'postmeta', 'meta_value', array( 'meta_key' => 'x', 'post_type' => 'old_form', 'type_registered' => '' ) + $live, Severity::Warning ),
			'revision'                           => array( 'posts', 'post_content', $revision, Severity::Warning ),
			'oEmbed cache'                       => array( 'posts', 'post_content', array( 'post_type' => 'oembed_cache' ) + $live, Severity::Warning ),
			'list of pinged addresses'           => array( 'posts', 'pinged', $live, Severity::Warning ),
			'guid, never to be changed'          => array( 'posts', 'guid', $live, Severity::Note ),
			'field of a published page'          => array( 'postmeta', 'meta_value', array( 'meta_key' => 'hero_link' ) + $live, Severity::Blocker ),
			'field of a revision'                => array( 'postmeta', 'meta_value', array( 'meta_key' => 'hero_link' ) + $revision, Severity::Warning ),
			'field without a post'               => array( 'postmeta', 'meta_value', array( 'meta_key' => 'x', 'post_type' => null, 'post_status' => null ), Severity::Warning ),
			'embed cache of a published page'    => array( 'postmeta', 'meta_value', array( 'meta_key' => '_oembed_ab12' ) + $live, Severity::Warning ),
			'term description'                   => array( 'term_taxonomy', 'description', array(), Severity::Blocker ),
			'term field'                         => array( 'termmeta', 'meta_value', array( 'meta_key' => 'x' ), Severity::Blocker ),
			'site address'                       => array( 'options', 'option_value', array( 'option_name' => 'home' ), Severity::Blocker ),
			'widget'                             => array( 'options', 'option_value', array( 'option_name' => 'widget_text' ), Severity::Blocker ),
			'theme settings'                     => array( 'options', 'option_value', array( 'option_name' => 'theme_mods_x' ), Severity::Blocker ),
			'transient'                          => array( 'options', 'option_value', array( 'option_name' => '_transient_x' ), Severity::Warning ),
			'plugin setting, maybe on purpose'   => array( 'options', 'option_value', array( 'option_name' => 'allowed_hosts' ), Severity::Warning ),
			'comment'                            => array( 'comments', 'comment_content', array(), Severity::Warning ),
			'active redirect'                    => array( 'redirection_items', 'action_data', array( 'status' => 'enabled' ), Severity::Blocker ),
			'disabled redirect'                  => array( 'redirection_items', 'action_data', array( 'status' => 'disabled' ), Severity::Warning ),
			'active short link'                  => array( 'prli_links', 'url', array( 'link_status' => 'enabled' ), Severity::Blocker ),
			'active webhook'                     => array( 'wc_webhooks', 'delivery_url', array( 'status' => 'active' ), Severity::Blocker ),
			'disabled webhook'                   => array( 'wc_webhooks', 'delivery_url', array( 'status' => 'disabled' ), Severity::Warning ),
			'Yoast canonical of a public page'   => array( 'yoast_indexable', 'permalink', array( 'post_status' => 'publish' ), Severity::Blocker ),
			'Yoast canonical of a term'          => array( 'yoast_indexable', 'permalink', array( 'post_status' => null ), Severity::Blocker ),
			'Yoast record of a draft'            => array( 'yoast_indexable', 'permalink', array( 'post_status' => 'draft' ), Severity::Warning ),
			'Yoast hash input, not an address'   => array( 'yoast_indexable', 'breadcrumb_title', array( 'post_status' => 'publish' ), Severity::Warning ),
			'Yoast link index'                   => array( 'yoast_seo_links', 'url', array(), Severity::Warning ),
			'link checker table'                 => array( 'blc_links', 'url', array(), Severity::Warning ),
		);
	}
}
