<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Embeds;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryComponentService;
use CetechDeliveryEngine\Presentation\Embeds\EmbedLocationPolicy;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationStore;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Tests\Support\PdpPrecisionTestKit;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use WC_Product;

require_once __DIR__ . '/embed-wordpress-stubs.php';

/**
 * Shared fixtures for the embeds tests: the product page's real renderer on the PDP precision
 * fixtures (Standard Delivery priced for Accra, Accra showroom pickup), a fake WooCommerce
 * session and a recording cart, and switch helpers.
 */
final class EmbedTestKit {

	public const PRODUCT_ID = PdpPrecisionTestKit::PRODUCT_ID;

	public ShopperLocationPrecisionFixture $fx;

	/** @var list<string> */
	public array $personal = [];

	private static ?int $saved_init = null;

	public function __construct() {
		if ( ! function_exists( 'get_woocommerce_currency' ) ) {
			eval( 'function get_woocommerce_currency(): string { return "GHS"; }' ); // phpcs:ignore Squiz.PHP.Eval -- test bootstrap only.
		}

		$GLOBALS['cetech_de_test_options']          = [];
		$GLOBALS['cetech_de_test_actions']          = [];
		$GLOBALS['cetech_de_test_shortcodes']       = [];
		$GLOBALS['cetech_de_test_block_types']      = [];
		$GLOBALS['cetech_de_test_enqueued_scripts'] = [];
		$GLOBALS['cetech_de_test_enqueued_styles']  = [];
		$GLOBALS['cetech_de_test_user_meta']        = [];
		$GLOBALS['cetech_de_test_logged_in']        = false;
		$GLOBALS['cetech_de_test_is_product']       = false;
		$GLOBALS['cetech_de_test_the_id']           = 0;
		$GLOBALS['cetech_de_test_transients']       = [];
		$GLOBALS['wp_current_filter']               = [];
		unset( $GLOBALS['cetech_de_test_queried_id'], $GLOBALS['_wp_current_template_content'] );
		$_POST    = [];
		$_REQUEST = [];
		// Block registration waits for `init`; keep that independent of earlier tests.
		self::$saved_init = $GLOBALS['wp_actions']['init'] ?? null;
		unset( $GLOBALS['wp_actions']['init'] );

		PdpPrecisionTestKit::enable_quote_runtime();
		PdpPrecisionTestKit::seed_simple_product();
		$this->fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$this->fx->add_greater_accra_entire_area();
		$this->fx->add_accra_selected_descendants();
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'session'   => new FakeWooSession(),
			'cart'      => new RecordingCart(),
			'countries' => new FakeWooCountries(),
		];
	}

	/**
	 * Runs a render as WordPress would inside a filter (`the_content`, `woocommerce_short_description`, ...).
	 *
	 * @param callable(): string $render
	 */
	public static function in_filter( string $filter, callable $render ): string {
		$GLOBALS['wp_current_filter'][] = $filter;
		try {
			return $render();
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
		}
	}

	public static function tear_down(): void {
		unset( $GLOBALS['cetech_de_test_wc'], $GLOBALS['cetech_de_test_queried_id'], $GLOBALS['_wp_current_template_content'] );
		$GLOBALS['wp_current_filter']         = [];
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_options']    = [];
		$GLOBALS['cetech_de_test_is_product'] = false;
		$GLOBALS['cetech_de_test_the_id']     = 0;
		$GLOBALS['cetech_de_test_logged_in']  = false;
		$_POST    = [];
		$_REQUEST = [];
		if ( null !== self::$saved_init ) {
			$GLOBALS['wp_actions']['init'] = self::$saved_init;
			self::$saved_init              = null;
		}
	}

	public function session(): FakeWooSession {
		return $GLOBALS['cetech_de_test_wc']->session;
	}

	public function cart(): RecordingCart {
		return $GLOBALS['cetech_de_test_wc']->cart;
	}

	public function embeds_on(): void {
		$this->flag( 'enable_delivery_embeds', true );
	}

	public function flag( string $flag, bool $on ): void {
		$GLOBALS['cetech_de_test_options'][ 'cetech_de_' . $flag ] = $on ? 1 : 0;
	}

	/** The shopper's current product page. */
	public function on_product_page( int $product_id = self::PRODUCT_ID ): void {
		$GLOBALS['cetech_de_test_is_product'] = true;
		$GLOBALS['cetech_de_test_the_id']     = $product_id;
	}

	public function remember_accra(): MatchingLocation {
		$accra = $this->fx->matching_accra();
		( new CustomerBrowsingLocationStore() )->save( $accra );

		return $accra;
	}

	public function renderer(): ProductDeliverySelectorRenderer {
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

	public function destination_store(): ShoppingDestinationStore {
		return new ShoppingDestinationStore( new EmbedLocationPolicy( $this->fx->resolver ) );
	}

	public function service( ?ProductDeliverySelectorRenderer $renderer = null, ?ShoppingDestinationStore $destination = null ): DeliveryComponentService {
		return new DeliveryComponentService(
			new FeatureFlags(),
			new Requirements(),
			$renderer ?? $this->renderer(),
			$destination ?? $this->destination_store(),
			function (): void {
				$this->personal[] = 'personal';
			}
		);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public static function product( array $data, string $status = 'publish', string $description = '', string $short = '', bool $purchasable = true ): WC_Product {
		return new EmbedTestProduct( $data, $status, $description, $short, $purchasable );
	}
}
