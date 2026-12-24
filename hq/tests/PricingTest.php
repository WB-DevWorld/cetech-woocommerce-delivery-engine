<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Tests\Support\HqTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PricingTest extends HqTestCase {

	public function test_a_full_quote_is_payable_and_expires(): void {
		$quote = $this->quote();

		self::assertTrue( $quote['payable'] );
		self::assertSame( '2027-01-04T09:30:00Z', $quote['expires_at'] );
		self::assertSame( 'test-1', $quote['rule_set_version'] );
		self::assertSame( [ 'exp' ], array_column( $quote['groups'][0]['alternatives'], 'offer_id' ) );
	}

	public function test_a_cart_that_is_not_fully_priced_is_never_payable(): void {
		self::assertFalse( $this->quote( [ 'lines' => [ self::line( 'L1' ), self::line( 'L2', 'T-BULKY' ) ] ] )['payable'] );
		self::assertFalse( $this->quote( [ 'destination' => [ 'country' => 'GH', 'region' => 'Far Region' ] ] )['payable'] );
	}

	public function test_an_address_outside_every_area_does_not_become_a_free_pickup(): void {
		$quote = $this->quote( [ 'destination' => [ 'country' => 'GH', 'region' => 'Far Region' ] ] );

		self::assertSame( [ [ 'line_key' => 'L1', 'reason' => 'outside_area' ] ], $quote['unpriced_lines'] );
	}

	public function test_a_country_the_channel_does_not_serve_is_outside_even_with_an_everywhere_else_area(): void {
		$rules                             = self::rules();
		$rules['areas']['rest']            = [ 'name' => 'Rest', 'everywhere_else' => true ];
		$rules['rate_cards']['std_rest']   = [ 'area' => 'rest', 'amount' => '35.00' ] + $rules['rate_cards']['std_a'];
		$this->stores->rules               = RuleSet::from_array( $rules );

		self::assertSame( '35.00', $this->quote( [ 'destination' => [ 'country' => 'GH', 'region' => 'Far Region' ] ] )['total']['amount'] );
		self::assertSame( 'not_deliverable', $this->quote( [ 'destination' => [ 'country' => 'TG' ] ] )['status'] );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, string}>
	 */
	public static function unpriced_lines(): iterable {
		yield 'no weight' => [ self::line( 'L1', 'T-NOFACTS' ), 'missing_product_facts' ];
		yield 'not known' => [ self::line( 'L1', 'T-NEW' ), 'product_unknown' ];
		yield 'offer that does not exist' => [ [ 'offer_id' => 'drone' ] + self::line( 'L1' ), 'no_offer' ];
		yield 'offer of the other kind' => [ [ 'offer_id' => 'std', 'fulfilment_choice' => 'store_pickup' ] + self::line( 'L1' ), 'no_offer' ];
		yield 'bulky delivery' => [ [ 'fulfilment_choice' => 'delivery' ] + self::line( 'L1', 'T-BULKY' ), 'needs_staff_quote' ];
	}

	/**
	 * @param array<string, mixed> $line
	 */
	#[DataProvider( 'unpriced_lines' )]
	public function test_what_cannot_be_priced_says_why( array $line, string $reason ): void {
		$quote = $this->quote( [ 'lines' => [ $line ] ] );

		self::assertSame( 'not_deliverable', $quote['status'] );
		self::assertSame( [ [ 'line_key' => 'L1', 'reason' => $reason ] ], $quote['unpriced_lines'] );
	}

	public function test_a_bulky_product_can_still_be_collected(): void {
		self::assertSame( 'priced', $this->quote( [ 'lines' => [ [ 'fulfilment_choice' => 'store_pickup' ] + self::line( 'L1', 'T-BULKY' ) ] ] )['status'] );
	}

	public function test_products_that_were_switched_off_or_cannot_be_collected_get_no_offer(): void {
		$this->facts(
			[
				[ 'product_code' => 'OFF', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1, 'disabled' => true ],
				[ 'product_code' => 'NOPICK', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1, 'pickup_allowed' => false ],
				[ 'product_code' => 'NOCLASS', 'packed_weight_kg' => 1 ],
			]
		);
		$quote = $this->quote( [ 'lines' => [ self::line( 'L1', 'OFF' ), [ 'fulfilment_choice' => 'store_pickup' ] + self::line( 'L2', 'NOPICK' ), self::line( 'L3', 'NOCLASS' ) ] ] );

		self::assertSame( [ 'no_offer', 'no_offer', 'missing_product_facts' ], array_column( $quote['unpriced_lines'], 'reason' ) );
	}

	public function test_lines_with_the_same_offer_share_one_charge(): void {
		$quote = $this->quote( [ 'lines' => [ self::line( 'L1' ), self::line( 'L2' ) ] ] );

		self::assertCount( 1, $quote['groups'] );
		self::assertSame( [ 'L1', 'L2' ], $quote['groups'][0]['line_keys'] );
		self::assertSame( '10.00', $quote['total']['amount'] );
	}

	public function test_a_charge_per_item_counts_every_item_in_the_group(): void {
		$rules                                      = self::rules();
		$rules['rate_cards']['std_a']['charge_type'] = 'fixed_per_item';
		$rules['rate_cards']['std_a']['amount']      = '0.35';
		$this->stores->rules                        = RuleSet::from_array( $rules );

		self::assertSame( '1.75', $this->quote( [ 'lines' => [ [ 'quantity' => 2 ] + self::line( 'L1' ), [ 'quantity' => 3 ] + self::line( 'L2' ) ] ] )['total']['amount'] );
	}

	public function test_goods_from_two_origins_travel_and_cost_separately(): void {
		$rules                             = self::rules();
		$rules['rate_cards']['std_a_far']  = [ 'origin_id' => 'Far Store', 'amount' => '15.00' ] + $rules['rate_cards']['std_a'];
		$this->stores->rules               = RuleSet::from_array( $rules );
		$this->facts(
			[
				[ 'product_code' => 'NEAR', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1, 'origin_id' => 'Near Store' ],
				[ 'product_code' => 'FAR', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1, 'origin_id' => 'Far Store' ],
			]
		);
		$quote = $this->quote( [ 'lines' => [ self::line( 'L1', 'NEAR' ), self::line( 'L2', 'FAR' ) ] ] );

		self::assertSame( [ 'Near Store', 'Far Store' ], array_column( $quote['groups'], 'origin_id' ) );
		self::assertSame( [ '10.00', '15.00' ], array_map( static fn ( array $group ): string => $group['price']['amount'], $quote['groups'] ) );
		self::assertSame( '25.00', $quote['total']['amount'] );
	}

	public function test_the_default_offer_gives_way_only_to_another_delivery(): void {
		$rules = self::rules();
		unset( $rules['rate_cards']['std_a'] );
		$this->stores->rules = RuleSet::from_array( $rules );
		self::assertSame( 'exp', $this->quote()['groups'][0]['offer']['offer_id'] );

		unset( $rules['rate_cards']['exp_a'] );
		$this->stores->rules = RuleSet::from_array( $rules );
		self::assertSame( 'no_offer', $this->quote()['unpriced_lines'][0]['reason'] );
	}

	public function test_a_rate_card_outside_its_dates_is_not_used(): void {
		$rules                                    = self::rules();
		$rules['rate_cards']['std_a']['valid_to'] = '2020-01-01T00:00:00Z';
		$this->stores->rules                      = RuleSet::from_array( $rules );

		self::assertSame( 'exp', $this->quote()['groups'][0]['offer']['offer_id'] );
	}

	public function test_a_closed_or_unknown_pickup_point_offers_no_pickup(): void {
		$rules                                      = self::rules();
		$rules['offers']['pick']['pickup_point_id'] = 'Shop 1';
		$this->stores->rules                        = RuleSet::from_array( $rules );
		$pickup                                     = [ 'lines' => [ [ 'fulfilment_choice' => 'store_pickup' ] + self::line( 'L1' ) ] ];
		self::assertSame( 'not_deliverable', $this->quote( $pickup )['status'] );

		$point = [ 'id' => 'Shop 1', 'company' => 'Test Company', 'country' => 'GH' ];
		foreach ( [ [ false, 'priced' ], [ true, 'not_deliverable' ] ] as [ $disabled, $status ] ) {
			$sent = $this->call( 'PUT', '/masters/pickup_points', [ 'source' => 'test', 'generated_at' => '2027-01-01T00:00:00Z', 'items' => [ [ 'disabled' => $disabled ] + $point ] ], self::BRIDGE_KEY );
			self::assertSame( 200, $sent->status );
			self::assertSame( $status, $this->quote( $pickup )['status'] );
		}
	}

	public function test_options_lists_delivery_and_pickup_with_prices(): void {
		$query  = [ 'channel' => 'test_shop', 'product_code' => 'T-SMALL', 'country' => 'GH', 'region' => 'Test Region' ];
		$answer = $this->call( 'GET', '/options', query: $query );
		self::assertSame( [ 'std' => '10.00', 'exp' => '20.00', 'pick' => '0.00' ], array_column( array_map( static fn ( array $offer ): array => [ $offer['offer_id'], $offer['price']['amount'] ], $answer->body['offers'] ), 1, 0 ) );

		$far = $this->call( 'GET', '/options', query: [ 'product_code' => 'T-SMALL', 'region' => 'Far Region' ] + $query );
		self::assertSame( [ 'pick' ], array_column( $far->body['offers'], 'offer_id' ) );
		self::assertProblem( 'unknown_product', $this->call( 'GET', '/options', query: [ 'product_code' => 'T-NEW' ] + $query ) );
	}

	/**
	 * @param array<string, mixed> $flag_rules
	 * @param array<string, mixed> $class      Changes to the small_parcel class.
	 */
	private function flagged( array $flag_rules, array $class = [] ): void {
		$rules                                     = self::rules();
		$rules['flag_rules']                       = $flag_rules;
		$rules['delivery_classes']['small_parcel'] = $class + $rules['delivery_classes']['small_parcel'];
		$this->stores->rules                       = RuleSet::from_array( $rules );
		$item                                      = [ 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1 ];
		$this->facts(
			[
				[ 'product_code' => 'PLAIN', 'flags' => [] ] + $item,
				[ 'product_code' => 'UNSEEN' ] + $item,
				[ 'product_code' => 'PAINT', 'flags' => [ 'flammable' ] ] + $item,
				[ 'product_code' => 'BOTH', 'flags' => [ 'battery', 'flammable' ] ] + $item,
			]
		);
	}

	/**
	 * @return list<string>
	 */
	private function offered( string $product ): array {
		return array_column( $this->call( 'GET', '/options', query: [ 'channel' => 'test_shop', 'product_code' => $product, 'country' => 'GH', 'region' => 'Test Region' ] )->body['offers'], 'offer_id' );
	}

	public function test_flags_change_nothing_until_a_rule_names_them(): void {
		$this->flagged( [] );
		foreach ( [ 'PLAIN', 'UNSEEN', 'PAINT', 'BOTH' ] as $product ) {
			self::assertSame( [ 'std', 'exp', 'pick' ], $this->offered( $product ) );
		}

		$this->flagged( [ 'fragile' => [ 'staff_quote' => true ] ] );
		self::assertSame( [ 'std', 'exp', 'pick' ], $this->offered( 'BOTH' ) );
	}

	public function test_a_flag_can_keep_goods_from_an_offer(): void {
		$this->flagged( [ 'flammable' => [ 'never_offers' => [ 'std' ] ] ] );

		self::assertSame( [ 'exp', 'pick' ], $this->offered( 'PAINT' ) );
		self::assertSame( [ 'std', 'exp', 'pick' ], $this->offered( 'PLAIN' ) );
		// The next delivery takes the place of the default one, and asking for the forbidden one fails.
		self::assertSame( 'exp', $this->quote( [ 'lines' => [ self::line( 'L1', 'PAINT' ) ] ] )['groups'][0]['offer']['offer_id'] );
		$asked = $this->quote( [ 'lines' => [ [ 'offer_id' => 'std' ] + self::line( 'L1', 'PAINT' ) ] ] );
		self::assertSame( [ [ 'line_key' => 'L1', 'reason' => 'no_offer' ] ], $asked['unpriced_lines'] );
	}

	public function test_a_mixed_cart_never_offers_the_forbidden_offer_to_the_flagged_goods(): void {
		$this->flagged( [ 'flammable' => [ 'never_offers' => [ 'exp' ] ] ] );
		$quote = $this->quote( [ 'lines' => [ self::line( 'L1', 'PLAIN' ), self::line( 'L2', 'PAINT' ) ] ] );

		self::assertCount( 1, $quote['groups'] );
		self::assertSame( [], $quote['groups'][0]['alternatives'] );
	}

	public function test_goods_with_every_delivery_forbidden_do_not_become_a_free_pickup(): void {
		$this->flagged( [ 'flammable' => [ 'never_offers' => [ 'std', 'exp' ] ] ] );

		self::assertSame( 'no_offer', $this->quote( [ 'lines' => [ self::line( 'L1', 'PAINT' ) ] ] )['unpriced_lines'][0]['reason'] );
		self::assertSame( [ 'pick' ], $this->offered( 'PAINT' ) );
	}

	public function test_the_strictest_flag_wins(): void {
		$this->flagged( [ 'battery' => [ 'never_offers' => [ 'exp' ] ], 'flammable' => [ 'never_offers' => [ 'std' ] ] ] );
		self::assertSame( [ 'pick' ], $this->offered( 'BOTH' ) );

		$this->flagged( [ 'battery' => [ 'never_offers' => [ 'exp' ] ], 'flammable' => [ 'staff_quote' => true ] ] );
		self::assertSame( 'needs_staff_quote', $this->quote( [ 'lines' => [ self::line( 'L1', 'BOTH' ) ] ] )['unpriced_lines'][0]['reason'] );
		self::assertSame( [ 'pick' ], $this->offered( 'BOTH' ) );
	}

	public function test_a_class_can_ask_whether_anybody_looked_at_the_flags(): void {
		$this->flagged( [ 'flammable' => [ 'never_offers' => [ 'std' ] ] ], [ 'needs_flags' => true ] );

		self::assertSame( 'missing_product_facts', $this->quote( [ 'lines' => [ self::line( 'L1', 'UNSEEN' ) ] ] )['unpriced_lines'][0]['reason'] );
		self::assertSame( [ 'pick' ], $this->offered( 'UNSEEN' ) );
		self::assertSame( [ 'std', 'exp', 'pick' ], $this->offered( 'PLAIN' ) );
	}

	public function test_too_many_pieces_of_one_class_need_a_staff_quote(): void {
		$cart = fn ( int ...$pieces ): array => $this->quote( [ 'lines' => array_map( static fn ( int $count, int $n ): array => [ 'quantity' => $count ] + self::line( "L$n" ), $pieces, array_keys( $pieces ) ) ] );
		self::assertTrue( $cart( 600 )['payable'] );

		$rules = self::rules();
		$rules['delivery_classes']['small_parcel']['max_pieces'] = 5;
		$this->stores->rules                                     = RuleSet::from_array( $rules );
		self::assertTrue( $cart( 5 )['payable'] );
		self::assertTrue( $cart( 2, 3 )['payable'] );
		self::assertSame( [ [ 'line_key' => 'L0', 'reason' => 'needs_staff_quote' ] ], $cart( 6 )['unpriced_lines'] );
		$options = fn ( string $pieces ): array => array_column( $this->call( 'GET', '/options', query: [ 'channel' => 'test_shop', 'product_code' => 'T-SMALL', 'country' => 'GH', 'region' => 'Test Region', 'quantity' => $pieces ] )->body['offers'], 'offer_id' );
		self::assertSame( [ 'std', 'exp', 'pick' ], $options( '5' ) );
		self::assertSame( [ 'pick' ], $options( '6' ) );
		// Six pieces in two lines are still six pieces.
		self::assertSame( [ 'needs_staff_quote', 'needs_staff_quote' ], array_column( $cart( 3, 3 )['unpriced_lines'], 'reason' ) );
	}

	public function test_the_piece_limit_counts_deliveries_from_one_origin_only(): void {
		$rules = self::rules();
		$rules['delivery_classes']['small_parcel']['max_pieces'] = 5;
		$this->stores->rules                                     = RuleSet::from_array( $rules );
		$item = [ 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1 ];
		$this->facts( [ [ 'product_code' => 'NEAR', 'origin_id' => 'Near Store' ] + $item, [ 'product_code' => 'FAR', 'origin_id' => 'Far Store' ] + $item ] );
		$four = [ 'quantity' => 4 ];

		self::assertTrue( $this->quote( [ 'lines' => [ $four + self::line( 'L1', 'NEAR' ), $four + self::line( 'L2', 'FAR' ) ] ] )['payable'] );
		self::assertTrue( $this->quote( [ 'lines' => [ $four + self::line( 'L1', 'NEAR' ), [ 'fulfilment_choice' => 'store_pickup', 'quantity' => 9 ] + self::line( 'L2', 'NEAR' ) ] ] )['payable'] );
	}

	public function test_the_bridge_can_send_every_mark_and_a_rule_can_use_it(): void {
		$rules               = self::rules();
		$rules['flag_rules'] = [ 'dangerous' => [ 'never_offers' => [ 'std', 'exp' ] ] ];
		$this->stores->rules = RuleSet::from_array( $rules );
		$send                = fn ( array $flags ) => $this->call( 'PUT', '/masters/products', [ 'source' => 'test', 'generated_at' => '2027-01-02T00:00:00Z', 'items' => [ [ 'product_code' => 'ACID', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 1, 'flags' => $flags ] ] ], self::BRIDGE_KEY );

		self::assertSame( 200, $send( [ 'battery', 'flammable', 'dangerous', 'fragile', 'oversize' ] )->status );
		self::assertSame( [ 'pick' ], $this->offered( 'ACID' ) );
		self::assertProblem( 'invalid_request', $send( [ 'dangerous', 'radioactive' ] ) );
		self::assertSame( [ 'pick' ], $this->offered( 'ACID' ) );
	}

	public function test_a_class_can_be_for_collection_only(): void {
		$rules = self::rules();
		$rules['delivery_classes']['small_parcel']['offers'] = [ 'pick' ];
		$this->stores->rules                                 = RuleSet::from_array( $rules );

		self::assertSame( 'pick', $this->quote()['groups'][0]['offer']['offer_id'] );
		self::assertSame( 'no_offer', $this->quote( [ 'lines' => [ [ 'fulfilment_choice' => 'delivery' ] + self::line( 'L1' ) ] ] )['unpriced_lines'][0]['reason'] );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>}>
	 */
	public static function refused_carts(): iterable {
		yield 'another currency' => [ [ 'currency' => 'USD' ] ];
		yield 'a seller, until its fields are agreed' => [ [ 'seller' => 'somebody' ] ];
		yield 'no lines' => [ [ 'lines' => [] ] ];
		yield 'the same line twice' => [ [ 'lines' => [ self::line( 'L1' ), self::line( 'L1' ) ] ] ];
		yield 'no quantity' => [ [ 'lines' => [ [ 'quantity' => 0 ] + self::line( 'L1' ) ] ] ];
		yield 'a quantity as text' => [ [ 'lines' => [ [ 'quantity' => '2' ] + self::line( 'L1' ) ] ] ];
		yield 'no country' => [ [ 'destination' => [ 'town' => 'Zone A Town' ] ] ];
		yield 'a country name' => [ [ 'destination' => [ 'country' => 'Ghana' ] ] ];
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	#[DataProvider( 'refused_carts' )]
	public function test_a_cart_hq_does_not_fully_understand_is_refused( array $changes ): void {
		self::assertProblem( 'invalid_request', $this->call( 'POST', '/quotes', self::cart( $changes ) ) );
		self::assertSame( [], $this->stores->quotes );
	}

	public function test_the_cart_hash_follows_what_sets_the_price_only(): void {
		$hash  = $this->quote()['cart_hash'];
		$place = self::cart()['destination'];

		self::assertSame( $hash, $this->quote( [ 'destination' => $place + [ 'landmark' => 'Blue gate' ] ] )['cart_hash'] );
		self::assertNotSame( $hash, $this->quote( [ 'destination' => [ 'town' => 'Elsewhere' ] + $place ] )['cart_hash'] );
		self::assertNotSame( $hash, $this->quote( [ 'lines' => [ [ 'quantity' => 3 ] + self::line( 'L1' ) ] ] )['cart_hash'] );

		$two = [ self::line( 'L1' ), self::line( 'L2' ) ];
		self::assertSame( $this->quote( [ 'lines' => $two ] )['cart_hash'], $this->quote( [ 'lines' => array_reverse( $two ) ] )['cart_hash'] );
	}

	/**
	 * @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>}>
	 */
	public static function broken_rules(): iterable {
		$with = static fn ( string $part, string $code, array $row ): callable => static function ( array $rules ) use ( $part, $code, $row ): array {
			$rules[ $part ][ $code ] = $row + ( $rules[ $part ][ $code ] ?? [] );

			return $rules;
		};
		yield 'format' => [ static fn ( array $rules ): array => [ 'format' => 'other/1' ] + $rules ];
		yield 'a card for a missing area' => [ $with( 'rate_cards', 'std_a', [ 'area' => 'nowhere' ] ) ];
		yield 'a card for a pickup' => [ $with( 'rate_cards', 'std_a', [ 'offer_id' => 'pick' ] ) ];
		yield 'a price as a number' => [ $with( 'rate_cards', 'std_a', [ 'amount' => 10 ] ) ];
		yield 'a negative price' => [ $with( 'rate_cards', 'std_a', [ 'amount' => '-1.00' ] ) ];
		yield 'more decimals than the currency' => [ $with( 'rate_cards', 'std_a', [ 'amount' => '1.005' ] ) ];
		yield 'an area with no rules' => [ $with( 'areas', 'zone_a', [ 'rules' => [] ] ) ];
		yield 'a class with a missing offer' => [ $with( 'delivery_classes', 'small_parcel', [ 'offers' => [ 'std', 'drone' ] ] ) ];
		yield 'a channel with no country' => [ $with( 'channels', 'test_shop', [ 'countries' => [] ] ) ];
		yield 'a rule for a flag that does not exist' => [ $with( 'flag_rules', 'flamable', [ 'staff_quote' => true ] ) ];
		yield 'a flag rule with a missing offer' => [ $with( 'flag_rules', 'flammable', [ 'never_offers' => [ 'drone' ] ] ) ];
		yield 'a flag rule for a pickup' => [ $with( 'flag_rules', 'flammable', [ 'never_offers' => [ 'pick' ] ] ) ];
		yield 'a flag rule that forbids nothing' => [ $with( 'flag_rules', 'flammable', [ 'staff_quote' => false ] ) ];
		yield 'a limit of no pieces' => [ $with( 'delivery_classes', 'small_parcel', [ 'max_pieces' => 0 ] ) ];
		yield 'a misspelt field' => [ $with( 'offers', 'std', [ 'lable' => 'Standard' ] ) ];
	}

	#[DataProvider( 'broken_rules' )]
	public function test_a_rule_set_with_a_mistake_cannot_be_used( callable $break ): void {
		$this->expectException( HqProblem::class );
		RuleSet::from_array( $break( self::rules() ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function line( string $key, string $product = 'T-SMALL' ): array {
		return [ 'line_key' => $key, 'product_code' => $product, 'quantity' => 1 ];
	}
}
