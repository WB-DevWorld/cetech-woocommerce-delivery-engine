<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyControl;

require_once __DIR__ . '/CheckoutTestFixtures.php';

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolverInterface;
use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolver;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyCheckoutFacts;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyCheckoutQuoteValidator;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use PHPUnit\Framework\TestCase;

final class QuoteValidationTest extends TestCase {
	private CheckoutSourceFixture $source;
	private object $rate;
	private PackageDestinationZoneResolverInterface $destination;
	protected function setUp(): void {
		$GLOBALS['blog_id'] = 1; $this->source = new CheckoutSourceFixture(); $this->rate = (object) [ 'amount' => '10.00', 'type' => 'fixed_per_shipment', 'zone_calls' => [] ];
		$this->destination = $this->createMock( PackageDestinationZoneResolverInterface::class ); $this->destination->method( 'resolve_zone_ids' )->willReturn( [ 3 ] );
		if ( ! class_exists( '\WC_Shipping_Method', false ) ) {
			eval( 'class WC_Shipping_Method { public string $id=""; public int $instance_id=0; public string $title=""; public string $method_title=""; public string $method_description=""; public string $tax_status=""; public array $supports=[]; public array $instance_form_fields=[]; public function init_form_fields():void{} public function init_settings():void{} public function get_option(string $key,$default_value=""){return $default_value;} public function process_admin_options():void{} }' );
		}
	}
	protected function tearDown(): void { unset( $GLOBALS['blog_id'] ); }
	private function validator( ?callable $refresh = null ): EmergencyCheckoutQuoteValidator {
		$offers = $this->createMock( DeliveryOfferRepositoryInterface::class ); $offers->method( 'findById' )->willReturn( [ 'id' => 21, 'status' => 'active', 'route' => 'local_delivery', 'public_label' => 'Delivery' ] );
		$pickups = $this->createMock( PickupLocationRepositoryInterface::class ); $pickups->method( 'findById' )->willReturn( [ 'id' => 55, 'status' => 'active', 'location_name' => 'Pickup' ] );
		$cards = $this->createMock( RateCardRepositoryInterface::class ); $state = $this->rate;
		$cards->method( 'listActiveForQuoteMatch' )->willReturnCallback( static function ( int $offer, int $zone, string $currency ) use ( $state ): array { $state->zone_calls[] = $zone; if ( $state->none ?? false ) { return []; } return [ [ 'id' => 9, 'internal_code' => 'PRIVATE_RATE', 'base_amount' => $state->amount, 'charge_type' => $state->type, 'priority' => 100, 'price_rules' => $state->rules ?? [] ] ]; } );
		return new EmergencyCheckoutQuoteValidator( $this->source, new ProductDeliveryOptionsBuilder( $offers, $pickups ), $this->destination, new RateQuoteEngine( $cards ), null, $refresh );
	}
	private function line_snapshot( array $changes = [] ): array {
		return $changes + [ 'contract_version' => '1', 'snapshot_version' => '1', 'product_id' => 10, 'variation_id' => null, 'fulfilment_availability' => 'in_store', 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 21, 'delivery_offer_public_label' => 'Delivery', 'delivery_offer_public_description' => null, 'estimate_text' => null, 'rule_id' => 7, 'destination_zone_id' => 3, 'quantity' => 1, 'currency_code' => 'GHS', 'quoted_amount' => '10.0000', 'quote_status' => 'quoted', 'rate_card_id' => 9, 'rate_card_code' => 'PRIVATE_RATE', 'snapshotted_at' => '2026-10-07T01:00:00+00:00', 'delivery_group_id' => DeliveryGroupIdentity::fromIntent( [ 'fulfilment_availability' => 'in_store', 'fulfilment_choice' => 'delivery', 'delivery_offer_id' => 21 ] ) ];
	}
	private function order( array $line_changes = [], string $shipping_amount = '10.00', int $quantity = 1 ): CheckoutOrderFixture {
		$line = $this->line_snapshot( $line_changes );
		$group = $line['delivery_group_id']; $pickup = 'store_pickup' === $line['fulfilment_choice'];
		$item = new \WC_Order_Item_Product( [ 'id' => 1, 'product_id' => 10, 'quantity' => $quantity, 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => json_encode( $line, JSON_THROW_ON_ERROR ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => $line['snapshot_version'] ] ] );
		$shipping = new CheckoutShippingFixture( [ 'method_id' => 'delivery_engine_selected_offer', 'total' => $shipping_amount, 'meta' => [ 'cetech_de_group_id' => $group ] ] );
		$package = [ 'snapshot_version' => $line['snapshot_version'], 'shipping_method_id' => 'delivery_engine_selected_offer', 'shipping_method_label' => 'Delivery', 'package_total_delivery_amount' => $shipping_amount, 'currency_code' => 'GHS', 'destination_zone_id' => 3, 'quote_status' => 'success', 'snapshotted_at' => '2026-10-07T01:00:00+00:00', 'groups' => [ [ 'group_id' => $group, 'shipping_method_id' => 'delivery_engine_selected_offer', 'shipping_method_label' => 'Delivery', 'package_total_delivery_amount' => $shipping_amount, 'fulfilment_choice' => $line['fulfilment_choice'], 'is_pickup' => $pickup, 'display_index' => 1 ] ] ];
		$order = new CheckoutOrderFixture( [ 'id' => 19, 'items' => [ $item ], 'shipping_items' => [ $shipping ], 'meta' => [ OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT => json_encode( $package, JSON_THROW_ON_ERROR ), OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION => $line['snapshot_version'] ] ] );
		$order->facts['shipping'] = $shipping_amount; return $order;
	}
	public function test_saved_money_and_snapshot_bytes_match_fresh_quote_without_rewrite(): void {
		$order = $this->order(); $before = $order->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ); $line = $order->get_items()[0]->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true );
		self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ) ); self::assertSame( $before, $order->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ) ); self::assertSame( $line, $order->get_items()[0]->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true ) ); self::assertSame( [ 3, 3 ], $this->rate->zone_calls );
	}
	/** A service or download carries no delivery, so it neither needs a saved quote nor stops the goods that do. */
	public function test_goods_that_are_not_shipped_need_no_saved_delivery(): void {
		$GLOBALS['cetech_de_test_wc_products'][30] = new \WC_Product( [ 'id' => 30, 'type' => 'simple', 'virtual' => true ] );
		$service = static fn ( array $meta = [] ): \WC_Order_Item_Product => new \WC_Order_Item_Product( [ 'id' => 2, 'product_id' => 30, 'quantity' => 1, 'meta' => $meta ] );
		$make = static function ( array $items, array $shipping, array $meta, string $total ): CheckoutOrderFixture {
			$order = new CheckoutOrderFixture( [ 'id' => 19, 'items' => $items, 'shipping_items' => $shipping, 'meta' => $meta ] );
			$order->facts['shipping'] = $total;
			return $order;
		};
		$base = $this->order(); $package = [ OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT => $base->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ), OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION => '1' ];
		try {
			foreach ( [ 'classic', 'blocks', 'store_api', 'order_pay' ] as $route ) {
				self::assertTrue( $this->validator()->validate_order( $make( [ $service() ], [], [], '0' ), $route ), $route );
				self::assertTrue( $this->validator()->validate_order( $make( [ ...$base->get_items(), $service() ], $base->get_items( 'shipping' ), $package, '10.00' ), $route ), $route );
			}
			// Nothing is shipped, so nothing may be charged or claimed for delivery.
			self::assertFalse( $this->validator()->validate_order( $make( [ $service() ], [], [], '10.00' ), 'classic' ) );
			self::assertFalse( $this->validator()->validate_order( $make( [ $service() ], $base->get_items( 'shipping' ), [], '10.00' ), 'classic' ) );
			self::assertFalse( $this->validator()->validate_order( $make( [ $service() ], [], $package, '0' ), 'classic' ) );
			// Malformed evidence on the line is still refused.
			self::assertFalse( $this->validator()->validate_order( $make( [ $service( [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => '{' ] ) ], [], [], '0' ), 'classic' ) );
			// The same line is refused as soon as the product is shipped, or can't be read.
			$GLOBALS['cetech_de_test_wc_products'][30] = new \WC_Product( [ 'id' => 30, 'type' => 'simple' ] );
			self::assertFalse( $this->validator()->validate_order( $make( [ $service() ], [], [], '0' ), 'classic' ) );
			unset( $GLOBALS['cetech_de_test_wc_products'][30] );
			self::assertFalse( $this->validator()->validate_order( $make( [ $service() ], [], [], '0' ), 'classic' ) );
		} finally {
			unset( $GLOBALS['cetech_de_test_wc_products'][30] );
		}
	}
	public function test_changed_current_price_refuses_a_new_order_without_repricing(): void {
		foreach ( [ 'classic', 'blocks', 'store_api' ] as $route ) {
			$order = $this->order(); $this->rate->amount = '11'; self::assertFalse( $this->validator()->validate_order( $order, $route ), $route ); self::assertSame( '10.00', $order->get_items( 'shipping' )[0]->get_total() );
		}
	}
	public function test_unpaid_order_keeps_its_own_price_when_the_current_price_changes(): void {
		foreach ( [ '11', '9' ] as $current ) {
			$order = $this->order(); $this->rate->amount = $current;
			self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ), $current );
			self::assertSame( '10.00', $order->get_items( 'shipping' )[0]->get_total() );
		}
	}
	public function test_unpaid_order_cannot_be_paid_when_its_delivery_can_no_longer_be_priced(): void {
		$order = $this->order(); $this->rate->type = 'unsupported'; self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) );
	}
	public function test_unpaid_order_whose_delivery_charge_disagrees_with_its_saved_lines_is_refused(): void {
		foreach ( [ '9', '11', '0' ] as $charged ) {
			self::assertFalse( $this->validator()->validate_order( $this->order( [], $charged ), 'order_pay' ), $charged );
		}
	}
	public function test_group_with_supplier_origin_or_profile_passes_and_still_checks_the_price(): void {
		foreach ( [ '21-l4', '21-s5-o3', '21-l4-s5-o3' ] as $segment ) {
			$this->rate->amount = '10.00';
			$order = $this->order( [ 'delivery_group_id' => 'in_store|delivery|' . $segment ] );
			self::assertTrue( $this->validator()->validate_order( $order, 'classic' ), $segment );
			$this->rate->amount = '11.00';
			self::assertFalse( $this->validator()->validate_order( $order, 'classic' ), $segment );
		}
	}
	public function test_group_naming_another_offer_or_a_malformed_dimension_is_refused(): void {
		foreach ( [ '22-s5', '21-o3-s5', '21-x5', '21-s0' ] as $segment ) {
			self::assertFalse( $this->validator()->validate_order( $this->order( [ 'delivery_group_id' => 'in_store|delivery|' . $segment ] ), 'classic' ), $segment );
		}
	}
	public function test_missing_saved_line_quote_cannot_be_rebuilt_from_current_price(): void { self::assertFalse( $this->validator()->validate_order( $this->order( [ 'quoted_amount' => null, 'quote_status' => 'selection_only' ] ), 'order_pay' ) ); }
	public function test_package_group_identity_cannot_be_forged_to_hide_saved_group_money(): void {
		$order = $this->order(); $raw = json_decode( $order->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ), true, 32, JSON_THROW_ON_ERROR ); $raw['groups'][0]['group_id'] = 'in_store|delivery|o99'; $raw['groups'][0]['package_total_delivery_amount'] = '999'; $order->update_meta_data( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, json_encode( $raw, JSON_THROW_ON_ERROR ) ); self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) );
	}
	public function test_aggregate_saved_shipping_money_must_match_actual_shipping_rows(): void { $order = $this->order(); $order->facts['shipping'] = '0'; self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) ); }
	public function test_changed_currency_and_quantity_or_partial_snapshot_refuse(): void {
		$order = $this->order(); $order->facts['currency'] = 'USD'; self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) );
		self::assertFalse( $this->validator()->validate_order( $this->order( [], '10', 2 ), 'order_pay' ) );
		self::assertFalse( $this->validator()->validate_order( $this->order( [ 'quantity' => '1garbage' ] ), 'order_pay' ) );
	}
	public function test_current_selection_removed_or_resolver_failed_refuses(): void { $this->source->managed = false; self::assertFalse( $this->validator()->validate_order( $this->order(), 'classic' ) ); $this->source->managed = true; $this->source->failed = true; self::assertFalse( $this->validator()->validate_order( $this->order(), 'classic' ) ); }
	public function test_per_item_quote_uses_group_quantity_not_unit_price(): void { $this->rate->type = 'fixed_per_item'; self::assertTrue( $this->validator()->validate_order( $this->order( [ 'quantity' => 2, 'quoted_amount' => '20' ], '20', 2 ), 'order_pay' ) ); self::assertFalse( $this->validator()->validate_order( $this->order( [ 'quantity' => 2 ], '10', 2 ), 'classic' ) ); }
	public function test_two_saved_lines_in_one_group_preserve_fixed_shipment_and_per_item_economics(): void {
		foreach ( [ 'fixed_per_shipment' => '10', 'fixed_per_item' => '20' ] as $type => $amount ) {
			$this->rate->type = $type; $base = $this->order( [], $amount ); $items = $base->get_items(); $items[] = new \WC_Order_Item_Product( [ 'id' => 2, 'product_id' => 10, 'quantity' => 1, 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => json_encode( $this->line_snapshot(), JSON_THROW_ON_ERROR ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => '1' ] ] );
			$order = new CheckoutOrderFixture( [ 'id' => 19, 'items' => $items, 'shipping_items' => $base->get_items( 'shipping' ), 'meta' => [ OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT => $base->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ), OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION => '1' ] ] ); $order->facts['shipping'] = $amount;
			self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ), $type );
		}
	}
	/** Two lines of 10 each may cost 30 together, because only together they reach a price by weight. */
	public function test_lines_that_are_heavy_together_can_still_be_paid_later(): void {
		$base = $this->order( [], '30' ); $items = $base->get_items(); $items[] = new \WC_Order_Item_Product( [ 'id' => 2, 'product_id' => 10, 'quantity' => 1, 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => json_encode( $this->line_snapshot(), JSON_THROW_ON_ERROR ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => '1' ] ] );
		$order = new CheckoutOrderFixture( [ 'id' => 19, 'items' => $items, 'shipping_items' => $base->get_items( 'shipping' ), 'meta' => [ OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT => $base->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ), OrderDeliverySnapshot::META_ORDER_SNAPSHOT_VERSION => '1' ] ] ); $order->facts['shipping'] = '30';
		self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ) );
		self::assertFalse( $this->validator()->validate_order( $order, 'classic' ), 'a new order needs the current price' );
	}
	public function test_pickup_zero_is_real_eligible_selection_not_paused_delivery_fallback(): void {
		$this->source->pickup = true; $context = CustomerCartContext::pickup( 55 );
		$changes = [ 'snapshot_version' => '2', 'fulfilment_choice' => 'store_pickup', 'delivery_offer_id' => null, 'quoted_amount' => null, 'quote_status' => 'selection_only', 'delivery_group_id' => DeliveryGroupIdentity::fromIntentAndContext( [ 'fulfilment_availability' => 'in_store', 'fulfilment_choice' => 'store_pickup' ], $context, true ), 'customer_context_version' => 1, 'pickup_location_id' => 55, 'matching_location' => null, 'delivery_address' => null, 'matching_identity' => null, 'delivery_location_identity' => null ];
		self::assertTrue( $this->validator()->validate_order( $this->order( $changes, '0' ), 'order_pay' ) ); self::assertSame( [], $this->rate->zone_calls );
		$changes['pickup_location_id'] = 56; self::assertFalse( $this->validator()->validate_order( $this->order( $changes, '0' ), 'order_pay' ) );
	}
	public function test_unproved_tax_facts_never_pass_as_zero(): void { $order = $this->order(); $order->get_items( 'shipping' )[0]->tax = '1'; self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) ); }
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_native_tax_per_rate_precision_and_rounded_total_are_distinct(): void {
		eval( 'function wc_tax_enabled():bool{return true;} function wc_round_tax_total($amount){return round((float)$amount,2);} class WC_Tax { public static function get_tax_class_slugs():array{return ["reduced-rate"];} public static function find_shipping_rates(array $location):array{return [5=>["rate"=>2.35]];} public static function calc_tax($amount,array $rates,bool $inclusive):array{return [5=>0.235];} }' );
		$GLOBALS['cetech_de_test_options']['woocommerce_tax_round_at_subtotal'] = 'no'; $GLOBALS['cetech_de_test_options']['woocommerce_shipping_tax_class'] = 'inherit';
		$order = $this->order(); $shipping = $order->get_items( 'shipping' )[0]; $shipping->tax = '0.24'; $shipping->taxes = [ 'total' => [ 5 => '0.2350' ] ]; $order->facts['shipping_tax'] = '0.24';
		self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ) );
		$shipping->tax = '0.2350'; $order->facts['shipping_tax'] = '0.2350'; self::assertFalse( $this->validator()->validate_order( $order, 'order_pay' ) );
	}
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_free_delivery_passes_in_a_shop_with_tax_although_woocommerce_writes_no_tax_rows(): void {
		eval( 'function wc_tax_enabled():bool{return true;} function wc_round_tax_total($amount){return round((float)$amount,2);} class WC_Tax { public static function get_tax_class_slugs():array{return [];} public static function find_shipping_rates(array $location):array{return [5=>["rate"=>15]];} public static function calc_tax($amount,array $rates,bool $inclusive):array{return [5=>0.0];} }' );
		$this->rate->amount = '0'; $order = $this->order( [ 'quoted_amount' => '0.0000' ], '0' ); $shipping = $order->get_items( 'shipping' )[0];
		$shipping->taxes = [ 'total' => [] ]; self::assertTrue( $this->validator()->validate_order( $order, 'classic' ) );
		$shipping->taxes = [ 'total' => [ 5 => '0' ] ]; self::assertTrue( $this->validator()->validate_order( $order, 'classic' ) );
		$shipping->taxes = [ 'total' => [ 5 => '1' ] ]; self::assertFalse( $this->validator()->validate_order( $order, 'classic' ) );
	}
	public function test_a_line_without_a_price_passes_only_where_the_fee_may_be_agreed_after_the_order(): void {
		$make = function ( bool $marked ): CheckoutOrderFixture {
			$order = $this->order( [ 'quoted_amount' => null, 'quote_status' => 'selection_only', 'rate_card_id' => null, 'rate_card_code' => null ], '0' );
			if ( $marked ) { $order->get_items( 'shipping' )[0]->fee = FeeAfterOrder::RATE_META_VALUE; }
			return $order;
		};
		try {
			$this->rate->type = 'fixed_per_shipment'; $this->rate->none = true;
			self::assertFalse( $this->validator()->validate_order( $make( true ), 'classic' ), 'switched off' );
			self::assertTrue( $this->validator()->validate_order( $make( true ), 'order_pay' ), 'an older order can still be paid' );
			FeeAfterOrder::install( static fn (): bool => true );
			self::assertTrue( $this->validator()->validate_order( $make( true ), 'classic' ) );
			self::assertFalse( $this->validator()->validate_order( $make( false ), 'classic' ), 'the customer was not told' );
			$this->rate->none = false;
			self::assertFalse( $this->validator()->validate_order( $make( true ), 'classic' ), 'there is a price now' );
		} finally {
			FeeAfterOrder::install( null );
		}
	}
	public function test_refresh_happens_before_current_eligibility_and_price_read(): void { $this->source->managed = false; self::assertTrue( $this->validator( function (): void { $this->source->managed = true; } )->validate_order( $this->order(), 'classic' ) ); }
	public function test_warmed_zone_match_cannot_admit_after_the_zone_is_deactivated(): void {
		$zones = new InMemoryDestinationZoneRepository();
		$zone = [ 'id' => 3, 'internal_name' => 'Fixture area', 'internal_code' => 'FIXTURE_AREA', 'status' => 'active', 'priority' => 100, 'is_fallback' => false ];
		$zones->save( $zone );
		$rules = new InMemoryDestinationRuleRepository();
		$rules->replaceForZone( 3, [ [ 'rule_type' => 'country', 'rule_value' => 'GH', 'match_mode' => 'exact' ] ] );
		$matcher = new DestinationZoneMatcher( $zones, $rules );
		$this->destination = new PackageDestinationZoneResolver( $matcher );
		$validator = $this->validator( static function () use ( $matcher ): void { $matcher->clearMemoization(); } );
		$order = $this->order();
		$before = $order->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true );
		self::assertTrue( $validator->validate_order( $order, 'order_pay' ) );
		$zone['status'] = 'inactive';
		$zones->save( $zone );
		self::assertFalse( $validator->validate_order( $order, 'order_pay' ) );
		self::assertSame( $before, $order->get_meta( OrderDeliverySnapshot::META_ORDER_QUOTE_SNAPSHOT, true ) );
		self::assertSame( '10.00', $order->get_items( 'shipping' )[0]->get_total() );
	}
	public function test_warmed_zone_match_cannot_admit_after_its_country_rule_changes(): void {
		$zones = new InMemoryDestinationZoneRepository();
		$zones->save( [ 'id' => 3, 'internal_name' => 'Fixture area', 'internal_code' => 'FIXTURE_AREA', 'status' => 'active', 'priority' => 100, 'is_fallback' => false ] );
		$rules = new InMemoryDestinationRuleRepository();
		$rules->replaceForZone( 3, [ [ 'rule_type' => 'country', 'rule_value' => 'GH', 'match_mode' => 'exact' ] ] );
		$matcher = new DestinationZoneMatcher( $zones, $rules );
		$this->destination = new PackageDestinationZoneResolver( $matcher );
		$validator = $this->validator( static function () use ( $matcher ): void { $matcher->clearMemoization(); } );
		$order = $this->order();
		$before = $order->get_items()[0]->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true );
		self::assertTrue( $validator->validate_order( $order, 'classic' ) );
		$rules->replaceForZone( 3, [ [ 'rule_type' => 'country', 'rule_value' => 'US', 'match_mode' => 'exact' ] ] );
		self::assertFalse( $validator->validate_order( $order, 'classic' ) );
		self::assertSame( $before, $order->get_items()[0]->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT, true ) );
	}
	public function test_fingerprint_binds_actual_context_money_and_private_bytes_without_exposing_them(): void { $order = $this->order(); $before = EmergencyCheckoutFacts::order_fingerprint( $order ); self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $before ); $order->facts['city'] = 'Kumasi'; self::assertNotSame( $before, EmergencyCheckoutFacts::order_fingerprint( $order ) ); }
	/** Everyday price rules: a new order is checked against its own goods amount, an older unpaid one is not refused by them. */
	public function test_price_rules_are_checked_on_new_orders_and_not_when_paying_an_older_one(): void {
		$this->rate->rules = [ 'minimum_amount' => '500' ]; $order = $this->order();
		$goods = static function ( string $total ) use ( $order ): void { $item = $order->get_items()[0]; ( function () use ( $total ): void { $this->data['total'] = $total; } )->call( $item ); };
		$goods( '499.99' ); self::assertFalse( $this->validator()->validate_order( $order, 'classic' ) ); self::assertTrue( $this->validator()->validate_order( $order, 'order_pay' ) );
		$goods( '500.00' ); self::assertTrue( $this->validator()->validate_order( $order, 'classic' ) );
		$this->rate->rules = [ 'free_from_amount' => '500' ]; self::assertFalse( $this->validator()->validate_order( $order, 'classic' ) );
		$goods( '499.99' ); self::assertTrue( $this->validator()->validate_order( $order, 'classic' ) );
	}
	public function test_money_equality_is_strict_and_does_not_lose_four_decimal_precision(): void { self::assertSame( 100001, EmergencyCheckoutQuoteValidator::money_units( '10.0001' ) ); self::assertSame( 100000, EmergencyCheckoutQuoteValidator::money_units( '10.00' ) ); foreach ( [ '1e2', '-1', '1.00001', '10 trailing', 10.0, '99999999999999' ] as $bad ) { self::assertNull( EmergencyCheckoutQuoteValidator::money_units( $bad ) ); } }
}
