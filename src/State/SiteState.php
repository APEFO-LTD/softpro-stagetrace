<?php
/**
 * Reads the settings that a release can break.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\State;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\RedirectMap\Url;
use SoftPro\Stagetrace\Severity;
use wpdb;

final class SiteState {

	public function __construct( private wpdb $db ) {}

	/** @return list<Finding> */
	public function indexing( ?string $environment = null ): array {
		$environment ??= wp_get_environment_type();
		if ( 'unknown' === $environment ) {
			return array( new Finding( Severity::NotVerified, 'indexing', 'Confirm whether this site is production or staging.', acceptable:false ) );
		}
		if ( 'production' !== $environment ) {
			return get_option( 'blog_public' ) ? array( new Finding( Severity::Warning, 'indexing', 'Staging allows indexing in WordPress. Verify access controls.' ) ) : array();
		}

		$findings = array();
		if ( ! get_option( 'blog_public' ) ) {
			$findings[] = new Finding( Severity::Blocker, 'indexing', 'Settings > Reading > "Discourage search engines" is on', acceptable:false );
		}
		if ( RobotsFile::closes_site( $this->robots() ) ) {
			$findings[] = new Finding( Severity::Blocker, 'indexing', 'robots.txt closes the whole site to search engines', acceptable:false );
		}
		return $findings;
	}

	/**
	 * Cached pages of WP Rocket for this host.
	 *
	 * @param int|null $release Unix time of the release.
	 * @param float    $seconds Time to read the folder.
	 * @return list<Finding>
	 */
	public function cache( ?int $release, float $seconds = 10.0 ): array {
		$root = defined( 'WP_ROCKET_CACHE_PATH' ) ? (string) constant( 'WP_ROCKET_CACHE_PATH' ) : '';
		if ( ! $root ) {
			return array();
		}
		if ( null === $release ) {
			return array( new Finding( Severity::Note, 'cache', 'Cached pages not compared: a quick check has no release time. Record a baseline before the release to find old copies after it.' ) );
		}
		$host  = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$path  = trailingslashit( $root ) . $host . '/' . trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$dirs  = realpath( $path ) && realpath( $root ) && str_starts_with( realpath( $path ) . '/', trailingslashit( realpath( $root ) ) . $host . '/' ) && is_readable( $path ) ? array( $path ) : array();
		$end   = microtime( true ) + $seconds;
		$empty = new Finding( Severity::Note, 'cache', 'WP Rocket holds no cached page of this site' );
		if ( ! $dirs && ! file_exists( $path ) && is_dir( $root ) && is_readable( $root ) ) {
			return array( $empty );
		}
		if ( ! $dirs ) {
			return array( new Finding( Severity::NotVerified, 'cache', 'Site cache directory unavailable.' ) );
		}
		$sets = array_fill_keys( array( 'desktop', 'mobile' ), array( 'old' => 0, 'fresh' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- short counters.
		foreach ( $dirs as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD ) as $file ) {
				if ( microtime( true ) >= $end ) {
					return array( new Finding( Severity::NotVerified, 'cache', 'Reading the cache of WP Rocket took longer than 10 seconds. Purge the cache and repeat the check.' ) );
				}
				if ( $file->isLink() || ! $file->isReadable() ) {
					return array( new Finding( Severity::NotVerified, 'cache', 'The cache folder of WP Rocket holds a link or a file that cannot be read. Its pages were not compared.' ) );
				}
				if ( 'html' === $file->getExtension() ) {
					++$sets[ str_contains( $file->getFilename(), '-mobile' ) ? 'mobile' : 'desktop' ][ $file->getMTime() < $release ? 'old' : 'fresh' ];
				}
			}
		}
		if ( ! ( array_sum( $sets['desktop'] ) + array_sum( $sets['mobile'] ) ) ) {
			return array( $empty );
		}
		return CacheCheck::judge( $sets['desktop'], $sets['mobile'] );
	}

	/** Whether WP Rocket still holds a copy of this page from before the release. */
	public static function outdated( string $url, int $release ): bool {
		if ( ! defined( 'WP_ROCKET_CACHE_PATH' ) ) {
			return false;
		}
		// WP Rocket names a folder after the path as the browser sends it, with the encoded letters in lower case.
		$path = (string) preg_replace_callback( '/%[0-9a-f]{2}|[^\x21-\x7e]/i', static fn( array $sent ): string => strtolower( 1 === strlen( $sent[0] ) ? rawurlencode( $sent[0] ) : $sent[0] ), explode( '?', Url::path( $url ), 2 )[0] );
		$dir  = trailingslashit( (string) constant( 'WP_ROCKET_CACHE_PATH' ) ) . strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) . untrailingslashit( $path );
		try {
			foreach ( is_dir( $dir ) ? new FilesystemIterator( $dir ) : array() as $file ) {
				if ( 'html' === $file->getExtension() && $file->getMTime() < $release ) {
					return true;
				}
			}
		} catch ( RuntimeException ) {
			// A purge removes the files just now, or they cannot be read.
			return true;
		}
		return false;
	}

	/** @return array<int,string> Status by id. Addresses, secrets and orders are not read. */
	public function webhooks(): array {
		$table = $this->db->prefix . 'wc_webhooks';
		if ( $this->db->get_var( $this->db->prepare( 'SHOW TABLES LIKE %s', $this->db->esc_like( $table ) ) ) !== $table ) {
			if ( $this->db->last_error || class_exists( 'WooCommerce' ) ) {
				throw new \RuntimeException( 'Webhook table unavailable.' );
			}
			return array();
		}
		$statuses = array();
		foreach ( (array) $this->db->get_results( $this->db->prepare( 'SELECT webhook_id, status FROM %i LIMIT 1001', $table ) ) as $row ) {
			$statuses[ (int) $row->webhook_id ] = (string) $row->status;
		}
		if ( $this->db->last_error || count( $statuses ) > 1000 ) {
			throw new \RuntimeException( 'Webhook discovery incomplete.' );
		}
		return $statuses;
	}

	/** Search engines read robots.txt only from the root of the host. */
	private function robots(): string {
		if ( '' !== trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) {
			return '';
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$file = get_home_path() . 'robots.txt';
		if ( file_exists( $file ) && ( ! is_readable( $file ) || is_link( $file ) || filesize( $file ) > 524288 ) ) {
			throw new \RuntimeException( 'Cannot read local robots file.' );
		}
		if ( is_readable( $file ) ) {
			return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file.
		}
		return (string) apply_filters( 'robots_txt', "User-agent: *\nDisallow: /wp-admin/\n", (bool) get_option( 'blog_public' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- a core filter, as in do_robots().
	}
}
