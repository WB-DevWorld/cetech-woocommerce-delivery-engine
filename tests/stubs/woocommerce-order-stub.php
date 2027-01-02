<?php

declare(strict_types=1);

/**
 * Minimal WooCommerce order stubs for Stage 14C unit tests.
 */

if ( ! class_exists( 'WC_Order', false ) ) {
	class WC_Order {
		private array $data;

		/** @param int|array<string, mixed> $data */
		public function __construct( int|array $data = [] ) {
			if ( is_int( $data ) ) {
				$saved = $GLOBALS['cetech_de_test_persisted_wc_orders'][$data] ?? $GLOBALS['cetech_de_test_wc_orders'][$data] ?? null;
				$data = $saved instanceof self ? $saved->data : [ 'id' => 0 ];
				foreach ( [ 'items', 'shipping_items' ] as $type ) { if ( is_array( $data[$type] ?? null ) ) { $data[$type] = array_map( static fn( mixed $item ): mixed => is_object( $item ) ? clone $item : $item, $data[$type] ); } }
			}
			$this->data = $data;
			$this->data['meta']            = is_array( $this->data['meta'] ?? null ) ? $this->data['meta'] : [];
			$this->data['items']           = is_array( $this->data['items'] ?? null ) ? $this->data['items'] : [];
			$this->data['shipping_items']  = is_array( $this->data['shipping_items'] ?? null ) ? $this->data['shipping_items'] : [];
		}

		public function get_order_key(): string {
			return (string) ( $this->data['order_key'] ?? '' );
		}

		public function get_id(): int {
			return (int) ( $this->data['id'] ?? 0 );
		}

		public function get_order_number(): string {
			return (string) ( $this->data['order_number'] ?? $this->get_id() );
		}

		public function get_status(): string {
			return (string) ( $this->data['status'] ?? 'pending' );
		}

		/** @param string|list<string> $status */
		public function has_status( string|array $status ): bool {
			return in_array( $this->get_status(), (array) $status, true );
		}

		public function is_paid(): bool {
			return (bool) ( $this->data['paid'] ?? false );
		}

		public function get_date_paid( $context = 'view' ): mixed {
			unset( $context );

			return $this->data['date_paid'] ?? null;
		}

		public function get_payment_method(): string {
			return (string) ( $this->data['payment_method'] ?? '' );
		}

		public function get_payment_method_title(): string {
			if ( isset( $this->data['payment_method_title'] ) ) {
				return (string) $this->data['payment_method_title'];
			}

			return 'cod' === $this->get_payment_method() ? 'Cash on delivery' : $this->get_payment_method();
		}

		public function get_date_created( $context = 'view' ): mixed {
			unset( $context );

			return $this->data['date_created'] ?? '2026-08-19 10:00:00';
		}

		public function get_formatted_shipping_address(): string {
			return (string) ( $this->data['shipping_address'] ?? '' );
		}

		public function get_formatted_billing_address(): string {
			return (string) ( $this->data['billing_address'] ?? '' );
		}

		public function get_billing_phone(): string {
			return (string) ( $this->data['billing_phone'] ?? '' );
		}

		public function get_shipping_phone(): string {
			return (string) ( $this->data['shipping_phone'] ?? '' );
		}

		public function get_billing_country(): string {
			return (string) ( $this->data['billing_country'] ?? '' );
		}

		public function get_shipping_country(): string {
			return (string) ( $this->data['shipping_country'] ?? '' );
		}

		public function get_customer_note(): string {
			return (string) ( $this->data['customer_note'] ?? '' );
		}

		/**
		 * @return array<int|string, object>
		 */
		public function get_items( string $type = '' ): array {
			if ( 'shipping' === $type ) {
				return $this->data['shipping_items'];
			}

			return $this->data['items'];
		}

		public function meta_exists( string $key ): bool {
			return array_key_exists( $key, $this->data['meta'] );
		}

		public function get_meta( string $key, bool $single = true ): mixed {
			unset( $single );

			return $this->data['meta'][ $key ] ?? '';
		}

		public function update_meta_data( string $key, mixed $value ): void {
			$this->data['meta'][ $key ] = $value;
		}

		public function delete_meta_data( string $key ): void {
			unset( $this->data['meta'][ $key ] );
		}

		public function save_meta_data(): void {
		}

		public function get_customer_id(): int {
			return (int) ( $this->data['customer_id'] ?? 0 );
		}

		public function get_view_order_url(): string {
			return 'https://example.test/my-account/view-order/' . $this->get_id() . '/';
		}

		public function get_remaining_refund_amount(): string {
			return (string) ( (float) $this->get_total() - $this->get_total_refunded() );
		}

		public function get_tax_refunded_for_item( int $item_id, int $tax_id, string $item_type = 'line_item' ): float {
			unset( $item_id, $tax_id, $item_type );

			return 0.0;
		}

		public function get_qty_refunded_for_item( int $item_id ): float {
			$map = is_array( $this->data['refunded_qty'] ?? null ) ? $this->data['refunded_qty'] : [];

			return (float) ( $map[ $item_id ] ?? 0 );
		}

		public function set_refunded_qty( int $item_id, float $qty ): void {
			if ( ! isset( $this->data['refunded_qty'] ) || ! is_array( $this->data['refunded_qty'] ) ) {
				$this->data['refunded_qty'] = [];
			}

			$this->data['refunded_qty'][ $item_id ] = $qty;
		}

		public function get_total_refunded(): float {
			return (float) ( $this->data['total_refunded'] ?? 0 );
		}

		/** Shipping refunds by the id of the shipping line, in `shipping_refunded`. */
		public function get_total_shipping_refunded(): float {
			return (float) array_sum( (array) ( $this->data['shipping_refunded'] ?? [] ) );
		}

		public function get_total_refunded_for_item( int $item_id, string $item_type = 'line_item' ): float {
			return 'shipping' === $item_type ? (float) ( $this->data['shipping_refunded'][ $item_id ] ?? 0 ) : 0.0;
		}

		/** @param array<int, float> $by_line */
		public function set_shipping_refunded( array $by_line ): void {
			$this->data['shipping_refunded'] = $by_line;
		}

		public function set_total_refunded( float $amount ): void {
			$this->data['total_refunded'] = $amount;
		}

		/**
		 * @return list<object>
		 */
		public function get_refunds(): array {
			return is_array( $this->data['refunds'] ?? null ) ? $this->data['refunds'] : [];
		}

		/**
		 * @param list<object> $refunds
		 */
		public function set_refunds( array $refunds ): void {
			$this->data['refunds'] = $refunds;
		}

		public function add_product_item( int $item_id, int $quantity = 1, string $name = 'Item' ): void {
			$this->data['items'][ $item_id ] = new WC_Order_Item_Product(
				[
					'id'       => $item_id,
					'quantity' => $quantity,
					'name'     => $name,
				]
			);
		}

		public function set_status( string $status ): void {
			$this->data['status'] = $status;
		}

		public function save(): void {
			$GLOBALS['cetech_de_test_wc_orders'][ $this->get_id() ] = $this;
		}

		public function get_edit_order_url(): string {
			return 'https://example.test/wp-admin/post.php?post=' . $this->get_id() . '&action=edit';
		}

		public function get_formatted_billing_full_name(): string {
			if ( isset( $this->data['billing_full_name'] ) ) {
				return (string) $this->data['billing_full_name'];
			}

			return trim( $this->get_billing_first_name() . ' ' . $this->get_billing_last_name() );
		}

		public function get_billing_first_name(): string {
			return (string) ( $this->data['billing_first_name'] ?? '' );
		}

		public function get_billing_last_name(): string {
			return (string) ( $this->data['billing_last_name'] ?? '' );
		}

		public function get_billing_email(): string {
			return (string) ( $this->data['billing_email'] ?? '' );
		}

		public function get_date_modified( $context = 'view' ): mixed {
			unset( $context );

			return $this->data['date_modified'] ?? null;
		}

		public function get_currency(): string {
			return (string) ( $this->data['currency'] ?? '' );
		}

		public function get_total(): string {
			return (string) ( $this->data['total'] ?? '0' );
		}

		public function get_billing_company(): string {
			return (string) ( $this->data['billing_company'] ?? '' );
		}
	}
}

if ( ! class_exists( 'WC_Order_Refund', false ) ) {
	class WC_Order_Refund {

		/** @param array<string, mixed> $data */
		public function __construct( private array $data = [] ) {
			$this->data['items'] = is_array( $this->data['items'] ?? null ) ? $this->data['items'] : [];
		}

		/**
		 * @return array<int|string, object>
		 */
		public function get_items( string $type = '' ): array {
			unset( $type );

			return $this->data['items'];
		}

		public function get_id(): int {
			return (int) ( $this->data['id'] ?? 0 );
		}

		public function get_amount(): string {
			return (string) ( $this->data['amount'] ?? '0' );
		}
	}
}

if ( ! class_exists( 'WC_Order_Item_Product', false ) ) {
	class WC_Order_Item_Product {

		/** @param array<string, mixed> $data */
		public function __construct( private array $data = [] ) {
			$this->data['meta'] = is_array( $this->data['meta'] ?? null ) ? $this->data['meta'] : [];
		}

		public function get_id(): int {
			return (int) ( $this->data['id'] ?? 0 );
		}

		public function get_name(): string {
			return (string) ( $this->data['name'] ?? '' );
		}

		public function get_product(): mixed {
			return $this->data['product'] ?? null;
		}

		public function get_sku(): string {
			return (string) ( $this->data['sku'] ?? '' );
		}

		public function get_product_id(): int {
			return (int) ( $this->data['product_id'] ?? 0 );
		}

		public function get_variation_id(): int {
			return (int) ( $this->data['variation_id'] ?? 0 );
		}

		public function get_quantity(): int {
			return (int) ( $this->data['quantity'] ?? 1 );
		}

		public function get_total( string $context = 'view' ): string {
			unset( $context );

			return (string) ( $this->data['total'] ?? '0' );
		}

		/** @return array<string, array<int, string>> */
		public function get_taxes(): array {
			return [ 'total' => $this->data['taxes'] ?? [] ];
		}

		public function get_total_tax( string $context = 'view' ): string {
			unset( $context );

			return (string) ( $this->data['total_tax'] ?? '0' );
		}

		public function meta_exists( string $key ): bool {
			return array_key_exists( $key, $this->data['meta'] );
		}

		public function get_meta( string $key, bool $single = true ): mixed {
			unset( $single );

			return $this->data['meta'][ $key ] ?? '';
		}

		public function add_meta_data( string $key, mixed $value, bool $unique = false ): void {
			unset( $unique );
			$this->data['meta'][ $key ] = $value;
		}

		public function update_meta_data( string $key, mixed $value ): void {
			$this->data['meta'][ $key ] = $value;
		}

		public function delete_meta_data( string $key ): void {
			unset( $this->data['meta'][ $key ] );
		}

		public function save(): void {
		}

		public function save_meta_data(): void {
		}
	}
}

if ( ! class_exists( 'WC_Order_Item_Shipping', false ) ) {
	class WC_Order_Item_Shipping {

		/** @param array<string, mixed> $data */
		public function __construct( private array $data = [] ) {
			$this->data['meta'] = is_array( $this->data['meta'] ?? null ) ? $this->data['meta'] : [];
		}

		public function get_id(): int {
			return (int) ( $this->data['id'] ?? 0 );
		}

		public function get_meta( string $key, bool $single = true ): mixed {
			unset( $single );

			return $this->data['meta'][ $key ] ?? '';
		}

		public function get_total(): string {
			return (string) ( $this->data['total'] ?? '0' );
		}

		public function get_quantity(): int {
			return 1;
		}

		/** @return array<string, array<int, string>> */
		public function get_taxes(): array {
			return [ 'total' => $this->data['taxes'] ?? [] ];
		}

		public function get_method_id(): string {
			return (string) ( $this->data['method_id'] ?? '' );
		}
	}
}

if ( ! class_exists( 'WC_Order_Item_Coupon', false ) ) {
	class WC_Order_Item_Coupon {

		/** @param array<string, mixed> $data */
		public function __construct( private array $data = [] ) {}

		public function set_discount( string $discount ): void {
			$this->data['discount'] = $discount;
		}
	}
}

if ( ! class_exists( 'WC_Order_Item_Fee', false ) ) {
	class WC_Order_Item_Fee {

		/** @param array<string, mixed> $data */
		public function __construct( private array $data = [] ) {}

		public function set_total( string $total ): void {
			$this->data['total'] = $total;
		}
	}
}

if ( ! function_exists( 'wc_get_orders' ) ) {
	/**
	 * @param array<string, mixed> $args
	 * @return list<WC_Order>
	 */
	function wc_get_orders( $args = [] ) {
		$GLOBALS['cetech_de_test_wc_get_orders_calls'][] = $args;
		$map  = $GLOBALS['cetech_de_test_wc_orders'] ?? [];
		$omit = array_map( 'intval', (array) ( $GLOBALS['cetech_de_test_wc_get_orders_omit_ids'] ?? [] ) );
		$include = [];

		foreach ( (array) ( $args['include'] ?? [] ) as $id ) {
			$include[] = (int) $id;
		}

		$found = [];

		foreach ( $include as $id ) {
			if ( in_array( $id, $omit, true ) ) {
				continue;
			}

			if ( isset( $map[ $id ] ) && $map[ $id ] instanceof WC_Order ) {
				$found[] = $map[ $id ];
			}
		}

		return $found;
	}
}

if ( ! function_exists( 'wc_get_order' ) ) {
	/**
	 * @return WC_Order|false
	 */
	function wc_get_order( $order_id ) {
		$id = (int) $order_id;
		if ( ! isset( $GLOBALS['cetech_de_test_wc_get_order_calls'] ) || ! is_array( $GLOBALS['cetech_de_test_wc_get_order_calls'] ) ) {
			$GLOBALS['cetech_de_test_wc_get_order_calls'] = [];
		}
		$GLOBALS['cetech_de_test_wc_get_order_calls'][] = $id;
		$map = $GLOBALS['cetech_de_test_wc_orders'] ?? [];

		return isset( $map[ $id ] ) && $map[ $id ] instanceof WC_Order ? $map[ $id ] : false;
	}
}
