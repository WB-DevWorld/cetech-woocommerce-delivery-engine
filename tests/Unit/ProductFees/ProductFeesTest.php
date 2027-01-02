<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ProductFees;

use CetechDeliveryEngine\Application\ProductFees\ProductCountryFees;
use CetechDeliveryEngine\Application\ProductFees\ProductFeesImport;
use CetechDeliveryEngine\Application\RateQuote\ParcelContents;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteResult;
use CetechDeliveryEngine\Domain\ProductFees\CountryFees;
use CetechDeliveryEngine\Domain\ProductFees\InvalidCountryFees;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryQuoteRateCardRepository;
use PHPUnit\Framework\TestCase;

/** Delivery, import duty and customs fee of each product, per country. */
final class ProductFeesTest extends TestCase {

	private const KEYS = [ 'cetech_de_test_post_meta', 'cetech_de_test_post_parents', 'cetech_de_test_skus', 'cetech_de_test_options' ];

	/** @var array<string, mixed> */
	private array $saved = [];

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/product-fees-stubs.php';
		foreach ( self::KEYS as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['cetech_de_test_post_meta']    = [];
		$GLOBALS['cetech_de_test_post_parents'] = [ 11 => 10 ];
		$GLOBALS['cetech_de_test_skus']         = [ 'CHAIR' => 10, 'CHAIR-RED' => 11, 'LAMP' => 20 ];
		$GLOBALS['cetech_de_test_options']['woocommerce_currency'] = 'GHS';
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
	}

	public function test_every_piece_pays_all_three_and_the_parts_add_up(): void {
		$this->store( 10, [ 'US' => self::row( '300', '120.55', '20' ) ] );
		$this->store( 20, [ 'US' => self::row( '100', '10', '0' ) ] );

		$result = $this->quote( [ 10 => 2, 20 => 1 ] );

		self::assertSame( '991.1000', $result->amount?->amount() );
		self::assertSame( [ '700.0000', '251.1000', '40.0000' ], array_values( $result->parts?->rate_meta() ?? [] ) );
		self::assertTrue( $result->parts?->has_import_charges() );
	}

	public function test_with_an_amount_for_further_pieces_only_the_dearest_pays_delivery_in_full(): void {
		$this->store( 10, [ 'US' => self::row( '300', '0', '0', '50' ) ] );
		$this->store( 20, [ 'US' => self::row( '100', '0', '0', '30' ) ] );

		self::assertSame( '410.0000', $this->quote( [ 20 => 2, 10 => 2 ] )->amount?->amount(), '300 + 50 + 30 + 30' );
		self::assertSame( '130.0000', $this->quote( [ 20 => 2 ] )->amount?->amount() );
		self::assertFalse( $this->quote( [ 20 => 2 ] )->parts?->has_import_charges() );
	}

	public function test_a_product_without_fees_for_the_country_has_no_price_and_is_never_free(): void {
		$this->store( 10, [ 'US' => self::row( '300', '0', '0' ) ] );

		foreach ( [ $this->quote( [ 10 => 1, 20 => 1 ] ), $this->quote( [ 10 => 1 ], 'GB' ), $this->quote( [ 20 => 1 ] ) ] as $result ) {
			self::assertFalse( $result->success );
			self::assertNull( $result->amount );
			self::assertSame( RateQuoteEngine::ERROR_NO_PRODUCT_FEES, $result->error_code );
		}
		self::assertSame( RateQuoteEngine::ERROR_PRODUCT_NEEDED, $this->quote( [ 10 => 1 ], '' )->error_code );
	}

	public function test_a_typed_zero_is_a_price(): void {
		$this->store( 10, [ 'US' => self::row( '0', '0', '0' ) ] );

		self::assertSame( '0.0000', $this->quote( [ 10 => 1 ] )->amount?->amount() );
	}

	public function test_a_variation_takes_a_missing_country_from_its_product(): void {
		$this->store( 10, [ 'US' => self::row( '300', '0', '0' ), 'GB' => self::row( '200', '0', '0' ) ] );
		$this->store( 11, [ 'US' => self::row( '350', '0', '0' ) ] );

		self::assertSame( '350.0000', $this->quote( [ 11 => 1 ] )->amount?->amount() );
		self::assertSame( '200.0000', $this->quote( [ 11 => 1 ], 'GB' )->amount?->amount() );
	}

	public function test_damaged_or_foreign_currency_fees_have_no_price(): void {
		$GLOBALS['cetech_de_test_post_meta'][10][ ProductCountryFees::META_KEY ] = [ 'currency' => 'GHS', 'countries' => [ 'US' => [ 'delivery' => '5' ] ] ];
		self::assertFalse( $this->quote( [ 10 => 1 ] )->success );

		$this->store( 10, [ 'US' => self::row( '300', '0', '0' ) ], 'EUR' );
		self::assertFalse( $this->quote( [ 10 => 1 ] )->success, 'No rate from euros.' );
	}

	/** @dataProvider wrong_rows */
	public function test_a_wrong_amount_is_named( array $row, string $field ): void {
		try {
			CountryFees::from_input( 'GHS', [ 'US' => $row ] );
			self::fail( 'Accepted.' );
		} catch ( InvalidCountryFees $invalid ) {
			self::assertSame( $field, $invalid->field );
		}
	}

	/** @return iterable<string, array{array<string, mixed>, string}> */
	public static function wrong_rows(): iterable {
		yield 'missing' => [ [ 'delivery' => '5', 'customs_fee' => '0' ], 'US.import_duty' ];
		yield 'empty' => [ self::row( '5', '', '0' ), 'US.import_duty' ];
		yield 'thousands mark' => [ self::row( '1,250', '0', '0' ), 'US.delivery' ];
		yield 'space' => [ self::row( '12 50', '0', '0' ), 'US.delivery' ];
		yield 'line break' => [ self::row( "12\n", '0', '0' ), 'US.delivery' ];
		yield 'negative' => [ self::row( '5', '0', '-1' ), 'US.customs_fee' ];
		yield 'three decimals' => [ self::row( '5.005', '0', '0' ), 'US.delivery' ];
		yield 'further piece above the first' => [ self::row( '5', '0', '0', '6' ), 'US.further_piece' ];
		yield 'unknown field' => [ self::row( '5', '0', '0' ) + [ 'dutty' => '9' ], 'US.dutty' ];
	}

	public function test_import_judges_each_product_alone_and_a_repeat_changes_nothing(): void {
		$send = [
			[ 'sku' => 'CHAIR', 'countries' => [ 'US' => self::row( 300, '120.5', 0 ) ] ],
			[ 'sku' => 'LAMP', 'countries' => [ 'US' => [ 'delivery' => '5' ] ] ],
			[ 'sku' => 'NOBODY', 'countries' => [] ],
			[ 'sku' => 'CHAIR', 'countries' => [] ],
		];
		$import = new ProductFeesImport();

		self::assertSame( 'saved', $import->take( 'GHS', $send, true )['products'][0]['state'] );
		self::assertSame( [], $GLOBALS['cetech_de_test_post_meta'], 'A dry run saves nothing.' );

		$answers = $import->take( 'GHS', $send, false )['products'];
		self::assertSame( [ 'saved', 'refused', 'refused', 'refused' ], array_column( $answers, 'state' ) );
		self::assertSame( [ null, 'invalid_fees', 'unknown_sku', 'repeated_sku' ], array_column( $answers, 'reason' ) );
		self::assertSame( 'US.import_duty', $answers[1]['field'] );
		self::assertSame( [ 'US' => self::row( '300.00', '120.50', '0.00' ) ], $import->read( 'CHAIR' )['countries'] ?? null );
		self::assertSame( 'unchanged', $import->take( 'GHS', $send, false )['products'][0]['state'] );

		self::assertSame( 'saved', $import->take( 'GHS', [ [ 'sku' => 'CHAIR', 'countries' => [] ] ], false )['products'][0]['state'] );
		self::assertSame( [], $import->read( 'CHAIR' )['countries'] ?? null );
		self::assertSame( 'unchanged', $import->take( 'GHS', [ [ 'sku' => 'CHAIR', 'countries' => [] ] ], false )['products'][0]['state'] );
		self::assertNull( $import->read( 'NOBODY' ) );
	}

	/** @return array<string, mixed> */
	private static function row( mixed $delivery, mixed $duty, mixed $customs, ?string $further = null ): array {
		return [ 'delivery' => $delivery, 'import_duty' => $duty, 'customs_fee' => $customs ] + ( null === $further ? [] : [ 'further_piece' => $further ] );
	}

	/** @param array<string, array<string, mixed>> $countries */
	private function store( int $id, array $countries, string $currency = 'GHS' ): void {
		$GLOBALS['cetech_de_test_post_meta'][ $id ][ ProductCountryFees::META_KEY ] = CountryFees::from_input( $currency, $countries )->to_array();
	}

	/** @param array<int, int> $pieces */
	private function quote( array $pieces, string $country = 'US' ): RateQuoteResult {
		$items = [];
		foreach ( $pieces as $id => $quantity ) {
			$items[] = [ 'product_id' => $id, 'quantity' => $quantity ];
		}
		$card = [ 'id' => 1, 'internal_code' => 'air', 'delivery_offer_id' => 2, 'destination_zone_id' => 3, 'charge_type' => 'product_fees', 'base_amount' => '0', 'base_currency' => 'GHS', 'status' => 'active' ];

		return ( new RateQuoteEngine( new InMemoryQuoteRateCardRepository( [ $card ] ) ) )->quote(
			new RateQuoteRequest( 2, 3, array_sum( $pieces ), new CurrencyCode( 'GHS' ), contents: ParcelContents::of_cart_items( $items ), country: $country )
		);
	}
}
