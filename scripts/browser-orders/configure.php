<?php
/**
 * Sets up the throwaway shop of the browser order tests, with the services the setup guide uses.
 * Run by setup.sh through `wp eval-file`.
 */

declare(strict_types=1);

use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Application\Configuration\ContextualEntityService;
use CetechDeliveryEngine\Application\Configuration\InStoreMethodSelection;
use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\SelectedOfferShippingMethod;

$created = static function ( array $result ): int {
	if ( [] !== $result['errors'] || $result['id'] < 1 ) {
		WP_CLI::error( 'Setup refused: ' . implode( ' ', $result['errors'] ) );
	}

	return $result['id'];
};

// The shop: Ghana, cedis, guests may order, cash on delivery.
$options = [
	'woocommerce_default_country'         => 'GH',
	'woocommerce_currency'                => 'GHS',
	'woocommerce_weight_unit'             => 'kg',
	'woocommerce_enable_guest_checkout'   => 'yes',
	'woocommerce_calc_taxes'              => 'no',
	'woocommerce_coming_soon'             => 'no',
	'woocommerce_cod_settings'            => [ 'enabled' => 'yes', 'title' => 'Cash on delivery' ],
	'woocommerce_onboarding_profile'      => [ 'skipped' => true ],
];
foreach ( $options as $name => $value ) {
	update_option( $name, $value );
}

// The Blocks pages are WooCommerce's own. The Classic checkout is a second page.
WC_Install::create_pages();
if ( ! has_block( 'woocommerce/checkout', wc_get_page_id( 'checkout' ) ) ) {
	WP_CLI::error( 'WooCommerce did not create a Blocks checkout page.' );
}
wp_insert_post(
	[
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Classic checkout',
		'post_name'    => 'classic-checkout',
		'post_content' => '[woocommerce_checkout]',
	]
);

// The plugin's shipping method, in one WooCommerce zone for Ghana.
$zone = new WC_Shipping_Zone();
$zone->set_zone_name( 'Ghana' );
$zone->add_location( 'GH', 'country' );
$zone->save();
$zone->add_shipping_method( SelectedOfferShippingMethod::METHOD_ID );

$container = Plugin::instance()->container();
$entities  = $container->get( ContextualEntityService::class );
$defaults  = $container->get( SiteWideDefaultsService::class );

$option = $created( $entities->create_delivery_option( [ 'name' => 'Standard Delivery', 'estimated_delivery' => '1-3 days', 'route' => 'local_delivery' ] ) );
$area   = $created( $entities->create_delivery_area( [ 'name' => 'Ghana', 'country' => 'GH' ] ) );
$pickup = $created( $entities->create_pickup_location( [ 'name' => 'Test Pickup Point', 'address' => '1 Sample Street', 'city' => 'Accra', 'ready_time' => 'Ready in 2 hours' ] ) );
$charge = $created(
	$entities->create_delivery_charge(
		[ 'name' => 'Standard Delivery', 'charge_style' => 'flat', 'amount' => '50', 'delivery_option_id' => $option, 'delivery_area_id' => $area ]
	)
);

// A higher price from 20 kg. Only the generator and the toolbox below have a weight.
$charges = $container->get( RateCardRepositoryInterface::class );
$charges->save( [ PriceRules::KEY => PriceRules::from_array( [ 'weight_steps' => [ [ 'from' => '20', 'amount' => '150' ] ], 'weight_unit' => 'kg' ] )->to_array() ] + (array) $charges->findById( $charge ) );

// Step 3 of the setup guide for "In Store": delivery and pickup, delivery first.
$selection = new InStoreMethodSelection( true, true, 'delivery', [ $option ], $pickup );
$defaults->save_profile_defaults(
	'in_store',
	[ ConfigurationFieldKey::ESTIMATED_DELIVERY => [ 'mode' => 'override', 'value' => '1-3 days' ] ] + $selection->field_payloads()
);

// "Apply" in the setup guide.
$defaults->apply_site_wide( [ 'in_store' ], 'in_store' );
$container->get( SetupWizardProgress::class )->mark_complete();
if ( ! $container->get( ClassicCheckoutRuntimeActivation::class )->activate() ) {
	WP_CLI::error( 'The plugin could not be switched on for customers.' );
}

$simple = new WC_Product_Simple();
$simple->set_name( 'Test Blanket' );
$simple->set_slug( 'test-blanket' );
$simple->set_regular_price( '100' );
$simple->save();

foreach ( [ 'Test Generator' => '45.5', 'Test Toolbox' => '10' ] as $name => $weight ) {
	$heavy = new WC_Product_Simple();
	$heavy->set_name( $name );
	$heavy->set_slug( sanitize_title( $name ) );
	$heavy->set_regular_price( '100' );
	$heavy->set_weight( $weight );
	$heavy->save();
}

$size = new WC_Product_Attribute();
$size->set_name( 'Size' );
$size->set_options( [ 'Small', 'Large' ] );
$size->set_visible( true );
$size->set_variation( true );
$variable = new WC_Product_Variable();
$variable->set_name( 'Test Shirt' );
$variable->set_slug( 'test-shirt' );
$variable->set_attributes( [ $size ] );
$variable->save();
foreach ( [ 'Small' => '80', 'Large' => '90' ] as $name => $price ) {
	$variation = new WC_Product_Variation();
	$variation->set_parent_id( $variable->get_id() );
	$variation->set_attributes( [ 'size' => $name ] );
	$variation->set_regular_price( $price );
	$variation->save();
}
WC_Product_Variable::sync( $variable->get_id() );

flush_rewrite_rules();
WP_CLI::success( 'The shop is configured.' );
