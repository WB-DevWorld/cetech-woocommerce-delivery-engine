<?php

declare(strict_types=1);

/**
 * Minimal WooCommerce payment gateway stubs.
 */

if ( ! class_exists( 'WC_Payment_Gateway', false ) ) {
	class WC_Payment_Gateway {

		public function __construct( public string $id = '', private string $method_title = '' ) {
		}

		public function can_refund_order( mixed $order ): bool {
			unset( $order );

			return 'paystack' === $this->id;
		}

		public function get_method_title(): string {
			return $this->method_title;
		}
	}
}

if ( ! class_exists( 'WC_Gateway_COD', false ) ) {
	class WC_Gateway_COD extends WC_Payment_Gateway {
	}
}
