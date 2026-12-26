<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Currency\CurrencySwitcher;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Shipment\CollectionHold;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Presentation\Rest\RestErrors;
use CetechDeliveryEngine\Tests\Support\Rest\RestApiHarness;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

require_once __DIR__ . '/../../Support/delivery-status-wordpress-stubs.php';

/**
 * `GET /delivery-setup` and `GET /products/{id}/delivery`: what a system that publishes products
 * asks before it puts one on sale.
 */
final class DeliverySetupRoutesTest extends RestTestCase {

	private RestApiHarness $api;

	protected function setUp(): void {
		parent::setUp();
		$this->api = new RestApiHarness();
	}

	public function test_the_shop_answers_its_default_setup_and_areas(): void {
		$setup = $this->read( '/delivery-setup' );

		self::assertSame( [ 'ready', true, 'in_warehouse' ], [ $setup['state'], $setup['ready'], $setup['default_setup'] ] );
		self::assertSame( [ 'in_warehouse', 'in_store' ], array_column( $setup['setups'], 'key' ) );
		self::assertSame( [ true, false ], array_column( $setup['setups'], 'configured' ) );
		self::assertSame( [ 'revision-of-in_warehouse', null ], array_column( $setup['setups'], 'revision' ) );
		self::assertSame( [ 'Next Day', null ], array_column( $setup['setups'], 'delivery_options' ), 'An empty setup promises nothing.' );
		self::assertSame( [ 'accra-east' ], array_column( $setup['delivery_areas'], 'code' ) );
	}

	public function test_a_shop_is_not_ready_without_a_filled_in_default(): void {
		$this->api->setup->configured = [ 'in_store' ];
		self::assertSame( [ 'not_set_up', false ], $this->state( '/delivery-setup' ), 'Another setup does not serve a new product.' );

		$this->api->setup->configured = [ 'in_warehouse' ];
		$this->api->setup->complete   = false;
		self::assertSame( [ 'not_set_up', false ], $this->state( '/delivery-setup' ) );

		$this->api->flags->set( 'enable_product_delivery_selector', false );
		self::assertSame( [ 'switched_off', false ], $this->state( '/delivery-setup' ) );
	}

	public function test_a_product_without_a_place_lists_its_choices_without_a_price(): void {
		$product = $this->read( '/products/10/delivery' );

		self::assertSame( [ 'ready', true, null, 'shop', null, null ], [ $product['state'], $product['ready'], $product['reason'], $product['settings_from'], $product['place'], $product['variation_id'] ] );
		self::assertSame(
			[ [ 'fulfilment_choice' => 'delivery', 'delivery_option_id' => 2, 'label' => 'Next Day', 'description' => null, 'estimate' => 'Tomorrow', 'price' => null, 'is_available' => true, 'is_default' => true ] ],
			$product['choices']
		);
		self::assertSame( [], $this->api->setup->asked );
	}

	public function test_a_place_gives_prices_or_says_it_is_not_served(): void {
		$accra = $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Accra', 'quantity' => 3 ] );
		self::assertSame( 'served', $accra['place'] );
		self::assertSame( [ 'amount' => '50.0000', 'currency' => 'GHS', 'basis' => 'per_shipment', 'text' => 'GH₵ 50.00' ], $accra['choices'][0]['price'] );
		self::assertSame( [ [ 'Accra', 10, 0, 3 ] ], $this->api->setup->asked );

		$kumasi = $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Kumasi' ] );
		self::assertSame( [ 'not_served', true, [] ], [ $kumasi['place'], $kumasi['ready'], $kumasi['choices'] ], 'Ready speaks of the settings, not of one place.' );

		$this->api->setup->pickup = true;
		self::assertSame( 'pickup_only', $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Kumasi' ] )['place'] );
		self::assertSame( 'served', $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Accra' ] )['place'] );

		$this->api->setup->place_complete = false;
		self::assertSame( 'incomplete', $this->read( '/products/10/delivery', [ 'country' => 'GH' ] )['place'] );
	}

	public function test_a_fee_agreed_after_the_order_is_never_read_as_free(): void {
		$this->api->setup->price = '';
		$price                   = $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Accra' ] )['choices'][0]['price'];

		self::assertNull( $price['amount'] );
		self::assertSame( 'after_order', $price['basis'] );
	}

	public function test_a_product_that_cannot_be_bought_says_why(): void {
		$this->api->setup->requirements = [ 10 => 'blocked' ];
		$blocked                        = $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Accra' ] );
		self::assertSame( [ 'blocked', false, 'Missing for 10', null ], [ $blocked['state'], $blocked['ready'], $blocked['reason'], $blocked['place'] ] );
		self::assertFalse( $blocked['choices'][0]['is_available'] );

		$this->api->setup->requirements = [ 10 => 'none' ];
		self::assertSame( [ 'not_set_up', false ], $this->state( '/products/10/delivery' ) );

		$this->api->flags->set( 'enable_product_delivery_selector', false );
		self::assertSame( [ 'switched_off', false ], $this->state( '/products/10/delivery' ) );
		self::assertSame( [ 'nothing_to_deliver', true ], $this->state( '/products/11/delivery' ), 'A service needs no delivery setup.' );
	}

	public function test_a_variable_product_is_ready_only_when_every_variation_is(): void {
		$fine = $this->read( '/products/20/delivery' );
		self::assertSame( [ 'ready', true, 'shop' ], [ $fine['state'], $fine['ready'], $fine['settings_from'] ] );

		$this->api->setup->requirements  = [ 22 => 'blocked' ];
		$this->api->setup->settings_from = [ 22 => 'variation' ];
		$all                             = $this->read( '/products/20/delivery' );
		self::assertSame( [ 'blocked', false, 'Missing for 22', 'variation', [ 22 ], [] ], [ $all['state'], $all['ready'], $all['reason'], $all['settings_from'], $all['variations_not_ready'], $all['choices'] ] );

		$one = $this->read( '/products/20/delivery', [ 'variation_id' => 22 ] );
		self::assertSame( [ 22, 'blocked', 'variation' ], [ $one['variation_id'], $one['state'], $one['settings_from'] ] );
		self::assertSame( [ 'ready', true ], $this->state( '/products/20/delivery', [ 'variation_id' => 21 ] ) );
		self::assertSame( [ 'no_variations', false ], $this->state( '/products/30/delivery' ) );
	}

	public function test_an_unknown_product_or_a_variation_of_another_is_404(): void {
		foreach ( [ [ '/products/404/delivery', [] ], [ '/products/21/delivery', [] ], [ '/products/10/delivery', [ 'variation_id' => 21 ] ], [ '/products/30/delivery', [ 'variation_id' => 21 ] ] ] as [ $path, $params ] ) {
			$response = $this->api->get( '/cetech-de/v1' . $path, $params );
			self::assertSame( [ 404, RestErrors::PRODUCT_NOT_FOUND ], [ $response->get_status(), $response->get_data()['code'] ], $path );
		}
	}

	public function test_a_pickup_made_ready_tells_the_last_day_to_collect(): void {
		$this->api->caps = [ 'update_shipment_status', 'read_private_shop_orders' ];
		$id              = $this->api->shipments->create( Shipment::create( 8001, 'in_store|store_pickup|p3', status: ShipmentStatus::Processing, fulfilment_choice: 'store_pickup', shipment_number: '8001-P1' ) )->id;
		self::assertNull( $this->read( '/shipments/' . $id )['collect_by'] );

		$first = gmdate( 'Y-m-d', time() + CollectionHold::DAYS * 86400 );
		$ready = $this->api->post( '/cetech-de/v1/shipments/' . $id . '/status', [ 'status' => 'ready_for_collection' ] );
		$later = gmdate( 'Y-m-d', time() + CollectionHold::DAYS * 86400 );
		self::assertSame( 200, $ready->get_status() );
		self::assertContains( $ready->get_data()['collect_by'], [ $first, $later ], 'The answer to the change says it at once.' );
		self::assertSame( $ready->get_data()['collect_by'], $this->read( '/shipments/' . $id )['collect_by'] );

		$collected = $this->api->post( '/cetech-de/v1/shipments/' . $id . '/status', [ 'status' => 'collected' ], 'fixture-key-0002' );
		self::assertSame( [ 200, null ], [ $collected->get_status(), $collected->get_data()['collect_by'] ] );
	}

	public function test_a_market_is_told_what_the_default_setup_offers_there(): void {
		$ghana = $this->read( '/delivery-setup', [ 'country' => 'gh' ] );
		self::assertSame( [ 'served', true, null, null ], [ $ghana['place'], $ghana['ready'], $ghana['reason'], $ghana['fix'] ] );
		self::assertCount( 1, $ghana['choices'], 'Only what staff switched on.' );
		self::assertSame( [ 'delivery', 2, 'Next Day', [ 'accra-east' ] ], [ $ghana['choices'][0]['fulfilment_choice'], $ghana['choices'][0]['delivery_option_id'], $ghana['choices'][0]['label'], $ghana['choices'][0]['delivery_areas'] ] );
		self::assertSame( [ 'code' => 'accra-east', 'name' => 'Accra East', 'countries' => [ 'GH' ] ], $ghana['delivery_areas'][0] );

		$everywhere = $this->read( '/delivery-setup' );
		self::assertSame( [ null, null, 1 ], [ $everywhere['place'], $everywhere['reason'], count( $everywhere['choices'] ) ] );

		self::assertSame( 'served', $this->read( '/delivery-setup', [ 'country' => 'GH', 'city' => 'Accra' ] )['place'] );
		self::assertSame( [ 'not_served', 'delivery_charges' ], $this->place_and_task( [ 'country' => 'GH', 'city' => 'Kumasi' ] ) );
		$this->api->setup->place_complete = false;
		$region                           = $this->read( '/delivery-setup', [ 'country' => 'GH', 'state' => 'AA' ] );
		self::assertSame( [ 'incomplete', null, [] ], [ $region['place'], $region['fix'], $region['choices'] ] );
		self::assertStringContainsString( 'town', (string) $region['reason'] );
	}

	public function test_a_market_without_delivery_says_why_and_where_to_put_it_right(): void {
		$togo = $this->read( '/delivery-setup', [ 'country' => 'TG' ] );
		self::assertSame( [ 'not_served', 'delivery_areas' ], [ $togo['place'], $togo['fix']['task'] ] );
		self::assertTrue( $togo['ready'], 'The shop itself is ready.' );
		self::assertStringContainsString( 'page=cetech-delivery-engine-destination-zones', $togo['fix']['url'] );
	}

	public function test_a_whole_country_needs_an_area_with_a_price(): void {
		$this->api->setup->charges = [];
		self::assertSame( [ 'not_served', 'delivery_charges' ], $this->place_and_task( [ 'country' => 'GH' ] ) );

		$this->api->setup->agreed_fee = true;
		self::assertSame( 'served', $this->read( '/delivery-setup', [ 'country' => 'GH' ] )['place'], 'A fee agreed after the order delivers too.' );
	}

	public function test_a_charge_counts_when_checkout_can_use_it(): void {
		$setup  = $this->api->setup;
		$place  = fn (): ?string => $setup->model( $this->api->flags, $this->api->zones, $this->api->offers )->shop( MatchingLocation::fromInput( [ 'country' => 'GH' ] ) )['place'];
		$charge = $setup->charges[0];

		$setup->charges = [ [ 'effective_to' => '2020-01-01 00:00:00' ] + $charge ];
		self::assertSame( 'not_served', $place(), 'A charge that has ended is no price.' );

		$setup->charges = [ [ 'base_currency' => 'USD' ] + $charge ];
		self::assertSame( 'not_served', $place(), 'Nothing converts dollars here.' );

		$switcher = $this->createStub( CurrencySwitcher::class );
		$switcher->method( 'rates' )->willReturn( [ 'USD' => 1.0, 'GHS' => 10.0 ] );
		$switcher->method( 'base_currency' )->willReturn( 'USD' );
		ShopCurrency::use_switcher( $switcher );

		try {
			self::assertSame( 'served', $place(), 'A currency switcher converts the charge, as at checkout.' );
		} finally {
			ShopCurrency::use_switcher( null );
		}
	}

	public function test_a_market_that_can_only_collect_is_not_called_served(): void {
		$this->api->setup->primary    = 'in_store';
		$this->api->setup->configured = [ 'in_store' ];
		$this->api->setup->pickup     = true;
		$togo                         = $this->read( '/delivery-setup', [ 'country' => 'TG' ] );

		self::assertSame( 'pickup_only', $togo['place'] );
		self::assertSame( [ 'store_pickup', null, 'Main shop', 'Sample Street, Accra' ], [ $togo['choices'][0]['fulfilment_choice'], $togo['choices'][0]['delivery_option_id'], $togo['choices'][0]['label'], $togo['choices'][0]['description'] ] );
	}

	public function test_an_area_names_its_countries(): void {
		$setup = $this->api->setup;
		$area  = fn (): ?array => $setup->model( $this->api->flags, $this->api->zones, $this->api->offers )->shop()['delivery_areas'][0]['countries'];
		self::assertSame( [ 'GH' ], $area() );

		$setup->rules->replaceForZone( 4, [ [ 'rule_type' => 'city', 'rule_value' => 'Accra' ] ] );
		self::assertNull( $area(), 'A town without a country is not limited to one.' );

		$setup->rules->replaceForZone( 4, [] );
		self::assertSame( [], $area(), 'An area without rules reaches nobody, unless it is the fallback.' );

		$togo = $setup->locations->seed( 'TG', GeographyLocationType::Country, 'Togo' );
		$setup->rules->replaceForZone( 4, [ [ 'rule_type' => 'country', 'rule_value' => 'GH' ] ] );
		$setup->coverage->save_group( [ 'zone_id' => 4, 'root_location_id' => $togo->id ] );
		self::assertSame( [ 'TG' ], $area(), 'Chosen places come before older rules, as at checkout.' );
	}

	public function test_each_missing_setup_names_the_page_that_fixes_it(): void {
		$setup             = $this->api->setup;
		$setup->configured = [];
		$first             = $this->read( '/delivery-setup' );
		self::assertSame( 'edit_default_setup', $first['fix']['task'] );
		self::assertStringContainsString( 'page=cetech-delivery-engine-delivery-settings&profile=in_warehouse', $first['fix']['url'] );
		self::assertNotNull( $first['reason'] );

		$setup->complete = false;
		self::assertSame( 'finish_setup', $this->read( '/delivery-setup' )['fix']['task'] );
		$setup->complete = true;

		$setup->requirements = [ 10 => 'blocked', 22 => 'blocked' ];
		self::assertSame( 'edit_default_setup', $this->read( '/products/10/delivery' )['fix']['task'], 'It uses the shop default, so that is what is wrong.' );
		$setup->setup_of = [ 10 => 'in_store' ];
		$other           = $this->read( '/products/10/delivery' );
		self::assertSame( 'in_store', $other['setup'] );
		self::assertStringContainsString( 'profile=in_store', $other['fix']['url'], 'The setup that the product uses, not the default.' );
		$setup->settings_from = [ 10 => 'product', 22 => 'variation' ];
		self::assertStringContainsString( 'scope_type=product&scope_id=10', $this->read( '/products/10/delivery' )['fix']['url'] );
		self::assertStringContainsString( 'scope_type=variation&scope_id=22&slice_key=&customize=1&parent_product_id=20', $this->read( '/products/20/delivery' )['fix']['url'], 'The first variation that is not ready.' );
		$setup->settings_from = [ 10 => 'older_rules' ];
		self::assertSame( 'older_settings', $this->read( '/products/10/delivery' )['fix']['task'] );
		self::assertSame( 'add_variations', $this->read( '/products/30/delivery' )['fix']['task'] );

		$setup->requirements = [];
		$kumasi              = $this->read( '/products/10/delivery', [ 'country' => 'GH', 'city' => 'Kumasi' ] );
		self::assertSame( [ true, 'delivery_charges' ], [ $kumasi['ready'], $kumasi['fix']['task'] ] );
		self::assertNotNull( $kumasi['reason'] );

		$this->api->flags->set( 'enable_product_delivery_selector', false );
		foreach ( [ '/delivery-setup', '/products/10/delivery' ] as $path ) {
			$off = $this->read( $path );
			self::assertSame( 'switch_on', $off['fix']['task'] );
			self::assertNotNull( $off['reason'] );
		}
	}

	public function test_the_link_carries_the_way_back_of_the_caller(): void {
		$plain = $this->read( '/delivery-setup', [ 'country' => 'TG' ] )['fix']['url'];
		$back  = $this->read( '/delivery-setup', [ 'country' => 'TG', 'return_url' => 'https://erp.example.com/desk/pim-home?product=7', 'return_label' => 'Togo, French' ] )['fix']['url'];
		self::assertStringStartsWith( $plain . '&cetech_de_back=', $back );

		$unsafe = $this->read( '/delivery-setup', [ 'country' => 'TG', 'return_url' => 'javascript:alert(1)' ] )['fix']['url'];
		self::assertSame( $plain, $unsafe );
	}

	public function test_a_shipment_names_the_steps_that_can_follow(): void {
		$id    = $this->api->shipments->create( Shipment::create( 8002, 'in_store|store_pickup|p3', status: ShipmentStatus::Processing, fulfilment_choice: 'store_pickup', shipment_number: '8002-P1' ) )->id;
		$steps = $this->read( '/shipments/' . $id )['next_steps'];

		self::assertSame( [ 'ready_for_collection', 'delayed', 'cancelled' ], array_column( $steps, 'status' ), 'A pickup is never dispatched.' );
		self::assertSame( [ false, true, true ], array_column( $steps, 'needs_reason' ) );
	}

	/** @param array<string, mixed> $params */
	private function place_and_task( array $params ): array {
		$answer = $this->read( '/delivery-setup', $params );

		return [ $answer['place'], $answer['fix']['task'] ?? null ];
	}

	/**
	 * @param array<string, mixed> $params
	 *
	 * @return array<string, mixed>
	 */
	private function read( string $path, array $params = [] ): array {
		$response = $this->api->get( '/cetech-de/v1' . $path, $params );
		self::assertSame( 200, $response->get_status(), $path );

		return $response->get_data();
	}

	/**
	 * @param array<string, mixed> $params
	 *
	 * @return array{string, bool}
	 */
	private function state( string $path, array $params = [] ): array {
		$answer = $this->read( $path, $params );

		return [ $answer['state'], $answer['ready'] ];
	}
}
