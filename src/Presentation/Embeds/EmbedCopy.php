<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * The few new customer-visible strings the embeds add. Everything else reuses the storefront copy.
 * Kept together so WS1 can review the wording in one place.
 */
final class EmbedCopy {

	private function __construct() {
	}

	public static function deliver_to(): string {
		return __( 'Deliver to', 'cetech-woocommerce-delivery-engine' );
	}

	public static function choose_location(): string {
		return __( 'Choose a location', 'cetech-woocommerce-delivery-engine' );
	}

	public static function save(): string {
		return __( 'Save', 'cetech-woocommerce-delivery-engine' );
	}

	public static function destination_note(): string {
		return __( 'Used for new delivery choices. Items already in your cart keep their own delivery details.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function destination_saved(): string {
		return __( 'Saved.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function destination_save_failed(): string {
		return __( 'Your location could not be saved. Please try again.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function destination_needs_country(): string {
		return __( 'Choose a country first.', 'cetech-woocommerce-delivery-engine' );
	}
}
