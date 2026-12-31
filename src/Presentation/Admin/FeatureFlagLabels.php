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
				'label'       => __( 'Show delivery choices on product pages', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets shoppers pick a delivery option before adding a product to the cart.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_cart_delivery_selection_capture' => [
				'label'       => __( 'Remember the shopper’s delivery choice in the cart', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Stores the selected delivery option with the cart item so it can be checked later.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_checkout_delivery_selection_validation' => [
				'label'       => __( 'Check delivery choices at checkout', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Confirms the shopper’s delivery choice is still valid before the order is placed.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_woocommerce_shipping_rate_calculation' => [
				'label'       => __( 'Calculate delivery fees in WooCommerce shipping', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds the selected delivery option’s fee as a WooCommerce shipping rate.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_order_delivery_snapshot_persistence' => [
				'label'       => __( 'Save delivery details on orders', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Stores a locked copy of the chosen delivery option on the order after checkout.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_customer_order_delivery_summary' => [
				'label'       => __( 'Show delivery details on the customer’s order page', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Displays the saved delivery summary on the customer’s order screen.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_customer_email_delivery_summary' => [
				'label'       => __( 'Show delivery details in order emails', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds the saved delivery summary to WooCommerce customer emails.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_shipment_records' => [
				'label'       => __( 'Keep shipment records', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Creates a shipment for each paid delivery order and shows the Shipments page to staff.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_tracking_links' => [
				'label'       => __( 'Show tracking links to customers', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows customers a “Track shipment” button when staff have added a tracking link. It does not contact the carrier or update by itself.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_classic_checkout_adapter' => [
				'label'       => __( 'Classic checkout support', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Classic WooCommerce checkout remains automatically available.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_blocks_adapter' => [
				'label'       => __( 'WooCommerce Cart and Checkout Blocks', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Nothing to turn on. It works automatically when your shop uses the Cart or Checkout blocks.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_category_rules' => [
				'label'       => __( 'Category-based product rules', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets older delivery rules apply to a whole product category.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_site_fallback_rule' => [
				'label'       => __( 'Older rule for all other products', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Uses one older rule for every product that has no rule of its own.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_effective_configuration_runtime' => [
				'label'       => __( 'Use Site-wide Defaults at checkout', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Checkout uses your Site-wide Defaults and Product Exceptions. The “Activate Delivery Engine” button turns this on.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_variable_product_ecr_runtime' => [
				'label'       => __( 'Use Site-wide Defaults for product variations', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Product variations use your Site-wide Defaults too, unless a variation has its own settings.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_promised_dates' => [
				'label'       => __( 'Show promised delivery dates', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows a delivery date range from the published delivery promise rules instead of a duration. Where no rule applies, customers keep seeing the duration.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_emergency_pause_control' => [
				'label'       => __( 'Emergency pause control', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets administrators pause and resume delivery checkout, with a reason and an optional end time.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_delivery_embeds' => [
				'label'       => __( 'Delivery shortcodes and blocks', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets you put the delivery choice and delivery information on any page, with a shortcode or a block.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_rest_api' => [
				'label'       => __( 'Delivery Engine REST API', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets authorised users and systems read delivery records, change shipment statuses and tracking, and create shipments for pay-on-delivery orders.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_webhooks' => [
				'label'       => __( 'Delivery events and webhooks', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Records delivery events and sends them, signed, to the webhook addresses that have been added. Nothing is sent until an address is added.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_pickup_schedule' => [
				'label'       => __( 'Use pickup hours, closed days and daily limits', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Uses the opening hours, closed days and daily capacity set on each Pickup Location: customers see their planned collection day, and cannot choose a location that is closed or fully booked. Locations with nothing set work as before. Needs “Save delivery details on orders”.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_pickup_collection' => [
				'label'       => __( 'Record store pickups', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets staff mark store pickups as ready for collection and collected. Needs shipment records. Orders made while this is off get no pickup record automatically.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_shipment_status_emails' => [
				'label'       => __( 'Email customers about their delivery', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Emails the customer when staff record that an order is dispatched, out for delivery, delivered, not delivered, delayed or ready for collection. Needs shipment records. Each email can be switched off or reworded in WooCommerce → Settings → Emails.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_complete_order_on_delivery' => [
				'label'       => __( 'Delivered completes the order', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sets a paid order from Processing to Completed when staff record that everything in it was delivered or collected. WooCommerce then sends its own “order completed” email. An order whose payment is not confirmed, such as cash on delivery, stays open for staff. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_rider_page' => [
				'label'       => __( 'Riders and their phone page', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds Delivery Engine → Riders. Staff give deliveries to a rider and send them a private link. The rider sees addresses and phone numbers on their phone, and records what was delivered and the cash collected. Turning this off closes every rider link. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_delivery_labels' => [
				'label'       => __( 'Printed parcel labels', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds a “Print labels” button to Today’s deliveries, to a rider’s page and to each shipment. Staff print a label with the customer’s name, address and phone number, the order number, what is still to be paid and a code that opens the shipment for staff. On A4 paper or on a label printer. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_returns' => [
				'label'       => __( 'Returns', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds Delivery Engine → Returns. Staff record goods that come back after a delivery or pickup, or because a delivery failed: why, which items, how they come back, whether they arrived and how it ended. The customer sees where the return stands with their order. Staff can start the WooCommerce refund from the return; a person always confirms the amount. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_return_requests' => [
				'label'       => __( 'Customers can ask for a return online', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Customers who received an order can ask for a return themselves, with a “Request a return” button on the order in their account and on the delivery status page. Staff accept or refuse each request under Delivery Engine → Returns, and the customer gets an email at each step. Off: customers contact the shop, and staff record the return. Needs Returns, and a number of days in your returns policy.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_product_messages' => [
				'label'       => __( 'Messages with products', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows short messages with products, such as “Pre-order – Ready in 2 to 3 weeks”, on product pages, in lists, in the cart and on orders. Write them under Delivery Engine → Product Messages; until you do, nothing changes. They inform only: prices, stock and delivery stay as they are.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_company_days' => [
				'label'       => __( 'Follow the company’s closed days in ERPNext', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'For companies that use ERPNext with the CETECH Commerce Bridge app. The shop reads every hour which days the company closes or keeps open, and uses them for promised dates; those days win over the shop’s own holidays. Set it up under Delivery Engine → Holidays; until you do, nothing changes. When ERPNext can’t be reached, the last days stay and customers can go on ordering. Shops without ERPNext leave this off.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_refused_checkout_emails' => [
				'label'       => __( 'Email staff when checkout refuses customers', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sends a short email to the addresses entered in Settings when the delivery check stops customers from ordering, so that somebody hears of it who is not in WordPress. At most one email an hour about the same problem, and one a day while checkout is paused. It holds no customer details.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_delivery_status_page' => [
				'label'       => __( 'Delivery status page', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds a page where a customer sees each delivery or pickup step without signing in, with the order number and the email address or phone number on the order. Shows no name, address or price. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_whatsapp_updates' => [
				'label'       => __( 'WhatsApp messages about shipment status', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sends WhatsApp messages to customers who asked for them on the delivery status page. Each message costs money, paid to WhatsApp. Needs the delivery status page and a WhatsApp Business connection.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_whatsapp_order_confirmation' => [
				'label'       => __( 'Order confirmation by WhatsApp', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'After ordering, customers can send you their order confirmation from their own WhatsApp, with a text they add themselves. It is a normal WhatsApp link: free, and no WhatsApp Business account is needed. Enter your WhatsApp number to start.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_clean_start' => [
				'label'       => __( 'Clean start tool', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows Delivery Engine → Clean Start to administrators. That page removes all delivery settings, shipments and history, and keeps the installed locations. Turning this on removes nothing.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_search_delivery_details' => [
				'label'       => __( 'Delivery details for search engines', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds the delivery price and the number of days to the product data that WooCommerce prints for search engines, which may show them in results. A country is included only when every address in it can get the product delivered. Where areas have different prices it says “at most”. Delivery Options with an estimate typed as text are left out, so fill in their days. Nothing changes for shoppers on the page.', 'cetech-woocommerce-delivery-engine' ),
			],
			'enable_delivery_fee_after_order' => [
				'label'       => __( 'Agree the delivery fee after the order', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'For places without a delivery price: the customer orders and pays for the products, staff send a delivery fee, and the customer accepts it or collects the goods. Choose which Delivery Options under Delivery Engine → Delivery Fees. Needs “Save delivery details on the order”.', 'cetech-woocommerce-delivery-engine' ),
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
