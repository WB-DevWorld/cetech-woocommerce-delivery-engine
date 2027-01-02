<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;

/**
 * Keeps the plugin's private order fields out of WooCommerce's own order and refund answers.
 *
 * WooCommerce returns every order and line field in `meta_data`, hidden ones too, and sends the same
 * answer in its order webhooks. The Commerce Bridge reads a few of ours there, so orders on
 * `wc/v3` keep those fields, and the three delivery records keep only the members listed here.
 * Every other field of ours is left out, a new one included. Refunds and `wc/v4` have no reader of
 * ours, so they keep none.
 *
 * A client may send a whole order back. The shortened records must then not replace the stored ones,
 * so a change to any of them through WooCommerce's order API is undone before it is saved.
 *
 * Not behind a switch: WooCommerce answers whether or not our own API is on.
 */
final class WooCommerceOrderPrivateFields {

	/** Order fields the Commerce Bridge reads as they are. */
	private const KEPT = [
		OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION,
		OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION,
		ShipmentCreationFailureStore::STATE_META,
		ShipmentCreationFailureStore::ERROR_META,
		ShipmentCreationFailureStore::ATTEMPTED_META,
		CodAwaitingShipmentStore::STATE_META,
	];

	/** Members kept in each delivery record. `true` keeps the value, a list keeps members of it. */
	private const RECORDS = [
		OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT => [
			'snapshot_version'              => true,
			'shipping_method_id'            => true,
			'shipping_method_label'         => true,
			'package_total_delivery_amount' => true,
			'currency_code'                 => true,
			'destination_zone_id'           => true,
			'quote_status'                  => true,
			'snapshotted_at'                => true,
		],
		OrderDeliverySnapshot::META_LINE_SNAPSHOT        => [
			'snapshot_version'                  => true,
			'fulfilment_availability'           => true,
			'fulfilment_choice'                 => true,
			'delivery_offer_public_label'       => true,
			'delivery_offer_public_description' => true,
			'estimate_text'                     => true,
			'destination_zone_id'               => true,
			'quantity'                          => true,
			'currency_code'                     => true,
			'quoted_amount'                     => true,
			'quote_status'                      => true,
			'snapshotted_at'                    => true,
			'pickup_location_label'             => true,
			'pickup_address'                    => true,
			'pickup_instructions'               => true,
			'matching_location'                 => [
				'country' => true,
				'state'   => true,
				'city'    => true,
			],
		],
		// ERPNext reads this one. If the shape given here ever changes, the number in "format" goes up.
		FrozenOrderPromiseReader::META_KEY               => [
			'format' => true,
		],
	];

	/**
	 * The promised days of one delivery. Its key and rule name internal ids and stay out.
	 * ERPNext reads them: if this list or the shape around it changes, the number in "format" goes up.
	 */
	private const PROMISE_MEMBERS = [
		'from'     => true,
		'to'       => true,
		'timezone' => true,
	];

	private const GROUP_MEMBERS = [
		'shipping_method_id'            => true,
		'shipping_method_label'         => true,
		'package_total_delivery_amount' => true,
		'fulfilment_choice'             => true,
		'is_pickup'                     => true,
		'display_index'                 => true,
	];

	private const LINES = [ 'line_items', 'shipping_lines', 'tax_lines', 'fee_lines', 'coupon_lines' ];

	/** After other plugins have added to the answer. */
	private const PRIORITY = 1000;

	public function register(): void {
		add_filter( 'woocommerce_rest_prepare_shop_order_object', [ $this, 'filter_order' ], self::PRIORITY );
		foreach ( [ 'woocommerce_rest_prepare_shop_order_refund_object', 'woocommerce_rest_api_v4_orders_item_response', 'woocommerce_rest_api_v4_refunds_item_response' ] as $hook ) {
			add_filter( $hook, [ $this, 'filter_without_exceptions' ], self::PRIORITY );
		}
		add_action( 'woocommerce_rest_set_order_item', [ $this, 'keep_stored_records' ], self::PRIORITY );
		add_filter( 'woocommerce_rest_pre_insert_shop_order_object', [ $this, 'keep_stored_records' ], self::PRIORITY );
	}

	public function filter_order( mixed $response ): mixed {
		return $this->filter( $response, true );
	}

	public function filter_without_exceptions( mixed $response ): mixed {
		return $this->filter( $response, false );
	}

	/**
	 * Puts back the stored value of a delivery record that a REST request is about to change.
	 * WooCommerce saves only entries that differ from their stored value.
	 */
	public function keep_stored_records( mixed $object ): mixed {
		if ( ! is_object( $object ) || ! method_exists( $object, 'get_meta_data' ) ) {
			return $object;
		}
		foreach ( $object->get_meta_data() as $meta ) {
			if ( ! is_object( $meta ) || ! method_exists( $meta, 'get_changes' ) || ! method_exists( $meta, 'get_data' ) || [] === $meta->get_changes() ) {
				continue;
			}
			$stored = $meta->get_data();
			if ( ! empty( $stored['id'] ) && isset( self::RECORDS[ (string) ( $stored['key'] ?? '' ) ] ) ) {
				$meta->key   = $stored['key'];
				$meta->value = $stored['value'];
			}
		}

		return $object;
	}

	private function filter( mixed $response, bool $for_bridge ): mixed {
		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		if ( is_array( $data['meta_data'] ?? null ) ) {
			$data['meta_data'] = self::rows( $data['meta_data'], $for_bridge );
		}
		foreach ( self::LINES as $group ) {
			if ( ! is_array( $data[ $group ] ?? null ) ) {
				continue;
			}
			foreach ( $data[ $group ] as $index => $line ) {
				if ( is_array( $line ) && is_array( $line['meta_data'] ?? null ) ) {
					$data[ $group ][ $index ]['meta_data'] = self::rows( $line['meta_data'], $for_bridge );
				}
			}
		}
		$response->set_data( $data );

		return $response;
	}

	/**
	 * @param array<mixed> $rows WooCommerce gives order fields as WC_Meta_Data and line fields as arrays.
	 *
	 * @return list<mixed>
	 */
	private static function rows( array $rows, bool $for_bridge ): array {
		$out = [];
		foreach ( $rows as $row ) {
			$entry = is_object( $row ) && method_exists( $row, 'get_data' ) ? $row->get_data() : (array) $row;
			$key   = strtolower( (string) ( $entry['key'] ?? '' ) );
			if ( ! str_starts_with( ltrim( $key, '_' ), 'cetech_de_' ) ) {
				$out[] = $row;
				continue;
			}
			if ( ! $for_bridge ) {
				continue;
			}
			if ( isset( self::RECORDS[ $key ] ) ) {
				$record = self::record( $key, $entry['value'] ?? null );
				if ( null === $record ) {
					continue;
				}
				$entry['value'] = $record;
				if ( array_key_exists( 'display_value', $entry ) ) {
					$entry['display_value'] = $record;
				}
				$out[] = $entry;
			} elseif ( in_array( $key, self::KEPT, true ) ) {
				$out[] = $row;
			}
		}

		return $out;
	}

	/** Null when the stored text cannot be read: it is then left out, never passed on whole. */
	private static function record( string $key, mixed $value ): ?string {
		$record = is_string( $value ) ? json_decode( $value, true ) : null;
		if ( ! is_array( $record ) ) {
			return null;
		}
		$kept = self::members( $record, self::RECORDS[ $key ] );
		if ( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT === $key ) {
			$groups         = is_array( $record['groups'] ?? null ) ? $record['groups'] : [];
			$kept['groups'] = array_map( static fn ( array $group ): array => self::members( $group, self::GROUP_MEMBERS ), array_values( array_filter( $groups, 'is_array' ) ) );
		}
		if ( FrozenOrderPromiseReader::META_KEY === $key ) {
			$kept['groups'] = [];
			foreach ( is_array( $record['groups'] ?? null ) ? $record['groups'] : [] as $id => $group ) {
				// The second part of the group's id says whether it is delivered or collected.
				$choice = explode( '|', (string) $id )[1] ?? '';
				if ( is_array( $group ) ) {
					$kept['groups'][] = [ 'fulfilment_choice' => in_array( $choice, [ 'delivery', 'store_pickup' ], true ) ? $choice : null ] + self::members( $group, self::PROMISE_MEMBERS );
				}
			}
		}
		$json = wp_json_encode( $kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		return is_string( $json ) ? $json : null;
	}

	/**
	 * @param array<mixed>        $values
	 * @param array<string, true|array<string, true>> $members
	 *
	 * @return array<string, mixed>
	 */
	private static function members( array $values, array $members ): array {
		$kept = [];
		foreach ( $members as $name => $inner ) {
			$value = $values[ $name ] ?? null;
			if ( is_array( $inner ) ) {
				$value = is_array( $value ) ? self::members( $value, $inner ) : null;
			} elseif ( is_array( $value ) ) {
				continue;
			}
			if ( array_key_exists( $name, $values ) ) {
				$kept[ $name ] = $value;
			}
		}

		return $kept;
	}
}
