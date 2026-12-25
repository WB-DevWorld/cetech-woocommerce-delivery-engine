<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration\Admin;

/**
 * Immutable notices for delivery-settings admin screens.
 */
final class ScopedConfigurationNotices {

	public static function transitional_title(): string {
		return __( 'Existing delivery configuration is still serving customers', 'cetech-woocommerce-delivery-engine' );
	}

	public static function transitional_message(): string {
		return __( 'You can edit these delivery settings here. Existing delivery configuration is still serving customers while you finish Delivery Engine setup.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function preview_limitation_title(): string {
		return __( 'This preview shows delivery settings, not a shipping price', 'cetech-woocommerce-delivery-engine' );
	}

	public static function preview_limitation_message(): string {
		return __( 'This page shows which delivery settings would apply for the selected product, variation, and delivery setup. It does not check the customer’s address, calculate a fee, or complete checkout.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function hard_constraint_note(): string {
		return __( 'Some fulfilment limits are applied later, when a shopper actually chooses a delivery option.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function category_warning_title(): string {
		return __( 'This product still uses a category delivery rule', 'cetech-woocommerce-delivery-engine' );
	}

	public static function category_warning_message(): string {
		return __( 'This product still gets its delivery settings from a category rule. Review it before relying on Site-wide Defaults for this product.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function legacy_runtime_label(): string {
		return __( 'Currently used for shoppers: existing delivery configuration', 'cetech-woocommerce-delivery-engine' );
	}

	public static function scoped_runtime_label(): string {
		return __( 'Stored here: Site-wide Defaults and Product Exceptions', 'cetech-woocommerce-delivery-engine' );
	}

	public static function product_legacy_title(): string {
		return __( 'This product still uses older delivery settings', 'cetech-woocommerce-delivery-engine' );
	}

	public static function product_legacy_message(): string {
		return __( 'This product still uses older delivery settings that need review. Customize it from the product Delivery panel if it should follow Site-wide Defaults or a Product Exception.', 'cetech-woocommerce-delivery-engine' );
	}

	/** Screens look for this text to offer the current settings, so it has one source. */
	public static function stale_message(): string {
		return __( 'These settings are out of date. Reload the current settings and submit the draft again.', 'cetech-woocommerce-delivery-engine' );
	}
}
