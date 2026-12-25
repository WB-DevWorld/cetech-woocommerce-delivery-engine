<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\Report\DeliveryReportSource;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

/**
 * Reads orders straight from the tables, because loading thousands of WooCommerce orders one by one
 * takes minutes. One query for each method, for both ways WooCommerce can store orders.
 */
final class WpdbDeliveryReportSource implements DeliveryReportSource {

	private const DRAFTS = "'trash', 'auto-draft', 'draft', 'checkout-draft', 'wc-checkout-draft'";

	/** @param bool|null $order_tables Only for tests; null asks WooCommerce which storage it uses. */
	public function __construct( private readonly ?bool $order_tables = null ) {
	}

	public function orders( string $from, string $until, int $limit ): array {
		$t     = $this->tables();
		$money = $this->money( 'o' );
		$sql   = "SELECT {$money['select']}, o.`{$t['created']}` AS created, fs.meta_value AS fee_status, pr.meta_value AS promise
			FROM `{$t['orders']}` o {$money['joins']}
			LEFT JOIN `{$t['meta']}` fs ON fs.`{$t['owner']}` = o.`{$t['id']}` AND fs.meta_key = %s
			LEFT JOIN `{$t['meta']}` pr ON pr.`{$t['owner']}` = o.`{$t['id']}` AND pr.meta_key = %s
			WHERE {$this->placed( 'o' )} ORDER BY o.`{$t['id']}` LIMIT %d";

		return $this->rows( $sql, FeeArrangementStore::META_STATUS, FrozenOrderPromiseReader::META_KEY, $from, $until, FeeArrangementStore::META_FOR_ORDER, $limit );
	}

	public function choices( string $from, string $until ): array {
		global $wpdb;

		$t     = $this->tables();
		$sql   = "SELECT i.order_id, MAX( m.meta_value LIKE %s ) AS delivery, MAX( m.meta_value LIKE %s ) AS pickup
			FROM `{$t['orders']}` o
			INNER JOIN `{$wpdb->prefix}woocommerce_order_items` i ON i.order_id = o.`{$t['id']}`
			INNER JOIN `{$wpdb->prefix}woocommerce_order_itemmeta` m ON m.order_item_id = i.order_item_id AND m.meta_key = %s
			WHERE {$this->placed( 'o' )} GROUP BY i.order_id";
		$found = [];

		foreach ( $this->rows( $sql, $this->choice( FulfilmentChoice::Delivery ), $this->choice( FulfilmentChoice::StorePickup ), OrderDeliverySnapshot::META_LINE_SNAPSHOT, $from, $until, FeeArrangementStore::META_FOR_ORDER ) as $row ) {
			$found[ (int) $row['order_id'] ] = [ 'delivery' => 1 === (int) $row['delivery'], 'pickup' => 1 === (int) $row['pickup'] ];
		}

		return $found;
	}

	public function fee_orders( string $from, string $until ): array {
		$t     = $this->tables();
		$money = $this->money( 'f' );
		$sql   = "SELECT {$money['select']}, o.`{$t['id']}` AS main_id FROM {$this->fees_of_placed_orders()} {$money['joins']} WHERE {$this->placed( 'o' )}";

		return $this->rows( $sql, FeeArrangementStore::META_FOR_ORDER, $from, $until, FeeArrangementStore::META_FOR_ORDER );
	}

	public function refunds( string $from, string $until ): array {
		global $wpdb;

		$t      = $this->tables();
		$money  = $this->money( 'r' );
		$named  = "EXISTS ( SELECT 1 FROM `{$wpdb->prefix}woocommerce_order_items` i WHERE i.order_id = r.`{$t['id']}` ) AS named";
		$select = "SELECT {$money['select']}, r.`{$t['parent']}` AS order_id, {$named}";
		$refund = "`{$t['orders']}` r ON r.`{$t['type']}` = 'shop_order_refund' AND r.`{$t['parent']}`";
		$sql    = "( {$select} FROM `{$t['orders']}` o INNER JOIN {$refund} = o.`{$t['id']}` {$money['joins']} WHERE {$this->placed( 'o' )} )
			UNION ALL ( {$select} FROM {$this->fees_of_placed_orders()} INNER JOIN {$refund} = f.`{$t['id']}` {$money['joins']} WHERE {$this->placed( 'o' )} )";
		$found  = [];

		foreach ( $this->rows( $sql, $from, $until, FeeArrangementStore::META_FOR_ORDER, FeeArrangementStore::META_FOR_ORDER, $from, $until, FeeArrangementStore::META_FOR_ORDER ) as $row ) {
			$found[ (int) $row['id'] ] = $row;
		}

		return array_values( $found );
	}

	public function deliveries( string $from, string $until ): array {
		$sql = "SELECT s.id, s.order_id, s.delivery_group_id, s.status, s.delivered_at FROM {$this->shipments_of_placed_orders()}
			WHERE {$this->placed( 'o' )} AND s.fulfilment_choice <> %s ORDER BY s.id";

		return $this->rows( $sql, $from, $until, FeeArrangementStore::META_FOR_ORDER, FulfilmentChoice::StorePickup->value );
	}

	public function history( string $from, string $until ): array {
		$events = TableNames::for( ShipmentSchema::EVENTS_SUFFIX );
		$failed = "'" . ShipmentStatus::FailedAttempt->value . "', '" . ShipmentStatus::ReturnedToStore->value . "'";
		$sent   = "'" . ShipmentStatus::Dispatched->value . "', '" . ShipmentStatus::InTransit->value . "', '" . ShipmentStatus::OutForDelivery->value . "'";
		$sql    = "SELECT e.shipment_id,
				SUM( e.to_status IN ( {$failed} ) ) - SUM( COALESCE( e.from_status, '' ) IN ( {$failed} ) AND COALESCE( e.public_note, '' ) = %s ) AS failed,
				SUM( e.to_status IN ( {$sent} ) ) AS sent,
				MAX( CASE WHEN e.to_status = %s THEN e.event_at END ) AS delivered_at
			FROM {$this->shipments_of_placed_orders()} INNER JOIN `{$events}` e ON e.shipment_id = s.id
			WHERE {$this->placed( 'o' )} AND s.fulfilment_choice <> %s AND e.event_type = %s AND e.to_status IS NOT NULL GROUP BY e.shipment_id";
		$found  = [];

		foreach ( $this->rows( $sql, ShipmentStatusService::CORRECTION_MARKER, ShipmentStatus::Delivered->value, $from, $until, FeeArrangementStore::META_FOR_ORDER, FulfilmentChoice::StorePickup->value, ShipmentEventType::StatusChanged->value ) as $row ) {
			$found[ (int) $row['shipment_id'] ] = [ 'failed' => (int) $row['failed'], 'sent' => (int) $row['sent'], 'delivered_at' => $row['delivered_at'] ];
		}

		return $found;
	}

	/** Values: the two times, and the key that marks a delivery fee order. */
	private function placed( string $order ): string {
		$t = $this->tables();

		return "{$order}.`{$t['type']}` = 'shop_order' AND {$order}.`{$t['status']}` NOT IN ( " . self::DRAFTS . " )
			AND {$order}.`{$t['created']}` >= %s AND {$order}.`{$t['created']}` < %s
			AND NOT EXISTS ( SELECT 1 FROM `{$t['meta']}` x WHERE x.`{$t['owner']}` = {$order}.`{$t['id']}` AND x.meta_key = %s )";
	}

	/** Value: the key that marks a delivery fee order. */
	private function fees_of_placed_orders(): string {
		$t = $this->tables();

		return "`{$t['meta']}` fm
			INNER JOIN `{$t['orders']}` f ON fm.meta_key = %s AND f.`{$t['id']}` = fm.`{$t['owner']}` AND f.`{$t['type']}` = 'shop_order'
			INNER JOIN `{$t['orders']}` o ON o.`{$t['id']}` = CAST( fm.meta_value AS UNSIGNED )";
	}

	private function shipments_of_placed_orders(): string {
		$t         = $this->tables();
		$shipments = TableNames::for( ShipmentSchema::SHIPMENTS_SUFFIX );

		return "`{$t['orders']}` o INNER JOIN `{$shipments}` s ON s.order_id = o.`{$t['id']}`";
	}

	/** The choice as it stands in the JSON stored with each product of an order. */
	private function choice( FulfilmentChoice $choice ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( '"fulfilment_choice":"' . $choice->value . '"' ) . '%';
	}

	/** @return array<string, string> Table and column names of the storage that WooCommerce uses. */
	private function tables(): array {
		global $wpdb;

		return $this->uses_order_tables()
			? [ 'orders' => $wpdb->prefix . 'wc_orders', 'id' => 'id', 'type' => 'type', 'status' => 'status', 'created' => 'date_created_gmt', 'parent' => 'parent_order_id', 'meta' => $wpdb->prefix . 'wc_orders_meta', 'owner' => 'order_id' ]
			: [ 'orders' => $wpdb->prefix . 'posts', 'id' => 'ID', 'type' => 'post_type', 'status' => 'post_status', 'created' => 'post_date_gmt', 'parent' => 'post_parent', 'meta' => $wpdb->prefix . 'postmeta', 'owner' => 'post_id' ];
	}

	/** @return array{select: string, joins: string} */
	private function money( string $order ): array {
		global $wpdb;

		if ( $this->uses_order_tables() ) {
			return [
				'select' => "{$order}.id AS id, {$order}.status AS status, {$order}.currency AS currency, {$order}.total_amount AS total, od.shipping_total_amount AS shipping, od.shipping_tax_amount AS shipping_tax, ( od.date_paid_gmt IS NOT NULL ) AS paid",
				'joins'  => "LEFT JOIN `{$wpdb->prefix}wc_order_operational_data` od ON od.order_id = {$order}.id",
			];
		}

		$select = "{$order}.ID AS id, {$order}.post_status AS status";
		$joins  = '';

		foreach ( [ 'currency' => '_order_currency', 'total' => '_order_total', 'shipping' => '_order_shipping', 'shipping_tax' => '_order_shipping_tax', 'paid' => '_date_paid' ] as $name => $key ) {
			$select .= ', ' . ( 'paid' === $name ? "( COALESCE( m_paid.meta_value, '' ) <> '' )" : "m_{$name}.meta_value" ) . " AS {$name}";
			$joins  .= " LEFT JOIN `{$wpdb->prefix}postmeta` m_{$name} ON m_{$name}.post_id = {$order}.ID AND m_{$name}.meta_key = '{$key}'";
		}

		return [ 'select' => $select, 'joins' => $joins ];
	}

	private function uses_order_tables(): bool {
		return $this->order_tables ?? ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $sql, string|int ...$values ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$values ), ARRAY_A );

		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			// Without this a broken read would look like a period without orders.
			throw new \RuntimeException( 'The delivery report could not read the database.' );
		}

		return array_map(
			static function ( array $row ): array {
				if ( isset( $row['status'] ) && str_starts_with( (string) $row['status'], 'wc-' ) ) {
					$row['status'] = substr( (string) $row['status'], 3 );
				}
				return $row;
			},
			array_values( array_filter( $rows, 'is_array' ) )
		);
	}
}
