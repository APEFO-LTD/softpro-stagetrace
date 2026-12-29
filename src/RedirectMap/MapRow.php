<?php
/**
 * One line of a redirect map.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

/** Addresses are absolute. Without a status, any permanent redirect is right. */
final class MapRow {

	public function __construct(
		public readonly int $line,
		public readonly string $old,
		public readonly ?string $expected,
		public readonly ?int $status,
	) {}

	/** Whether the old address should answer 404 or 410. */
	public function is_removed(): bool {
		return 404 === $this->status || 410 === $this->status;
	}

	/** Whether the old address should lead somewhere else. */
	public function is_redirect(): bool {
		return ! $this->is_removed() && 200 !== $this->status;
	}
}
