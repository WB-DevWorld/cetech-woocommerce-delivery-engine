<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliverySetup;

/**
 * The staff task that ends a missing or unusable delivery setup, for a system that sends people to
 * the place where it is fixed.
 */
enum DeliveryFix: string {

	case FinishSetup      = 'finish_setup';
	case EditDefaultSetup = 'edit_default_setup';
	case SwitchOn         = 'switch_on';
	case ProductSettings  = 'product_settings';
	case OlderSettings    = 'older_settings';
	case AddVariations    = 'add_variations';
	case DeliveryAreas    = 'delivery_areas';
	case DeliveryCharges  = 'delivery_charges';

	/** What the person does there. It is also the text of a button. */
	public function label(): string {
		return match ( $this ) {
			self::FinishSetup      => __( 'Finish the delivery setup', 'cetech-woocommerce-delivery-engine' ),
			self::EditDefaultSetup => __( 'Edit the shop’s delivery defaults', 'cetech-woocommerce-delivery-engine' ),
			self::SwitchOn         => __( 'Turn on delivery choices', 'cetech-woocommerce-delivery-engine' ),
			self::ProductSettings  => __( 'Edit this product’s delivery settings', 'cetech-woocommerce-delivery-engine' ),
			self::OlderSettings    => __( 'Edit this product’s older delivery rule', 'cetech-woocommerce-delivery-engine' ),
			self::AddVariations    => __( 'Add the product’s variations', 'cetech-woocommerce-delivery-engine' ),
			self::DeliveryAreas    => __( 'Add a Delivery Area for this place', 'cetech-woocommerce-delivery-engine' ),
			self::DeliveryCharges  => __( 'Add a Delivery Charge for this place', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/**
	 * The right that the page asks for. Shop managers and administrators have all of them unless
	 * the shop changed it.
	 */
	public function capability(): string {
		return match ( $this ) {
			self::FinishSetup, self::SwitchOn                 => 'manage_delivery_settings',
			self::EditDefaultSetup                            => 'manage_site_wide_defaults',
			self::ProductSettings, self::OlderSettings        => 'manage_product_delivery_rules',
			self::AddVariations                               => 'edit_products',
			self::DeliveryAreas                               => 'manage_delivery_zones',
			self::DeliveryCharges                             => 'manage_delivery_rate_cards',
		};
	}
}
