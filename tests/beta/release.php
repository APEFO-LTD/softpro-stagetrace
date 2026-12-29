<?php
/** Disposable WordPress only. */
use SoftPro\Stagetrace\{Jobs, Profile, Store};
use SoftPro\Stagetrace\Admin\Export;

if ( 'local' !== wp_get_environment_type() || 'YES' !== getenv( 'STAGETRACE_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Use a disposable local site.' );
}
$expect = static function ( $ok, $test ) {
	if ( ! $ok ) {
		throw new RuntimeException( "Failed $test" );
	}
	echo "OK $test\n";
};
global $wpdb;
Store::reset();
wp_set_current_user( 1 );
$in = array( 'environment' => 'production', 'hosts' => 'stage.example.org', 'origins' => 'https://www.example.org' );
$p = Profile::parse( $in + array( 'urls' => 'https://www.example.org/page/ | 200' ) );
$expect( Jobs::run( 'quick', $p )->counts()['not-verified'] > 0, 'Configured key pages cannot pass with HTTP disabled' );
$expect( 'any' === current( $p['pages'] )['expect'], 'Explicit 200 is a status-only check' );
try {
	Profile::parse( $in + array( 'urls' => "https://www.example.org/ | index\nhttps://www.example.org/ | 410" ) );
	$expect( false, 'Duplicate URL' );
} catch ( InvalidArgumentException $e ) {
	$expect( true, 'Duplicate URL policies rejected' );
}
$p = Profile::parse( $in );
Store::put( 'settings', $p );
$post = wp_insert_post( array( 'post_title' => 'Launch check fixture', 'post_status' => 'publish' ) );
$expect( $post > 0, 'Temporary post created' );
try {
	foreach ( array( 'https:\u002f\u002fstage.example.org/page', 'https:&#47;&#47;stage.example.org/test', 'https://user:fixture-private@stage.example.org/path' ) as $i => $value ) {
		$wpdb->update( $wpdb->posts, array( 'post_content' => $value ), array( 'ID' => $post ) );
		$report = Jobs::run( 'quick', $p );
		$expect( 'blocker' === $report->verdict(), "Production reference variant $i blocks" );
		$expect( ! str_contains( wp_json_encode( Store::get( 'item_' . array_key_first( Store::history() ) ) ), 'fixture-private' ), "Variant $i does not store raw content" );
	}
} finally {
	wp_delete_post( $post, true );
}
$expect( '[IP] [IP] [IP] [host] [email] robots.txt' === Export::clean( '192.0.2.1:8080 [2001:db8::1]:443 2001:db8::2 piemērs.lv:8080/private hello@example.org robots.txt' ), 'Redact addresses and keep public diagnostic labels' );
$expect( "'=1" === Export::cell( '=1' ), 'Neutralise spreadsheet formulas' );
$key = wp_generate_uuid4();
$fault = static fn( $new, $old ) => $old;
add_filter( 'pre_update_option_softpro_stagetrace_index', $fault, 10, 2 );
try {
	Store::save( array( 'id' => $key, 'home' => home_url( '/' ), 'started' => time(), 'mode' => 'quick' ) );
	$expect( false, 'Failed index write' );
} catch ( RuntimeException $error ) {
	$expect( ! Store::get( 'item_' . $key ) && ! isset( Store::history()[ $key ] ), 'Index failure leaves no orphan' );
} finally {
	remove_filter( 'pre_update_option_softpro_stagetrace_index', $fault );
}
Store::reset();
