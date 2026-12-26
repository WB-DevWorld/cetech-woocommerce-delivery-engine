<?php
/**
 * Asks the two delivery setup routes about the throwaway shop, with real settings, prices and
 * products. Run by setup.sh through `wp eval-file`, after configure.php. It leaves the shop as it was.
 */

declare(strict_types=1);

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Presentation\Rest\RestApi;

$ask = static function ( string $path, array $query = [] ): array {
	$request = new WP_REST_Request( 'GET', '/cetech-de/v1' . $path );
	$request->set_query_params( $query );
	$answer = rest_do_request( $request );

	return [ 'status' => $answer->get_status() ] + (array) $answer->get_data();
};
$expect = static function ( array $expected, array $answer, string $what ): void {
	$got = array_intersect_key( $answer, $expected );
	ksort( $got );
	ksort( $expected );
	if ( $expected !== $got ) {
		WP_CLI::error( "{$what}: " . wp_json_encode( $answer ) );
	}
};
$product = static function ( string $slug ): int {
	return (int) get_page_by_path( $slug, OBJECT, 'product' )->ID;
};
$prices = static function ( array $answer ): array {
	return array_map( static fn ( array $choice ): ?string => $choice['price']['amount'] ?? null, $answer['choices'] );
};

// The API is off in this shop, so its routes are added for this run only.
rest_get_server();
Plugin::instance()->container()->get( RestApi::class )->register_routes();
$accra  = [ 'country' => 'GH', 'city' => 'Accra' ];
$simple = $product( 'test-blanket' );
$shirt  = $product( 'test-shirt' );

$expect( [ 'status' => 200, 'state' => 'ready', 'default_setup' => 'in_store' ], $ask( '/delivery-setup' ), 'The shop' );

// What the shop offers in a market, and the page that puts a gap right.
$code   = (string) $ask( '/delivery-setup' )['delivery_areas'][0]['code'];
$answer = $ask( '/delivery-setup', [ 'country' => 'GH' ] );
$expect( [ 'place' => 'served', 'reason' => null, 'fix' => null ], $answer, 'Ghana' );
if ( [ 'delivery', 'store_pickup' ] !== array_column( $answer['choices'], 'fulfilment_choice' ) || [ $code ] !== $answer['choices'][0]['delivery_areas'] || [ 'GH' ] !== $answer['delivery_areas'][0]['countries'] ) {
	WP_CLI::error( 'The choices in Ghana: ' . wp_json_encode( $answer ) );
}
$expect( [ 'place' => 'served' ], $ask( '/delivery-setup', $accra ), 'The shop in Accra' );
$answer = $ask( '/delivery-setup', [ 'country' => 'TG', 'return_url' => 'https://erp.example.com/desk/pim-home?market=TG', 'return_label' => 'Togo, French' ] );
$expect( [ 'place' => 'pickup_only', 'ready' => true ], $answer, 'Togo' );
if ( ! str_contains( (string) ( $answer['choices'][0]['description'] ?? '' ), 'Sample Street, ' ) ) {
	WP_CLI::error( 'The pickup address is not written for people: ' . wp_json_encode( $answer['choices'] ) );
}
if ( 'delivery_areas' !== $answer['fix']['task'] || ! in_array( 'Administrator', $answer['fix']['who'], true ) || ! str_contains( $answer['fix']['url'], '&cetech_de_back=' ) ) {
	WP_CLI::error( 'The way to put Togo right: ' . wp_json_encode( $answer['fix'] ) );
}
$refused = $ask( '/delivery-setup', [ 'return_url' => 'http://erp.example.com/' ] );
$expect( [ 'status' => 400 ], $refused, 'A way back without https' );

// The revision of a setup: kept by a price, changed by a new name of its Delivery Option.
$container = Plugin::instance()->container();
$revision  = static fn (): string => (string) $ask( '/delivery-setup' )['setups'][0]['revision'];
$options   = $container->get( DeliveryOfferRepositoryInterface::class );
$charges   = $container->get( RateCardRepositoryInterface::class );
$option    = (array) $options->findById( (int) $ask( "/products/{$simple}/delivery" )['choices'][0]['delivery_option_id'] );
$charge    = (array) $charges->list()[0];
$before    = $revision();
$charges->save( [ 'base_amount' => '51' ] + $charge );
$priced = $revision();
$charges->save( $charge );
$options->save( [ 'public_label' => 'Another name' ] + $option );
$renamed = $revision();
$options->save( $option );
if ( '' === $before || $before !== $priced || $before === $renamed || $before !== $revision() ) {
	WP_CLI::error( "The revision went {$before}, {$priced}, {$renamed}, " . $revision() . '.' );
}
$expect( [ 'status' => 200, 'state' => 'ready', 'settings_from' => 'shop', 'place' => null ], $ask( "/products/{$simple}/delivery" ), 'A product' );

$answer = $ask( "/products/{$simple}/delivery", $accra );
$expect( [ 'place' => 'served' ], $answer, 'Accra' );
if ( [ '50.0000', '0.0000' ] !== $prices( $answer ) ) {
	WP_CLI::error( 'Delivery and pickup in Accra: ' . wp_json_encode( $answer ) );
}
$answer = $ask( '/products/' . $product( 'test-toolbox' ) . '/delivery', $accra + [ 'quantity' => 2 ] );
if ( '150.0000' !== $prices( $answer )[0] ) {
	WP_CLI::error( 'Two toolboxes weigh 20 kg: ' . wp_json_encode( $answer ) );
}
$expect( [ 'place' => 'pickup_only' ], $ask( "/products/{$simple}/delivery", [ 'country' => 'NG', 'city' => 'Lagos' ] ), 'Lagos' );

$variation = (int) wc_get_product( $shirt )->get_children()[0];
$expect( [ 'state' => 'ready', 'settings_from' => 'shop', 'variations_not_ready' => [] ], $ask( "/products/{$shirt}/delivery" ), 'All sizes' );
$expect( [ 'state' => 'ready', 'variation_id' => $variation, 'place' => 'served' ], $ask( "/products/{$shirt}/delivery", $accra + [ 'variation_id' => $variation ] ), 'One size' );
$expect( [ 'status' => 404, 'code' => 'cetech_de_rest_product_not_found' ], $ask( "/products/{$simple}/delivery", [ 'variation_id' => $variation ] ), 'A size of another product' );

// Before publishing: a draft with the shop's default, then with a setup that is empty.
$draft = new WC_Product_Simple();
$draft->set_name( 'Draft' );
$draft->set_status( 'draft' );
$draft->set_regular_price( '10' );
$draft_id = $draft->save();
$expect( [ 'state' => 'ready', 'settings_from' => 'shop' ], $ask( "/products/{$draft_id}/delivery" ), 'A draft' );
Plugin::instance()->container()->get( SiteWideDefaultsService::class )->classify_product( $draft_id, 'in_warehouse' );
$answer = $ask( "/products/{$draft_id}/delivery" );
$expect( [ 'ready' => false, 'choices' => [] ], $answer, 'A draft with an empty setup' );
if ( null === $answer['reason'] || 'edit_default_setup' !== $answer['fix']['task'] || ! str_contains( $answer['fix']['url'], 'profile=in_warehouse' ) ) {
	WP_CLI::error( 'A draft with an empty setup gives no reason, or no page to put it right: ' . wp_json_encode( $answer ) );
}
$draft->set_virtual( true );
$draft->save();
$expect( [ 'state' => 'nothing_to_deliver', 'ready' => true ], $ask( "/products/{$draft_id}/delivery" ), 'A service' );
Plugin::instance()->container()->get( SiteWideDefaultsService::class )->reset_product_to_site_wide( $draft_id, 'in_warehouse' );
$draft->delete( true );

$flags = Plugin::instance()->container()->get( FeatureFlags::class );
$flags->set( 'enable_product_delivery_selector', false );
$expect( [ 'state' => 'switched_off', 'ready' => false ], $ask( "/products/{$simple}/delivery" ), 'Delivery choices off' );
$expect( [ 'task' => 'switch_on' ], $ask( '/delivery-setup' )['fix'], 'The page that switches them on' );
$flags->set( 'enable_product_delivery_selector', true );

WP_CLI::success( 'The delivery setup routes agree with the shop.' );
