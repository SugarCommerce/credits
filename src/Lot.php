<?php
/**
 * Some credits somebody was given at one time.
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
 * A lot: a pack bought, a month's credits, a present from the shop. Each
 * keeps its own end and what is left of it, so an old one running out takes
 * nothing from a newer one, and a refund takes back only what it paid for.
 *
 * @since 1.0.0
 */
final readonly class Lot {

	/**
	 * It can be spent.
	 *
	 * @since 1.0.0
	 */
	public const string ACTIVE = 'active';

	/**
	 * It cannot, for now or for good: its order was refunded, or is
	 * disputed. What is left stays in it for when it is let go.
	 *
	 * @since 1.0.0
	 */
	public const string HELD = 'held';

	/**
	 * Build it.
	 *
	 * @param int         $id        Its id.
	 * @param int         $account   Whose it is.
	 * @param int         $credits   How many it was.
	 * @param int         $remaining How many are left.
	 * @param string      $status    ACTIVE or HELD.
	 * @param string|null $expires   When what is left runs out, UTC as MySQL
	 *                               writes it; null for never.
	 *
	 * @since 1.0.0
	 */
	public function __construct(
		public int $id,
		public int $account,
		public int $credits,
		public int $remaining,
		public string $status = self::ACTIVE,
		public ?string $expires = null
	) {}

	/**
	 * Whether it can be spent.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function is_active(): bool {
		return self::ACTIVE === $this->status;
	}
}
