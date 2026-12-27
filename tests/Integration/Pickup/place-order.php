<?php

declare(strict_types=1);

/**
 * One customer placing one pickup order in its own process and database session, for
 * PickupScheduleRealDatabaseTest. Arguments: table prefix, location id, order id, start time, and
 * optionally the customer's own unpaid order, or "pay" to confirm the order instead of placing it.
 * Prints the day it holds, or why it was refused.
 */

use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Domain\Pickup\PickupRefusal;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbPickupScheduleStore;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;

require dirname( __DIR__, 2 ) . '/bootstrap.php';

[ , $prefix, $location_id, $order_id, $start ] = $argv;

$extra = $argv[5] ?? '';

$GLOBALS['wpdb'] = new RealMysqliWpdb( RealMysqliWpdb::try_connect()->pdo(), $prefix );
$service         = new PickupScheduleService( new WpdbPickupScheduleStore(), static fn (): DateTimeZone => new DateTimeZone( 'UTC' ), static fn (): array => is_numeric( $extra ) ? [ (int) $extra ] : [] );
if ( microtime( true ) < (float) $start ) {
	time_sleep_until( (float) $start );
}

if ( 'pay' === $extra ) {
	$service->confirm( (int) $order_id );
	exit( 'paid' );
}

try {
	$days = $service->secure( (int) $order_id, [ (int) $location_id ], [], new DateTimeImmutable( '+1 hour' ) );
	echo $days[ (int) $location_id ]->date;
} catch ( PickupRefusal $refusal ) {
	echo $refusal->reason;
}
