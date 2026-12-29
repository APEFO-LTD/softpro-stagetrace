<?php
/**
 * What the requests for one row showed.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use SoftPro\Stagetrace\Severity;

/** Without a severity the row is right. */
final class RowResult {

	public function __construct( public readonly ?Severity $severity = null, public readonly string $reason = '' ) {}

	/** @return array{string,string} */
	public function to_array(): array {
		return array( $this->severity->value ?? '', $this->reason );
	}

	/** @param array{string,string} $stored */
	public static function from_array( array $stored ): self {
		return new self( Severity::tryFrom( $stored[0] ), $stored[1] );
	}
}
