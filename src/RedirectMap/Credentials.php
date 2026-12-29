<?php
/**
 * Login for a site behind HTTP Basic authentication.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace\RedirectMap;

use InvalidArgumentException;
use SensitiveParameter;

/** Sent only over HTTPS and only to the named origins, whatever a redirect says. Never printed or stored. */
final class Credentials {

	private string $header;

	/** @var list<string> */
	private array $origins = array();

	/**
	 * @param string $login   As user:password.
	 * @param string $origins Such as https://staging.example.com, separated by commas.
	 * @throws InvalidArgumentException When any part is unsafe. The message never holds the values.
	 */
	public function __construct( #[SensitiveParameter] string $login, #[SensitiveParameter] string $origins ) {
		if ( ! preg_match( '/^[^:\x00-\x1f\x7f]+:[^\x00-\x1f\x7f]+$/D', $login ) ) {
			throw new InvalidArgumentException( 'The HTTP login must look like user:password.' );
		}
		foreach ( explode( ',', $origins ) as $origin ) {
			$origin  = rtrim( trim( $origin ), '/' );
			$checked = Url::origin( $origin );
			if ( null === $checked || ! str_starts_with( $checked, 'https://' ) || strtolower( $origin ) !== $checked ) {
				throw new InvalidArgumentException( 'Each origin for the HTTP login must look like https://staging.example.com: https, no path, no default port.' );
			}
			$this->origins[] = $checked;
		}
		$this->header = 'Basic ' . base64_encode( $login ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- required by RFC 7617.
	}

	public function header_for( string $url ): ?string {
		return in_array( Url::origin( $url ), $this->origins, true ) ? $this->header : null;
	}
}
