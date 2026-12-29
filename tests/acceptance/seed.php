<?php
/**
 * Fills the test site. Run with "wp eval-file".
 *
 * @package SoftPro\Stagetrace
 */

global $wpdb;

$brands = array();
foreach ( array( 'North', 'South' ) as $name ) {
	$brands[] = wp_insert_term( $name, 'brand' )['term_id'];
}
for ( $i = 1; $i <= 12; $i++ ) {
	$review = wp_insert_post(
		array(
			'post_type'    => 'review',
			'post_status'  => 'publish',
			'post_title'   => "Review $i",
			'post_content' => '<!-- wp:paragraph --><p>Text with a <a href="' . home_url( '/about/' ) . '">link</a>.</p><!-- /wp:paragraph -->',
			'post_date'    => sprintf( '2026-01-%02d 10:00:00', $i ),
		)
	);
	wp_set_object_terms( $review, $brands[ $i % 2 ], 'brand' );
}
foreach ( array( 'About', 'Contact', 'Guide' ) as $name ) {
	wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => $name,
		)
	);
}
wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'draft',
		'post_title'  => 'Plans',
		'post_name'   => 'plans',
	)
);
$front = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Front',
	)
);
$news  = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'News',
	)
);
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', $front );
update_option( 'page_for_posts', $news );

$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_links (link_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, url text, note varchar(200))" );
$wpdb->query( "CREATE TABLE {$wpdb->prefix}fixture_pairs (a varchar(50) NOT NULL, b varchar(50) NOT NULL, note longtext, PRIMARY KEY (a, b))" );
$wpdb->query( "CREATE TABLE {$wpdb->prefix}wc_webhooks (webhook_id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, status varchar(200) NOT NULL, name text NOT NULL, delivery_url text NOT NULL, secret text NOT NULL)" );
$wpdb->query( "INSERT INTO {$wpdb->prefix}wc_webhooks (status, name, delivery_url, secret) VALUES ('active', 'Orders', 'https://erp.test/hook', 'webhook-secret'), ('active', 'Stock', 'https://erp.test/stock', 'webhook-secret')" );
for ( $batch = 0; $batch < 12; $batch++ ) {
	$rows = array_map( static fn( int $n ): string => "('https://example.org/" . ( $batch * 1000 + $n ) . "', 'ok')", range( 1, 1000 ) );
	$wpdb->query( "INSERT INTO {$wpdb->prefix}fixture_links (url, note) VALUES " . implode( ',', $rows ) );
}
