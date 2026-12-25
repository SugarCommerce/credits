<?php
/**
 * Lots kept in memory.
 *
 * @package     SugarCommerce\Credits
 * @copyright   Copyright (c) 2026, ArrayPress Limited
 * @license     GPL-2.0-or-later
 * @since       1.0.0
 * @author      David Sherlock
 */

declare( strict_types=1 );

namespace SugarCommerce\Credits\Stores;

use SugarCommerce\Credits\Lot;
use SugarCommerce\Credits\LotStore;
use SugarCommerce\Credits\Movement;

/**
 * For a test, or to try a change out before making it: gone with the
 * request. What a plugin's own store does, in the fewest lines.
 *
 * @since 1.0.0
 */
final class MemoryStore implements LotStore {

	/**
	 * The lots, by id.
	 *
	 * @var array<int, Lot>
	 */
	private array $lots = [];

	/**
	 * Which lot each source gave.
	 *
	 * @var array<string, int>
	 */
	private array $sources = [];

	/**
	 * The history, oldest first.
	 *
	 * @var Movement[]
	 */
	private array $movements = [];

	/**
	 * One lot.
	 *
	 * @param int $id The lot.
	 *
	 * @return Lot|null
	 * @since 1.0.0
	 */
	public function get( int $id ): ?Lot {
		return $this->lots[ $id ] ?? null;
	}

	/**
	 * The lot something gave.
	 *
	 * @param string $source What gave it.
	 *
	 * @return Lot|null
	 * @since 1.0.0
	 */
	public function from( string $source ): ?Lot {
		return $this->get( $this->sources[ $source ] ?? 0 );
	}

	/**
	 * An account's lots with something left.
	 *
	 * @param int $account Whose.
	 *
	 * @return Lot[]
	 * @since 1.0.0
	 */
	public function left( int $account ): array {
		return array_values( array_filter( $this->lots, static fn( Lot $lot ): bool => $account === $lot->account && $lot->remaining > 0 ) );
	}

	/**
	 * Lots with something left whose end has come.
	 *
	 * @param string $now   UTC, as MySQL writes it.
	 * @param int    $limit The most to read.
	 *
	 * @return Lot[]
	 * @since 1.0.0
	 */
	public function due( string $now, int $limit ): array {
		return array_slice( array_values( array_filter( $this->lots, static fn( Lot $lot ): bool => $lot->remaining > 0 && null !== $lot->expires && $lot->expires <= $now ) ), 0, $limit );
	}

	/**
	 * Keep a new lot.
	 *
	 * @param int                  $account Whose.
	 * @param int                  $credits How many.
	 * @param string               $source  What gave it.
	 * @param string|null          $expires When it runs out.
	 * @param array<string, mixed> $more    Not kept.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function add( int $account, int $credits, string $source, ?string $expires, array $more ): int {
		$id                = count( $this->lots ) + 1;
		$this->lots[ $id ] = new Lot( $id, $account, $credits, $credits, Lot::ACTIVE, $expires );

		if ( '' !== $source ) {
			$this->sources[ $source ] = $id;
		}

		return $id;
	}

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
	public function change( int $id, int $remaining, string $status ): bool {
		$lot = $this->get( $id );

		if ( ! $lot ) {
			return false;
		}

		$this->lots[ $id ] = new Lot( $id, $lot->account, $lot->credits, $remaining, $status, $lot->expires );

		return true;
	}

	/**
	 * Write a line of the history.
	 *
	 * @param Movement $movement The line.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function write( Movement $movement ): void {
		$this->movements[] = $movement;
	}

	/**
	 * An account's lines about one thing, oldest first.
	 *
	 * @param int    $account   Whose.
	 * @param string $reference As the lines have it.
	 *
	 * @return Movement[]
	 * @since 1.0.0
	 */
	public function about( int $account, string $reference ): array {
		return array_values( array_filter( $this->movements, static fn( Movement $movement ): bool => $account === $movement->account && $reference === $movement->reference ) );
	}

	/**
	 * An account's whole history, oldest first.
	 *
	 * @param int $account Whose.
	 *
	 * @return Movement[]
	 * @since 1.0.0
	 */
	public function history( int $account ): array {
		return array_values( array_filter( $this->movements, static fn( Movement $movement ): bool => $account === $movement->account ) );
	}
}
