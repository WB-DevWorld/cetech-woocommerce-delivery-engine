<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\DeliveryComponentService;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedContext;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * DE-EMBED-001 / DE-EMBED-002: one component service renders the product page's selector and a
 * display-only delivery information block for an explicit product, with one interactive selector
 * per product per page and the product-page hook yielding to an embed placement.
 */
final class DeliveryComponentServiceTest extends TestCase {

	private EmbedTestKit $kit;

	protected function setUp(): void {
		$this->kit = new EmbedTestKit();
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
		unset( $GLOBALS['product'] );
	}

	public function test_switch_off_renders_nothing_for_every_component(): void {
		$this->kit->on_product_page();
		$this->kit->remember_accra();
		$service = $this->kit->service();

		foreach ( [ EmbedNames::COMPONENT_SELECTOR, EmbedNames::COMPONENT_INFO, EmbedNames::COMPONENT_DESTINATION ] as $component ) {
			self::assertSame( '', $service->render( $component, DeliveryEmbedContext::for_current_product() ), $component );
		}
		self::assertSame( [], $GLOBALS['cetech_de_test_enqueued_scripts'] );
		self::assertSame( [], $this->kit->personal );
	}

	public function test_embeds_need_the_product_selector_switch_too(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service(); // The fixture renderer turns the product selector on; switch it off afterwards.
		$this->kit->flag( 'enable_product_delivery_selector', false );

		self::assertFalse( $service->is_enabled() );
		self::assertSame( '', $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::for_current_product() ) );
	}

	public function test_selector_on_its_own_product_page_is_interactive_and_bridged_to_the_form(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$this->kit->remember_accra();

		$html = $this->kit->service()->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );

		self::assertStringContainsString( 'data-cetech-de-embed="delivery_selector"', $html );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', $html );
		self::assertStringContainsString( 'data-cetech-de-form-bridge="101"', $html );
		self::assertStringContainsString( 'data-cetech-de-selector="1"', $html );
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $html );
		self::assertStringContainsString( 'name="cetech_de_pdp_context"', $html );
		self::assertStringNotContainsString( '<form', $html, 'never a nested form' );
		self::assertContains( EmbedNames::SCRIPT_HANDLE, $GLOBALS['cetech_de_test_enqueued_scripts'] );
		self::assertContains( EmbedNames::STYLE_HANDLE, $GLOBALS['cetech_de_test_enqueued_styles'] );
		self::assertContains( ProductDeliverySelectorRenderer::STYLE_HANDLE, $GLOBALS['cetech_de_test_enqueued_styles'] );
		self::assertSame( [ 'personal' ], $this->kit->personal, 'a page showing the shopper\'s location is not cacheable' );
	}

	public function test_a_second_selector_for_the_same_product_shows_the_information_only(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service();

		$first  = $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );
		$second = $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );

		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', $first );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="info"', $second );
		self::assertStringContainsString( 'data-cetech-de-info="1"', $second );
		self::assertStringNotContainsString( '<input', $second );
		self::assertStringNotContainsString( 'data-cetech-de-form-bridge', $second );
	}

	public function test_hook_placement_yields_once_an_embed_claimed_the_product(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$renderer = $this->kit->renderer();
		$service  = $this->kit->service( $renderer );
		$service->register();

		self::assertStringContainsString( 'data-cetech-de-selector="1"', $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() ) );
		self::assertSame( '', $this->hook_output( $renderer ) );
	}

	public function test_an_embed_after_the_hook_shows_the_information_instead_of_a_second_selector(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$renderer = $this->kit->renderer();
		$service  = $this->kit->service( $renderer );
		$service->register();

		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $this->hook_output( $renderer ) );
		$embed = $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="info"', $embed );
		self::assertStringNotContainsString( '<input', $embed );
	}

	public function test_hook_placement_yields_when_the_page_places_an_embed_selector(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();

		foreach ( [
			'description shortcode'       => [ 'See below. [cetech_de_delivery_selector]', '' ],
			'short description, explicit' => [ '', '[cetech_de_delivery_selector product_id="101" layout="compact"]' ],
		] as $case => [ $description, $short ] ) {
			$GLOBALS['product'] = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'publish', $description, $short );
			$renderer           = $this->kit->renderer();
			$this->kit->service( $renderer )->register();
			self::assertSame( '', $this->hook_output( $renderer ), $case );
		}

		$GLOBALS['product'] = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'publish', '[cetech_de_delivery_selector product_id="202"]' );
		$renderer           = $this->kit->renderer();
		$this->kit->service( $renderer )->register();
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $this->hook_output( $renderer ), 'another product\'s embed does not move this selector' );

		unset( $GLOBALS['product'] );
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:group --><div><!-- wp:cetech-de/delivery-selector {"layout":"compact","style":{"spacing":{"margin":{"top":"1em"}}}} /--></div><!-- /wp:group -->';
		$renderer = $this->kit->renderer();
		$this->kit->service( $renderer )->register();
		self::assertSame( '', $this->hook_output( $renderer ), 'block template places the selector' );
	}

	public function test_without_the_embeds_registration_the_hook_renders_exactly_as_before(): void {
		$this->kit->on_product_page();
		$this->kit->remember_accra();
		$GLOBALS['product'] = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'publish', '[cetech_de_delivery_selector]' );

		$plain = $this->hook_output( $this->kit->renderer() );

		// Switch off: the module builds the service (for the shortcodes) but never registers it.
		$renderer = $this->kit->renderer();
		$this->kit->service( $renderer )->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );
		self::assertSame( $plain, $this->hook_output( $renderer ) );
		self::assertSame( $plain, $this->hook_output( $renderer ), 'the hook still renders on every call' );
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $plain );
	}

	public function test_selector_on_another_page_and_explicit_product_show_the_information(): void {
		$this->kit->embeds_on();
		$this->kit->remember_accra();

		$html = $this->kit->service()->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::from_shortcode( [ 'product_id' => '101' ] ) );

		self::assertStringContainsString( 'data-cetech-de-embed-mode="info"', $html );
		self::assertStringContainsString( 'data-product-id="101"', $html );
		self::assertStringContainsString( '>Delivery to Accra<', $html );
		self::assertStringContainsString( 'Standard Delivery', $html );
		self::assertStringContainsString( 'data-cetech-de-price="', $html );
		self::assertMatchesRegularExpression( '/Delivery fee: [^<]*50\.00/', $html );
		self::assertStringContainsString( 'Store Pickup — Accra showroom', $html );
		self::assertStringContainsString( 'Independence Avenue', $html );
		self::assertStringNotContainsString( '<input', $html );
		self::assertStringNotContainsString( 'data-cetech-de-form-bridge', $html );
	}

	public function test_information_without_a_location_shows_the_estimate_but_no_fee(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();

		$html = $this->kit->service()->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::for_current_product() );

		self::assertStringContainsString( 'Standard Delivery', $html );
		self::assertStringContainsString( 'cetech-de-delivery-option__estimate', $html );
		self::assertStringNotContainsString( 'Delivery fee', $html );
		self::assertMatchesRegularExpression( '/data-cetech-de-info-heading="1" hidden>/', $html );
		self::assertStringContainsString( '>Free<', $html, 'pickup is free unless the server prices it' );
		self::assertSame( [], $this->kit->personal );
	}

	public function test_no_product_or_an_invalid_product_id_renders_nothing(): void {
		$this->kit->embeds_on();
		$service = $this->kit->service();

		self::assertSame( '', $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() ), 'no current product' );
		$this->kit->on_product_page();
		foreach ( [ 'abc', '-3', '12abc', '1.5', '<script>', '0x10' ] as $raw ) {
			self::assertSame( '', $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::from_shortcode( [ 'product_id' => $raw ] ) ), $raw );
		}
		self::assertSame( '', $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::from_shortcode( [ 'product_id' => '555' ] ) ), 'unknown product' );
	}

	public function test_an_unpublished_product_is_shown_only_to_someone_who_may_read_it(): void {
		$this->kit->embeds_on();
		$GLOBALS['cetech_de_test_wc_products'][101] = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'draft' );
		$context = DeliveryEmbedContext::from_shortcode( [ 'product_id' => '101' ] );

		$GLOBALS['cetech_de_test_caps'] = [];
		self::assertSame( '', $this->kit->service()->render( EmbedNames::COMPONENT_INFO, $context ) );

		$GLOBALS['cetech_de_test_caps'] = [ 'read_post' => true ];
		self::assertStringContainsString( 'data-cetech-de-info="1"', $this->kit->service()->render( EmbedNames::COMPONENT_INFO, $context ) );
		unset( $GLOBALS['cetech_de_test_caps'] );
	}

	public function test_layout_hint_is_allowlisted(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service();

		$compact = $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::from_shortcode( [ 'layout' => 'Compact' ] ) );
		$hostile = $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::from_shortcode( [ 'layout' => '"><script>alert(1)</script>' ] ) );

		self::assertStringContainsString( 'cetech-de-embed--layout-compact', $compact );
		self::assertStringContainsString( 'data-cetech-de-layout="default"', $hostile );
		self::assertStringNotContainsString( '<script', $hostile );
	}

	public function test_shopping_destination_markup_uses_its_own_field_names_and_unique_ids(): void {
		$this->kit->embeds_on();
		$service = $this->kit->service();

		$first  = $service->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );
		$second = $service->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );

		self::assertStringContainsString( '>Deliver to<', $first );
		self::assertStringContainsString( '>Choose a location<', $first );
		self::assertStringContainsString( 'data-cetech-de-destination-set="0"', $first );
		self::assertStringContainsString( 'name="cetech_de_destination_country"', $first );
		self::assertStringContainsString( 'name="cetech_de_destination_location_key"', $first );
		self::assertStringNotContainsString( 'name="cetech_de_matching_', $first, 'never posts as an add-to-cart location' );
		self::assertStringNotContainsString( 'cetech_de_delivery_option_key', $first );
		self::assertStringNotContainsString( '<form', $first );
		self::assertStringContainsString( 'aria-controls="cetech-de-destination-1-panel"', $first );
		self::assertStringContainsString( 'id="cetech-de-destination-1-panel"', $first );
		self::assertStringContainsString( 'id="cetech-de-destination-2-panel"', $second );
		self::assertContains( \CetechDeliveryEngine\Presentation\Frontend\CartCustomerContextEditorRenderer::SCRIPT_HANDLE, $GLOBALS['cetech_de_test_enqueued_scripts'], 'reuses the cart editor place picker' );
		self::assertSame( [], $this->kit->personal );
	}

	public function test_a_saved_destination_is_shown_escaped_and_marks_the_page_personal(): void {
		$this->kit->embeds_on();
		$store = $this->kit->destination_store();
		$store->save( $this->kit->fx->matching_accra() );

		$html = $this->kit->service( null, $store )->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );

		self::assertStringContainsString( 'data-cetech-de-destination-value="1">Accra<', $html );
		self::assertStringContainsString( 'data-cetech-de-destination-set="1"', $html );
		self::assertSame( [ 'personal' ], $this->kit->personal );

		$this->kit->session()->set( EmbedNames::DESTINATION_SESSION_KEY, [ 'country' => 'GH', 'city' => '<b onmouseover="x">Town</b>' ] );
		$hostile = $this->kit->service( null, $this->kit->destination_store() )->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );
		self::assertStringNotContainsString( '<b ', $hostile );
		self::assertStringNotContainsString( 'onmouseover="x"', $hostile );
	}

	public function test_the_shopping_destination_seeds_the_product_page_default(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$store = $this->kit->destination_store();
		$store->save( $this->kit->fx->matching_accra() );

		$plain = $this->kit->renderer();
		self::assertNull( $plain->shopper_location(), 'no browsing location and no embeds registration' );

		$renderer = $this->kit->renderer();
		$this->kit->service( $renderer, $store )->register();
		self::assertSame( 'Accra', $renderer->shopper_location()?->city );
		self::assertMatchesRegularExpression( '/name="cetech_de_matching_city"[^>]*value="Accra"/', $this->hook_output( $renderer ) );

		$this->kit->remember_accra();
		$tema = $this->kit->fx->matching_tema();
		( new \CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore() )->save( $tema );
		self::assertSame( $tema->city, $renderer->shopper_location()?->city, 'the shopper\'s own browsing location wins' );
	}

	public function test_content_scan_matches_only_selectors_for_this_product(): void {
		$yes = [
			'[cetech_de_delivery_selector]',
			'[cetech_de_delivery_selector layout="compact"]',
			"[cetech_de_delivery_selector product_id='101']",
			'[cetech_de_delivery_selector PRODUCT_ID=101 /]',
			'<!-- wp:cetech-de/delivery-selector /-->',
			'<!-- wp:cetech-de/delivery-selector {"productId":101} /-->',
		];
		$no = [
			'[cetech_de_delivery_info]',
			'[cetech_de_delivery_selector_extra]',
			'[cetech_de_delivery_selector product_id="7"]',
			'[cetech_de_delivery_selector product_id="abc"]',
			'<!-- wp:cetech-de/delivery-selector {"productId":7} /-->',
			'<!-- wp:cetech-de/delivery-info /-->',
			'Plain text about delivery.',
		];

		foreach ( $yes as $content ) {
			self::assertTrue( DeliveryComponentService::content_places_selector( $content, 101 ), $content );
		}
		foreach ( $no as $content ) {
			self::assertFalse( DeliveryComponentService::content_places_selector( $content, 101 ), $content );
		}
	}

	private function hook_output( ProductDeliverySelectorRenderer $renderer ): string {
		ob_start();
		$renderer->render_form_controls();

		return (string) ob_get_clean();
	}
}
