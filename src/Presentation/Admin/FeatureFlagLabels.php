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
				'label'       => 'Save delivery details on orders',
				'description' => 'Stores a locked copy of the chosen delivery option on the order after checkout.',
			],
			'enable_customer_order_delivery_summary' => [
				'label'       => 'Show delivery details on the customer’s order page',
				'description' => 'Displays the saved delivery summary on the customer’s order screen.',
			],
			'enable_customer_email_delivery_summary' => [
				'label'       => 'Show delivery details in order emails',
				'description' => 'Adds the saved delivery summary to WooCommerce customer emails.',
			],
			'enable_shipment_records' => [
				'label'       => 'Keep shipment records',
				'description' => 'Creates a shipment for each paid delivery order and shows the Shipments page to staff.',
			],
			'enable_customer_timeline' => [
				'label'       => 'Customer delivery timeline (future feature)',
				'description' => 'Reserved for a future customer-facing tracking timeline. Not part of this release.',
			],
			'enable_tracking_links' => [
				'label'       => 'Show tracking links to customers',
				'description' => 'Shows customers a “Track shipment” button when staff have added a tracking link. It does not contact the carrier or update by itself.',
			],
			'enable_wpml_adapter' => [
				'label'       => 'WPML translation support',
				'description' => 'Not available in this release.',
			],
			'enable_wcml_adapter' => [
				'label'       => 'WooCommerce Multilingual support',
				'description' => 'Not available in this release.',
			],
			'enable_woodmart_adapter' => [
				'label'       => 'WoodMart theme support',
				'description' => 'Nothing to turn on. Delivery choices work in WoodMart as in any WooCommerce theme.',
			],
			'enable_wcfm_adapter' => [
				'label'       => 'WCFM marketplace support',
				'description' => 'Nothing to turn on. When WCFM is installed, vendors are always kept out of the delivery settings. There are no delivery screens for vendors.',
			],
			'enable_vitepos_adapter' => [
				'label'       => 'Vitepos support',
				'description' => 'Not available in this release.',
			],
			'enable_bulk_import' => [
				'label'       => 'Bulk import tools',
				'description' => 'Nothing to turn on. Bulk Tools are in the Delivery Engine menu for everyone who has permission.',
			],
			'enable_classic_checkout_adapter' => [
				'label'       => 'Classic checkout support',
				'description' => 'Classic WooCommerce checkout remains automatically available.',
			],
			'enable_blocks_adapter' => [
				'label'       => 'WooCommerce Cart and Checkout Blocks',
				'description' => 'Nothing to turn on. It works automatically when your shop uses the Cart or Checkout blocks.',
			],
			'enable_category_rules' => [
				'label'       => 'Category-based product rules',
				'description' => 'Lets older delivery rules apply to a whole product category.',
			],
			'enable_site_fallback_rule' => [
				'label'       => 'Older rule for all other products',
				'description' => 'Uses one older rule for every product that has no rule of its own.',
			],
			'enable_effective_configuration_runtime' => [
				'label'       => 'Use Site-wide Defaults at checkout',
				'description' => 'Checkout uses your Site-wide Defaults and Product Exceptions. The “Activate Delivery Engine” button turns this on.',
			],
			'enable_variable_product_ecr_runtime' => [
				'label'       => 'Use Site-wide Defaults for product variations',
				'description' => 'Product variations use your Site-wide Defaults too, unless a variation has its own settings.',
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
				'description' => 'Lets you put the delivery choice and delivery information on any page, with a shortcode or a block.',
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
				'label'       => 'Use pickup hours, closed days and daily limits',
				'description' => 'Uses the opening hours, closed days and daily capacity set on each Pickup Location: customers see their planned collection day, and cannot choose a location that is closed or fully booked. Locations with nothing set work as before. Needs “Save delivery details on orders”.',
			],
			'enable_pickup_collection' => [
				'label'       => 'Record store pickups',
				'description' => 'Lets staff mark store pickups as ready for collection and collected. Needs shipment records. Orders made while this is off get no pickup record automatically.',
			],
			'enable_shipment_status_emails' => [
				'label'       => 'Email customers about their delivery',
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
			'enable_search_delivery_details' => [
				'label'       => 'Delivery details for search engines',
				'description' => 'Adds the delivery price and the number of days to the product data that WooCommerce prints for search engines, which may show them in results. A country is included only when every address in it can get the product delivered. Where areas have different prices it says “at most”. Delivery Options with an estimate typed as text are left out, so fill in their days. Nothing changes for shoppers on the page.',
			],
			'enable_delivery_fee_after_order' => [
				'label'       => 'Agree the delivery fee after the order',
				'description' => 'For places without a delivery price: the customer orders and pays for the products, staff send a delivery fee, and the customer accepts it or collects the goods. Choose which Delivery Options under Delivery Engine → Delivery Fees. Needs “Save delivery details on the order”.',
			],
			'demo_data_on_activation' => [
				'label'       => 'Demo data on activation',
				'description' => 'Not used. The plugin never adds example Delivery Areas, Delivery Options or Delivery Charges.',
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
