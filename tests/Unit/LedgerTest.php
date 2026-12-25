<?php
/**
 * The ledger.
 *
 * @package SugarCommerce\Credits
 */

declare( strict_types=1 );

namespace SugarCommerce\Credits\Tests\Unit;

use SugarCommerce\Credits\Ledger;
use SugarCommerce\Credits\Lot;
use SugarCommerce\Credits\Movement;
use SugarCommerce\Credits\Stores\MemoryStore;
use SugarCommerce\CustomTables\NamedLock;
use SugarCommerce\Dates\Clock;
use WP_Error;
use WP_UnitTestCase;

/**
 * Giving, spending, giving back, holding and running out. After each test
 * the history adds up to the balance.
 */
final class LedgerTest extends WP_UnitTestCase {

	private const int PAT = 7;

	private MemoryStore $store;

	private Ledger $ledger;

	public function set_up(): void {
		parent::set_up();

		Clock::freeze( '2027-01-01 12:00:00' );

		$this->store  = new MemoryStore();
		$this->ledger = new Ledger( $this->store, 'test_credits' );
	}

	public function tear_down(): void {
		$this->ledger->expire();

		$moved = array_sum( array_map( static fn( Movement $line ): int => $line->credits, $this->store->history( self::PAT ) ) );
		$has   = $this->ledger->balance( self::PAT );

		Clock::reset();
		parent::tear_down();

		$this->assertSame( $has, $moved, 'The history adds up to the balance.' );
	}

	/**
	 * What is left of each lot, by id.
	 *
	 * @return array<int, int>
	 */
	private function left(): array {
		$left = [];

		foreach ( $this->store->left( self::PAT ) as $lot ) {
			$left[ $lot->id ] = $lot->remaining;
		}

		return $left;
	}

	public function test_credits_are_given_and_spent(): void {
		$this->assertInstanceOf( Lot::class, $this->ledger->add( self::PAT, 10 ) );
		$this->assertTrue( $this->ledger->spend( self::PAT, 3, 'unlock:1' ) );
		$this->assertSame( 7, $this->ledger->balance( self::PAT ) );
		$this->assertSame( 0, $this->ledger->balance( 8 ), 'Nobody else’s.' );
	}

	public function test_a_source_gives_once(): void {
		$first  = $this->ledger->add( self::PAT, 10, [ 'source' => 'item:1' ] );
		$second = $this->ledger->add( self::PAT, 10, [ 'source' => 'item:1' ] );

		$this->assertSame( $first->id, $second->id );
		$this->assertSame( 10, $this->ledger->balance( self::PAT ) );

		$this->ledger->add( self::PAT, 1 );
		$this->ledger->add( self::PAT, 1 );
		$this->assertSame( 12, $this->ledger->balance( self::PAT ), 'Unnamed, each is its own.' );
	}

	public function test_the_soonest_to_run_out_goes_first(): void {
		$never = $this->ledger->add( self::PAT, 5 )->id;
		$later = $this->ledger->add( self::PAT, 5, [ 'expires' => '2027-03-01 00:00:00' ] )->id;
		$soon  = $this->ledger->add( self::PAT, 5, [ 'expires' => '2027-02-01 00:00:00' ] )->id;

		$this->assertSame(
			[
				'credits' => 5,
				'expires' => '2027-02-01 00:00:00',
			],
			$this->ledger->next_to_expire( self::PAT )
		);

		$this->ledger->spend( self::PAT, 7, 'unlock:1' );

		$this->assertSame(
			[
				$never => 5,
				$later => 3,
			],
			$this->left()
		);
		$this->assertArrayNotHasKey( $soon, $this->left() );

		$this->ledger->spend( self::PAT, 3, 'unlock:2' );
		$this->assertNull( $this->ledger->next_to_expire( self::PAT ) );
	}

	public function test_all_or_nothing(): void {
		$this->ledger->add( self::PAT, 2 );
		$this->ledger->add( self::PAT, 2 );

		$short = $this->ledger->spend( self::PAT, 5, 'unlock:1' );

		$this->assertInstanceOf( WP_Error::class, $short );
		$this->assertSame( Ledger::SHORT, $short->get_error_code() );
		$this->assertSame( [ 5, 4 ], [ $short->get_error_data()['needs'], $short->get_error_data()['has'] ] );
		$this->assertSame( 4, $this->ledger->balance( self::PAT ) );
	}

	public function test_the_same_thing_is_paid_for_once(): void {
		$this->ledger->add( self::PAT, 10 );
		$this->ledger->spend( self::PAT, 4, 'unlock:1' );

		$this->assertTrue( $this->ledger->spend( self::PAT, 4, 'unlock:1' ) );
		$this->assertSame( 6, $this->ledger->balance( self::PAT ) );
	}

	public function test_a_spend_goes_back_to_the_lots_it_came_from(): void {
		$soon  = $this->ledger->add( self::PAT, 2, [ 'expires' => '2027-02-01 00:00:00' ] )->id;
		$never = $this->ledger->add( self::PAT, 5 )->id;

		$this->ledger->spend( self::PAT, 4, 'unlock:1' );

		$this->assertSame( 4, $this->ledger->put_back( self::PAT, 'unlock:1' ) );
		$this->assertSame(
			[
				$soon  => 2,
				$never => 5,
			],
			$this->left()
		);
		$this->assertSame( 0, $this->ledger->put_back( self::PAT, 'unlock:1' ), 'Once.' );
		$this->assertSame( 0, $this->ledger->put_back( self::PAT, '' ) );

		$this->ledger->spend( self::PAT, 4, 'unlock:1' );
		$this->assertSame( 3, $this->ledger->balance( self::PAT ), 'Undone, it is paid for again.' );
	}

	public function test_a_lot_set_aside_cannot_be_spent(): void {
		$lot = $this->ledger->add( self::PAT, 10 )->id;

		$this->ledger->spend( self::PAT, 4, 'unlock:1' );

		$this->assertSame( 6, $this->ledger->hold( $lot ) );
		$this->assertSame( 0, $this->ledger->hold( $lot ), 'Already.' );
		$this->assertSame( 0, $this->ledger->balance( self::PAT ) );
		$this->assertInstanceOf( WP_Error::class, $this->ledger->spend( self::PAT, 1, 'unlock:2' ) );

		$this->ledger->put_back( self::PAT, 'unlock:1' );
		$this->assertSame( 0, $this->ledger->balance( self::PAT ), 'What comes back to it is set aside too.' );

		$this->assertSame( 10, $this->ledger->release( $lot ) );
		$this->assertSame( 10, $this->ledger->balance( self::PAT ) );
	}

	public function test_credits_run_out(): void {
		$this->ledger->add( self::PAT, 5, [ 'expires' => '2027-01-02 00:00:00' ] );
		$this->ledger->add( self::PAT, 3 );
		$held = $this->ledger->add( self::PAT, 9, [ 'expires' => '2027-01-02 00:00:00' ] )->id;
		$this->ledger->hold( $held );
		$this->ledger->spend( self::PAT, 1, 'unlock:1' );

		$this->assertSame( [], $this->ledger->expire(), 'Not yet.' );

		Clock::freeze( '2027-01-02 00:00:00' );

		$this->assertSame( 3, $this->ledger->balance( self::PAT ), 'From that moment, swept or not.' );
		$this->assertSame( [ self::PAT => 4 ], $this->ledger->expire(), 'Only what could have been spent.' );
		$this->assertSame( [], $this->ledger->expire() );
	}

	public function test_some_are_taken_by_hand(): void {
		$this->ledger->add( self::PAT, 5 );

		$this->assertTrue( $this->ledger->remove( self::PAT, 2, 'Added by mistake' ) );
		$this->assertTrue( $this->ledger->remove( self::PAT, 2 ), 'A second time is a second time.' );
		$this->assertInstanceOf( WP_Error::class, $this->ledger->remove( self::PAT, 2 ) );
		$this->assertSame( 1, $this->ledger->balance( self::PAT ) );
	}

	public function test_one_lot_is_taken_back(): void {
		$wrong = $this->ledger->add( self::PAT, 5, [ 'expires' => '2027-02-01 00:00:00' ] )->id;
		$this->ledger->add( self::PAT, 3 );
		$this->ledger->spend( self::PAT, 2, 'unlock:1' );

		$this->assertSame( 3, $this->ledger->take_back( $wrong, 'Added by mistake' ), 'What is left of it.' );
		$this->assertSame( 0, $this->ledger->take_back( $wrong ), 'Once.' );
		$this->assertSame( 0, $this->ledger->take_back( 999 ), 'Not there.' );
		$this->assertSame( 3, $this->ledger->balance( self::PAT ), 'The other lot is as it was.' );
	}

	public function test_credits_set_aside_are_not_taken_back(): void {
		$lot = $this->ledger->add( self::PAT, 5 )->id;

		$this->ledger->hold( $lot );

		$this->assertSame( 0, $this->ledger->take_back( $lot ) );
		$this->assertSame( 5, $this->ledger->release( $lot ) );
	}

	public function test_nothing_is_not_a_number_of_credits(): void {
		$this->assertSame( Ledger::NONE, $this->ledger->add( self::PAT, 0 )->get_error_code() );
		$this->assertSame( Ledger::NONE, $this->ledger->add( 0, 5 )->get_error_code() );
		$this->assertSame( Ledger::NONE, $this->ledger->spend( self::PAT, -5, 'unlock:1' )->get_error_code() );
	}

	public function test_each_account_is_changed_by_one_request_at_a_time(): void {
		$name  = NamedLock::name( 'test_credits_' . self::PAT );
		$asked = [];
		$look  = static function ( $query ) use ( &$asked ) {
			if ( str_contains( (string) $query, 'GET_LOCK' ) ) {
				$asked[] = (string) $query;

				// Somebody else has it.
				return 'SELECT 0';
			}

			return $query;
		};

		$this->ledger->add( self::PAT, 5 );
		add_filter( 'query', $look );
		$busy = $this->ledger->spend( self::PAT, 1, 'unlock:1' );
		remove_filter( 'query', $look );

		$this->assertSame( Ledger::BUSY, $busy->get_error_code() );
		$this->assertStringContainsString( $name, $asked[0] );
		$this->assertSame( 5, $this->ledger->balance( self::PAT ), 'Nothing changed.' );
	}
}
