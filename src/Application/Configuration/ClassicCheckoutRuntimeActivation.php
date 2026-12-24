<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Configuration;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;

/**
 * Activates the supported RC.3 Classic Checkout runtime chain as one operation.
 *
 * Incomplete setup must not enable customer-facing runtime.
 */
final class ClassicCheckoutRuntimeActivation {

	/**
	 * Required Classic Checkout + site-wide defaults runtime flags.
	 *
	 * @var list<string>
	 */
	public const CHAIN = [
		'enable_product_delivery_selector',
		'enable_cart_delivery_selection_capture',
		'enable_checkout_delivery_selection_validation',
		'enable_woocommerce_shipping_rate_calculation',
		'enable_order_delivery_snapshot_persistence',
		'enable_classic_checkout_adapter',
		'enable_effective_configuration_runtime',
		'enable_variable_product_ecr_runtime',
	];

	/**
	 * Finished features that go live together with the chain. They are not part of it: the runtime
	 * stays active when staff switch one of them off, and activating again leaves that choice alone.
	 *
	 * @var list<string>
	 */
	public const FEATURES = [
		'enable_pickup_schedule',
		'enable_customer_order_delivery_summary',
		'enable_customer_email_delivery_summary',
		// The next two do nothing without shipment records.
		'enable_shipment_records',
		'enable_pickup_collection',
		'enable_shipment_status_emails',
	];

	public function __construct(
		private readonly FeatureFlags $feature_flags,
		private readonly SiteWideDefaultsSettings $settings
	) {
	}

	public function is_active(): bool {
		foreach ( self::CHAIN as $flag ) {
			if ( ! $this->feature_flags->is_enabled( $flag ) ) {
				return false;
			}
		}

		return true;
	}

	public function can_activate(): bool {
		return $this->settings->is_setup_complete();
	}

	public function activate(): bool {
		if ( ! $this->can_activate() ) {
			return false;
		}

		foreach ( $this->is_active() ? self::CHAIN : [ ...self::CHAIN, ...self::FEATURES ] as $flag ) {
			$this->feature_flags->set( $flag, true );
		}

		return true;
	}
}
