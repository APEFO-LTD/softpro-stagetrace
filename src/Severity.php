<?php
/**
 * Levels of a finding.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

/** Worst first. Accepted findings and notes never change the verdict. */
enum Severity: string {
	case Blocker     = 'blocker';
	case Warning     = 'warning';
	case NotVerified = 'not-verified';
	case Accepted    = 'accepted';
	case Note        = 'note';

	public function label(): string {
		return str_replace( '-', ' ', $this->value );
	}

	public function counts(): bool {
		return 0 !== $this->exit_code();
	}

	/** Exit code of a run that fails at this level. 1 stays WP-CLI's own "could not run". */
	public function exit_code(): int {
		return match ( $this ) {
			self::Blocker     => 2,
			self::Warning     => 3,
			self::NotVerified => 4,
			self::Accepted,
			self::Note        => 0,
		};
	}
}
