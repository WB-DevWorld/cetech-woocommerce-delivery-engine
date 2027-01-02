<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Presentation\Embeds\DeliveryComponentService;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedContext;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedShortcodes;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;
use WC_Product;

/**
 * DE-EMBED-001 / DE-EMBED-002: one component service renders the product page's selector and a
 * display-only delivery information block for an explicit product, with one interactive selector
 * per product per page and the product-page hook yielding to an embed placement.
 */
final class DeliveryComponentServiceTest extends TestCase {

	/** Left in the form when the selector is elsewhere. It has no name, so it is never sent. */
	private const ELSEWHERE = '<input type="hidden" data-cetech-de-selector-elsewhere="1" />';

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

		$html = self::visible( $this->kit->service(), EmbedNames::COMPONENT_SELECTOR );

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
		$this->assertNoShopperLocation( $html, 'the shopper remembered Accra; the embed may be page-cached' );
	}

	public function test_a_second_selector_for_the_same_product_shows_the_information_only(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service();

		$first  = self::visible( $service, EmbedNames::COMPONENT_SELECTOR );
		$second = self::visible( $service, EmbedNames::COMPONENT_SELECTOR );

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

		self::assertStringContainsString( 'data-cetech-de-selector="1"', self::visible( $service, EmbedNames::COMPONENT_SELECTOR ) );
		self::assertSame( self::ELSEWHERE, $this->hook_output( $renderer ) );
	}

	public function test_an_embed_after_the_hook_shows_the_information_instead_of_a_second_selector(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$renderer = $this->kit->renderer();
		$service  = $this->kit->service( $renderer );
		$service->register();

		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $this->hook_output( $renderer ) );
		$embed = self::visible( $service, EmbedNames::COMPONENT_SELECTOR );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="info"', $embed );
		self::assertStringNotContainsString( '<input', $embed );
	}

	public function test_an_information_embed_before_the_hook_leaves_the_selector_pre_filled(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$this->kit->remember_accra();
		$expected = $this->hook_output( $this->kit->renderer() );
		self::assertStringContainsString( 'value="Accra"', $expected, 'the hook selector starts from the remembered place' );

		$renderer = $this->kit->renderer();
		$service  = $this->kit->service( $renderer );
		$service->register();
		$this->assertNoShopperLocation( self::visible( $service, EmbedNames::COMPONENT_INFO ), 'the embed itself prints no place' );
		self::assertSame( $expected, $this->hook_output( $renderer ), 'rendering an embed first must not empty the hook selector' );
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
			self::assertSame( self::ELSEWHERE, $this->hook_output( $renderer ), $case );
		}

		$GLOBALS['product'] = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'publish', '[cetech_de_delivery_selector product_id="202"]' );
		$renderer           = $this->kit->renderer();
		$this->kit->service( $renderer )->register();
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $this->hook_output( $renderer ), 'another product\'s embed does not move this selector' );

		unset( $GLOBALS['product'] );
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:group --><div><!-- wp:cetech-de/delivery-selector {"layout":"compact","style":{"spacing":{"margin":{"top":"1em"}}}} /--></div><!-- /wp:group -->';
		$renderer = $this->kit->renderer();
		$this->kit->service( $renderer )->register();
		self::assertSame( self::ELSEWHERE, $this->hook_output( $renderer ), 'block template places the selector' );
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
		self::assertStringContainsString( 'Standard Delivery', $html );
		self::assertStringContainsString( 'Store Pickup — Accra showroom', $html );
		self::assertStringContainsString( 'Independence Avenue', $html );
		self::assertStringNotContainsString( '<input', $html );
		self::assertStringNotContainsString( 'data-cetech-de-form-bridge', $html );
		// Gate A 2.12: the remembered Accra and its fee arrive through the options AJAX, not the page HTML.
		$this->assertNoShopperLocation( $html, 'information may be page-cached' );
		self::assertMatchesRegularExpression( '/data-cetech-de-info-heading="1" hidden>/', $html );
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
	}

	/** Gate A 2.12: a saved destination is never printed; the script reads it and shows it. */
	public function test_a_saved_destination_is_not_printed_so_the_page_may_be_cached(): void {
		$this->kit->embeds_on();
		$blank = $this->kit->service()->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );

		$this->kit->destination_store()->save( $this->kit->fx->matching_accra() );
		$this->kit->remember_accra();
		$html = $this->kit->service()->render( EmbedNames::COMPONENT_DESTINATION, DeliveryEmbedContext::for_current_product() );

		self::assertSame( $blank, $html, 'every visitor gets the same markup' );
		self::assertStringContainsString( 'data-cetech-de-destination-value="1">Choose a location<', $html );
		self::assertStringContainsString( 'data-cetech-de-destination-set="0"', $html );
		$this->assertNoShopperLocation( $html, 'destination' );
		self::assertStringNotContainsString( 'value="Accra"', $html );
	}

	/** DE-CTX-007 + 2.12: the destination seeds new choices in the browser, not in the product page HTML. */
	public function test_the_shopping_destination_is_not_printed_into_the_product_page(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$this->kit->destination_store()->save( $this->kit->fx->matching_accra() );

		$plain    = $this->hook_output( $this->kit->renderer() );
		$renderer = $this->kit->renderer();
		$this->kit->service( $renderer )->register();

		self::assertNull( $renderer->shopper_location(), 'the destination is not a server-side default' );
		self::assertSame( $plain, $this->hook_output( $renderer ) );
		$this->assertNoShopperLocation( $plain, 'product page' );

		$tema = $this->kit->fx->matching_tema();
		( new \CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore() )->save( $tema );
		self::assertSame( $tema->city, $renderer->shopper_location()?->city, 'the browsing location stays the M2 product-page default' );
	}

	public function test_no_component_marks_the_page_uncacheable(): void {
		$root = dirname( __DIR__, 3 ) . '/src/';
		$files = array_merge( glob( $root . 'Presentation/Embeds/*.php' ) ?: [], [ $root . 'Presentation/Frontend/ProductDeliverySelectorRenderer.php', $root . 'Bootstrap/Module/EmbedsModule.php' ] );
		self::assertGreaterThan( 5, count( $files ) );
		foreach ( $files as $file ) {
			$source = (string) file_get_contents( $file );
			foreach ( [ 'DONOTCACHEPAGE', 'nocache_headers', 'Cache-Control' ] as $needle ) {
				self::assertStringNotContainsString( $needle, $source, basename( $file ) . ' must not use ' . $needle );
			}
		}
	}

	/** Every component, rendered for a shopper with a destination and a browsing location, prints neither. */
	public function test_every_component_prints_the_same_markup_with_or_without_a_shopper_location(): void {
		$render = function (): array {
			$this->kit->embeds_on();
			$this->kit->on_product_page();
			$service = $this->kit->service();
			$out     = [];
			foreach ( [ EmbedNames::COMPONENT_SELECTOR, EmbedNames::COMPONENT_INFO, EmbedNames::COMPONENT_DESTINATION ] as $component ) {
				$out[ $component ] = self::visible( $service, $component );
			}
			$out['elsewhere'] = $service->render( EmbedNames::COMPONENT_INFO, DeliveryEmbedContext::from_shortcode( [ 'product_id' => '101' ] ) );

			return $out;
		};

		$anonymous = $render();
		$this->kit->destination_store()->save( $this->kit->fx->matching_accra() );
		$this->kit->remember_accra();
		$personal = $render();

		self::assertSame( $anonymous, $personal );
		foreach ( $personal as $component => $html ) {
			self::assertNotSame( '', $html, $component );
			$this->assertNoShopperLocation( $html, $component );
		}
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

	public function test_a_hidden_render_never_takes_the_selector(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service();

		$hidden = $service->render( EmbedNames::COMPONENT_SELECTOR, DeliveryEmbedContext::for_current_product() );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="info"', $hidden, 'a do_shortcode() outside the page shows the information only' );
		self::assertStringNotContainsString( '<input', $hidden );

		foreach ( EmbedNames::VISIBLE_FILTERS as $filter ) {
			self::assertSame( 'yes', EmbedTestKit::in_filter( $filter, static fn (): string => $service->in_visible_render() ? 'yes' : 'no' ), $filter );
		}
		self::assertFalse( $service->in_visible_render() );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', self::visible( $service, EmbedNames::COMPONENT_SELECTOR ), 'the visible placement still gets it' );
	}

	public function test_long_description_placement_keeps_the_selector_visible_and_out_of_the_structured_data(): void {
		$product = $this->product_page_with( 'Hand-made kettle. [cetech_de_delivery_selector]', '' );

		$page = $this->render_classic_product_page( $product );

		self::assertSame( self::ELSEWHERE, $page['form'], 'the add-to-cart hook yields to the placement' );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', $page['description_tab'] );
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $page['description_tab'] );
		self::assertStringContainsString( 'data-cetech-de-form-bridge="101"', $page['description_tab'] );
		self::assertSame( 'Hand-made kettle.', $page['json_ld_description'] );
		self::assertNoDeliveryText( $page['json_ld_description'] );
	}

	public function test_short_description_placement_keeps_the_selector_visible_and_out_of_the_structured_data(): void {
		$product = $this->product_page_with( 'The long story of this kettle.', 'Ready to ship. [cetech_de_delivery_selector]' );

		$page = $this->render_classic_product_page( $product );

		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', $page['short_description'] );
		self::assertStringContainsString( 'name="cetech_de_delivery_option_key"', $page['short_description'] );
		self::assertSame( self::ELSEWHERE, $page['form'] );
		self::assertSame( 'Ready to ship.', $page['json_ld_description'] );
		self::assertNoDeliveryText( $page['json_ld_description'] );
	}

	public function test_a_short_description_in_a_list_shows_no_delivery_until_the_switch_is_on(): void {
		$this->product_page_with( '', '' );
		$GLOBALS['cetech_de_test_is_product'] = false;
		( new DeliveryEmbedShortcodes( $this->kit->service() ) )->register();
		$short = static fn (): string => EmbedTestKit::in_filter( 'woocommerce_short_description', static fn (): string => do_shortcode( '[cetech_de_delivery_info]' ) );

		self::assertSame( '', $short() );
		self::assertNotSame( '', do_shortcode( '[cetech_de_delivery_info]' ), 'put on a page by an editor' );

		$this->kit->flag( 'enable_displays_outside_product_page', true );
		self::assertNotSame( '', $short() );
	}

	public function test_structured_data_built_outside_the_summary_window_is_still_recognised(): void {
		$product = $this->product_page_with( '[cetech_de_delivery_info] [cetech_de_shopping_destination] [cetech_de_delivery_selector]', '' );
		$service = $this->kit->service();
		$service->register();
		( new DeliveryEmbedShortcodes( $service ) )->register();

		$structured = new \WC_Structured_Data();
		$structured->generate_product_data( $product ); // A theme may call it from another hook.

		self::assertSame( '', $structured->product['description'] );
		self::assertFalse( $service->in_structured_data_pass(), 'only while WC_Structured_Data is on the stack' );
		$tab = EmbedTestKit::in_filter( 'the_content', static fn (): string => do_shortcode( (string) $product->get_description() ) );
		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', $tab, 'the structured data pass claimed nothing' );
	}

	public function test_a_shortcode_typed_into_a_block_template_is_a_visible_render(): void {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$service = $this->kit->service();
		( new DeliveryEmbedShortcodes( $service ) )->register();
		$GLOBALS['_wp_current_template_content'] = '<!-- wp:shortcode -->[cetech_de_delivery_selector]<!-- /wp:shortcode -->';

		self::assertStringContainsString( 'data-cetech-de-embed-mode="selector"', get_the_block_template_html() );
	}

	private function product_page_with( string $description, string $short ): WC_Product {
		$this->kit->embeds_on();
		$this->kit->on_product_page();
		$this->kit->remember_accra();
		$product = EmbedTestKit::product( [ 'id' => 101, 'type' => 'simple' ], 'publish', $description, $short );
		$GLOBALS['product']                         = $product;
		$GLOBALS['cetech_de_test_wc_products'][101] = $product;

		return $product;
	}

	/**
	 * A classic theme's single product page in WooCommerce's order: the short description at 20
	 * (through `woocommerce_short_description`), the add-to-cart form at 30, the structured data at
	 * 60 of `woocommerce_single_product_summary`, then the description tab through `the_content`.
	 *
	 * @return array{short_description: string, form: string, json_ld_description: string, description_tab: string}
	 */
	private function render_classic_product_page( WC_Product $product ): array {
		$renderer = $this->kit->renderer();
		$service  = $this->kit->service( $renderer );
		$service->register();
		( new DeliveryEmbedShortcodes( $service ) )->register();
		$structured = new \WC_Structured_Data();
		$page       = [ 'short_description' => '', 'form' => '' ];

		add_action(
			'woocommerce_single_product_summary',
			static function () use ( $product, &$page ): void {
				$page['short_description'] = EmbedTestKit::in_filter( 'woocommerce_short_description', static fn (): string => do_shortcode( (string) $product->get_short_description() ) );
			},
			20
		);
		add_action(
			'woocommerce_single_product_summary',
			function () use ( $renderer, &$page ): void {
				$page['form'] = $this->hook_output( $renderer );
			},
			30
		);
		add_action(
			'woocommerce_single_product_summary',
			static function () use ( $structured, $product ): void {
				$structured->generate_product_data( $product );
			},
			EmbedNames::STRUCTURED_DATA_PRIORITY
		);
		do_action( 'woocommerce_single_product_summary' );

		$page['json_ld_description'] = $structured->product['description'] ?? '';
		$page['description_tab']     = EmbedTestKit::in_filter( 'the_content', static fn (): string => do_shortcode( (string) $product->get_description() ) );

		return $page;
	}

	private static function assertNoDeliveryText( string $text ): void {
		foreach ( [ 'Delivery', 'delivery', 'Pickup', 'GHS', '50.00', 'Accra', 'business days', 'Deliver to' ] as $needle ) {
			self::assertStringNotContainsString( $needle, $text );
		}
	}

	/** A render of the visible page: inside `the_content`, as a description tab or post body is. */
	private static function visible( DeliveryComponentService $service, string $component, ?DeliveryEmbedContext $context = null ): string {
		return EmbedTestKit::in_filter( 'the_content', static fn (): string => $service->render( $component, $context ?? DeliveryEmbedContext::for_current_product() ) );
	}

	private function hook_output( ProductDeliverySelectorRenderer $renderer ): string {
		ob_start();
		$renderer->render_form_controls();

		return (string) ob_get_clean();
	}

	/**
	 * Nothing about the shopper's Accra or Tema in page HTML: no place key, no pre-filled City / Town,
	 * no "Delivery to <place>" heading and no fee priced for the place. (The fixture pickup point is
	 * called "Accra showroom"; that is the store's, not the shopper's.)
	 */
	private function assertNoShopperLocation( string $html, string $message ): void {
		foreach ( [ $this->kit->fx->matching_accra(), $this->kit->fx->matching_tema() ] as $place ) {
			if ( '' !== $place->canonical_location_key ) {
				self::assertStringNotContainsString( $place->canonical_location_key, $html, $message . ': place key' );
			}
			self::assertDoesNotMatchRegularExpression( '/value="' . preg_quote( $place->city, '/' ) . '"/', $html, $message . ': pre-filled place' );
			self::assertStringNotContainsString( '>Delivery to ' . $place->city . '<', $html, $message . ': heading' );
		}
		self::assertStringNotContainsString( 'Delivery fee', $html, $message . ': fee for the place' );
		self::assertStringNotContainsString( 'data-cetech-de-destination-set="1"', $html, $message );
	}
}
