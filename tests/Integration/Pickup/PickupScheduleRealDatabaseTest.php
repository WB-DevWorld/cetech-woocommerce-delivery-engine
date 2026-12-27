<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Pickup;

use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Pickup\PickupReservation;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Infrastructure\Persistence\PickupScheduleSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbPickupScheduleStore;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Migration 14 and pickup capacity on a real database, with customers in separate processes
 * (place-order.php) racing for the last place.
 *
 * @group pickup-schedule-real-db
 */
final class PickupScheduleRealDatabaseTest extends TestCase {

	private const PREFIX = 'l6pick_';
	private const TABLE  = self::PREFIX . 'delivery_engine_';

	private RealMysqliWpdb $wpdb;
	private WpdbPickupScheduleStore $store;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb                        = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb']                   = $this->wpdb;
		$GLOBALS['cetech_de_test_options'] = [ SchemaVersion::OPTION_NAME => PickupScheduleSchema::VERSION ];
		$this->drop();
		foreach ( PickupScheduleSchema::create_table_statements( $this->wpdb->get_charset_collate(), self::TABLE ) as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
		$this->store = new WpdbPickupScheduleStore();
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		$GLOBALS['cetech_de_test_options'] = [];
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function drop(): void {
		foreach ( PickupScheduleSchema::SUFFIXES as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS `' . self::TABLE . $suffix . '`' );
		}
	}

	private function service( ?\DateTimeImmutable $now = null ): PickupScheduleService {
		return new PickupScheduleService( $this->store, static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ), null, null === $now ? null : static fn (): \DateTimeImmutable => $now );
	}

	/** @return resource */
	private function customer( int $order_id, float $start, string $extra = '' ) {
		$process = proc_open( [ PHP_BINARY, __DIR__ . '/place-order.php', self::PREFIX, '4', (string) $order_id, sprintf( '%.3F', $start ), $extra ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		self::assertIsResource( $process );
		$this->pipes[ $order_id ] = $pipes;

		return $process;
	}

	/** @var array<int, array<int, resource>> */
	private array $pipes = [];

	/** @param array<int, resource> $processes */
	private function answers( array $processes ): array {
		$out = [];
		foreach ( $processes as $order_id => $process ) {
			$out[ $order_id ] = stream_get_contents( $this->pipes[ $order_id ][1] );
			$error            = stream_get_contents( $this->pipes[ $order_id ][2] );
			self::assertSame( 0, proc_close( $process ), $out[ $order_id ] . $error );
		}

		return $out;
	}

	public function test_the_migration_check_accepts_the_tables_and_notices_a_missing_index(): void {
		$migration = require dirname( __DIR__, 3 ) . '/database/migrations/' . PickupScheduleSchema::MIGRATION_ID . '.php';
		$migration->verify();
		$this->wpdb->query( 'ALTER TABLE `' . self::TABLE . 'pickup_reservations` DROP INDEX `location_day`' );
		$this->expectExceptionMessage( 'pickup_reservations is missing location_day' );
		$migration->verify();
	}

	public function test_a_schedule_is_read_back_exactly_and_an_empty_one_is_removed(): void {
		$week     = array_fill_keys( PickupSchedule::DAYS, [ '09:00', '17:00' ] );
		$schedule = new PickupSchedule( 4, 'Africa/Accra', array_replace( $week, [ 'sun' => null ] ), [ [ 'from' => '2026-12-25', 'to' => '2026-12-26', 'note' => 'Boxing Day – “closed” 🎁' ] ], 20, 1, 30 );
		$this->store->save( $schedule );
		$this->store->save( new PickupSchedule( 5, preparation_days: 0 ) );
		self::assertEquals( [ 4 => $schedule, 5 => new PickupSchedule( 5, preparation_days: 0 ) ], $this->store->schedules() );

		$this->store->save( new PickupSchedule( 4, preparation_days: 2 ) );
		self::assertEquals( new PickupSchedule( 4, preparation_days: 2 ), $this->store->schedules()[4], 'Cleared fields are cleared.' );
		$this->store->save( new PickupSchedule( 4 ) );
		self::assertSame( [ 5 ], array_keys( $this->store->schedules() ) );
	}

	public function test_customers_ordering_at_the_same_moment_never_exceed_the_limit(): void {
		$this->store->save( new PickupSchedule( 4, daily_capacity: 2, preparation_days: 1, booking_window_days: 2 ) );
		$start     = microtime( true ) + 1.0;
		$processes = [];
		for ( $order_id = 1; $order_id <= 10; ++$order_id ) {
			$processes[ $order_id ] = $this->customer( $order_id, $start );
		}
		$answers = array_count_values( $this->answers( $processes ) );

		self::assertSame( 6, $answers['full'] ?? 0, (string) wp_json_encode( $answers ) );
		unset( $answers['full'] );
		self::assertSame( [ 2, 2 ], array_values( $answers ) );
		self::assertSame( [ 2, 2 ], array_values( $this->service()->upcoming( 4 ) ) );
	}

	public function test_the_second_customer_waits_and_sees_that_the_last_place_went(): void {
		$this->store->save( new PickupSchedule( 4, daily_capacity: 1, preparation_days: 1, booking_window_days: 1 ) );
		$tomorrow = gmdate( 'Y-m-d', time() + 86400 );
		$second   = null;
		$this->store->locked(
			[ 4 ],
			function () use ( $tomorrow, &$second ): void {
				$this->store->hold( new PickupReservation( 1, 4, $tomorrow, true, new \DateTimeImmutable( '+1 hour' ) ) );
				$second = $this->customer( 2, microtime( true ) );
				usleep( 700000 );
				self::assertTrue( proc_get_status( $second )['running'], 'It waits for the first customer.' );
			}
		);

		self::assertSame( [ 2 => 'full' ], $this->answers( [ 2 => $second ] ) );
		self::assertSame( [], $this->store->reservations( 2 ) );
	}

	public function test_a_customers_new_order_gets_their_own_place_while_others_race_for_it(): void {
		$this->store->save( new PickupSchedule( 4, daily_capacity: 1, preparation_days: 1, booking_window_days: 1 ) );
		$this->service()->secure( 1, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		$start     = microtime( true ) + 1.0;
		$processes = [ 2 => $this->customer( 2, $start, '1' ) ];
		for ( $order_id = 3; $order_id <= 8; ++$order_id ) {
			$processes[ $order_id ] = $this->customer( $order_id, $start );
		}
		$answers = $this->answers( $processes );

		self::assertSame( gmdate( 'Y-m-d', time() + 86400 ), $answers[2] );
		unset( $answers[2] );
		self::assertSame( [ 'full' ], array_values( array_unique( $answers ) ) );
		self::assertFalse( $this->store->reservations( 1 )[4]->held );
		self::assertSame( [ 1 ], array_values( $this->service()->upcoming( 4 ) ) );
	}

	/** Whoever comes first, the paid order ends with a place and is never left without one. */
	public function test_paying_the_earlier_order_while_a_new_one_is_placed_never_loses_the_paid_place(): void {
		$this->store->save( new PickupSchedule( 4, daily_capacity: 1, preparation_days: 1, booking_window_days: 1 ) );
		for ( $round = 0; $round < 6; ++$round ) {
			[ $earlier, $new ] = [ 10 * $round + 1, 10 * $round + 2 ];
			$this->service()->secure( $earlier, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
			$start   = microtime( true ) + 0.4;
			$answers = $this->answers( [ $earlier => $this->customer( $earlier, $start, 'pay' ), $new => $this->customer( $new, $start, (string) $earlier ) ] );

			$paid = $this->store->reservations( $earlier )[4];
			self::assertSame( [ 'paid', true, null ], [ $answers[ $earlier ], $paid->held, $paid->held_until ] );
			self::assertSame( 'full' !== $answers[ $new ], isset( $this->store->reservations( $new )[4] ) );
			$this->service()->release( $earlier );
			$this->service()->release( $new );
		}
	}

	public function test_holds_end_and_paid_or_released_places_are_counted_correctly(): void {
		$now = new \DateTimeImmutable( '2026-12-01 10:00:00', new \DateTimeZone( 'UTC' ) );
		$this->store->save( new PickupSchedule( 4, daily_capacity: 1, preparation_days: 0, booking_window_days: 1 ) );
		$this->service( $now )->secure( 1, [ 4 ], [], $now->modify( '+60 minutes' ) );
		$this->service( $now )->secure( 2, [ 4 ], [], $now->modify( '+60 minutes' ) );
		self::assertFalse( $this->service( $now )->availability( 4 )->can_choose() );
		$this->service( $now )->confirm( 1 );

		$later = $now->modify( '+61 minutes' );
		self::assertSame( [ '2026-12-01' => 1 ], $this->service( $later )->upcoming( 4 ) );
		self::assertSame( '2026-12-02', $this->service( $later )->availability( 4 )->day->date );
		$this->service( $later )->release( 1 );
		self::assertSame( '2026-12-01', $this->service( $later )->availability( 4 )->day->date );
		self::assertFalse( $this->store->reservations( 1 )[4]->held );
	}

	public function test_a_failed_write_undoes_the_whole_order(): void {
		$this->store->save( new PickupSchedule( 4, preparation_days: 0 ) );
		try {
			$this->store->locked(
				[ 4 ],
				function (): void {
					$this->store->hold( new PickupReservation( 1, 4, '2026-12-01' ) );
					throw new \LogicException( 'stop' );
				}
			);
			self::fail( 'The error should have been passed on.' );
		} catch ( \LogicException ) {
			self::assertSame( [], $this->store->reservations( 1 ) );
		}
	}

	public function test_a_missing_table_is_an_error_not_an_empty_answer(): void {
		$this->drop();
		$this->expectExceptionMessage( 'Pickup schedules could not be read.' );
		$this->store->schedules();
	}
}
