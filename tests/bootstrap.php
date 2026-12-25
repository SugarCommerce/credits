<?php
/**
 * PHPUnit bootstrap: WordPress and a real database.
 *
 * The ledger works on whatever keeps its lots; its lock is the database's, so
 * the suite runs with WordPress loaded rather than against stubs of it.
 *
 * @package SugarCommerce\Credits
 */

declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

$credits_tests_dir = getenv( 'WP_TESTS_DIR' ) ?: dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

if ( ! is_readable( $credits_tests_dir . '/includes/functions.php' ) ) {
	fwrite( STDERR, "Could not find the WordPress test library at {$credits_tests_dir}. Run 'composer install', or set WP_TESTS_DIR.\n" );
	exit( 1 );
}

require_once $credits_tests_dir . '/includes/functions.php';
require_once $credits_tests_dir . '/includes/bootstrap.php';
