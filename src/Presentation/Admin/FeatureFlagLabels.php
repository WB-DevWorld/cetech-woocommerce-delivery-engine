<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

/**
 * Operational labels for administrator-visible feature switches.
 */
final class FeatureFlagLabels {

	/**
	 * @return array{label: string, description: string, caution?: string}
	 */
	public static function describe( string $flag ): array {
		return match ( $flag ) {
			'enable_product_delivery_selector' => [
				'label'       => 'Show delivery choices on product pages',
				'description' => 'Lets shoppers pick a delivery option before adding a product to the cart.',
			],
			'enable_cart_delivery_selection_capture' => [
				'label'       => 'Remember the shopper’s delivery choice in the cart',
				'description' => 'Stores the selected delivery option with the cart item so it can be checked later.',
			],
			'enable_checkout_delivery_selection_validation' => [
				'label'       => 'Check delivery choices at checkout',
				'description' => 'Confirms the shopper’s delivery choice is still valid before the order is placed.',
			],
			'enable_woocommerce_shipping_rate_calculation' => [
				'label'       => 'Calculate delivery fees in WooCommerce shipping',
				'description' => 'Adds the selected delivery option’s fee as a WooCommerce shipping rate.',
			],
			'enable_order_delivery_snapshot_persistence' => [
				'label'       => 'Save delivery details on the order',
				'description' => 'Stores a locked copy of the chosen delivery option on the order after checkout.',
			],
			'enable_customer_order_delivery_summary' => [
				'label'       => 'Show delivery details on customer order pages',
				'description' => 'Displays the saved delivery summary on the customer’s order screen.',
			],
			'enable_customer_email_delivery_summary' => [
				'label'       => 'Include delivery details in order emails',
				'description' => 'Adds the saved delivery summary to WooCommerce customer emails.',
			],
			'enable_shipment_records' => [
				'label'       => 'Enable shipment records',
				'description' => 'Turns on shipment creation and the staff Shipments workspace for eligible paid Delivery Engine orders.',
			],
			'enable_customer_timeline' => [
				'label'       => 'Customer delivery timeline (future feature)',
				'description' => 'Reserved for a future customer-facing tracking timeline. Not part of this release.',
			],
			'enable_tracking_links' => [
				'label'       => 'Enable customer tracking links',
				'description' => 'Allows customers to use Track shipment when a shipment has a valid tracking URL. This does not contact carriers or update tracking automatically.',
			],
			'enable_wpml_adapter' => [
				'label'       => 'WPML language adapter',
				'description' => 'Optional WPML compatibility. No adapter is implemented in this release.',
			],
			'enable_wcml_adapter' => [
				'label'       => 'WooCommerce Multilingual adapter',
				'description' => 'Optional WCML compatibility. No adapter is implemented in this release.',
			],
			'enable_woodmart_adapter' => [
				'label'       => 'WoodMart theme adapter',
				'description' => 'No dedicated WoodMart adapter. Core delivery uses generic WooCommerce hooks.',
			],
			'enable_wcfm_adapter' => [
				'label'       => 'WCFM marketplace adapter',
				'description' => 'Reserved stored key. WCFM administrative isolation is automatic when WCFM is present and cannot be turned off. Vendor fulfilment screens are not provided.',
			],
			'enable_vitepos_adapter' => [
				'label'       => 'Vitepos adapter',
				'description' => 'Optional Vitepos compatibility. No adapter is implemented in this release.',
			],
			'enable_bulk_import' => [
				'label'       => 'Bulk import tools',
				'description' => 'Bulk Tools are available from the Delivery Engine menu when the user has the required capability. This stored key is unused.',
			],
			'enable_classic_checkout_adapter' => [
				'label'       => 'Classic checkout support',
				'description' => 'Classic WooCommerce checkout remains automatically available.',
			],
			'enable_blocks_adapter' => [
				'label'       => 'WooCommerce Cart and Checkout Blocks',
				'description' => 'Blocks support is automatic when WooCommerce Cart or Checkout Blocks are present. This stored key is not an operator switch.',
			],
			'enable_category_rules' => [
				'label'       => 'Category-based product rules',
				'description' => 'Allows legacy delivery rules to target product categories.',
			],
			'enable_site_fallback_rule' => [
				'label'       => 'Site-wide fallback product rule',
				'description' => 'Uses a fallback legacy rule when no product-specific rule matches.',
			],
			'enable_effective_configuration_runtime' => [
				'label'       => 'Use Site-wide Defaults at checkout',
				'description' => 'When active, eligible products use Site-wide Defaults and Product Exceptions for live checkout. Activated with the Delivery Engine; not an ordinary Settings switch.',
			],
			'enable_variable_product_ecr_runtime' => [
				'label'       => 'Use Site-wide Defaults for product variations',
				'description' => 'Variation inheritance and overrides follow Site-wide Defaults when that runtime is active.',
			],
			'enable_promised_dates' => [
				'label'       => 'Show promised delivery dates',
				'description' => 'Shows a delivery date range from the published delivery promise rules instead of a duration. Where no rule applies, customers keep seeing the duration.',
			],
			'enable_emergency_pause_control' => [
				'label'       => 'Emergency pause control',
				'description' => 'Lets administrators pause and resume delivery checkout, with a reason and an optional end time.',
			],
			'enable_delivery_embeds' => [
				'label'       => 'Delivery shortcodes and blocks',
				'description' => 'Makes the delivery selector and delivery information available as shortcodes and blocks.',
			],
			'enable_rest_api' => [
				'label'       => 'Delivery Engine REST API',
				'description' => 'Lets authorised users and systems read delivery records, change shipment statuses and tracking, and create shipments for pay-on-delivery orders.',
			],
			'enable_webhooks' => [
				'label'       => 'Delivery events and webhooks',
				'description' => 'Records delivery events and sends them, signed, to the webhook addresses that have been added. Nothing is sent until an address is added.',
			],
			'enable_pickup_schedule' => [
				'label'       => 'Pickup hours, closures and capacity',
				'description' => 'Uses the opening hours, closed days and daily capacity set on each Pickup Location: customers see their planned collection day, and cannot choose a location that is closed or fully booked. Locations with nothing set work as before. Needs “Save delivery details on the order”.',
			],
			'enable_pickup_collection' => [
				'label'       => 'Record store pickups',
				'description' => 'Lets staff mark store pickups as ready for collection and collected. Needs shipment records. Orders made while this is off get no pickup record automatically.',
			],
			'enable_shipment_status_emails' => [
				'label'       => 'Shipment status emails',
				'description' => 'Emails the customer when staff record that an order is dispatched, out for delivery, delivered, not delivered, delayed or ready for collection. Needs shipment records. Each email can be switched off or reworded in WooCommerce → Settings → Emails.',
			],
			'enable_complete_order_on_delivery' => [
				'label'       => 'Delivered completes the order',
				'description' => 'Sets a paid order from Processing to Completed when staff record that everything in it was delivered or collected. WooCommerce then sends its own “order completed” email. An order whose payment is not confirmed, such as cash on delivery, stays open for staff. Needs shipment records.',
			],
			'enable_delivery_status_page' => [
				'label'       => 'Delivery status page',
				'description' => 'Adds a page where a customer sees each delivery or pickup step without signing in, with the order number and the email address or phone number on the order. Shows no name, address or price. Needs shipment records.',
			],
			'enable_whatsapp_updates' => [
				'label'       => 'WhatsApp messages about shipment status',
				'description' => 'Sends WhatsApp messages to customers who asked for them on the delivery status page. Each message costs money, paid to WhatsApp. Needs the delivery status page and a WhatsApp Business connection.',
			],
			'enable_clean_start' => [
				'label'       => 'Clean start tool',
				'description' => 'Shows Delivery Engine → Clean Start to administrators. That page removes all delivery settings, shipments and history, and keeps the installed locations. Turning this on removes nothing.',
			],
			'demo_data_on_activation' => [
				'label'       => 'Demo data on activation',
				'description' => 'Not used. This release does not seed demo Delivery Areas, Delivery Options, or Delivery Charges.',
			],
			default => [
				'label'       => $flag,
				'description' => '',
			],
		};
	}

	public static function label( string $flag ): string {
		$described = self::describe( $flag );

		return $described['label'];
	}
}
