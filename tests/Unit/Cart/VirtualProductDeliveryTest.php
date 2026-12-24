<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Cart;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Tests\Support\PdpPrecisionTestKit;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use PHPUnit\Framework\TestCase;

/** Shop-wide delivery settings reach every product. A service or a download has nothing to deliver. */
final class VirtualProductDeliveryTest extends TestCase {
	private ShopperLocationPrecisionFixture $fx;

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_notices'] = [];
		if ( ! class_exists( 'WooCommerce', false ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval -- test bootstrap only.
		}
		PdpPrecisionTestKit::enable_quote_runtime();
		$_POST    = [];
		$this->fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc_products'][ PdpPrecisionTestKit::PRODUCT_ID ] );
		$GLOBALS['cetech_de_test_notices'] = [];
	}

	public function test_a_shipped_product_must_have_a_delivery_choice(): void {
		$this->product( false );
		$capture = PdpPrecisionTestKit::capture( $this->fx->precision );

		self::assertSame( 'required', $capture->assess_product_selection( PdpPrecisionTestKit::PRODUCT_ID, 0 )['requirement'] );
		self::assertFalse( $capture->validate_add_to_cart( true, PdpPrecisionTestKit::PRODUCT_ID, 1 ) );
		self::assertNotSame( '', $this->selector( false ) );
		self::assertNotSame( '', $this->information() );
	}

	public function test_a_product_that_is_not_shipped_is_sold_without_one(): void {
		$this->product( true );
		$capture = PdpPrecisionTestKit::capture( $this->fx->precision );

		self::assertSame( [ 'requirement' => 'none', 'options' => [] ], $capture->assess_product_selection( PdpPrecisionTestKit::PRODUCT_ID, 0 ) );
		self::assertTrue( $capture->validate_add_to_cart( true, PdpPrecisionTestKit::PRODUCT_ID, 1 ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_notices'] );
		self::assertSame( '', $this->selector( false ) );
		self::assertSame( '', $this->selector( true ) );
		self::assertSame( '', $this->information() );
	}

	public function test_a_choice_saved_before_the_product_stopped_being_shipped_is_dropped(): void {
		$saved = [
			CartDeliverySelectionCapture::CART_SELECTION_KEY => [ 'display_key' => 'old' ],
			CustomerCartContext::CART_KEY                    => [ 'contract_version' => 1 ],
		];
		$line     = [ 'product_id' => PdpPrecisionTestKit::PRODUCT_ID, 'variation_id' => 0, 'data' => $this->product( true ) ];
		$restored = PdpPrecisionTestKit::capture( $this->fx->precision )->restore_cart_item_from_session( $line + $saved, $saved, 'line' );

		self::assertSame( $line, $restored );
	}

	private function product( bool $virtual ): \WC_Product {
		return $GLOBALS['cetech_de_test_wc_products'][ PdpPrecisionTestKit::PRODUCT_ID ] = new \WC_Product(
			[ 'id' => PdpPrecisionTestKit::PRODUCT_ID, 'type' => 'simple', 'name' => 'Installation', 'virtual' => $virtual ]
		);
	}

	private function selector( bool $interactive ): string {
		return $this->renderer()->product_markup_html( $GLOBALS['cetech_de_test_wc_products'][ PdpPrecisionTestKit::PRODUCT_ID ], $interactive, false );
	}

	private function information(): string {
		return $this->renderer()->delivery_info_html( $GLOBALS['cetech_de_test_wc_products'][ PdpPrecisionTestKit::PRODUCT_ID ] );
	}

	private function renderer(): ProductDeliverySelectorRenderer {
		return new ProductDeliverySelectorRenderer(
			new FeatureFlags(),
			new Requirements(),
			PdpPrecisionTestKit::source(),
			PdpPrecisionTestKit::builder(),
			new CustomerBrowsingLocationStore(),
			PdpPrecisionTestKit::location_aware_quote( $this->fx ),
			$this->fx->precision
		);
	}
}
