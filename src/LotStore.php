<?php
/**
 * Where the lots and their movements are kept.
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
 * The plugin's own two tables, read and written its own way.
 *
 * The ledger calls it holding the account's lock, so a store needs none of
 * its own: it reads what is there, uncached, and writes what it is told. A
 * plugin whose accounts have separate books -- test purchases beside real
 * ones -- makes a store for each.
 *
 * @since 1.0.0
 */
interface LotStore {

	/**
	 * One lot.
	 *
	 * @param int $id The lot.
	 *
	 * @return Lot|null
	 * @since 1.0.0
	 */
	public function get( int $id ): ?Lot;

	/**
	 * The lot something gave, by the name it was given under.
	 *
	 * @param string $source As Ledger::add() was told it.
	 *
	 * @return Lot|null
	 * @since 1.0.0
	 */
	public function from( string $source ): ?Lot;

	/**
	 * An account's lots with something left in them, in any order: held and
	 * run out ones too.
	 *
	 * @param int $account Whose.
	 *
	 * @return Lot[]
	 * @since 1.0.0
	 */
	public function left( int $account ): array;

	/**
	 * Lots with something left whose end has come, anybody's.
	 *
	 * @param string $now   UTC, as MySQL writes it.
	 * @param int    $limit The most to read.
	 *
	 * @return Lot[]
	 * @since 1.0.0
	 */
	public function due( string $now, int $limit ): array;

	/**
	 * Keep a new lot.
	 *
	 * @param int                  $account Whose.
	 * @param int                  $credits How many.
	 * @param string               $source  What gave it; '' for nothing to name.
	 * @param string|null          $expires When it runs out.
	 * @param array<string, mixed> $more    Columns of the plugin's own.
	 *
	 * @return int Its id; 0 when it could not be written.
	 * @since 1.0.0
	 */
	public function add( int $account, int $credits, string $source, ?string $expires, array $more ): int;

	/**
	 * Change what is left of a lot, and whether it is held.
	 *
	 * @param int    $id        The lot.
	 * @param int    $remaining How many are left.
	 * @param string $status    Lot::ACTIVE or Lot::HELD.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function change( int $id, int $remaining, string $status ): bool;

	/**
	 * Write a line of the history.
	 *
	 * @param Movement $movement The line.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function write( Movement $movement ): void;

	/**
	 * An account's lines about one thing, oldest first.
	 *
	 * @param int    $account   Whose.
	 * @param string $reference As the lines have it.
	 *
	 * @return Movement[]
	 * @since 1.0.0
	 */
	public function about( int $account, string $reference ): array;
}
