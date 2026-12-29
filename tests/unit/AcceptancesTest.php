<?php
declare( strict_types=1 );

namespace SoftPro\Stagetrace\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SoftPro\Stagetrace\Acceptances;
use SoftPro\Stagetrace\Finding;
use SoftPro\Stagetrace\Severity;

final class AcceptancesTest extends TestCase {

	private const HOME    = 'https://example.com/';
	private const RELEASE = 1_766_000_000;
	private const DAY     = 1_766_620_800; // 2025-12-25 UTC.

	public function test_an_accepted_finding_names_who_and_why_and_no_longer_counts(): void {
		$list = new Acceptances( self::HOME );
		self::accept( $list, self::trace() );

		$again = $list->judge( self::RELEASE, self::trace() )[0];

		self::assertSame( Severity::Accepted, $again->severity );
		self::assertSame( 'wp_posts.post_content: 1 in 1 row. Accepted by Dana on 2025-12-25: old press release', $again->message );
		self::assertSame( 'blocker', $again->details['accepted']['severity'] );
	}

	public function test_only_faults_can_be_accepted(): void {
		$findings = ( new Acceptances( self::HOME ) )->judge(
			self::RELEASE,
			new Finding( Severity::Blocker, 'traces', 'a' ),
			new Finding( Severity::Warning, 'traces', 'b' ),
			new Finding( Severity::NotVerified, 'traces', 'c' ),
			new Finding( Severity::Note, 'traces', 'd' ),
			new Finding( Severity::Blocker, 'traces', 'The database was not searched', acceptable: false ),
		);

		self::assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $findings[0]->id );
		self::assertNotSame( $findings[0]->id, $findings[1]->id );
		self::assertSame( array( '', '', '' ), array( $findings[2]->id, $findings[3]->id, $findings[4]->id ) );
	}

	#[DataProvider( 'changes' )]
	public function test_a_finding_that_changed_counts_again( Finding $changed, bool $says_so ): void {
		$list = new Acceptances( self::HOME );
		self::accept( $list, self::trace() );

		$again = $list->judge( self::RELEASE, $changed )[0];

		self::assertSame( $changed->severity, $again->severity );
		self::assertSame( $says_so, str_ends_with( $again->message, '. An earlier acceptance no longer covers it (Dana, 2025-12-25: old press release)' ) );
	}

	/** @return array<string,array{Finding,bool}> */
	public static function changes(): array {
		return array(
			'one row more'                      => array( self::trace( count: 2 ), true ),
			'another row, as many as before'    => array( self::trace( state: 'row 8' ), true ),
			'the same place at another level'    => array( self::trace( severity: Severity::Warning ), false ),
			'the same words from another check' => array( self::trace( check: 'indexing' ), false ),
			'another place'                     => array( self::trace( subject: 'wp_options.option_value' ), false ),
		);
	}

	public function test_a_copy_of_the_database_at_another_address_starts_afresh(): void {
		$list = new Acceptances( self::HOME );
		self::accept( $list, self::trace() );

		$copy  = new Acceptances( 'https://staging.example.com/', $list->accepted() );
		$again = $copy->judge( self::RELEASE, self::trace() )[0];

		self::assertSame( Severity::Blocker, $again->severity );
		self::assertSame( self::trace()->message, $again->message );
	}

	#[DataProvider( 'checks' )]
	public function test_what_a_release_did_is_accepted_for_that_release_only( string $check, Severity $after_the_next ): void {
		$list    = new Acceptances( self::HOME );
		$finding = new Finding( Severity::Blocker, $check, 'Something is wrong' );
		self::accept( $list, $finding );

		self::assertSame( Severity::Accepted, $list->judge( self::RELEASE, $finding )[0]->severity );
		self::assertSame( $after_the_next, $list->judge( self::RELEASE + 60, $finding )[0]->severity );
	}

	/** @return array<string,array{string,Severity}> */
	public static function checks(): array {
		return array(
			'content stays accepted'       => array( 'traces', Severity::Accepted ),
			'a setting stays accepted'     => array( 'indexing', Severity::Accepted ),
			'routing is per release'       => array( 'routing', Severity::Blocker ),
			'the cache is per release'     => array( 'cache', Severity::Blocker ),
			'webhooks are per release'     => array( 'webhooks', Severity::Blocker ),
			'an unknown one is per release' => array( 'new-check', Severity::Blocker ),
		);
	}

	public function test_accepting_again_replaces_the_old_acceptance(): void {
		$list = new Acceptances( self::HOME );
		self::accept( $list, self::trace() );
		self::accept( $list, self::trace( count: 2 ) );

		self::assertCount( 1, $list->accepted() );
		self::assertSame( Severity::Accepted, $list->judge( self::RELEASE, self::trace( count: 2 ) )[0]->severity );
	}

	/** @param list<string> $extra */
	#[DataProvider( 'refusals' )]
	public function test_refuses_and_changes_nothing( array $extra, string $by, string $reason, string $words ): void {
		$list = new Acceptances( self::HOME );
		$id   = $list->judge( self::RELEASE, self::trace() )[0]->id;

		try {
			$list->accept( array( $id, ...$extra ), $by, $reason, self::DAY );
			self::fail( 'It was accepted.' );
		} catch ( InvalidArgumentException $refusal ) {
			self::assertStringContainsString( $words, $refusal->getMessage() );
		}
		self::assertSame( array(), $list->accepted() );
	}

	/** @return array<string,array{list<string>,string,string,string}> */
	public static function refusals(): array {
		return array(
			'an id that no check reported' => array( array( 'deadbeef' ), 'Dana', 'old', 'deadbeef' ),
			'no reason'                    => array( array(), 'Dana', " \n", 'who accepts it and why' ),
			'no name'                      => array( array(), '', 'old', 'who accepts it and why' ),
		);
	}

	public function test_accepting_nothing_is_refused(): void {
		$this->expectExceptionMessage( 'at least one finding' );
		( new Acceptances( self::HOME ) )->accept( array(), 'Dana', 'old', self::DAY );
	}

	public function test_a_reason_stays_on_one_line(): void {
		$list = new Acceptances( self::HOME );
		$id   = $list->judge( self::RELEASE, self::trace() )[0]->id;
		$list->accept( array( $id ), 'Dana', "old\n  text ", self::DAY );

		self::assertStringEndsWith( ': old text', $list->judge( self::RELEASE, self::trace() )[0]->message );
	}

	public function test_an_acceptance_can_be_taken_back(): void {
		$list = new Acceptances( self::HOME );
		$id   = self::accept( $list, self::trace() );
		$list->revoke( array( $id ) );

		self::assertSame( Severity::Blocker, $list->judge( self::RELEASE, self::trace() )[0]->severity );

		$this->expectException( InvalidArgumentException::class );
		$list->revoke( array( $id ) );
	}

	private static function accept( Acceptances $list, Finding $finding ): string {
		$id = $list->judge( self::RELEASE, $finding )[0]->id;
		$list->accept( array( $id ), 'Dana', 'old press release', self::DAY );
		return $id;
	}

	private static function trace( Severity $severity = Severity::Blocker, string $check = 'traces', string $subject = 'wp_posts.post_content', int $count = 1, string $state = 'row 7' ): Finding {
		return new Finding( $severity, $check, "$subject: $count in 1 row", array( 'count' => $count ), $subject, $state );
	}
}
