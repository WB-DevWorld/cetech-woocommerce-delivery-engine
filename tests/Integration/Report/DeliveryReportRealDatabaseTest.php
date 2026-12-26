<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\Report;

use CetechDeliveryEngine\Application\Order\PromiseOrderFreezeSnapshot;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Application\Report\DeliveryReportService;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;
use CetechDeliveryEngine\Infrastructure\Persistence\ShipmentSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDeliveryReportSource;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * The delivery report against a hand count, for both ways WooCommerce stores orders. The expected
 * figures were added up from the list in fill(), not taken from the code.
 *
 * @group delivery-report-real-db
 */
final class DeliveryReportRealDatabaseTest extends TestCase {

	private const PREFIX = 'report_';
	private const ZONE   = 'Africa/Nairobi';

	private RealMysqliWpdb $wpdb;

	private bool $order_tables = true;

	private int $next = 0;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb      = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->next      = 1000;
		$this->drop();
		$meta = 'meta_id bigint AUTO_INCREMENT PRIMARY KEY, meta_key varchar(255), meta_value longtext, KEY meta_key (meta_key(191))';
		foreach ( [
			'wc_orders'                       => 'id bigint PRIMARY KEY, type varchar(20), status varchar(20), currency varchar(10), total_amount decimal(26,8), parent_order_id bigint, date_created_gmt datetime',
			'wc_order_operational_data'       => 'order_id bigint PRIMARY KEY, shipping_total_amount decimal(26,8), shipping_tax_amount decimal(26,8), date_paid_gmt datetime',
			'wc_orders_meta'                  => "order_id bigint, KEY order_id (order_id), {$meta}",
			'posts'                           => 'ID bigint PRIMARY KEY, post_type varchar(20), post_status varchar(20), post_parent bigint, post_date_gmt datetime',
			'postmeta'                        => "post_id bigint, KEY post_id (post_id), {$meta}",
			'woocommerce_order_items'         => 'order_item_id bigint PRIMARY KEY, order_id bigint, KEY order_id (order_id)',
			'woocommerce_order_itemmeta'      => "order_item_id bigint, KEY order_item_id (order_item_id), {$meta}",
		] as $name => $columns ) {
			self::assertNotFalse( $this->wpdb->query( 'CREATE TABLE `' . self::PREFIX . $name . "` ({$columns}) ENGINE=InnoDB" ), $this->wpdb->last_error );
		}
		foreach ( ShipmentSchema::create_table_statements( $this->wpdb->get_charset_collate(), self::PREFIX . 'delivery_engine_' ) as $sql ) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function drop(): void {
		foreach ( [ 'wc_orders', 'wc_order_operational_data', 'wc_orders_meta', 'posts', 'postmeta', 'woocommerce_order_items', 'woocommerce_order_itemmeta', 'delivery_engine_shipments', 'delivery_engine_shipment_items', 'delivery_engine_shipment_events' ] as $name ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS `' . self::PREFIX . $name . '`' );
		}
	}

	public function test_the_figures_equal_a_hand_count_with_order_tables(): void {
		$this->compare_with_the_hand_count( true );
	}

	public function test_the_figures_equal_a_hand_count_with_orders_kept_as_posts(): void {
		$this->compare_with_the_hand_count( false );
	}

	public function test_more_orders_need_no_more_reads(): void {
		$this->fill( true );
		$few = $this->reads();
		$this->wpdb->query( 'INSERT INTO `report_wc_orders` SELECT id + 5000, type, status, currency, total_amount, parent_order_id, date_created_gmt FROM `report_wc_orders`' );
		self::assertSame( [ $few, 6 ], [ $this->reads(), $few ] );
	}

	public function test_a_broken_read_is_an_error_and_not_a_period_without_orders(): void {
		$this->fill( true );
		$this->wpdb->query( 'DROP TABLE `report_wc_order_operational_data`' );
		$this->expectException( \Throwable::class );
		$this->report();
	}

	private function compare_with_the_hand_count( bool $order_tables ): void {
		$this->fill( $order_tables );
		$report = $this->report();

		self::assertSame( [ 11, 1, 1, 1 ], [ $report->orders(), $report->waiting_for_payment, $report->payment_failed, $report->cancelled_orders ] );
		self::assertSame( [ 10, 2, 1, 1 ], [ $report->with_delivery, $report->with_pickup, $report->without_shipment, $report->fee_not_agreed ] );
		self::assertSame( 0, $report->with_neither, 'Every order here has a choice.' );
		self::assertSame( [ 1, 1, 1 ], [ count( $report->overdue_orders ), count( $report->orders_without_shipment ), count( $report->orders_without_fee ) ], 'The orders behind each open point are named.' );
		self::assertSame(
			[ 'on_time' => 3, 'late' => 3, 'overdue' => 1, 'not_due' => 1, 'no_day' => 1, 'day_unknown' => 0, 'cancelled' => 1 ],
			$report->timing
		);
		self::assertSame( [ 4, 7 ], [ $report->late(), $report->judged() ] );
		self::assertSame( [ 2, 8, 1 ], [ $report->failed, $report->sent, $report->failed_then_delivered ] );

		self::assertSame( [ 'GHS', 'USD' ], array_keys( $report->money ) );
		$cedis = $report->money['GHS'];
		self::assertEqualsWithDelta( [ 360.0, 7.5, 120.0, 70.0, 410.0, 57.5, 30.0 ], [ $cedis->charged, $cedis->income_tax(), $cedis->fees, $cedis->given_back, $cedis->income(), $cedis->not_paid, $cedis->unclear_refunds ], 0.001 );
		self::assertEqualsWithDelta( 10.0, $report->money['USD']->income(), 0.001 );
		self::assertSame( [ 4, 2 ], [ array_sum( array_column( $report->lines, 'late' ) ), array_sum( array_column( $report->lines, 'failed' ) ) ], 'The rows for each order add up to the same.' );
	}

	/** November 2026 in Nairobi, which is three hours ahead of the stored times. Today is 25 December. */
	private function fill( bool $order_tables ): void {
		$this->order_tables = $order_tables;
		$out                = [ 'dispatched', 'out_for_delivery' ];

		// In the period only by the shop's clock: 1 November 00:30. Delivered on the promised day at 23:30.
		$this->shipment( $this->order( '2026-10-31 21:30', 50, tax: 7.5, promised: [ 'a' => '2026-11-03' ] ), 'a', 'delivered', $out, '2026-11-03 20:30:00' );
		// Late by an hour: 01:00 on the next day.
		$this->shipment( $this->order( '2026-11-05 06:00', 80, promised: [ 'a' => '2026-11-05' ] ), 'a', 'delivered', $out, '2026-11-05 22:00:00' );
		// Two failed attempts, then late.
		$this->shipment( $this->order( '2026-11-10 06:00', 50, promised: [ 'a' => '2026-11-11' ] ), 'a', 'delivered', [ ...$out, 'failed_attempt', 'out_for_delivery', 'failed_attempt' ], '2026-11-13 07:00:00' );
		// Back in the store, so failed and late.
		$this->shipment( $this->order( '2026-11-12 06:00', 50, promised: [ 'a' => '2026-11-13' ] ), 'a', 'returned_to_store', [ ...$out, 'failed_attempt', 'returned_to_store' ] );
		// Cash on delivery, not paid, no shipment. Its fee after the order is not agreed either.
		$this->meta( $this->order( '2026-11-15 06:00', 50, tax: 7.5, paid: false, promised: [ 'a' => '2026-11-16' ] ), '_cetech_de_fee_status', 'offered' );
		// Pickup only.
		$this->order( '2026-11-16 06:00', 0, choices: [ 'store_pickup' ] );
		// Left out: not paid, failed, cancelled, in the bin, and one minute after the period.
		$this->order( '2026-11-17 06:00', 50, 'pending', paid: false );
		$this->order( '2026-11-17 06:00', 50, 'failed', paid: false );
		$this->shipment( $this->order( '2026-11-17 06:00', 50, 'cancelled', promised: [ 'a' => '2026-11-18' ] ), 'a', 'dispatched', $out );
		$this->order( '2026-11-17 06:00', 50, 'trash' );
		$this->order( '2026-11-30 21:01', 50 );
		// Refunded as a whole, without saying what for. Delivered on time before that. An old version kept the time in the history only.
		$whole = $this->order( '2026-11-19 06:00', 50, 'refunded', promised: [ 'a' => '2026-11-21' ] );
		$this->shipment( $whole, 'a', 'delivered', [ ...$out, 'delivered' ] );
		$this->refund( $whole, 150, 0, false );
		// 20 of the delivery money given back, and 30 without a reason. The failure was a mistake and was corrected. No promised day.
		$part = $this->order( '2026-11-20 06:00', 50 );
		$this->shipment( $part, 'a', 'delivered', [ ...$out, 'failed_attempt', '!out_for_delivery' ], '2026-11-24 07:00:00' );
		$this->refund( $part, 20, 20, true );
		$this->refund( $part, 30, 0, false );
		// A fee agreed and paid after the order. The fee order is not an order of its own. Not due yet.
		$later = $this->order( '2026-11-22 06:00', 0, promised: [ 'a' => '2026-12-31' ] );
		$this->shipment( $later, 'a', 'awaiting_fulfilment', [] );
		$this->meta( $this->order( '2026-11-23 06:00', 120, choices: [] ), '_cetech_de_fee_for_order', (string) $later );
		// Another currency, late.
		$this->shipment( $this->order( '2026-11-25 06:00', 10, currency: 'USD', promised: [ 'a' => '2026-11-26' ] ), 'a', 'delivered', $out, '2026-11-28 07:00:00' );
		// Two deliveries and a pickup in one order: one on time, one cancelled before it left.
		$both = $this->order( '2026-11-30 20:59', 30, choices: [ 'delivery', 'store_pickup' ], promised: [ 'a' => '2026-12-02', 'b' => '2026-12-02' ] );
		$this->shipment( $both, 'a', 'delivered', $out, '2026-12-02 07:00:00' );
		$this->shipment( $both, 'b', 'cancelled', [] );
		$this->shipment( $both, 'p', 'collected', [ 'collected' ], choice: 'store_pickup' );
	}

	private function report(): DeliveryReport {
		$zone    = new \DateTimeZone( self::ZONE );
		$service = new DeliveryReportService( new WpdbDeliveryReportSource( $this->order_tables ), static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-12-25 12:00', $zone ) );
		$period  = ReportPeriod::between( '2026-11-01', '2026-11-30', $zone );
		self::assertNotNull( $period );

		return $service->report( $period );
	}

	private function reads(): int {
		$this->wpdb->clear_sql_log();
		$this->report();

		return count( $this->wpdb->sql_log );
	}

	/**
	 * @param list<string>          $choices
	 * @param array<string, string> $promised Delivery group => last promised day.
	 */
	private function order( string $utc, float $shipping, string $status = 'completed', float $tax = 0, bool $paid = true, string $currency = 'GHS', array $choices = [ 'delivery' ], array $promised = [] ): int {
		$id = $this->store( 'shop_order', in_array( $status, [ 'trash' ], true ) ? $status : 'wc-' . $status, $utc . ':00', 0, $currency, 100 + $shipping + $tax, $shipping, $tax, $paid ? $utc . ':00' : null );
		foreach ( $choices as $choice ) {
			$this->insert( 'woocommerce_order_items', [ 'order_item_id' => ++$this->next, 'order_id' => $id ] );
			$this->insert( 'woocommerce_order_itemmeta', [ 'order_item_id' => $this->next, 'meta_key' => '_cetech_de_delivery_snapshot', 'meta_value' => (string) json_encode( [ 'fulfilment_availability' => 'in_store', 'fulfilment_choice' => $choice ] ) ] );
		}
		$this->meta( $id, '_cetech_de_promise_snapshot', PromiseOrderFreezeSnapshot::encode( array_map( static fn ( string $day ): PromiseDisplay => PromiseDisplay::window( $day, $day, self::ZONE, 'rule:1' ), $promised ), 'test' ) );

		return $id;
	}

	private function refund( int $order, float $amount, float $shipping, bool $named ): void {
		$id = $this->store( 'shop_order_refund', 'wc-completed', '2026-12-01 06:00:00', $order, 'GHS', -$amount, -$shipping, 0, null );
		if ( $named ) {
			$this->insert( 'woocommerce_order_items', [ 'order_item_id' => ++$this->next, 'order_id' => $id ] );
		}
	}

	private function store( string $type, string $status, string $utc, int $parent, string $currency, float $total, float $shipping, float $tax, ?string $paid ): int {
		$id = ++$this->next;
		if ( $this->order_tables ) {
			$this->insert( 'wc_orders', [ 'id' => $id, 'type' => $type, 'status' => $status, 'currency' => $currency, 'total_amount' => $total, 'parent_order_id' => $parent, 'date_created_gmt' => $utc ] );
			$this->insert( 'wc_order_operational_data', [ 'order_id' => $id, 'shipping_total_amount' => $shipping, 'shipping_tax_amount' => $tax, 'date_paid_gmt' => $paid ] );
			return $id;
		}
		$this->insert( 'posts', [ 'ID' => $id, 'post_type' => $type, 'post_status' => $status, 'post_parent' => $parent, 'post_date_gmt' => $utc ] );
		foreach ( [ '_order_currency' => $currency, '_order_total' => $total, '_order_shipping' => $shipping, '_order_shipping_tax' => $tax, '_date_paid' => null === $paid ? '' : (string) strtotime( $paid . ' UTC' ) ] as $key => $value ) {
			$this->meta( $id, $key, (string) $value );
		}

		return $id;
	}

	private function meta( int $order, string $key, string $value ): void {
		$this->insert( $this->order_tables ? 'wc_orders_meta' : 'postmeta', [ $this->order_tables ? 'order_id' : 'post_id' => $order, 'meta_key' => $key, 'meta_value' => $value ] );
	}

	/** @param list<string> $history Statuses it went to. "!" marks a correction. */
	private function shipment( int $order, string $group, string $status, array $history, ?string $delivered_at = null, string $choice = 'delivery' ): void {
		$id = ++$this->next;
		$this->insert( 'delivery_engine_shipments', [ 'id' => $id, 'order_id' => $order, 'shipment_number' => "{$order}-{$group}", 'idempotency_key' => "{$order}|{$group}", 'delivery_group_id' => $group, 'status' => $status, 'fulfilment_choice' => $choice, 'delivered_at' => $delivered_at ] );
		$from = 'processing';
		foreach ( $history as $to ) {
			$corrected = str_starts_with( $to, '!' );
			$to        = ltrim( $to, '!' );
			$this->insert( 'delivery_engine_shipment_events', [ 'shipment_id' => $id, 'event_type' => 'status_changed', 'from_status' => $from, 'to_status' => $to, 'public_note' => $corrected ? 'correction' : null, 'source' => 'staff', 'event_at' => '2026-11-21 07:00:00' ] );
			$from = $to;
		}
	}

	/** @param array<string, mixed> $row */
	private function insert( string $table, array $row ): void {
		self::assertNotFalse( $this->wpdb->insert( self::PREFIX . $table, $row ), $this->wpdb->last_error );
	}
}
