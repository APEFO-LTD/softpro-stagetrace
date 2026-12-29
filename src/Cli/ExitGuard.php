<?php
/**
 * Notices when something else ends the run.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Cli;

/** Plugins may call exit while an address is resolved. PHP would then end with code 0, which reads as a pass. */
final class ExitGuard {

	private bool $armed = false;

	public function arm(): void {
		$this->armed = true;
		register_shutdown_function(
			function (): void {
				if ( $this->armed ) {
					fwrite( STDERR, "Error: code of the site or a PHP error stopped the check. There is no result.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
					exit( 1 );
				}
			}
		);
	}

	public function release(): void {
		$this->armed = false;
	}
}
