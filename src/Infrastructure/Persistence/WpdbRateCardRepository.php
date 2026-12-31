<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\RateCardAmountFormatter;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;

/**
 * Rate card persistence for admin configuration only.
 *
 * Must not be read by customer-facing templates, cart/checkout flows,
 * WooCommerce shipping methods, REST/Store API responses, or emails.
 *
 * Every row carries its price rules under PriceRules::KEY: an empty array for none, false when they
 * cannot be read.
 */
final class WpdbRateCardRepository extends AbstractWpdbRepository implements RateCardRepositoryInterface {

	private RateCardPriceRuleStore $price_rules;

	public function __construct( ?RateCardPriceRuleStore $price_rules = null ) {
		$this->price_rules = $price_rules ?? new RateCardPriceRuleStore();
	}

	protected function table_suffix(): string {
		return 'rate_cards';
	}

	public function findById( int $id ): ?array {
		return $this->with_price_rules( $this->fetch_row_by_id( $id ) );
	}

	public function findByCode( string $code ): ?array {
		return $this->with_price_rules( $this->fetch_row_by_code( $code ) );
	}

	/**
	 * Saves the charge, and its price rules when $data carries PriceRules::KEY. Without that key the
	 * stored rules stay as they are.
	 */
	public function save( array $data ): int {
		if ( ! array_key_exists( PriceRules::KEY, $data ) ) {
			return $this->save_row( $data );
		}

		$id = isset( $data['id'] ) ? (int) $data['id'] : 0;

		if ( $data[ PriceRules::KEY ] === ( $id > 0 ? $this->price_rules->for_card( $id ) : [] ) ) {
			return $this->save_row( $data );
		}

		$rules = PriceRules::from_row( $data );
		$joins = $this->transaction_is_open();

		try {
			return self::run_shared_unit(
				function () use ( $data, $rules ): int {
					$saved = $this->save_row( $data );

					if ( $saved <= 0 || ! $this->price_rules->replace( $saved, $rules ) ) {
						throw new \RuntimeException( 'The Delivery Charge and its price rules could not be saved together.' );
					}

					return $saved;
				}
			);
		} catch ( \RuntimeException $exception ) {
			$this->price_rules->clear();

			// Whoever opened the transaction has to roll it back.
			if ( $joins ) {
				throw $exception;
			}

			return 0;
		}
	}

	/** @param array<string, mixed> $data */
	private function save_row( array $data ): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		$id  = isset( $data['id'] ) ? (int) $data['id'] : 0;

		$row = [
			'internal_code'        => (string) ( $data['internal_code'] ?? '' ),
			'delivery_offer_id'    => (int) ( $data['delivery_offer_id'] ?? 0 ),
			'destination_zone_id'  => (int) ( $data['destination_zone_id'] ?? 0 ),
			'logistics_profile_id' => $this->nullable_positive_int( $data['logistics_profile_id'] ?? null ),
			'supplier_id'          => $this->nullable_positive_int( $data['supplier_id'] ?? null ),
			'origin_id'            => $this->nullable_positive_int( $data['origin_id'] ?? null ),
			'charge_type'          => (string) ( $data['charge_type'] ?? '' ),
			'base_amount'          => RateCardAmountFormatter::format( $this->require_base_amount( $data ) ),
			'base_currency'        => strtoupper( trim( (string) ( $data['base_currency'] ?? '' ) ) ),
			'priority'             => (int) ( $data['priority'] ?? 100 ),
			'effective_from'       => $this->nullable_datetime( $data['effective_from'] ?? null ),
			'effective_to'         => $this->nullable_datetime( $data['effective_to'] ?? null ),
			'status'               => (string) ( $data['status'] ?? 'active' ),
			'updated_at'           => $now,
		];

		$formats = [ '%s', '%d', '%d', '%d', '%d', '%d', '%s', '%f', '%s', '%d', '%s', '%s', '%s', '%s' ];

		if ( $id > 0 ) {
			if ( ! $this->update_row( $id, $row, $formats ) ) {
				return 0;
			}

			return $id;
		}

		$row['created_at'] = $now;
		$insert_formats    = array_merge( $formats, [ '%s' ] );

		$insert_id = $this->insert_row( $row, $insert_formats );

		return $insert_id > 0 ? $insert_id : 0;
	}

	public function list( array $criteria = [] ): array {
		return array_map( [ $this, 'with_price_rules' ], $this->fetch_list( $criteria, (int) ( $criteria['limit'] ?? 500 ) ) );
	}

	public function softDelete( int $id ): bool {
		return $this->mark_inactive( $id );
	}

	public function hardDelete( int $id ): bool {
		return $this->delete_row_by_id( $id ) && ( [] === $this->price_rules->for_card( $id ) || $this->price_rules->replace( $id, PriceRules::none() ) );
	}

	public function count_all(): int {
		return parent::count_all();
	}

	public function countByDeliveryOfferId( int $delivery_offer_id ): int {
		return $this->count_where( 'delivery_offer_id', $delivery_offer_id );
	}

	public function countByDestinationZoneId( int $destination_zone_id ): int {
		return $this->count_where( 'destination_zone_id', $destination_zone_id );
	}

	public function countActiveByDestinationZoneId( int $destination_zone_id ): int {
		if ( $destination_zone_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = $this->table_name();
		$sql   = "SELECT COUNT(*) FROM `{$table}` WHERE destination_zone_id = %d AND status = %s";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $destination_zone_id, RecordStatus::Active->value ) );
	}

	public function listActiveByDestinationZoneId( int $destination_zone_id ): array {
		if ( $destination_zone_id <= 0 ) {
			return [];
		}
		global $wpdb;
		$table = $this->table_name();
		$sql   = "SELECT * FROM `{$table}` WHERE destination_zone_id = %d AND status = %s ORDER BY id ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $destination_zone_id, RecordStatus::Active->value ), ARRAY_A );

		return is_array( $rows ) ? array_map( [ $this, 'with_price_rules' ], $rows ) : [];
	}

	public function countActiveByDeliveryOfferId( int $delivery_offer_id ): int {
		if ( $delivery_offer_id <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = $this->table_name();
		$sql   = "SELECT COUNT(*) FROM `{$table}` WHERE delivery_offer_id = %d AND status = %s";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $delivery_offer_id, RecordStatus::Active->value ) );
	}

	public function countOrderSnapshotReferences( int $rate_card_id ): int {
		global $wpdb;

		if ( $rate_card_id <= 0 ) {
			return 0;
		}

		$patterns = [
			'%"rate_card_id":' . $rate_card_id . ',%',
			'%"rate_card_id":' . $rate_card_id . '}',
			'%"rate_card_id": ' . $rate_card_id . ',%',
			'%"rate_card_id": ' . $rate_card_id . '}',
		];

		// Line snapshots are order item meta (OrderDeliverySnapshotPersister), which WooCommerce keeps
		// in its own item meta table under both HPOS and posts storage. Counting wp_postmeta always
		// gave 0, so a rate card used by past orders could be deleted without a warning.
		$table = self::order_item_meta_table( $wpdb );
		$total = 0;

		foreach ( $patterns as $pattern ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM `{$table}` WHERE meta_key = %s AND meta_value LIKE %s",
					OrderDeliverySnapshot::META_LINE_SNAPSHOT,
					$pattern
				)
			);

			$total += $count;
		}

		return $total;
	}

	/** WooCommerce registers `$wpdb->order_itemmeta`; the prefixed default covers early or test loads. */
	private static function order_item_meta_table( object $wpdb ): string {
		$table = isset( $wpdb->order_itemmeta ) && is_string( $wpdb->order_itemmeta ) && '' !== $wpdb->order_itemmeta
			? $wpdb->order_itemmeta
			: ( is_string( $wpdb->prefix ?? null ) ? $wpdb->prefix : 'wp_' ) . 'woocommerce_order_itemmeta';

		return preg_replace( '/[^A-Za-z0-9_]/', '', $table ) ?? 'wp_woocommerce_order_itemmeta';
	}

	public function countByLogisticsProfileId( int $logistics_profile_id ): int {
		return $this->count_where( 'logistics_profile_id', $logistics_profile_id );
	}

	public function listActiveForQuoteMatch(
		int $delivery_offer_id,
		int $destination_zone_id,
		string $currency_code
	): array {
		global $wpdb;

		$table         = $this->table_name();
		$currency_code = strtoupper( trim( $currency_code ) );
		$sql           = "SELECT * FROM `{$table}` WHERE status = %s AND delivery_offer_id = %d AND destination_zone_id = %d AND base_currency = %s ORDER BY priority ASC, id ASC";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				$sql,
				RecordStatus::Active->value,
				$delivery_offer_id,
				$destination_zone_id,
				$currency_code
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( [ $this, 'with_price_rules' ], $rows ) : [];
	}

	public function page_after( int $after_id, int $limit = 100, array $criteria = [] ): array {
		return array_values( array_filter( array_map( [ $this, 'with_price_rules' ], parent::page_after( $after_id, $limit, $criteria ) ) ) );
	}

	/**
	 * @param array<string, mixed>|null $row
	 *
	 * @return array<string, mixed>|null
	 */
	private function with_price_rules( ?array $row ): ?array {
		return null === $row ? null : [ PriceRules::KEY => $this->price_rules->for_card( (int) ( $row['id'] ?? 0 ) ) ] + $row;
	}

	private function nullable_positive_int( mixed $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$int = (int) $value;

		return $int > 0 ? $int : null;
	}

	private function nullable_datetime( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		$string = trim( (string) $value );

		if ( '' === $string ) {
			return null;
		}

		$timestamp = strtotime( $string );

		if ( false === $timestamp ) {
			return null;
		}

		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function require_base_amount( array $data ): mixed {
		if ( ! array_key_exists( 'base_amount', $data ) ) {
			throw new \InvalidArgumentException( 'Rate card base_amount is required and must be numeric.' );
		}

		return $data['base_amount'];
	}
}
