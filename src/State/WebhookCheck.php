<?php
/**
 * Finds WooCommerce webhooks that stopped.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\State;

use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

/** WooCommerce disables a webhook by itself after repeated failed deliveries. */
final class WebhookCheck {

	/**
	 * @param array<int,string> $before Status by webhook id, in the baseline.
	 * @param array<int,string> $now
	 * @return list<Finding>
	 */
	public static function judge( array $before, array $now ): array {
		$findings = array();
		foreach ( $before as $id => $status ) {
			$current = $now[ $id ] ?? 'deleted';
			if ( 'active' === $status && 'active' !== $current ) {
				$findings[] = new Finding(
					'disabled' === $current ? Severity::Blocker : Severity::Warning,
					'webhooks',
					sprintf( 'WooCommerce webhook %d was active in the baseline and is %s now', $id, $current ),
					array( 'webhook' => $id )
				);
			}
		}
		return $findings;
	}
}
