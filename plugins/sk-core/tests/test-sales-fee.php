<?php
/**
 * Sales fee — the amount and the way to the lock.
 *
 * Nobody may be charged above the cap, and nobody may be locked before every
 * reminder was sent and the week after the last one has passed.
 */

require __DIR__ . '/bootstrap.php';

define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

require SK_TEST_PLUGIN . '/modules/sk-payments/includes/Commission/Generator.php';
require SK_TEST_PLUGIN . '/modules/sk-payments/includes/Commission/Enforcement.php';

use SK\Modules\Payments\Commission\Enforcement;
use SK\Modules\Payments\Commission\Generator;

$fails = 0;
function check( $label, $actual, $expected ) {
	global $fails;
	$ok = $actual === $expected;
	if ( ! $ok ) { $fails++; }
	printf( "%-6s %-58s got=%-12s expected=%s\n", $ok ? 'PASS' : 'FAIL', $label,
		var_export( $actual, true ), var_export( $expected, true ) );
}

// --- Amount -----------------------------------------------------------------
check( '5 % of 100000', Generator::calculate( 100000, 5, 250000 ), 5000 );
check( '2.5 % of 100000', Generator::calculate( 100000, 2.5, 250000 ), 2500 );
check( 'exactly at the cap', Generator::calculate( 5000000, 5, 250000 ), 250000 );
check( 'above the cap', Generator::calculate( 21000000, 5, 250000 ), 250000 );
check( 'cap 0 means no cap', Generator::calculate( 21000000, 5, 0 ), 1050000 );
check( 'never below one sat', Generator::calculate( 3, 5, 250000 ), 1 );
check( 'rate 0 is free', Generator::calculate( 100000, 0, 250000 ), 0 );
check( 'nothing sold, no fee', Generator::calculate( 0, 5, 250000 ), 0 );

// --- Reminders --------------------------------------------------------------
// Walk the six-hourly cron from the day the fee is due and note what happens.
$due   = 1800000000;
$sent  = 0;
$last  = 0;
$steps = [];

for ( $now = $due; $now < $due + 40 * DAY_IN_SECONDS; $now += 6 * HOUR_IN_SECONDS ) {
	$step = Enforcement::next_step( $last, $sent >= 3, $now );

	if ( 'wait' === $step ) {
		continue;
	}

	// Seven days after the sale the fee is due, so day 0 here is day 7.
	$steps[] = $step . '@' . ( 7 + intdiv( $now - $due, DAY_IN_SECONDS ) );

	if ( 'lock' === $step ) {
		break;
	}

	$sent++;
	$last = $now;
}

check( 'day 7, 14, 21 reminded, day 28 locked', implode( ' ', $steps ), 'remind@7 remind@14 remind@21 lock@28' );
check( 'no lock a day after the last reminder', Enforcement::next_step( $due, true, $due + DAY_IN_SECONDS ), 'wait' );
check( 'no lock without a final reminder', Enforcement::next_step( $due, false, $due + 8 * DAY_IN_SECONDS ), 'remind' );
check( 'after a long pause it starts over', Enforcement::next_step( $due, true, $due + 60 * DAY_IN_SECONDS ), 'remind' );

echo $fails ? "{$fails} checks FAILED\n" : "all checks passed\n";
exit( $fails ? 1 : 0 );
