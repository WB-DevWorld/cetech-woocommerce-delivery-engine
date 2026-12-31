<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CustomerContext;

use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\ShopperLocationPrecision;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use CetechDeliveryEngine\Tests\Support\PdpPrecisionTestKit;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use PHPUnit\Framework\TestCase;

final class MatchingLocationOptionsPrecisionTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options']     = [];
		$GLOBALS['cetech_de_test_wc_products'] = [];
		$GLOBALS['cetech_de_test_notices']     = [];

		if ( ! class_exists( 'WooCommerce', false ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval -- test bootstrap only.
		}

		if ( ! function_exists( 'get_woocommerce_currency' ) ) {
			eval( 'function get_woocommerce_currency(): string { return "GHS"; }' ); // phpcs:ignore Squiz.PHP.Eval -- test bootstrap only.
		}

		PdpPrecisionTestKit::enable_flags();
		PdpPrecisionTestKit::seed_simple_product();
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_wc_products'] = [];
		$GLOBALS['cetech_de_test_filters']     = [];
		$_POST                                 = [];
	}

	public function test_greater_accra_broad_selection_needs_locality_precision(): void {
		$fx       = $this->accra_fixture();
		$endpoint = $this->endpoint( $fx );
		$payload  = $endpoint->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->matching_greater_accra() );

		self::assertSame( 'need_precision', $payload['status'] );
		self::assertFalse( $payload['precision']['sufficient'] );
		self::assertSame( ShopperLocationPrecision::LEVEL_LOCALITY, $payload['precision']['required_level'] );
		self::assertSame( ShopperLocationPrecision::REASON_SELECTED_DESCENDANT, $payload['precision']['reason'] );
		self::assertSame( ShopperLocationPrecision::MESSAGE_KEY_LOCALITY, $payload['precision']['message_key'] );
		self::assertSame( CustomerStorefrontCopy::select_city_town_for_exact_fee(), $payload['message'] );
		self::assertTrue( $payload['requires_location'] );
		self::assertArrayNotHasKey( 'default_key', $payload );
		self::assertTrue( $payload['has_pickup'] );
		self::assertSame( [], $this->delivery_options( $payload ) );
		self::assertNotEmpty( $this->pickup_options( $payload ) );
		$encoded = (string) wp_json_encode( $payload );
		self::assertStringNotContainsString( '50.00', $encoded );
		self::assertStringNotContainsString( '30.00', $encoded );
		self::assertStringNotContainsString( 'GH₵30', $encoded );
	}

	public function test_canonical_accra_returns_ok_delivery_quote(): void {
		$fx       = $this->accra_fixture();
		$endpoint = $this->endpoint( $fx );
		$payload  = $endpoint->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->whole( $fx->matching_accra() ) );

		self::assertSame( 'ok', $payload['status'] );
		self::assertTrue( $payload['precision']['sufficient'] );
		$delivery = $this->delivery_options( $payload );
		self::assertNotEmpty( $delivery );
		self::assertSame( '50.0000', (string) ( $delivery[0]['price_amount'] ?? '' ) );
		self::assertNotSame( '30.0000', (string) ( $delivery[0]['price_amount'] ?? '' ) );
		self::assertNotSame( '', (string) ( $payload['default_key'] ?? '' ) );
	}

	public function test_a_typed_town_gets_the_price_of_that_town(): void {
		$fx      = $this->accra_fixture();
		$payload = $this->endpoint( $fx )->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->whole( $fx->matching_typed_accra_without_key() ) );

		self::assertSame( '50.0000', (string) ( $this->delivery_options( $payload )[0]['price_amount'] ?? '' ) );
	}

	public function test_a_town_without_its_area_shows_no_price_and_no_promise(): void {
		$fx      = $this->accra_fixture();
		$payload = $this->endpoint( $fx )->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->matching_accra() );

		self::assertSame( [ 'need_precision', ShopperLocationPrecision::LEVEL_AREA ], [ $payload['status'], $payload['precision']['required_level'] ] );
		self::assertSame( [], $this->delivery_options( $payload ) );
		self::assertStringNotContainsString( '50.00', (string) wp_json_encode( $payload ) );
	}

	public function test_non_accra_greater_accra_locality_allows_broader_quote(): void {
		$fx       = $this->accra_fixture();
		$endpoint = $this->endpoint( $fx );
		$payload  = $endpoint->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->whole( $fx->matching_tema(), 'Community 1' ) );

		self::assertSame( 'ok', $payload['status'] );
		self::assertTrue( $payload['precision']['sufficient'] );
		$delivery = $this->delivery_options( $payload );
		self::assertNotEmpty( $delivery );
		self::assertSame( '30.0000', (string) ( $delivery[0]['price_amount'] ?? '' ) );
		self::assertNotSame( '50.0000', (string) ( $delivery[0]['price_amount'] ?? '' ) );
	}

	public function test_the_date_counts_for_the_place_asked_for_even_when_it_is_not_remembered(): void {
		$fx    = $this->accra_fixture();
		$typed = \CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Tema' ] );

		$this->endpoint( $fx )->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $typed );
		self::assertSame( $typed, \CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces::asked_location() );

		$this->endpoint( $fx )->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, null );
		self::assertNull( \CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces::asked_location() );
	}

	public function test_an_unpublished_product_gets_no_answer_about_delivery(): void {
		$GLOBALS['cetech_de_test_wc_products'][ PdpPrecisionTestKit::PRODUCT_ID ] = new class( [ 'id' => PdpPrecisionTestKit::PRODUCT_ID, 'type' => 'simple' ] ) extends \WC_Product {
			public function get_status(): string {
				return 'draft';
			}
		};
		$fx = $this->accra_fixture();

		$payload = $this->endpoint( $fx )->build_payload( PdpPrecisionTestKit::PRODUCT_ID, 0, $fx->matching_accra() );

		self::assertSame( [ 'unavailable', [] ], [ $payload['status'], $payload['options'] ] );
	}

	private function accra_fixture(): ShopperLocationPrecisionFixture {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_accra_selected_descendants();

		return $fx;
	}

	private function endpoint( ShopperLocationPrecisionFixture $fx ): MatchingLocationOptionsEndpoint {
		$precision = $fx->precision;

		return new MatchingLocationOptionsEndpoint(
			new FeatureFlags(),
			new Requirements(),
			PdpPrecisionTestKit::capture( $precision ),
			PdpPrecisionTestKit::location_aware_quote( $fx ),
			new CustomerBrowsingLocationStore(),
			$precision
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return list<array<string, mixed>>
	 */
	private function delivery_options( array $payload ): array {
		return array_values(
			array_filter(
				$payload['options'],
				static fn ( array $row ): bool => FulfilmentChoice::Delivery->value === (string) ( $row['fulfilment_choice'] ?? '' )
			)
		);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return list<array<string, mixed>>
	 */
	private function pickup_options( array $payload ): array {
		return array_values(
			array_filter(
				$payload['options'],
				static fn ( array $row ): bool => FulfilmentChoice::StorePickup->value === (string) ( $row['fulfilment_choice'] ?? '' )
			)
		);
	}
}
