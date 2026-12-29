<?php
/**
 * Tools > SoftPro Stagetrace.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Admin;

use SoftPro\Stagetrace\{Store, Jobs, Profile};
use SoftPro\Stagetrace\Baseline;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Report;
use SoftPro\Stagetrace\Run;
use SoftPro\Stagetrace\Severity;
use const SoftPro\Stagetrace\VERSION;

final class Page {

	public const CAPABILITY = 'manage_options';

	private const SLUG = 'softpro-stagetrace';

	public static function url(): string {
		return admin_url( 'tools.php?page=' . self::SLUG );
	}

	public static function add(): void {
		$hook = add_management_page( __( 'SoftPro Stagetrace', 'softpro-stagetrace' ), __( 'SoftPro Stagetrace', 'softpro-stagetrace' ), self::CAPABILITY, self::SLUG, array( self::class, 'show' ) );
		if ( false !== $hook ) {
			add_action( "load-$hook", array( self::class, 'load_assets' ) );
		}
	}

	/**
	 * @param array<string,string> $links Links in the list of plugins.
	 * @return array<string,string>
	 */
	public static function add_link( array $links ): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}
		return array( 'check' => sprintf( '<a href="%s">%s</a>', esc_url( self::url() ), esc_html__( 'Check the site', 'softpro-stagetrace' ) ) ) + $links;
	}

	public static function load_assets(): void {
		$folder = plugins_url( 'assets/', dirname( __DIR__, 2 ) . '/softpro-stagetrace.php' );
		wp_enqueue_style( self::SLUG, $folder . 'page.css', array(), VERSION );
		wp_enqueue_script( self::SLUG, $folder . 'page.js', array(), VERSION, array( 'in_footer' => true ) );
	}

	public static function form( string $action = '', string $id = '', bool $upload = false ): void {
		?><form action="<?php echo esc_url( home_url( '/index.php' ) ); ?>" method="post" class="st-form"
		<?php
		if ( $upload ) {
			echo 'enctype="multipart/form-data"';
		}
		?>
		>
		<?php
		wp_nonce_field( Request::FIELD, '_wpnonce', false );
		if ( $action ) {
			self::hidden( 'action', $action );
		}
		if ( $id ) {
			self::hidden( 'id', $id );
		}
	}
	public static function hidden( string $key, string $value ): void {
		?>
		<input type="hidden" name="softpro_stagetrace[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>">
		<?php
	}
	public static function button( string $label, string $action = '', bool $primary = false ): void {
		?>
		<button type="submit" class="button <?php echo $primary ? 'button-primary' : ''; ?>"
		<?php
		if ( $action ) {
			?>
			name="softpro_stagetrace[action]" value="<?php echo esc_attr( $action ); ?>"<?php } ?>><?php echo esc_html( $label ); ?></button>
		<?php
	}
	public static function field( string $key, string $label, string $value = '', string $kind = 'text', string $hint = '' ): void {
		?>
		<label class="st-field"><strong><?php echo esc_html( $label ); ?></strong>
		<?php
		if ( 'textarea' === $kind ) {
			?>
			<textarea rows="3" name="softpro_stagetrace[<?php echo esc_attr( $key ); ?>]"><?php echo esc_textarea( $value ); ?></textarea>
			<?php
		} else {
			?>
			<input type="<?php echo esc_attr( $kind ); ?>" name="softpro_stagetrace[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $value ); ?>"><?php } ?>
		<?php
		if ( $hint ) {
			?>
			<small><?php echo esc_html( $hint ); ?></small><?php } ?></label>
		<?php
	}
	public static function toggle( string $key, string $label, bool $on ): void {
		?>
		<label class="st-check"><input type="checkbox" name="softpro_stagetrace[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( $on ); ?>> <?php echo esc_html( $label ); ?></label>
		<?php
	}
	public static function show(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$tabs = apply_filters(
			'softpro_stagetrace_tabs',
			array(
				'overview' => __( 'Overview', 'softpro-stagetrace' ),
				'history'  => __( 'History', 'softpro-stagetrace' ),
				'settings' => __( 'Settings', 'softpro-stagetrace' ),
			)
		);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selection.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = 'overview';
		}
		$p       = Profile::current();
		$history = Store::history();
		$j       = Jobs::current();
		?>
		<div class="wrap" id="softpro-stagetrace">
		<header class="st-head"><h1>SoftPro Stagetrace</h1><span class="st-env"><?php echo esc_html( $p['environment'] . ' · ' . $p['profile'] ); ?></span></header>
		<nav class="st-tabs">
		<?php
		foreach ( $tabs as $k => $label ) {
			?>
			<a href="<?php echo esc_url( add_query_arg( 'tab', $k, self::url() ) ); ?>"
			<?php
			if ( $tab === $k ) {
						echo 'aria-current="page"';
			}
			?>
><?php echo esc_html( $label ); ?></a><?php } ?></nav>
		<?php
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- A read-only confirmation, no changes.
		if ( isset( $_GET['notice'] ) && is_string( $_GET['notice'] ) && sanitize_key( wp_unslash( $_GET['notice'] ) ) === 'saved' ) {
			?>
		<p class="notice notice-success inline"><?php esc_html_e( 'Settings saved.', 'softpro-stagetrace' ); ?></p>
			<?php
		}
		if ( 'settings' === $tab ) {
			self::settings( $p );
		} elseif ( 'history' === $tab ) {
			self::history( $history );
		} elseif ( 'overview' === $tab ) {
			$active = in_array( $j['status'] ?? '', Jobs::ACTIVE, true );
			if ( $active ) {
				?>
				<section class="st-panel"><h2><?php echo esc_html( $j['mode'] . ' · ' . $j['status'] ); ?></h2>
				<p id="st-progress" role="status" aria-live="polite"><?php echo esc_html( ( $j['error'] ?? $j['phase'] ) . ' · ' . wp_date( 'H:i:s', $j['beat'] ) ); ?></p>
				<?php
				if ( time() - $j['beat'] > 120 ) {
					?>
					<p><?php esc_html_e( 'No recent heartbeat. Resume the worker here or use WP-CLI.', 'softpro-stagetrace' ); ?></p>
					<?php
				}
				self::form( '', $j['id'] );
				if ( in_array( $j['status'], array( 'running', 'queued' ), true ) ) {
					self::button( __( 'Pause', 'softpro-stagetrace' ), 'pause' );
					?>
					<span id="st-tick" data-rows="<?php esc_html_e( 'rows', 'softpro-stagetrace' ); ?>" data-requests="<?php esc_html_e( 'requests', 'softpro-stagetrace' ); ?>" data-error="<?php esc_html_e( 'Worker unavailable. Reload to continue from the last checkpoint.', 'softpro-stagetrace' ); ?>"></span>
					<?php
				} else {
					self::button( __( 'Resume', 'softpro-stagetrace' ), 'resume', true );
				}
				self::button( __( 'Cancel run', 'softpro-stagetrace' ), 'cancel' );
				?>
				</form></section>
				<?php
			} else {
				?>
				<section class="st-panel"><h2><?php esc_html_e( 'Release checks', 'softpro-stagetrace' ); ?></h2>
				<?php
				if ( 'unknown' === $p['environment'] || ! $p['hosts'] ) {
					?>
					<p><a href="<?php echo esc_url( add_query_arg( 'tab', 'settings', self::url() ) ); ?>"><?php esc_html_e( 'Confirm the environment and staging hosts', 'softpro-stagetrace' ); ?></a> <?php esc_html_e( 'to verify indexing and database traces.', 'softpro-stagetrace' ); ?></p>
					<?php
				}
				self::form();
				?>
				<div class="st-grid"><?php self::field( 'label', __( 'Release label', 'softpro-stagetrace' ) ); ?>
				<label class="st-field"><strong><?php esc_html_e( 'Compare with', 'softpro-stagetrace' ); ?></strong><select name="softpro_stagetrace[base]"><option value=""><?php esc_html_e( 'Latest baseline for this profile', 'softpro-stagetrace' ); ?></option>
				<?php
				foreach ( $history as $id => $row ) {
					if ( 'baseline' === $row['mode'] && 'completed' === $row['status'] ) {
						?>
					<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( wp_date( 'j M Y H:i', $row['started'] ) . ' · ' . $row['label'] . ' ' . $row['profile'] ); ?></option>
						<?php
					}
				}
				?>
				</select></label></div>
				<p><?php esc_html_e( 'Record a baseline before deployment. After deployment, verify the release. A quick check only tests the current state.', 'softpro-stagetrace' ); ?></p>
				<?php
				self::button( __( 'Record baseline', 'softpro-stagetrace' ), 'baseline', ! $history );
				self::button( __( 'Verify release', 'softpro-stagetrace' ), 'verify', (bool) $history );
				self::button( __( 'Quick check', 'softpro-stagetrace' ), 'quick' );
				?>
				</form></section>
				<?php
			}
			if ( $history ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only lookup restricted to the current site index.
				$key = isset( $_GET['report'] ) && is_string( $_GET['report'] ) ? sanitize_key( wp_unslash( $_GET['report'] ) ) : '';
				if ( ! isset( $history[ $key ] ) ) {
					$key = array_key_first( $history );
				}
				self::report( Store::record( $key ), array_key_first( $history ) === $key );
			}
		} else {
			do_action( 'softpro_stagetrace_tab', $tab, $p );
		}
		?>
		</div>
		<?php
	}
	/**
	 * @param array<string,mixed> $p
	 */
	private static function settings( array $p ): void {
		$custom = array();
		foreach ( $p['custom'] as $name => $cols ) {
			foreach ( $cols as $col ) {
				$custom[] = "$name.$col";
			}
		}
		?>
		<section class="st-panel"><h2><?php esc_html_e( 'Check scope', 'softpro-stagetrace' ); ?></h2>
		<?php
		self::form( 'settings' );
		do_action( 'softpro_stagetrace_profile_fields', $p );
		?>
		<div class="st-grid"><label class="st-field"><strong><?php esc_html_e( 'Environment', 'softpro-stagetrace' ); ?></strong><select name="softpro_stagetrace[environment]">
		<?php
		foreach ( array(
			'unknown'    => __( 'Choose environment', 'softpro-stagetrace' ),
			'production' => __( 'Production', 'softpro-stagetrace' ),
			'staging'    => __( 'Staging or development', 'softpro-stagetrace' ),
		) as $value => $label ) {
			?>
			<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $p['environment'], $value ); ?>><?php echo esc_html( $label ); ?></option><?php } ?></select></label>
		<?php self::field( 'hosts', __( 'Staging hosts, comma separated', 'softpro-stagetrace' ), $p['hosts'], 'text', 'stage.example.org, preview.example.org' ); ?></div>
		<h3><?php esc_html_e( 'Public HTTP checks', 'softpro-stagetrace' ); ?></h3>
		<p><?php esc_html_e( 'Only enable requests to sites you control. Each destination can see the server IP and requested path. Checks run without browser cookies.', 'softpro-stagetrace' ); ?></p>
		<?php
		self::toggle( 'http', __( 'Allow checks on the site origin and the additional origins below', 'softpro-stagetrace' ), $p['http'] );
		self::toggle( 'robots', __( 'Check public robots.txt', 'softpro-stagetrace' ), $p['robots'] );
		self::field( 'origins', __( 'Additional origins, one per line', 'softpro-stagetrace' ), implode( "\n", array_slice( $p['origins'], 1 ) ), 'textarea', 'https://www.example.org' );
		self::field( 'urls', __( 'Key pages, one per line', 'softpro-stagetrace' ), $p['urls'], 'textarea', '/services/ | index | /services/     ·     /search/ | noindex     ·     /old/ | 410' );
		?>
		<p class="description"><?php esc_html_e( 'Use index, noindex, 200 (status only), 404 or 410. The previous any policy also means 200.', 'softpro-stagetrace' ); ?></p>
		<?php
		do_action( 'softpro_stagetrace_after_pages', $p );
		?>
		<details><summary><?php esc_html_e( 'Database and retention', 'softpro-stagetrace' ); ?></summary>
		<p><?php esc_html_e( 'Default tables, when available', 'softpro-stagetrace' ); ?> — <?php echo esc_html( implode( ', ', \SoftPro\Stagetrace\Traces\DatabaseScanner::scope() ) ); ?></p>
		<?php
		self::field( 'exclude', __( 'Exclude tables, comma separated', 'softpro-stagetrace' ), implode( ',', $p['skip_tables'] ) );
		self::field( 'custom', __( 'Additional non-sensitive table.column fields, one per line', 'softpro-stagetrace' ), implode( "\n", $custom ), 'textarea', 'catalogue.public_url' );
		?>
		<div class="st-grid">
		<?php
		self::field( 'retention', __( 'Report retention in days (1–365)', 'softpro-stagetrace' ), (string) $p['retention'], 'number' );
		self::field( 'age', __( 'Maximum baseline age in days (1–90)', 'softpro-stagetrace' ), (string) $p['age'], 'number' );
		self::field( 'batch', __( 'Database windows per step (1–30)', 'softpro-stagetrace' ), (string) $p['batch'], 'number' );
		?>
		</div></details><?php self::button( __( 'Save settings', 'softpro-stagetrace' ), '', true ); ?></form></section>
		<section class="st-panel"><details><summary><?php esc_html_e( 'Clear Stagetrace data', 'softpro-stagetrace' ); ?></summary>
		<?php
		self::form( 'reset' );
		self::field( 'confirm', __( 'Type DELETE to remove runs, settings, accepted findings and schedules', 'softpro-stagetrace' ) );
		self::button( __( 'Clear data', 'softpro-stagetrace' ) );
		?>
		</form></details></section>
		<?php
	}
	/**
	 * @param array<string,mixed> $history
	 */
	private static function history( array $history ): void {
		?>
		<section class="st-panel"><h2><?php esc_html_e( 'Saved runs', 'softpro-stagetrace' ); ?></h2><p><?php esc_html_e( 'Results below show the original verdict at completion.', 'softpro-stagetrace' ); ?></p>
		<?php
		foreach ( $history as $key => $r ) {
			?>
		<div class="st-line"><a href="<?php echo esc_url( add_query_arg( 'report', $key, self::url() ) ); ?>"><?php echo esc_html( wp_date( 'j M Y · H:i:s', $r['started'] ) . ' · ' . $r['label'] . ' ' . $r['mode'] ); ?></a><span><?php echo esc_html( $r['profile'] . ' / ' . $r['verdict'] . ( 'offline' === $r['mode'] ? ' · file only' : '' ) ); ?></span></div>
			<?php
		}
		if ( ! $history ) {
			?>
		<p><?php esc_html_e( 'Run your first check from Overview.', 'softpro-stagetrace' ); ?></p>
			<?php
		}
		?>
		</section><?php do_action( 'softpro_stagetrace_history', $history ); ?>
		<section class="st-panel"><details><summary><?php esc_html_e( 'Acknowledgement log', 'softpro-stagetrace' ); ?></summary>
		<?php
		foreach ( Store::get( 'audit' ) as $entry ) {
			?>
			<p><?php echo esc_html( wp_date( 'Y-m-d H:i', $entry['time'] ) . ' · ' . $entry['actor'] . ' · ' . $entry['action'] . ' ' . substr( $entry['ids'][0], 0, 12 ) . ' ' . $entry['reason'] ); ?></p><?php } ?></details></section>
		<?php
	}
	/**
	 * @param array<string,mixed> $item
	 */
	private static function report( array $item, bool $latest ): void {
		$report = Jobs::report( $item, $latest );
		$help   = array(
			'traces'   => __( 'Inspect the source field, correct unintended staging references and repeat the check.', 'softpro-stagetrace' ),
			'routing'  => __( 'Compare registrations and saved rewrite rules on staging first.', 'softpro-stagetrace' ),
			'indexing' => __( 'Review Reading settings, robots directives and the response at the edge.', 'softpro-stagetrace' ),
			'webhooks' => __( 'Check the WooCommerce webhook status and delivery logs.', 'softpro-stagetrace' ),
			'cache'    => __( 'Compare desktop and mobile HTML through your CDN.', 'softpro-stagetrace' ),
		);
		?>
		<section class="st-panel"><div class="st-line"><h2><?php echo esc_html( $item['label'] ? $item['label'] : ucfirst( $item['mode'] ) ); ?></h2>
		<span class="st-pill<?php echo esc_attr( 'offline' === $item['mode'] && 'pass' === $report->verdict() ? '' : ' st-' . $report->verdict() ); ?>"><?php echo esc_html( $report->label() ); ?></span></div>
		<p><?php echo esc_html( wp_date( 'j M Y H:i:s', $item['started'] ) . ' · ' . $item['profile'] . ' · ' . $item['mode'] . ' · ' . $item['status'] ); ?></p>
		<?php
		if ( ! $latest ) {
			?>
			<p><?php esc_html_e( 'Historical evidence before current acknowledgements.', 'softpro-stagetrace' ); ?></p>
			<?php
		}
		if ( 'baseline' === $item['mode'] && 'completed' !== $item['status'] ) {
			?>
			<p><strong><?php esc_html_e( 'This baseline cannot be used to verify a release. Fix or accept the blockers, complete the unverified checks and record it again.', 'softpro-stagetrace' ); ?></strong></p><?php } ?>
		<div class="st-counts">
		<?php
		foreach ( $report->counts() as $severity => $count ) {
			?>
			<button type="button" class="st-count" data-show="<?php echo esc_attr( $severity ); ?>"><b><?php echo esc_html( (string) $count ); ?></b><?php echo esc_html( ucfirst( str_replace( '-', ' ', $severity ) ) ); ?></button><?php } ?></div>
		<details open><summary><?php esc_html_e( 'Coverage', 'softpro-stagetrace' ); ?></summary>
		<?php
		foreach ( $item['coverage'] as $name => $status ) {
			?>
			<div class="st-line"><strong><?php echo esc_html( ucfirst( $name ) ); ?></strong><span><?php echo esc_html( $status ); ?></span></div><?php } ?></details>
		<?php
		if ( ! empty( $item['snapshot']['pages'] ) ) {
			?>
		<details><summary><?php esc_html_e( 'Page snapshots', 'softpro-stagetrace' ); ?></summary>
			<?php
			foreach ( $item['snapshot']['pages'] as $url => $facts ) {
				?>
				<details><summary><?php echo esc_html( $facts['status'] . ' · ' . $url ); ?></summary><pre><?php echo esc_html( wp_json_encode( $facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre></details><?php } ?></details><?php } ?>
		<?php
		if ( ! empty( $item['snapshot']['map'] ) ) {
			?>
			<details><summary><?php esc_html_e( 'Map response codes', 'softpro-stagetrace' ); ?></summary>
			<?php
			foreach ( $item['snapshot']['map'] as $row ) {
				?>
			<p><?php echo esc_html( $row['line'] . ' · ' . $row['url'] . ' · ' . implode( ' → ', $row['observed'] ) . ' · ' . $row['status'] ); ?></p><?php } ?></details><?php } ?>
		<?php
		if ( $report->findings() ) {
			?>
			<div class="st-line"><h3><?php esc_html_e( 'Findings', 'softpro-stagetrace' ); ?></h3><button class="button-link" type="button" data-show="all"><?php esc_html_e( 'Show all', 'softpro-stagetrace' ); ?></button></div>
			<?php
		}
		foreach ( $report->findings() as $f ) {
			?>
			<article data-level="<?php echo esc_attr( $f->severity->value ); ?>"><span class="st-pill st-<?php echo esc_attr( $f->severity->value ); ?>"><?php echo esc_html( $f->severity->label() ); ?></span> <strong><?php echo esc_html( ucfirst( $f->check ) ); ?></strong>
			<p><?php echo esc_html( $f->message ); ?></p>
			<?php
			if ( isset( $f->details['url'] ) ) {
				?>
				<p><code><?php echo esc_html( $f->details['url'] ); ?></code></p>
				<?php
			}
			if ( isset( $help[ $f->check ] ) ) {
				?>
			<p class="description"><?php echo esc_html( $help[ $f->check ] ); ?></p>
				<?php
			}
			if ( preg_match( '/^(posts|postmeta)\./', $f->details['place'] ?? '' ) ) {
				foreach ( $f->details['ids'] as $post_id ) {
					if ( current_user_can( 'edit_post', $post_id ) && get_edit_post_link( $post_id ) ) {
						?>
			<a href="<?php echo esc_url( get_edit_post_link( $post_id, 'raw' ) ); ?>"><?php esc_html_e( 'Edit post', 'softpro-stagetrace' ); ?> #<?php echo esc_html( (string) $post_id ); ?></a>
								<?php
					}
				}
			}
			if ( $f->details ) {
				?>
			<details><summary><?php esc_html_e( 'Evidence', 'softpro-stagetrace' ); ?></summary><pre><?php echo esc_html( wp_json_encode( $f->details, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></pre></details>
				<?php
			}
			if ( $latest && $f->id ) {
				$accepted = Severity::Accepted === $f->severity;
				self::form( $accepted ? 'revoke' : 'accept', $item['id'] );
				self::hidden( 'finding', $f->id );
				if ( ! $accepted ) {
					self::field( 'reason', __( 'Reason for accepting this finding for up to 30 days', 'softpro-stagetrace' ) );
				}
				self::button( $accepted ? __( 'Revoke', 'softpro-stagetrace' ) : __( 'Accept finding', 'softpro-stagetrace' ) );
				?>
				</form>
				<?php
			}
			?>
			</article>
			<?php
		}
		?>
		<div id="st-pager" hidden><button type="button" class="button" id="st-prev"><?php esc_html_e( 'Previous', 'softpro-stagetrace' ); ?></button> <span role="status"></span> <button type="button" class="button" id="st-next"><?php esc_html_e( 'Next', 'softpro-stagetrace' ); ?></button></div>
		<h3><?php esc_html_e( 'Redacted exports', 'softpro-stagetrace' ); ?></h3>
		<?php
		foreach ( apply_filters( 'softpro_stagetrace_formats', array( 'json', 'csv' ) ) as $format ) {
			self::form( 'export', $item['id'] );
			self::hidden( 'format', $format );
			self::button( strtoupper( $format ) );
			?>
			</form> <?php } ?>
		</section>
		<?php
	}
}
