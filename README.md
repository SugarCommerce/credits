# Credits

Credits people buy, are given and spend: one ledger, spent soonest to run out
first, held on a refund and expired.

## What it does

A shop that sells credits -- a pack of fifty, ten a month -- has to get the
same few things right whatever it sells: the last credit is spent once,
however many tabs are open; a month's credits running out takes nothing from
a pack that never does; a refund takes back what it paid for and no more; and
somebody asking where their credits went can be told.

Each time credits are given they are a lot, with its own end and what is left
of it. `Ledger` moves them, one request to an account at a time, and writes a
line in the history for every change, so the history always adds up to the
balance. The plugin brings its two tables, behind `LotStore`.

## Features

* Give credits once for each thing that gives them, however often the shop says so
* Spend the soonest to run out first; all of what something costs, or none
* Undo a spend, each credit back to the lot it came from, with that lot's end
* Set a lot aside while an order is disputed, or for good when it is refunded, and let it go again
* Run lots out at their end: unspendable from that moment, and noted by a sweep
* Take some away by hand
* Say what runs out next, and when
* Separate books for the same people, such as test purchases beside real ones

## Installation

```bash
composer require sugarcommerce/credits
```

## Quick start

```php
use SugarCommerce\Credits\Ledger;

// A store is the plugin's own: eight short methods over its two tables.
$ledger = new Ledger( new MyLotStore(), 'my_plugin_credits' );

$ledger->add( $customer_id, 50, [
	'source'  => 'item:' . $item_id,      // gives once
	'expires' => '2027-06-01 00:00:00',   // UTC; left out, never
	'note'    => 'Fifty credits, order #1042',
] );

$ledger->balance( $customer_id );         // 50
$ledger->next_to_expire( $customer_id );  // [ 'credits' => 50, 'expires' => '2027-06-01 00:00:00' ]

$spent = $ledger->spend( $customer_id, 5, 'unlock:12' );

if ( is_wp_error( $spent ) && Ledger::SHORT === $spent->get_error_code() ) {
	$spent->get_error_data();             // [ 'status' => 402, 'needs' => 5, 'has' => 3 ]
}

$ledger->put_back( $customer_id, 'unlock:12' );  // 5
$ledger->take_back( $lot_id, 'Added by mistake' ); // how many were left of it
$ledger->hold( $lot_id, 'Order refunded' );      // how many were set aside
$ledger->release( $lot_id );
$ledger->expire();                               // from a daily job: credits run out, by account
```

`Stores\MemoryStore` keeps the lots for the length of a request, for a test.

## Requirements

* PHP 8.3 or later
* WordPress 7.2 or later
* MySQL or MariaDB, for `GET_LOCK()`

## License

GPL-2.0-or-later
