<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests;

use CetechDeliveryHq\Api\HqApi;
use CetechDeliveryHq\Api\Signature;
use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\MinorMoney;
use CetechDeliveryHq\Master\MasterSets;
use CetechDeliveryHq\Quote\Pricer;
use CetechDeliveryHq\Record\RecordService;
use CetechDeliveryHq\Record\StatusLadder;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Tests\Support\HqTestCase;

final class ApiTest extends HqTestCase {

	public function test_switched_off_it_answers_nothing(): void {
		foreach ( HqApi::ROUTES as [ $method, $path ] ) {
			self::assertProblem( 'hq_paused', $this->call( $method, $path, [ 'x' => 1 ], switched_on: false ) );
		}
		self::assertSame( [], $this->stores->quotes );
	}

	public function test_without_published_rules_it_refuses_instead_of_guessing(): void {
		$this->stores->rules = null;

		self::assertProblem( 'hq_paused', $this->call( 'POST', '/quotes', self::cart() ) );
	}

	public function test_every_call_needs_a_known_key(): void {
		foreach ( HqApi::ROUTES as [ $method, $path ] ) {
			self::assertProblem( 'unauthorised', $this->call( $method, $path, [ 'x' => 1 ], 'nobody-0123456789abcdef' ) );
			self::assertProblem( 'unauthorised', $this->call( $method, $path, [ 'x' => 1 ], headers: [ 'Authorization' => '' ] ) );
		}
	}

	public function test_a_key_makes_only_its_own_calls(): void {
		foreach ( HqApi::ROUTES as [ $method, $path, $roles ] ) {
			foreach ( [ 'shop' => self::SHOP_KEY, 'bridge' => self::BRIDGE_KEY ] as $role => $key ) {
				$code = $this->call( $method, $path, [ 'x' => 1 ], $key )->body['code'];
				self::assertSame( ! in_array( $role, $roles, true ), 'forbidden_call' === $code, "$role $path" );
			}
		}
	}

	public function test_a_key_speaks_only_for_its_own_channels(): void {
		self::assertProblem( 'forbidden_channel', $this->call( 'POST', '/quotes', self::cart(), self::OTHER_KEY ) );
		self::assertProblem( 'forbidden_channel', $this->call( 'GET', '/records/other_shop/1', key: self::BRIDGE_KEY ) );
		self::assertProblem( 'forbidden_channel', $this->call( 'GET', '/rule-sets/current', query: [ 'channel' => 'other_shop' ] ) );
		self::assertProblem( 'unknown_channel', $this->call( 'POST', '/quotes', self::cart( [ 'channel' => 'closed_shop' ] ) ) );
	}

	public function test_a_bridge_cannot_post_a_status_to_another_channels_record(): void {
		$quote  = $this->call( 'POST', '/quotes', self::cart( [ 'channel' => 'other_shop' ] ), self::OTHER_KEY )->body;
		$record = $this->confirm( $quote, [ 'channel' => 'other_shop' ], self::OTHER_KEY )->body;

		self::assertProblem( 'record_unknown', $this->call( 'POST', '/records/' . $record['record_id'] . '/events', [ 'x' => 1 ], self::BRIDGE_KEY ) );
	}

	public function test_a_signature_fits_one_call_only(): void {
		$one  = $this->quote();
		$two  = $this->quote();
		$body = [ 'channel' => 'test_shop', 'store_order_id' => '7', 'charged_total' => [ 'amount' => '10.00', 'currency' => 'XTS' ], 'cart_hash' => $one['cart_hash'] ];
		$sign = fn ( string $path, int $at ): array => [
			'X-HQ-Timestamp' => (string) $at,
			'X-HQ-Signature' => Signature::make( self::secret( self::SHOP_KEY ), $at, 'POST', $path, json_encode( $body ) ),
		];
		$time = $this->now->getTimestamp();
		$path = '/quotes/' . $one['quote_id'] . '/confirm';

		self::assertProblem( 'bad_signature', $this->call( 'POST', '/quotes/' . $two['quote_id'] . '/confirm', $body, headers: $sign( $path, $time ) ) );
		self::assertProblem( 'bad_signature', $this->call( 'POST', $path, [ 'store_order_id' => '8' ] + $body, headers: $sign( $path, $time ) ) );
		self::assertProblem( 'bad_signature', $this->call( 'POST', $path, $body, headers: [ 'X-HQ-Signature' => '' ] ) );
		self::assertProblem( 'stale_timestamp', $this->call( 'POST', $path, $body, headers: $sign( $path, $time - 301 ) ) );
		self::assertSame( [], $this->stores->records );
		self::assertSame( 200, $this->call( 'POST', $path, $body, headers: $sign( $path, $time - 299 ) )->status );
	}

	public function test_a_fault_is_reported_inside_and_not_told_to_the_client(): void {
		$quote                       = $this->quote();
		$this->stores->before_insert = static fn () => throw new \RuntimeException( 'secret table name' );
		$answer                      = $this->confirm( $quote );

		self::assertProblem( 'internal', $answer );
		self::assertStringNotContainsString( 'secret table name', json_encode( $answer->body ) );
		self::assertSame( 'secret table name', $this->faults[0]->getMessage() );
	}

	public function test_masters_replace_a_whole_set_and_count_what_changed(): void {
		$send = fn ( array $items, string $at = '2027-01-02T00:00:00Z', string $kind = 'products' ) => $this->call( 'PUT', '/masters/' . $kind, [ 'source' => 'erpnext', 'generated_at' => $at, 'items' => $items ], self::BRIDGE_KEY );
		$keep = [ 'product_code' => 'T-SMALL', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 0.5 ];

		self::assertSame( [ 'kind' => 'products', 'created' => 1, 'updated' => 1, 'removed' => 1, 'unchanged' => 1, 'refused' => [] ], $send( [ $keep, [ 'product_code' => 'T-BULKY' ], [ 'product_code' => 'NEW' ] ] )->body );
		self::assertProblem( 'stale_masters', $send( [ $keep ], '2027-01-01T23:59:59Z' ) );
		self::assertProblem( 'invalid_request', $send( [] ) );
		self::assertProblem( 'invalid_request', $send( [ $keep, $keep ] ) );
		self::assertProblem( 'invalid_request', $send( [ $keep ], '2027-01-03T00:00:00' ) );
		self::assertProblem( 'not_found', $send( [ $keep ], kind: 'prices' ) );
		self::assertCount( 3, $this->stores->masters['products']['items'] );
	}

	public function test_a_product_hq_cannot_read_is_refused_alone(): void {
		$send = fn ( array $items ) => $this->call( 'PUT', '/masters/products', [ 'source' => 'erpnext', 'generated_at' => '2027-01-02T00:00:00Z', 'items' => $items ], self::BRIDGE_KEY );
		$good = [ 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 0.5 ];
		$sent = $send(
			[
				[ 'product_code' => 'T-NOFACTS' ] + $good,
				[ 'product_code' => 'T-SMALL', 'flags' => [ 'radioactive' ] ] + $good,
				[ 'product_code' => 'T-BULKY', 'packed_weight_kg' => 0 ] + $good,
				[ 'product_code' => 'NEW', 'colour' => 'red' ] + $good,
			]
		);

		self::assertSame( 200, $sent->status );
		self::assertSame( [ 1, 0, 0 ], [ $sent->body['updated'], $sent->body['created'], $sent->body['removed'] ] );
		self::assertSame(
			[ [ 'T-SMALL', 'unknown_value', 'flags' ], [ 'T-BULKY', 'invalid_value', 'packed_weight_kg' ], [ 'NEW', 'unknown_field', 'colour' ] ],
			array_map( static fn ( array $one ): array => [ $one['product_code'], $one['code'], $one['field'] ], $sent->body['refused'] )
		);
		self::assertSame( 'flags has an entry that is not allowed: radioactive.', $sent->body['refused'][0]['reason'] );

		// The good news was taken, and the refused product stops at once, although it was sold before.
		self::assertTrue( $this->quote( [ 'lines' => [ [ 'line_key' => 'L1', 'product_code' => 'T-NOFACTS', 'quantity' => 1 ] ] ] )['payable'] );
		foreach ( [ 'delivery', 'store_pickup' ] as $choice ) {
			$quote = $this->quote( [ 'lines' => [ [ 'line_key' => 'L1', 'product_code' => 'T-SMALL', 'quantity' => 1, 'fulfilment_choice' => $choice ] ] ] );
			self::assertSame( [ [ 'line_key' => 'L1', 'reason' => 'missing_product_facts' ] ], $quote['unpriced_lines'] );
		}

		self::assertSame( [], $send( [ [ 'product_code' => 'T-SMALL' ] + $good ] )->body['refused'] );
		self::assertTrue( $this->quote()['payable'] );
	}

	public function test_a_set_that_is_wrong_itself_is_still_refused_whole(): void {
		$send   = fn ( array $items, string $kind = 'products' ) => $this->call( 'PUT', '/masters/' . $kind, [ 'source' => 'erpnext', 'generated_at' => '2027-01-02T00:00:00Z', 'items' => $items ], self::BRIDGE_KEY );
		$good   = [ 'product_code' => 'GOOD' ];
		$bad    = [ 'product_code' => 'BAD', 'packed_weight_kg' => 0 ];
		$before = $this->stores->masters;

		self::assertProblem( 'invalid_request', $send( [ $bad ] ) );
		self::assertProblem( 'invalid_request', $send( [ $good, [ 'packed_weight_kg' => 1 ] ] ) );
		self::assertProblem( 'invalid_request', $send( [ $good, 'text' ] ) );
		self::assertProblem( 'invalid_request', $send( [ $good, $bad, [ 'product_code' => 'BAD' ] ] ) );
		$place = [ 'id' => 'Shop 1', 'company' => 'Test Company', 'country' => 'GH' ];
		self::assertProblem( 'invalid_request', $send( [ $place, [ 'id' => 'Shop 2', 'country' => 'Ghana' ] + $place ], 'pickup_points' ) );
		self::assertSame( $before, $this->stores->masters );
	}

	public function test_a_shop_gets_the_rules_without_other_shops_settings(): void {
		$answer = $this->call( 'GET', '/rule-sets/current', query: [ 'channel' => 'test_shop' ] );

		self::assertSame( [ 'test_shop' ], array_keys( $answer->body['rules']['channels'] ) );
		self::assertSame( base64_encode( hash_hmac( 'sha256', CanonicalJson::encode( $answer->body['rules'] ), self::secret( self::SHOP_KEY ), true ) ), $answer->body['signature'] );
		self::assertSame( 'test-1', RuleSet::from_array( $answer->body['rules'] )->version );
		self::assertSame( 304, $this->call( 'GET', '/rule-sets/current', headers: [ 'If-None-Match' => $answer->headers['ETag'] ], query: [ 'channel' => 'test_shop' ] )->status );
	}

	public function test_money_keeps_each_currencys_decimals(): void {
		self::assertSame( '10.01', MinorMoney::rounded( '10.0050', 'XTS' )->text() );
		self::assertSame( '10.00', MinorMoney::rounded( '10.0049', 'XTS' )->text() );
		self::assertSame( '1500', MinorMoney::rounded( '1499.5', 'XOF' )->text() );
		self::assertSame( '0.05', MinorMoney::exact( '0.05', 'GHS' )->text() );
		self::assertTrue( MinorMoney::exact( '10', 'GHS' )->equals( MinorMoney::exact( '10.0000', 'GHS' ) ) );
		foreach ( [ '1e3', ' 1', '1,000.00', '', '.5', '-1', '1.001' ] as $bad ) {
			try {
				MinorMoney::exact( $bad, 'GHS' );
				self::fail( "Accepted: $bad" );
			} catch ( \InvalidArgumentException ) {
				$this->addToAssertionCount( 1 );
			}
		}
	}

	/** The published contract and the code must say the same. */
	public function test_the_contract_file_matches_the_code(): void {
		$contract = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/contract/delivery-hq-v1.openapi.json' ), true, 64, JSON_THROW_ON_ERROR );
		$listed   = [];
		foreach ( $contract['paths'] as $path => $calls ) {
			foreach ( $calls as $method => $call ) {
				$signed                                       = in_array( [ '$ref' => '#/components/parameters/Signature' ], $call['parameters'] ?? [], true );
				$listed[ strtoupper( $method ) . ' ' . $path ] = [ $call['tags'], $signed ];
			}
		}
		$built = [];
		foreach ( HqApi::ROUTES as [ $method, $path, $roles, $signed ] ) {
			$built[ "$method $path" ] = [ $roles, $signed ];
		}
		ksort( $listed );
		ksort( $built );
		self::assertSame( $built, $listed );

		$schemas = $contract['components']['schemas'];
		self::assertSame( array_keys( HqProblem::CODES ), $schemas['Problem']['properties']['code']['enum'] );
		self::assertSame( Pricer::REASONS, $schemas['Quote']['properties']['unpriced_lines']['items']['properties']['reason']['enum'] );
		self::assertSame( RecordService::MISMATCHES, $schemas['ConfirmAnswer']['properties']['mismatches']['items']['enum'] );
		self::assertSame( array_keys( StatusLadder::STEPS ), $schemas['Event']['properties']['status']['enum'] );
		self::assertSame( MasterSets::FLAGS, $schemas['ProductFacts']['properties']['flags']['items']['enum'] );
		self::assertSame( RuleSet::SERVICE_LEVELS, $schemas['Offer']['properties']['service_level']['enum'] );
	}

	public function test_real_answers_hold_only_what_the_contract_names(): void {
		$contract = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/contract/delivery-hq-v1.openapi.json' ), true, 64, JSON_THROW_ON_ERROR );
		$quote    = $this->quote();
		$confirm  = $this->confirm( $quote )->body;
		$options  = $this->call( 'GET', '/options', query: [ 'channel' => 'test_shop', 'product_code' => 'T-SMALL', 'country' => 'GH' ] )->body;
		foreach ( [ 'Quote' => $quote, 'QuoteGroup' => $quote['groups'][0], 'Offer' => $quote['groups'][0]['offer'], 'ConfirmAnswer' => $confirm, 'Record' => $confirm['record'], 'OptionsAnswer' => $options ] as $name => $answer ) {
			$schema = $contract['components']['schemas'][ $name ];
			self::assertSame( [], array_diff( array_keys( $answer ), array_keys( $schema['properties'] ) ), "$name says more than the contract" );
			self::assertSame( [], array_diff( $schema['required'], array_keys( $answer ) ), "$name leaves out something required" );
		}
	}
}
