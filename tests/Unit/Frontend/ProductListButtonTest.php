<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Frontend;

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Presentation\Frontend\ProductListButton;
use CetechDeliveryEngine\Tests\Support\PdpPrecisionTestKit;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use PHPUnit\Framework\TestCase;

/** In a product list there is no place to choose a delivery, so the button opens the product. */
final class ProductListButtonTest extends TestCase {

	private const LINK = 'https://example.test/blanket/';

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [];
		if ( ! class_exists( 'WooCommerce', false ) ) {
			eval( 'class WooCommerce {}' ); // phpcs:ignore Squiz.PHP.Eval -- test bootstrap only.
		}
		PdpPrecisionTestKit::enable_quote_runtime();
		( new FeatureFlags() )->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_options'] = [];
	}

	private function button( bool $shop_wide = true ): ProductListButton {
		$defaults = new SiteWideDefaultsSettings();
		if ( $shop_wide ) {
			$defaults->save( [ 'setup_completed' => true, 'active_profiles' => [ 'in_store' ], 'primary_profile' => 'in_store' ] );
		}
		$fixture = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();

		return new ProductListButton( PdpPrecisionTestKit::capture( $fixture->precision ), $defaults, new FeatureFlags() );
	}

	private function product( string $type = 'simple', bool $virtual = false, bool $in_stock = true ): \WC_Product {
		return new class( [ 'id' => 101, 'type' => $type, 'name' => 'Blanket', 'virtual' => $virtual ], $in_stock, self::LINK ) extends \WC_Product {
			public function __construct( array $data, private bool $in_stock, private string $link ) {
				parent::__construct( $data );
			}

			public function is_purchasable(): bool {
				return true;
			}

			public function is_in_stock(): bool {
				return $this->in_stock;
			}

			public function get_permalink(): string {
				return $this->link;
			}
		};
	}

	/** @return array<int, mixed> */
	private static function shown( ProductListButton $button, \WC_Product $product ): array {
		return [ $button->supports( true, 'ajax_add_to_cart', $product ), $button->url( '?add-to-cart=101', $product ), $button->text( 'Add to cart', $product ) ];
	}

	public function test_a_shipped_product_opens_instead_of_being_refused(): void {
		$button = $this->button();

		self::assertSame( [ false, self::LINK, 'Select options' ], self::shown( $button, $this->product() ) );
		self::assertStringContainsString( 'Blanket', $button->description( 'Add to cart: Blanket', $this->product() ) );
		self::assertTrue( $button->supports( true, 'other', $this->product() ) );
	}

	public function test_every_other_button_stays_as_woocommerce_made_it(): void {
		$plain = [ true, '?add-to-cart=101', 'Add to cart' ];

		self::assertSame( $plain, self::shown( $this->button(), $this->product( virtual: true ) ), 'a download' );
		self::assertSame( $plain, self::shown( $this->button(), $this->product( in_stock: false ) ), 'sold out' );
		self::assertSame( $plain, self::shown( $this->button(), $this->product( 'external' ) ), 'another kind' );
		$GLOBALS['cetech_de_test_options'] = [];
		PdpPrecisionTestKit::enable_quote_runtime();
		( new FeatureFlags() )->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		self::assertSame( $plain, self::shown( $this->button( false ), $this->product() ), 'products set up one by one' );
		self::assertSame( 'Add to cart', $this->button()->text( 'Add to cart' ), 'no product given' );
	}
}
