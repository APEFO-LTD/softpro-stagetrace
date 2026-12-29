<?php
/**
 * One result of a check.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

/** Messages and details never hold stored values: those may contain secrets or personal data. */
final class Finding {

	/**
	 * @param array<string,mixed> $details
	 * @param string              $subject What the finding is about, when the message holds more than that.
	 * @param string              $state   Changes with the fault where the details do not show it.
	 * @param bool                $acceptable False when the fault means that a check did not run.
	 * @param string              $id      For accepting it. Only faults have one.
	 */
	public function __construct(
		public readonly Severity $severity,
		public readonly string $check,
		public readonly string $message,
		public readonly array $details = array(),
		public readonly string $subject = '',
		public readonly string $state = '',
		public readonly bool $acceptable = true,
		public readonly string $id = '',
	) {}

	/** @return array{severity:string,check:string,id:string,message:string,details:array<string,mixed>} */
	public function to_array(): array {
		return array(
			'severity' => $this->severity->value,
			'check'    => $this->check,
			'id'       => $this->id,
			'message'  => $this->message,
			'details'  => $this->details,
		);
	}
}
