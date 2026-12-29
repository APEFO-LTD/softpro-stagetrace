<?php
/**
 * One sampled address and what WordPress makes of it.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\Routing;

/** Answers are short names such as "post 12", "term 5", "archive product" or "404". */
final class RouteState {

	/**
	 * @param string      $label      What it is, such as: post type "page".
	 * @param string      $url        Address, as in the baseline when there is one.
	 * @param string      $expected   Answer that is right for it.
	 * @param string|null $before     Answer in the baseline, null when it is not in the baseline.
	 * @param string      $stored     Answer with the permalink rules saved in the database: what visitors get.
	 * @param string      $generated  Answer with the rules that WordPress would save now.
	 * @param bool        $registered Whether the post type or taxonomy still exists and is public.
	 * @param string|null $url_now    Address now, null when the item is no longer public.
	 */
	public function __construct(
		public readonly string $label,
		public readonly string $url,
		public readonly string $expected,
		public readonly ?string $before,
		public readonly string $stored,
		public readonly string $generated,
		public readonly bool $registered,
		public readonly ?string $url_now,
	) {}
}
