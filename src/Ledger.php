<?php
/**
 * Credits: given, spent, given back, held and run out.
 *
 * @package     SugarCommerce\Credits
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Credits;

use SugarCommerce\CustomTables\NamedLock;
use SugarCommerce\Dates\Clock;
use WP_Error;

/**
 * One book of accounts.
 *
 * An account is a number of the plugin's -- a customer -- and its credits
 * are in lots, each with its own end. Whatever changes one is done holding
 * the account's lock, so two requests spending the last credit cannot both
 * have it, and is written in the history, whose lines add up to the
 * balance.
 *
 * @since 1.0.0
 */
final class Ledger {

	/**
	 * There are not enough credits: a refusal's code. Its data has `needs`
	 * and `has`.
	 *
	 * @since 1.0.0
	 */
	public const string SHORT = 'sugarcommerce_credits_short';

	/**
	 * Somebody else had the account for too long: a refusal's code. Nothing
	 * was changed.
	 *
	 * @since 1.0.0
	 */
	public const string BUSY = 'sugarcommerce_credits_busy';

	/**
	 * A number of credits that cannot be: a refusal's code.
	 *
	 * @since 1.0.0
	 */
	public const string NONE = 'sugarcommerce_credits_none';

	/**
	 * Build it.
	 *
	 * @param LotStore $store Where the lots are.
	 * @param string   $name  The book's name, its own in the plugin:
	 *                        `acme_credits`. Its locks are named after it.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		private readonly LotStore $store,
		private readonly string $name
	) {}

	/**
	 * How many credits an account can spend now.
	 *
	 * @param int $account Whose.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function balance( int $account ): int {
		return self::sum( $this->spendable( $account ) );
	}

	/**
	 * The lots an account can spend, in the order they are spent: the
	 * soonest to run out first, those that never do last, the oldest first
	 * among equals.
	 *
	 * @param int $account Whose.
	 *
	 * @return Lot[]
	 * @since 1.0.0
	 */
	public function spendable( int $account ): array {
		$now  = self::now();
		$lots = array_values( array_filter( $this->store->left( $account ), static fn( Lot $lot ): bool => $lot->is_active() && $lot->remaining > 0 && ! self::is_over( $lot, $now ) ) );

		usort( $lots, static fn( Lot $a, Lot $b ): int => [ null === $a->expires, (string) $a->expires, $a->id ] <=> [ null === $b->expires, (string) $b->expires, $b->id ] );

		return $lots;
	}

	/**
	 * What runs out next: how many, and when.
	 *
	 * @param int $account Whose.
	 *
	 * @return array{credits: int, expires: string}|null Null when nothing
	 *                                                   they have will.
	 * @since 1.0.0
	 */
	public function next_to_expire( int $account ): ?array {
		$lots = $this->spendable( $account );
		$when = $lots[0]->expires ?? null;

		return null === $when ? null : [
			'credits' => self::sum( array_filter( $lots, static fn( Lot $lot ): bool => $lot->expires === $when ) ),
			'expires' => $when,
		];
	}

	/**
	 * Give an account credits.
	 *
	 * @param int                  $account Whose.
	 * @param int                  $credits How many.
	 * @param array<string, mixed> $args    {
	 *     @type string      $source  What gives them, `item:42`: it gives them once,
	 *                                however often this is asked. Anything, any
	 *                                number of times, when left out.
	 *     @type string|null $expires When what is left runs out, UTC as MySQL
	 *                                writes it.
	 *     @type string      $note    What the history says of it.
	 *     @type array       $more    Columns of the plugin's own, for its store.
	 * }
	 *
	 * @return Lot|WP_Error The lot; the one there is when the source has
	 *                      given already.
	 * @since 1.0.0
	 */
	public function add( int $account, int $credits, array $args = [] ): Lot|WP_Error {
		if ( $account < 1 || $credits < 1 ) {
			return self::none();
		}

		return $this->alone(
			$account,
			function () use ( $account, $credits, $args ): Lot|WP_Error {
				$source = (string) ( $args['source'] ?? '' );
				$there  = '' !== $source ? $this->store->from( $source ) : null;

				if ( $there ) {
					return $there;
				}

				$expires = isset( $args['expires'] ) && '' !== $args['expires'] ? (string) $args['expires'] : null;
				$id      = $this->store->add( $account, $credits, $source, $expires, (array) ( $args['more'] ?? [] ) );

				if ( $id < 1 ) {
					return new WP_Error( 'sugarcommerce_credits_not_kept', __( 'The credits could not be added. Try again.', 'sugarcommerce' ), [ 'status' => 500 ] );
				}

				$this->store->write( new Movement( $id, $account, Movement::ADDED, $credits, $source, (string) ( $args['note'] ?? '' ) ) );

				return new Lot( $id, $account, $credits, $credits, Lot::ACTIVE, $expires );
			}
		);
	}

	/**
	 * Spend some.
	 *
	 * All of them or none. The same thing is paid for once: asked again
	 * with a reference whose spend stands, nothing more goes.
	 *
	 * @param int    $account   Whose.
	 * @param int    $credits   How many.
	 * @param string $reference What for, `unlock:12`: put_back() undoes it by
	 *                          this.
	 * @param string $note      What the history says of it.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	public function spend( int $account, int $credits, string $reference, string $note = '' ): bool|WP_Error {
		return $this->take_out( $account, $credits, Movement::SPENT, $reference, $note );
	}

	/**
	 * Take some away by hand, never more than there are.
	 *
	 * @param int    $account Whose.
	 * @param int    $credits How many.
	 * @param string $note    Why, for the history.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	public function remove( int $account, int $credits, string $note = '' ): bool|WP_Error {
		return $this->take_out( $account, $credits, Movement::REMOVED, '', $note );
	}

	/**
	 * Take away what is left of one lot: credits added by mistake. What was
	 * spent of it already stays spent, and a second time does nothing.
	 *
	 * @param int    $lot_id The lot.
	 * @param string $note   Why, for the history.
	 *
	 * @return int|WP_Error How many went.
	 * @since 1.0.0
	 */
	public function take_back( int $lot_id, string $note = '' ): int|WP_Error {
		$lot = $this->store->get( $lot_id );

		if ( ! $lot ) {
			return 0;
		}

		return $this->alone(
			$lot->account,
			function () use ( $lot_id, $note ): int {
				$lot = $this->store->get( $lot_id );

				// Held or run out, they are out of the balance already.
				if ( ! $lot || $lot->remaining < 1 || ! $lot->is_active() || self::is_over( $lot, self::now() ) ) {
					return 0;
				}

				$this->store->change( $lot_id, 0, $lot->status );
				$this->store->write( new Movement( $lot_id, $lot->account, Movement::REMOVED, -$lot->remaining, '', $note ) );

				return $lot->remaining;
			}
		);
	}

	/**
	 * Undo a spend: each credit goes back to the lot it came from, with
	 * that lot's end. A second time does nothing.
	 *
	 * @param int    $account   Whose.
	 * @param string $reference What it was spent on.
	 * @param string $note      Why, for the history.
	 *
	 * @return int|WP_Error How many went back.
	 * @since 1.0.0
	 */
	public function put_back( int $account, string $reference, string $note = '' ): int|WP_Error {
		if ( '' === $reference ) {
			return 0;
		}

		return $this->alone(
			$account,
			function () use ( $account, $reference, $note ): int {
				$back = 0;

				foreach ( $this->spent_on( $account, $reference ) as $lot_id => $credits ) {
					$lot = $this->store->get( $lot_id );

					if ( ! $lot ) {
						continue;
					}

					$this->store->change( $lot_id, $lot->remaining + $credits, $lot->status );
					$this->store->write( new Movement( $lot_id, $account, Movement::RETURNED, $credits, $reference, $note ) );

					// Into a lot set aside, they are set aside with it.
					if ( ! $lot->is_active() ) {
						$this->store->write( new Movement( $lot_id, $account, Movement::HELD, -$credits ) );
					}

					$back += $credits;
				}

				return $back;
			}
		);
	}

	/**
	 * Set a lot aside: what is left of it cannot be spent until release().
	 *
	 * @param int    $lot_id The lot.
	 * @param string $note   Why, for the history.
	 *
	 * @return int|WP_Error How many were set aside.
	 * @since 1.0.0
	 */
	public function hold( int $lot_id, string $note = '' ): int|WP_Error {
		return $this->set_status( $lot_id, Lot::HELD, $note );
	}

	/**
	 * Let a lot go again.
	 *
	 * @param int    $lot_id The lot.
	 * @param string $note   Why, for the history.
	 *
	 * @return int|WP_Error How many can be spent again.
	 * @since 1.0.0
	 */
	public function release( int $lot_id, string $note = '' ): int|WP_Error {
		return $this->set_status( $lot_id, Lot::ACTIVE, $note );
	}

	/**
	 * Empty the lots whose end has come. They could not be spent from that
	 * moment anyway; this says so in the history. For a job that runs now
	 * and then.
	 *
	 * @param int $limit The most lots in one go.
	 *
	 * @return array<int, int> How many credits ran out, by account.
	 * @since 1.0.0
	 */
	public function expire( int $limit = 200 ): array {
		$gone = [];

		foreach ( $this->store->due( self::now(), $limit ) as $due ) {
			$lost = $this->alone(
				$due->account,
				function () use ( $due ): int {
					$lot = $this->store->get( $due->id );

					if ( ! $lot || $lot->remaining < 1 || ! self::is_over( $lot, self::now() ) ) {
						return 0;
					}

					$this->store->change( $lot->id, 0, $lot->status );

					// Held, they were out of the balance already.
					if ( ! $lot->is_active() ) {
						return 0;
					}

					$this->store->write( new Movement( $lot->id, $lot->account, Movement::EXPIRED, -$lot->remaining ) );

					return $lot->remaining;
				}
			);

			if ( is_int( $lost ) && $lost > 0 ) {
				$gone[ $due->account ] = ( $gone[ $due->account ] ?? 0 ) + $lost;
			}
		}

		return $gone;
	}

	/**
	 * Take credits out of an account, the soonest to run out first.
	 *
	 * @param int    $account   Whose.
	 * @param int    $credits   How many.
	 * @param string $type      Movement::SPENT or Movement::REMOVED.
	 * @param string $reference What for.
	 * @param string $note      What the history says of it.
	 *
	 * @return true|WP_Error
	 * @since 1.0.0
	 */
	private function take_out( int $account, int $credits, string $type, string $reference, string $note ): bool|WP_Error {
		if ( $account < 1 || $credits < 1 ) {
			return self::none();
		}

		return $this->alone(
			$account,
			function () use ( $account, $credits, $type, $reference, $note ): bool|WP_Error {
				if ( '' !== $reference && [] !== $this->spent_on( $account, $reference ) ) {
					return true;
				}

				$lots = $this->spendable( $account );
				$has  = self::sum( $lots );

				if ( $has < $credits ) {
					return new WP_Error(
						self::SHORT,
						/* translators: 1: how many credits it takes, 2: how many there are. */
						sprintf( __( 'That takes %1$s credits, and there are %2$s.', 'sugarcommerce' ), number_format_i18n( $credits ), number_format_i18n( $has ) ),
						[
							'status' => 402,
							'needs'  => $credits,
							'has'    => $has,
						]
					);
				}

				foreach ( $lots as $lot ) {
					$from = min( $lot->remaining, $credits );

					$this->store->change( $lot->id, $lot->remaining - $from, $lot->status );
					$this->store->write( new Movement( $lot->id, $account, $type, -$from, $reference, $note ) );

					$credits -= $from;

					if ( $credits < 1 ) {
						break;
					}
				}

				return true;
			}
		);
	}

	/**
	 * Hold a lot, or let it go.
	 *
	 * @param int    $lot_id The lot.
	 * @param string $status Lot::HELD or Lot::ACTIVE.
	 * @param string $note   Why.
	 *
	 * @return int|WP_Error How many credits it was about.
	 * @since 1.0.0
	 */
	private function set_status( int $lot_id, string $status, string $note ): int|WP_Error {
		$lot = $this->store->get( $lot_id );

		if ( ! $lot ) {
			return 0;
		}

		return $this->alone(
			$lot->account,
			function () use ( $lot_id, $status, $note ): int {
				$lot = $this->store->get( $lot_id );

				if ( ! $lot || $status === $lot->status ) {
					return 0;
				}

				$this->store->change( $lot_id, $lot->remaining, $status );

				if ( $lot->remaining > 0 ) {
					$held = Lot::HELD === $status;

					$this->store->write( new Movement( $lot_id, $lot->account, $held ? Movement::HELD : Movement::RELEASED, $held ? -$lot->remaining : $lot->remaining, '', $note ) );
				}

				return $lot->remaining;
			}
		);
	}

	/**
	 * What is still spent on something, by the lot it came from.
	 *
	 * @param int    $account   Whose.
	 * @param string $reference What on.
	 *
	 * @return array<int, int> Credits by lot; none once they were put back.
	 * @since 1.0.0
	 */
	private function spent_on( int $account, string $reference ): array {
		$spent = [];

		foreach ( $this->store->about( $account, $reference ) as $movement ) {
			if ( in_array( $movement->type, [ Movement::SPENT, Movement::RETURNED ], true ) ) {
				$spent[ $movement->lot_id ] = ( $spent[ $movement->lot_id ] ?? 0 ) - $movement->credits;
			}
		}

		return array_filter( $spent, static fn( int $credits ): bool => $credits > 0 );
	}

	/**
	 * Do something to an account while nobody else does.
	 *
	 * @template T
	 *
	 * @param int           $account Whose.
	 * @param callable(): T $work    What to do.
	 *
	 * @return T|WP_Error BUSY when the account could not be had.
	 * @since 1.0.0
	 */
	private function alone( int $account, callable $work ): mixed {
		return NamedLock::run(
			$this->name . '_' . $account,
			static fn( bool $held ): mixed => $held ? $work() : new WP_Error( self::BUSY, __( 'These credits are being used somewhere else. Try again in a moment.', 'sugarcommerce' ), [ 'status' => 503 ] )
		);
	}

	/**
	 * What some lots have left between them.
	 *
	 * @param Lot[] $lots The lots.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	private static function sum( array $lots ): int {
		return array_sum( array_map( static fn( Lot $lot ): int => $lot->remaining, $lots ) );
	}

	/**
	 * Whether a lot's end has come.
	 *
	 * @param Lot    $lot The lot.
	 * @param string $now UTC, as MySQL writes it.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	private static function is_over( Lot $lot, string $now ): bool {
		return null !== $lot->expires && $lot->expires <= $now;
	}

	/**
	 * Now, UTC as MySQL writes it.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s', Clock::time() );
	}

	/**
	 * Refused: not a number of credits, or nobody's account.
	 *
	 * @return WP_Error
	 * @since 1.0.0
	 */
	private static function none(): WP_Error {
		return new WP_Error( self::NONE, __( 'Say how many credits: 1 or more.', 'sugarcommerce' ), [ 'status' => 400 ] );
	}
}
