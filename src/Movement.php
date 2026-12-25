<?php
/**
 * One line of an account's history.
 *
 * @package     SugarCommerce\Credits
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Credits;

/**
 * Credits coming into a lot or going out of it. Nothing changes a balance
 * without one, so an account's movements always add up to its balance.
 *
 * @since 1.0.0
 */
final readonly class Movement {

	/**
	 * What moved them.
	 *
	 * `added` came in and `spent` went out; `returned` is a spend undone;
	 * `removed` was taken by hand; `held` and `released` are a lot set aside
	 * and let go; `expired` ran out.
	 *
	 * @since 1.0.0
	 */
	public const string ADDED    = 'added';
	public const string SPENT    = 'spent';
	public const string RETURNED = 'returned';
	public const string REMOVED  = 'removed';
	public const string HELD     = 'held';
	public const string RELEASED = 'released';
	public const string EXPIRED  = 'expired';

	/**
	 * Build it.
	 *
	 * @param int    $lot_id    The lot.
	 * @param int    $account   Whose.
	 * @param string $type      One of the above.
	 * @param int    $credits   How many: more than nothing in, less out.
	 * @param string $reference What it was for, in the plugin's own words
	 *                          (`unlock:12`), by which a spend is undone.
	 * @param string $note      What a person said of it.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public int $lot_id,
		public int $account,
		public string $type,
		public int $credits,
		public string $reference = '',
		public string $note = ''
	) {}
}
