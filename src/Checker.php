<?php
/**
 * Records the state of the site and checks it.
 *
 * @package SoftPro\Stagetrace
 */

declare( strict_types=1 );

namespace SoftPro\Stagetrace;

use InvalidArgumentException;


final class Checker {
	private string $home;
	public function __construct() {
		$this->home = home_url( '/' ); }
	/** @return Report|null The last check with the acceptances of now. */
	public function last(): ?Report {
		return Run::load( $this->home )?->report( Acceptances::load( $this->home ) );
	}

	/**
	 * @param list<string> $ids Findings of the last check.
	 * @return list<string> What was accepted.
	 * @throws InvalidArgumentException When one id is unknown or nobody says why. Then nothing is accepted.
	 */
	public function accept( array $ids, string $by, string $reason ): array {
		$acceptances = Acceptances::load( $this->home );
		Run::load( $this->home )?->report( $acceptances );
		$messages = $acceptances->accept( $ids, $by, $reason, time() );
		$this->save( $acceptances );
		Store::audit( 'accept', $ids, $by, $reason );
		return $messages;
	}

	/**
	 * @param list<string> $ids
	 * @throws InvalidArgumentException When one id was not accepted. Then nothing changes.
	 */
	public function revoke( array $ids ): void {
		$acceptances = Acceptances::load( $this->home );
		$acceptances->revoke( $ids );
		Store::audit( 'revoke', $ids, get_current_user_id() ? 'User ' . get_current_user_id() : 'CLI', '' );
		$this->save( $acceptances );
	}

	/** @throws InvalidArgumentException When WordPress did not store it. */
	private function save( Acceptances $acceptances ): void {
		if ( ! $acceptances->save() ) {
			throw new InvalidArgumentException( 'The change could not be saved.' );
		}
	}
}
