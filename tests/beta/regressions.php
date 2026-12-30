<?php
/**
 * Defects found in the reviews of 0.3.0-beta.1 and 0.3.0. Disposable site only:
 * STAGETRACE_DISPOSABLE=YES wp eval-file tests/beta/regressions.php
 *
 * @package SoftPro\Stagetrace
 */

use SoftPro\Stagetrace\{Checker, Jobs, Network, Profile, Report, Store};
use SoftPro\Stagetrace\Admin\Export;
use SoftPro\Stagetrace\RedirectMap\Url;
use SoftPro\Stagetrace\State\SiteState;

if ( 'local' !== wp_get_environment_type() || 'YES' !== getenv( 'STAGETRACE_DISPOSABLE' ) ) {
	throw new RuntimeException( 'Use a disposable local site.' );
}

$failed = 0;
$expect = static function ( bool $ok, string $name, string $seen = '' ) use ( &$failed ): void {
	$failed += $ok ? 0 : 1;
	echo ( $ok ? 'ok      ' : 'FAILED  ' ) . $name . ( $ok || '' === $seen ? '' : "\n          $seen" ) . "\n";
};
$refuses = static function ( callable $action ): string {
	try {
		$action();
	} catch ( InvalidArgumentException $e ) {
		return $e->getMessage();
	}
	return '';
};
$messages = static fn( Report $report ): string => implode( ' // ', array_map( static fn( $f ) => $f->severity->value . ': ' . $f->message, $report->findings() ) );
$settings = static function ( array $more = array() ): array {
	$p = Profile::parse( $more + array( 'environment' => 'production', 'hosts' => 'stage.example.org', 'profile' => 'Regressions' ) );
	Store::put( 'settings', $p );
	return $p;
};
$age = static function ( int $seconds ): void {
	$job         = Store::get( 'job' );
	$job['beat'] = time() - $seconds;
	Store::put( 'job', $job );
};

global $wpdb;
Store::reset();
wp_set_current_user( 1 );
$link = 'https://stage.example.org/x/';

// A key that only contains a protected word is read. A protected key is named without its value.
$p = $settings();
Jobs::run( 'baseline', $p );
update_option( 'stlab_options_footer_logo', $link );
$report = Jobs::run( 'verify', $p );
$expect( 'blocker' === $report->verdict() || 'warning' === $report->verdict(), 'an option whose name contains "_logo" is read', $messages( $report ) );
$expect( str_contains( $report->json(), 'options.option_value' ), 'and names the column', $messages( $report ) );
delete_option( 'stlab_options_footer_logo' );
update_option( 'stlab_payment_token', $link . 'canary-value' );
$post = wp_insert_post( array( 'post_title' => 'Fixture', 'post_status' => 'publish' ) );
update_post_meta( $post, 'order_form_link', $link );
$report = Jobs::run( 'verify', $p );
$expect( 'warning' === $report->verdict(), 'a staging link under a protected name is no pass', $messages( $report ) );
$expect( str_contains( $report->json(), 'options — 1 row' ) && str_contains( $report->json(), 'postmeta — 1 row' ), 'counts the rows', $messages( $report ) );
$expect( ! str_contains( $report->json(), 'canary-value' ) && ! str_contains( $report->json(), 'stlab_payment_token' ), 'without the name or the value' );
delete_option( 'stlab_payment_token' );
wp_delete_post( $post, true );
$expect( 'pass' === Jobs::run( 'verify', $p )->verdict(), 'the clean site passes again' );

// A row above 512 KiB is not read. The database still says whether it holds the staging host.
update_option( 'stlab_large', str_repeat( 'x', 530000 ), false );
$large  = (int) $wpdb->get_var( "SELECT option_id FROM $wpdb->options WHERE option_name = 'stlab_large'" );
$report = Jobs::run( 'verify', $p );
$expect( 'pass' === $report->verdict(), 'a large row without the staging host is clean', $messages( $report ) );
update_option( 'stlab_large', str_repeat( 'x', 530000 ) . $link, false );
$report = Jobs::run( 'verify', $p );
$expect( 'not-verified' === $report->verdict() && str_contains( $messages( $report ), "options — 1 row holds a staging host in more than 512 KiB of text. Values not read. Check by hand (IDs $large)" ), 'a large row with it is named', $messages( $report ) );
delete_option( 'stlab_large' );
$post   = wp_insert_post( array( 'post_title' => 'Long', 'post_status' => 'publish', 'post_content' => str_repeat( "<a href=\"$link\">x</a> ", 1100 ) ) );
$report = Jobs::run( 'verify', $p );
$expect( 'blocker' === $report->verdict() && str_contains( $messages( $report ), "1100 host references · stage.example.org (IDs $post)" ), 'a long page full of staging links is named', $messages( $report ) );
// PCRE gives up on this text when it compiles its patterns.
wp_update_post( array( 'ID' => $post, 'post_content' => 'A mention of stage.example.org. //' . str_repeat( 'a.', 250000 ) ) );
$report = Jobs::run( 'verify', $p );
$expect( ( ini_get( 'pcre.jit' ) ? 'blocker' : 'warning' ) === $report->verdict(), 'text that cannot be searched for a link counts as one', $messages( $report ) );
wp_delete_post( $post, true );

// Tables the baseline had.
$wpdb->query( "CREATE TABLE {$wpdb->prefix}redirection_items (id INT PRIMARY KEY, url TEXT, action_data TEXT, status VARCHAR(11))" );
Jobs::run( 'baseline', $p );
$wpdb->query( "DROP TABLE {$wpdb->prefix}redirection_items" );
$report = Jobs::run( 'verify', $p );
$expect( 'warning' === $report->verdict() && str_contains( $messages( $report ), 'redirection_items' ), 'a table that disappeared after the baseline is named', $messages( $report ) );

// Core content left out of the scan.
$q = $settings( array( 'exclude' => 'posts,postmeta' ) );
Jobs::run( 'baseline', $q );
$report = Jobs::run( 'verify', $q );
$expect( 'not-verified' === $report->verdict(), 'excluded core tables are no pass', $messages( $report ) );

// Old evidence.
$p   = $settings( array( 'batch' => '1' ) );
$job = Jobs::start( 'quick', $p );
Jobs::tick( $job['id'] );
Jobs::control( 'pause', $job['id'] );
$expect( '' === $refuses( static fn() => Jobs::control( 'resume', $job['id'] ) ), 'a short pause can go on' );
Jobs::control( 'pause', $job['id'] );
$age( 2 * DAY_IN_SECONDS );
$expect( '' !== $refuses( static fn() => Jobs::control( 'resume', $job['id'] ) ), 'a check paused two days ago cannot go on' );
Jobs::control( 'cancel', $job['id'] );
$job = Jobs::start( 'quick', $p );
Jobs::tick( $job['id'] );
$age( 2 * DAY_IN_SECONDS );
$state = Jobs::tick( $job['id'] );
$expect( 'failed' === $state['status'], 'an abandoned check does not finish with old evidence', $state['status'] );
Jobs::control( 'cancel', $job['id'] );
$job = Jobs::start( 'quick', $p );
$age( 2 * DAY_IN_SECONDS );
$expect( 'running' === Jobs::tick( $job['id'] )['status'], 'a check that had to wait for its first step starts' );
Jobs::control( 'cancel', $job['id'] );

// The baseline in use outlives the history limit.
$p = $settings();
Jobs::run( 'baseline', $p );
$base  = array_key_first( Store::history() );
$limit = (int) apply_filters( 'softpro_stagetrace_history_limit', 10 );
$index = Store::get( 'index' );
for ( $i = 0; $i < $limit + 2; $i++ ) {
	$index = array( "fake-$i" => array( 'id' => "fake-$i", 'mode' => 'verify' ) + $index[ $base ] ) + $index;
}
Store::put( 'index', $index );
Store::prune();
$kept = Store::history();
$expect( isset( $kept[ $base ] ), 'the newest baseline stays in the history' );
$expect( count( $kept ) === $limit + 1, 'the rest is still limited', (string) count( $kept ) );
$expect( 'pass' === Jobs::run( 'verify', $p )->verdict(), 'and can be compared with' );

// Acceptances of content findings.
$post   = wp_insert_post( array( 'post_title' => 'Old', 'post_status' => 'publish', 'post_content' => 'An old mention of stage.example.org' ) );
$report = Jobs::run( 'quick', $p );
( new Checker() )->accept( array( $report->findings()[0]->id ), 'Test', 'Known' );
$expect( 1 === Jobs::run( 'quick', $p )->counts()['accepted'], 'an acceptance holds' );
Jobs::run( 'baseline', $p );
$report = Jobs::run( 'verify', $p );
$expect( 1 === $report->counts()['accepted'] && 'pass' === $report->verdict(), 'and outlives a new baseline', $messages( $report ) );
wp_update_post( array( 'ID' => $post, 'post_content' => 'Another mention of stage.example.org' ) );
$report = Jobs::run( 'verify', $p );
$expect( 0 === $report->counts()['accepted'] && 'warning' === $report->verdict(), 'changed content counts again', $messages( $report ) );
wp_delete_post( $post, true );

// Robots rules are for the crawler they name.
$rules = static function ( string $header, string $meta = '' ): bool {
	$html = '<html><head><title>T</title><meta name="robots" content="' . $meta . '"></head><body><p>T</p></body></html>';
	return Network::inspect( 'https://www.example.org/', array( 'status' => 200, 'body' => $html, 'type' => 'text/html', 'robots' => $header, 'link' => '' ) )['noindex'];
};
$expect( $rules( 'noindex' ) && $rules( 'googlebot: nofollow, noindex' ) && $rules( "otherbot: nofollow\nnoindex" ) && $rules( 'otherbot: nofollow, googlebot: none' ) && $rules( '', 'noindex, follow' ), 'noindex for all or for Google counts' );
$expect( ! $rules( 'otherbot: nofollow, noindex' ), 'noindex for another crawler does not' );
$expect( ! $rules( 'max-image-preview: none' ) && ! $rules( 'index, max-snippet: -1', 'index, follow, max-image-preview:none' ), 'nor does a preview rule' );

// Another process holds the lock.
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$key   = 'stagetrace_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 40 );
$other->get_var( $other->prepare( 'SELECT GET_LOCK(%s,0)', $key ) );
$error = '';
try {
	do_action( 'softpro_stagetrace_cleanup' );
} catch ( Throwable $e ) {
	$error = $e->getMessage();
}
$expect( '' === $error, 'a busy cleanup does not stop WP-Cron', $error );
if ( property_exists( Store::class, 'wait' ) ) {
	Store::$wait = 2;
	$start       = microtime( true );
	$expect( '' !== $refuses( static fn() => Store::locked( static fn() => null ) ) && microtime( true ) - $start > 1.5, 'the command line waits for the lock' );
	Store::$wait = 0;
} else {
	$expect( false, 'the command line waits for the lock' );
}
$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );

// One event of WP-Cron does more than one step.
$job = Jobs::start( 'quick', $settings( array( 'batch' => '1' ) ) );
do_action( 'softpro_stagetrace_tick' );
$expect( 'completed' === Jobs::current()['status'], 'one cron event finishes a small site', Jobs::current()['status'] );

// A page counts only when the parser has read it to its end.
$page = static fn( string $body ): array => Network::inspect( 'https://www.example.org/', array( 'status' => 200, 'body' => "<html><head><title>T</title></head><body>$body</body></html>", 'type' => 'text/html', 'robots' => '', 'link' => '' ) );
$expect( ! isset( $page( '<p>T</p>' )['error'] ) && ! isset( $page( '<p>T' )['error'] ), 'an ordinary page is read' );
$expect( ! isset( $page( "<p>caf\xe9</p><p>T</p>" )['error'] ), 'a byte that is not UTF-8 does not end the page' );
$expect( isset( $page( str_repeat( '<div>', 300 ) . 'T' . str_repeat( '</div>', 300 ) )['error'] ), 'a page that the parser gives up on is not verified' );
$expect( isset( $page( '<p>T</p><a href="/x' )['error'] ), 'nor is a page cut inside a tag' );
$expect( true === ( $page( '<p>T</p>' )['complete'] ?? null ), 'a page with its closing tag is complete' );
$expect( false === ( Network::inspect( 'https://www.example.org/', array( 'status' => 200, 'body' => '<html><head><title>T</title></head><body><p>T</p>', 'type' => 'text/html', 'robots' => '', 'link' => '' ) )['complete'] ?? null ), 'a page that breaks off between two tags is not' );
$ends = static fn( string $rest ): ?bool => Network::inspect( 'https://www.example.org/', array( 'status' => 200, 'body' => '<!doctype html><html><head><title>T</title></head><body>' . $rest, 'type' => 'text/html', 'robots' => '', 'link' => '' ) )['complete'] ?? null;
$expect( false === $ends( "<script>f.srcdoc='<html></html>';</script><p>T</p>" ), 'a closing tag in a script does not make it complete' );
$expect( false === $ends( '<!-- </html> --><p>T</p>' ) && false === $ends( '<textarea></html></textarea><p>T</p>' ) && false === $ends( '<iframe srcdoc="<p>T</p></html>"></iframe><p>T</p>' ), 'nor does one in a comment, a field or an attribute' );
$expect( true === $ends( "<script>f.srcdoc='<html></html>';</script><p>T</p></body></HTML>\n<!-- Cached -->" ), 'a page that has both is complete' );

// Why the HTML of a page was not checked. Its header is known all the same.
$answer = static fn( array $more ): array => Network::inspect( 'https://www.example.org/', $more + array( 'status' => 200, 'body' => '<html><head><title>T</title></head><body><p>T</p></body></html>', 'type' => 'text/html', 'robots' => 'noindex', 'link' => '' ) );
$why    = static fn( array $more ): string => $answer( $more )['error'] ?? '';
$expect( str_contains( $why( array( 'type' => 'application/json' ) ), 'did not answer with an HTML page' ), 'another type of answer is named', $why( array( 'type' => 'application/json' ) ) );
$expect( str_contains( $why( array( 'body' => '' ) ), 'is empty' ), 'an empty page too', $why( array( 'body' => '' ) ) );
$expect( str_contains( $why( array( 'body' => str_repeat( 'x', 2097153 ), 'truncated' => true ) ), 'larger than 2 MiB' ), 'and a page above the limit', $why( array( 'body' => str_repeat( 'x', 2097153 ), 'truncated' => true ) ) );
$expect( str_contains( $why( array( 'truncated' => true, 'compressed' => true ) ), 'compressed' ), 'and one that arrives compressed', $why( array( 'truncated' => true, 'compressed' => true ) ) );
$expect( str_contains( $why( array( 'truncated' => true ) ), 'did not arrive complete' ), 'and one that breaks off on the way', $why( array( 'truncated' => true ) ) );
$expect( true === ( $answer( array( 'truncated' => true ) )['header_noindex'] ?? null ), 'noindex in the header of such a page is found' );

// The robots rule and the canonical, as a search engine reads them.
$read = static fn( string $html ): array => Network::inspect( 'https://www.example.org/a/', array( 'status' => 200, 'body' => $html, 'type' => 'text/html', 'robots' => '', 'link' => '' ) );
$expect( true === $read( '<br><b>Deprecated</b>: x<html><head><title>T</title><meta name="robots" content="noindex"></head><body>T</body></html>' )['noindex'], 'a noindex below a PHP notice is found' );
$expect( false === $read( '<html><head><title>T</title></head><body><noscript><meta name="robots" content="noindex"></noscript><template><meta name="robots" content="noindex"></template>T</body></html>' )['noindex'], 'but not one that no visitor gets' );
$canonical = static fn( string $target ): string => $read( "<html><head><title>T</title><link rel=\"canonical\" href=\"$target\"></head><body>T</body></html>" )['canonical'][0];
$expect( ! Url::same( 'https://www.example.org/a/', $canonical( '/a/?utm_source=private' ) ), 'a canonical with a query names another address', $canonical( '/a/?utm_source=private' ) );
$expect( ! str_contains( $canonical( '/a/?utm_source=private' ), 'private' ), 'and the query is not kept' );
$expect( Url::same( 'https://www.example.org/?page_id=2', $canonical( '/?page_id=2' ) ), 'a page of a site with plain permalinks names itself', $canonical( '/?page_id=2' ) );
$expect( 'https://www.example.org/a/' === $canonical( '/a/#top' ) && 'https://www.example.org/a/' === $canonical( '/a/?' ), 'a fragment or an empty query changes nothing' );

// What a server refuses, and what it only answers in another way.
if ( method_exists( Network::class, 'refused' ) ) {
	$refused = static fn( int $status, string $error = '', bool $challenge = false ): bool => Network::refused( array( 'status' => $status, 'error' => $error, 'challenge' => $challenge ) );
	$expect( $refused( 0, 'Origin, DNS or transport refused' ) && $refused( 401 ) && $refused( 403 ) && $refused( 429 ) && $refused( 500 ) && $refused( 503 ) && $refused( 200, '', true ), 'refusals and failures count towards the stop' );
	$expect( ! $refused( 200 ) && ! $refused( 301 ) && ! $refused( 404 ) && ! $refused( 0, Network::OUTSIDE ), 'a redirect outside the confirmed scope does not' );
	$expect( '/caf%E9/' === Network::utf8( "/caf\xe9/" ) && '/piemērs/' === Network::utf8( '/piemērs/' ), 'a header with other bytes can be stored' );
} else {
	$expect( false, 'a redirect outside the confirmed scope is no refusal' );
}

// Labels and exports.
$name = 'A' . str_repeat( 'Ж', 120 );
try {
	$job = Jobs::start( 'quick', $settings(), $name );
	$expect( 'A' . str_repeat( 'Ж', 99 ) === $job['label'], 'a long label in another alphabet is cut between letters', $job['label'] );
	Jobs::control( 'cancel', $job['id'] );
} catch ( RuntimeException $e ) {
	$expect( false, 'a long label in another alphabet is cut between letters', $e->getMessage() );
}
$expect( 'termmeta.meta_value · 2 host references · [host] (IDs 1, 2)' === Export::clean( 'termmeta.meta_value · 2 host references · stage.example.org (IDs 1, 2)' ) && 'fixture_links.url · 1 email reference · [host] (IDs 7)' === Export::clean( 'fixture_links.url · 1 email reference · stage.example.org (IDs 7)' ), 'an export names the place of a staging link', Export::clean( 'fixture_links.url · 1 email reference · stage.example.org (IDs 7)' ) );
$expect( '[host] · 2 rows' === Export::clean( 'stage.example · 2 rows' ), 'but no address in the same position' );
try {
	$expect( '[unreadable]' === Export::clean( "caf\xe9 stage.example.org" ), 'a message with other bytes does not stop an export' );
} catch ( TypeError $e ) {
	$expect( false, 'a message with other bytes does not stop an export', $e->getMessage() );
}

// What a person reads when a check cannot go on.
Store::reset();
$report = Jobs::run( 'verify', $settings() );
$expect( str_contains( $messages( $report ), 'this plugin version' ) && str_contains( $messages( $report ), 'ends with a blocker' ), 'a missing baseline names everything that it depends on', $messages( $report ) );
$settings( array( 'hosts' => '' ) );
$seen = WP_CLI::runcommand( 'stagetrace baseline', array( 'return' => 'all', 'exit_error' => false ) );
$expect( 0 !== $seen->return_code && str_contains( $seen->stderr, 'cannot be used to verify a release' ), 'a baseline that does not count says so at once', wp_json_encode( $seen ) );
$job = Jobs::start( 'quick', $settings() );
Jobs::control( 'pause', $job['id'] );
Store::put( 'job', array( 'phase' => 'nowhere' ) + Store::get( 'job' ) );
$seen = WP_CLI::runcommand( 'stagetrace resume', array( 'return' => 'all', 'exit_error' => false ) );
$expect( 1 === $seen->return_code && str_contains( $seen->stderr, 'Could not complete nowhere' ), 'a check that fails after "resume" says why', wp_json_encode( $seen ) );
Jobs::control( 'cancel', $job['id'] );

// A page cache whose files Stagetrace cannot read.
$p = $settings();
Jobs::run( 'baseline', $p );
$cached = static fn( string $command ) => WP_CLI::runcommand( "stagetrace $command --exec='define( \"WP_CACHE\", true );'", array( 'return' => 'all', 'exit_error' => false ) );
$seen   = $cached( 'verify' );
$expect( 0 === $seen->return_code && 1 === preg_match( '/^WARNING +cache +(\w+) /m', $seen->stdout, $found ) && str_contains( $seen->stdout, 'Verdict: WARNING' ), 'a page cache of unknown age is no silent pass', wp_json_encode( $seen ) );
$cached( 'accept ' . ( $found[1] ?? 'none' ) . ' --by=Dana --reason=Purged' );
$seen = $cached( 'verify' );
$expect( str_contains( $seen->stdout, 'Purged' ) && str_contains( $seen->stdout, 'Verdict: PASS' ), 'and a person can accept it for this release', wp_json_encode( $seen ) );

// The requests of the baseline fill a page cache. These copies are from before the release.
define( 'WP_ROCKET_CACHE_PATH', sys_get_temp_dir() . '/stagetrace-' . wp_generate_password( 8, false ) . '/' );
$copy = WP_ROCKET_CACHE_PATH . wp_parse_url( home_url(), PHP_URL_HOST ) . '/index.html';
wp_mkdir_p( dirname( $copy ) );
$p = $settings();
Jobs::run( 'baseline', $p );
$ended = Store::record( (string) array_key_first( Store::history() ) )['ended'];
touch( $copy, $ended );
$report = Jobs::run( 'verify', $p );
$expect( str_contains( $messages( $report ), '1 cached pages are older than the release' ), 'a copy that the baseline has put into the cache is old', $messages( $report ) );
touch( $copy, $ended + 5 );
$report = Jobs::run( 'verify', $p );
$expect( 'pass' === $report->verdict(), 'a copy made later is not', $messages( $report ) );
$report = Jobs::run( 'quick', $p );
$expect( 'pass' === $report->verdict() && str_contains( $messages( $report ), 'note: Cached pages not compared' ), 'a quick check has no release time and says so', $messages( $report ) );
$many = dirname( $copy ) . '/many/';
mkdir( $many );
for ( $i = 0; $i < 5100; $i++ ) {
	touch( "$many$i.html", $ended + 5 );
}
$report = Jobs::run( 'verify', $p );
$expect( 'pass' === $report->verdict(), 'a cache of more than 5,000 files is read to its end', $messages( $report ) );
touch( "{$many}5099.html", $ended );
$report = Jobs::run( 'verify', $p );
$expect( str_contains( $messages( $report ), '1 cached pages are older than the release' ), 'and an old copy in it is found', $messages( $report ) );
$cache = static fn( float $seconds ): string => implode( ' // ', array_map( static fn( $f ) => $f->severity->value . ': ' . $f->message, ( new SiteState( $wpdb ) )->cache( $ended, $seconds ) ) );
$expect( str_starts_with( $cache( 0.0 ), 'not-verified: Reading the cache of WP Rocket took longer than' ), 'a cache that takes too long says so', $cache( 0.0 ) );
symlink( $copy, "{$many}link.html" );
$expect( str_starts_with( $cache( 10.0 ), 'not-verified: The cache folder of WP Rocket holds a link or a file that cannot be read' ), 'and so does one with a link', $cache( 10.0 ) );
array_map( 'unlink', (array) glob( $many . '*.html' ) );
rmdir( $many );
unlink( $copy );
rmdir( dirname( $copy ) );
rmdir( WP_ROCKET_CACHE_PATH );

Store::reset();
echo $failed ? "$failed failed\n" : "all passed\n";
exit( $failed ? 1 : 0 );
