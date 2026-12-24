<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\CleanStart;

use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;

/**
 * No order can be placed or paid from the shop while a clean start is at work: it would be saved with
 * delivery choices that are gone a moment later. It opens again by itself, because the database ends
 * the lock when the clean start ends or breaks off.
 */
final class CleanStartCheckoutHold {

	public function __construct( private CleanStartStore $store ) {
	}

	public function register(): void {
		add_action( 'woocommerce_after_checkout_validation', [ $this, 'classic' ], -1000, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'store_api' ], -1000, 0 );
		add_action( 'woocommerce_before_pay_action', [ $this, 'pay' ], -1000, 0 );
	}

	/** @param array<string, mixed> $data */
	public function classic( array $data, \WP_Error $errors ): void {
		unset( $data );
		if ( $this->busy() ) {
			$errors->add( 'cetech_de_clean_start', self::message() );
		}
	}

	public function store_api(): void {
		if ( ! $this->busy() ) {
			return;
		}
		$class = '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException';
		throw class_exists( $class ) ? new $class( 'cetech_de_clean_start', self::message(), 409 ) : new \RuntimeException( self::message() );
	}

	/** WooCommerce takes no payment for an order while there is an error notice. */
	public function pay(): void {
		if ( $this->busy() ) {
			wc_add_notice( self::message(), 'error' );
		}
	}

	private function busy(): bool {
		try {
			return $this->store->is_locked();
		} catch ( \RuntimeException ) {
			return true; // The database does not answer, so the order could not be saved either.
		}
	}

	private static function message(): string {
		return __( 'We are updating our delivery options. Please try again in a few minutes.', 'cetech-woocommerce-delivery-engine' );
	}
}
