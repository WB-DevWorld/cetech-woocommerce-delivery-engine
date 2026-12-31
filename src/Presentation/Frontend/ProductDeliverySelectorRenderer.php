<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlRuntime;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlResponse;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\CustomerContext\ClassicPdpContextPayload;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Application\CustomerContext\LocationAwareDeliveryOptions;
use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\CustomerContext\ProductPageQuoteContext;
use CetechDeliveryEngine\Application\CustomerContext\ShopperDeliveryLocationPrecision;
use CetechDeliveryEngine\Application\Destination\ServedPlaces;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Application\Pickup\PickupLocationAddressFormatter;
use CetechDeliveryEngine\Application\Selector\CustomerVisibleDeliveryOptionGate;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryFulfilmentCapabilities;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\ServicePromise\Presentation\PromisePublicProjection;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\ShopperLocationPrecision;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\ProductTargetType;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels;
use WC_Product;

/**
 * Product-page delivery selector (feature-flagged, off by default).
 *
 * Display-only when cart capture is disabled. Radio submission inside add-to-cart form when capture is enabled.
 * Stage 6A: variable products render an AJAX-driven shell when variable ECR flags are enabled.
 * Stage 13F: compact public hierarchy (label + estimate). Does not calculate shipping prices or write order meta.
 * M2 D2: the customer chooses Delivery or Store Pickup first (both always offered, an unconfigured one
 * disabled with a reason); the only valid choice is pre-selected; after a card is chosen the chooser
 * collapses to one compact line with a single "Change" control.
 * M7 embeds (DE-EMBED-001): the same markup can be produced for an explicit product, and a display-only
 * delivery information block reuses it. The embeds module (switch `enable_delivery_embeds`) may set a
 * placement guard; without it, the product-page hooks behave as before. Embed markup carries no shopper
 * location, so a page cache may store it; the embeds script fills the location in the browser.
 * Gate A 2.12: with `enable_promised_dates` on, the script asks for the options once on load when the
 * page already holds a country, so a simple product gets its promised window from the AJAX payload.
 */
final class ProductDeliverySelectorRenderer {

	public const STYLE_HANDLE = 'cetech-de-product-delivery-selector';

	public const SCRIPT_HANDLE = 'cetech-de-product-delivery-selector';

	/** @var (\Closure(WC_Product): bool)|null Returns false when an embed places this product's selector elsewhere. */
	private ?\Closure $placement_guard = null;

	/** True while embed markup renders: no shopper location goes into page HTML. */
	private bool $location_withheld = false;

	/** @var array<int, true> Products whose selector a product-page hook rendered on this request. */
	private array $hook_rendered = [];

	/** @var array<int, true> Products whose selector an embed claimed on this request. */
	private array $embed_claimed = [];

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private ProductDeliveryConfigurationSourceInterface $configuration_source,
		private ProductDeliveryOptionsBuilder $options_builder,
		private ?CustomerBrowsingLocationStore $browsing_store = null,
		private ?LocationAwareDeliveryOptions $location_options = null,
		private ?ShopperDeliveryLocationPrecision $precision = null,
		private ?EmergencyControlRuntime $emergency_control = null,
		private ?ServedPlaces $served_places = null
	) {
	}

	public function register(): void {
		if ( ! $this->feature_flags->is_enabled( 'enable_product_delivery_selector' ) ) {
			return;
		}

		if ( ! $this->requirements->is_woocommerce_active() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_assets' ] );

		if ( $this->is_capture_enabled() ) {
			add_action( 'woocommerce_before_add_to_cart_button', [ $this, 'render_form_controls' ], 10 );
			add_action( 'woocommerce_single_product_summary', [ $this, 'render_variable_notice' ], 25 );
		} else {
			add_action( 'woocommerce_single_product_summary', [ $this, 'render' ], 25 );
		}
	}

	public function enqueue_assets(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$version = defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : '1.0.0-rc.3';
		$base    = defined( 'CETECH_DE_URL' ) ? CETECH_DE_URL : '';

		wp_enqueue_style(
			self::STYLE_HANDLE,
			$base . 'assets/frontend/product-delivery-selector.css',
			[],
			$version
		);

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			$base . 'assets/frontend/product-delivery-selector.js',
			[],
			$version,
			true
		);

		$product    = $this->resolve_product();
		$product_id = $product instanceof WC_Product ? (int) $product->get_id() : 0;

		wp_localize_script( self::SCRIPT_HANDLE, 'cetechDeMatchingLocation', $this->matching_location_config( $product_id ) );
	}

	/**
	 * The selector script's `cetechDeMatchingLocation` config.
	 *
	 * @return array<string, mixed>
	 */
	public function matching_location_config( int $product_id ): array {
		return [
			'ajaxUrl'   => StorefrontLanguage::ajax_url(),
			'action'    => MatchingLocationOptionsEndpoint::ACTION,
			'nonce'     => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( MatchingLocationOptionsEndpoint::ACTION ) : '',
			'productId' => $product_id,
			'i18n'      => [
				'needLocation' => CustomerStorefrontCopy::where_do_you_want_this_item(),
				'needPrecision' => CustomerStorefrontCopy::select_city_town_for_exact_fee(),
				'needPrecisionRegion' => CustomerStorefrontCopy::select_region_for_exact_fee(),
				'needPrecisionArea' => CustomerStorefrontCopy::enter_area_for_exact_fee(),
				'areaLabel'     => CustomerStorefrontCopy::area_label(),
				'areaHint'      => CustomerStorefrontCopy::area_hint(),
				/* translators: %s: place the basket goes to now. */
				'basketElsewhere' => __( 'Your basket is going to %s.', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: place chosen for this product. */
				'basketMove'    => __( 'Send my whole basket to %s instead', 'cetech-woocommerce-delivery-engine' ),
				'basketMoveOn'  => __( 'One delivery. The delivery price of your basket may change; you see it in the cart.', 'cetech-woocommerce-delivery-engine' ),
				'basketMoveOff' => __( 'This item is then a separate delivery with its own delivery price.', 'cetech-woocommerce-delivery-engine' ),
				'unavailable' => __( 'Delivery is not available to this location.', 'cetech-woocommerce-delivery-engine' ),
				'loading'     => __( 'Updating delivery options…', 'cetech-woocommerce-delivery-engine' ),
				'error'       => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ),
				'delivery'    => CustomerStorefrontCopy::delivery(),
				'storePickup' => CustomerStorefrontCopy::store_pickup(),
				'estimated'   => __( 'Estimated delivery', 'cetech-woocommerce-delivery-engine' ),
				'choose'      => __( 'Choose a delivery option.', 'cetech-woocommerce-delivery-engine' ),
				'selectOption' => __( 'Please select a delivery option for this product.', 'cetech-woocommerce-delivery-engine' ),
				'enterLocation' => __( 'Please enter a delivery location for this product.', 'cetech-woocommerce-delivery-engine' ),
				'townHint'      => __( 'Start typing your town', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: what the shopper typed. */
				'townNotFound'  => __( '“%s” is not on our list. Check the spelling. If it is right, go on and fill in your area.', 'cetech-woocommerce-delivery-engine' ),
				'free'          => CustomerStorefrontCopy::free(),
				'deliveryFee'   => CustomerStorefrontCopy::delivery_fee(),
				'deliveryTo'    => CustomerStorefrontCopy::delivery_to( '%s' ),
				'loadMore'      => __( 'Load more', 'cetech-woocommerce-delivery-engine' ),
				'change'        => CustomerStorefrontCopy::change(),
				'pickupAt'      => CustomerStorefrontCopy::pickup_at( '%s' ),
				'pickupNotAvailable'   => CustomerStorefrontCopy::pickup_not_available(),
				'deliveryNotAvailable' => CustomerStorefrontCopy::delivery_not_available(),
			],
			'postField' => CartDeliverySelectionCapture::POST_FIELD,
			'contextField' => ClassicPdpContextPayload::POST_FIELD,
			'storeNamespace' => \CetechDeliveryEngine\Integrations\Blocks\BlocksCheckoutAdapter::NAMESPACE,
			'geography' => [
				'childrenAction' => \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::CHILDREN_ACTION,
				'searchAction'   => \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::SEARCH_ACTION,
				'postcodeAction' => \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::POSTCODE_ACTION,
				'childrenNonce'  => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::CHILDREN_ACTION ) : '',
				'searchNonce'    => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::SEARCH_ACTION ) : '',
				'postcodeNonce'  => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( \CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint::POSTCODE_ACTION ) : '',
			],
		] + $this->promise_refresh_config();
	}

	/**
	 * Gate A 2.12: product HTML keeps the M2 card (it may be page-cached), so with promised dates on
	 * the selector asks once on load. With the switch off the key is absent: the config is unchanged.
	 *
	 * @return array<string, bool>
	 */
	private function promise_refresh_config(): array {
		return $this->feature_flags->is_enabled( 'enable_promised_dates' ) ? [ 'refreshOnLoad' => true ] : [];
	}

	/**
	 * Embeds only: lets the product-page hooks yield when an embed places this product's selector.
	 *
	 * @param callable(WC_Product): bool $guard
	 */
	public function set_placement_guard( callable $guard ): void {
		$this->placement_guard = \Closure::fromCallable( $guard );
	}

	/** The shopper's browsing location (session), which the product-page hooks pre-fill as in M2. */
	public function shopper_location(): ?MatchingLocation {
		return $this->browsing_store instanceof CustomerBrowsingLocationStore ? $this->browsing_store->get() : null;
	}

	/** The location this render may print: none while embed markup renders. */
	private function page_location(): ?MatchingLocation {
		$location = $this->location_withheld ? null : $this->shopper_location();
		if ( ! $location instanceof MatchingLocation ) {
			return null;
		}
		do_action( ShopperPageCacheGuard::ACTION );

		// A remembered country that is no longer offered can't be shown in the list: start afresh.
		$offered = $this->served_places?->offered_countries();

		return null === $offered || in_array( $location->country_identity, $offered, true ) ? $location : null;
	}

	/** The location fields, with the shop's own country already chosen for a shopper without a location. */
	private function location_fields( ?MatchingLocation $browsing, bool $force_locality ): string {
		$default = (string) $this->served_places?->default_country();
		$country = $browsing instanceof MatchingLocation && '' !== $browsing->country ? $browsing->country : $default;
		$fields  = MatchingLocationFieldRenderer::render(
			$browsing,
			'cetech-de-matching',
			false,
			false,
			false,
			$force_locality,
			'',
			$this->served_places?->offered_countries(),
			$default
		);

		// The page then knows by itself that the place is not complete, and asks for no prices yet.
		return '' !== $country && true === $this->precision?->area_required( $country )
			? str_replace( 'data-cetech-de-matching-location="1"', 'data-cetech-de-matching-location="1" data-cetech-de-asks-area="1"', $fields )
			: $fields;
	}

	/**
	 * One interactive selector per product per page: the first placement wins. Returns true (and
	 * records the claim) when an embed may render the selector for this product.
	 */
	public function claim_embed_selector( int $product_id ): bool {
		if ( $product_id <= 0 || isset( $this->hook_rendered[ $product_id ] ) || isset( $this->embed_claimed[ $product_id ] ) ) {
			return false;
		}

		$this->embed_claimed[ $product_id ] = true;

		return true;
	}

	/**
	 * The product-page selector markup for an explicit product (same server rendering as the hooks),
	 * without the shopper's location: the markup may be page-cached, so the browser fills it in.
	 *
	 * @param bool $interactive          Radios that submit with the add-to-cart form (cart capture on).
	 * @param bool $allow_variable_shell Variable products need the product page's variations form.
	 */
	public function product_markup_html( WC_Product $product, bool $interactive, bool $allow_variable_shell ): string {
		return $this->without_shopper_location( fn () => $this->render_product_markup( $product, $interactive, $allow_variable_shell ) );
	}

	/**
	 * Display-only delivery information for an explicit product: estimate and pickup locations,
	 * with no shopper location in the markup. The embeds script asks the server for the fee
	 * once it knows the shopper's location. No inputs.
	 */
	public function delivery_info_html( WC_Product $product ): string {
		return $this->without_shopper_location( fn () => $this->render_info_markup( $product ) );
	}

	/**
	 * @param \Closure(): void $render
	 */
	private function without_shopper_location( \Closure $render ): string {
		$withheld                = $this->location_withheld;
		$this->location_withheld = true;
		ob_start();
		try {
			$render();
		} finally {
			$html                    = (string) ob_get_clean();
			$this->location_withheld = $withheld;
		}

		return $html;
	}

	public function render_variable_notice(): void {
		if ( ! $this->is_capture_enabled() ) {
			return;
		}

		if ( $this->is_variable_ecr_enabled() ) {
			// Interactive shell is rendered inside the add-to-cart form.
			return;
		}

		$product = $this->resolve_product();

		if ( null === $product || ! $product->is_type( 'variable' ) ) {
			return;
		}

		if ( ! $this->hook_placement_allowed( $product ) ) {
			return;
		}

		$this->render_notice(
			__(
				'Delivery options may update after selecting a product option.',
				'cetech-woocommerce-delivery-engine'
			)
		);
	}

	public function render(): void {
		if ( ! $this->feature_flags->is_enabled( 'enable_product_delivery_selector' ) || $this->is_capture_enabled() ) {
			return;
		}

		$this->render_for_product( false );
	}

	public function render_form_controls(): void {
		if ( ! $this->is_capture_enabled() ) {
			return;
		}

		$this->render_for_product( true );
	}

	private function is_capture_enabled(): bool {
		return $this->feature_flags->is_enabled( 'enable_cart_delivery_selection_capture' );
	}

	private function is_variable_ecr_enabled(): bool {
		return $this->feature_flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG )
			&& $this->feature_flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG );
	}

	private function render_for_product( bool $interactive ): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}

		$product = $this->resolve_product();

		if ( null === $product ) {
			return;
		}

		if ( ! $this->hook_placement_allowed( $product ) ) {
			if ( $interactive ) {
				// WooCommerce's "Add to Cart + Options" block sends a real form, which the selector elsewhere on
				// the page joins, only when it finds a form field here. Without a name it is never sent.
				echo '<input type="hidden" data-cetech-de-selector-elsewhere="1" />';
			}

			return;
		}

		$this->hook_rendered[ (int) $product->get_id() ] = true;
		$this->render_product_markup( $product, $interactive, true );
	}

	/** Without the embeds guard the hooks render exactly as before. */
	private function hook_placement_allowed( WC_Product $product ): bool {
		if ( null === $this->placement_guard ) {
			return true;
		}

		return ! isset( $this->embed_claimed[ (int) $product->get_id() ] ) && ( $this->placement_guard )( $product );
	}

	private function render_product_markup( WC_Product $product, bool $interactive, bool $allow_variable_shell ): void {
		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : null;
		$product_id = null !== $variation_id ? $product->get_parent_id() : $product->get_id();
		$decision = $this->emergency_control?->product_decision( $product_id, $variation_id );
		if ( null !== $decision && ! $decision->allowed ) {
			do_action( ShopperPageCacheGuard::ACTION );
			$this->render_notice( EmergencyControlResponse::shopper_message( $decision ) ); return;
		}

		if ( $product->is_type( 'variable' ) ) {
			if ( $this->is_variable_ecr_enabled() && $allow_variable_shell ) {
				$this->render_variable_shell( $product );

				return;
			}

			$this->render_notice(
				__(
					'Delivery options may update after selecting a product option.',
					'cetech-woocommerce-delivery-engine'
				)
			);

			return;
		}

		if ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) {
			return;
		}

		if ( ! $product->needs_shipping() ) {
			return;
		}

		$target_type = $product->is_type( 'variation' )
			? ProductTargetType::Variation->value
			: ProductTargetType::Product->value;
		$target_id = (int) $product->get_id();

		$result = $this->configuration_source->resolve( $target_type, $target_id )->result;

		if ( ! $result->success ) {
			return;
		}

		$options = PickupScheduleSurfaces::for_page( $this->options_builder->buildFromResolution( $result ) );

		if ( [] === $options ) {
			$this->render_notice(
				__(
					'Delivery options are not available for this product.',
					'cetech-woocommerce-delivery-engine'
				)
			);

			return;
		}

		if ( $interactive ) {
			$this->render_interactive_options( $options, (int) $product->get_id() );
		} else {
			$this->render_display_options( $options );
		}
	}

	private function render_variable_shell( ?WC_Product $product = null ): void {
		$product = $product ?? $this->resolve_product();
		$product_id = $product instanceof WC_Product ? (int) $product->get_id() : 0;

		echo '<div class="cetech-de-product-delivery-selector cetech-de-product-delivery-selector--variable" data-cetech-de-variable-selector="1" data-cetech-de-selector="1" data-product-id="' . esc_attr( (string) $product_id ) . '" data-cetech-de-has-delivery="0" data-cetech-de-has-pickup="0">';
		echo '<fieldset class="cetech-de-delivery-selector__fieldset">';
		echo '<legend class="cetech-de-delivery-selector__title">' . esc_html( CustomerStorefrontCopy::delivery_and_pickup() ) . '</legend>';
		$browsing = $this->page_location();
		$force_locality = false;
		if ( $this->precision instanceof ShopperDeliveryLocationPrecision && $browsing instanceof MatchingLocation ) {
			$precision = $this->precision->evaluate( $browsing );
			$force_locality = ! $precision->sufficient && ShopperLocationPrecision::LEVEL_LOCALITY === $precision->required_level;
		}
		echo '<div class="cetech-de-delivery-selector__location" data-cetech-de-location-panel="1">';
		echo '<p class="cetech-de-matching-location__prompt">' . esc_html( CustomerStorefrontCopy::where_do_you_want_this_item() ) . '</p>';
		echo $this->location_fields( $browsing, $force_locality ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer returns escaped HTML.
		echo '</div>';
		echo $this->pdp_context_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo '<div class="cetech-de-delivery-selector__status" role="status" aria-live="polite" data-cetech-de-status>';
		echo esc_html__( 'Select your product options to see delivery choices.', 'cetech-woocommerce-delivery-engine' );
		echo '</div>';
		echo '<div class="cetech-de-delivery-selector__options" data-cetech-de-options></div>';
		echo '<input type="hidden" name="' . esc_attr( CartDeliverySelectionCapture::POST_VARIATION_FIELD ) . '" value="" data-cetech-de-variation-id disabled="disabled" />';
		echo '</fieldset>';
		echo '</div>';
	}

	private function resolve_product(): ?WC_Product {
		global $product;

		if ( $product instanceof WC_Product ) {
			return $product;
		}

		if ( ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$post_id = get_the_ID();
		$loaded  = is_int( $post_id ) ? wc_get_product( $post_id ) : false;

		return $loaded instanceof WC_Product ? $loaded : null;
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	private function render_display_options( array $options ): void {
		echo '<div class="cetech-de-product-delivery-selector">';
		echo '<h3 class="cetech-de-delivery-selector__title">' . esc_html( CustomerStorefrontCopy::delivery_and_pickup() ) . '</h3>';
		echo '<ul class="cetech-de-delivery-options">';

		foreach ( $options as $option ) {
			$this->render_display_option( $option );
		}

		echo '</ul>';
		echo '</div>';
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	private function render_interactive_options( array $options, int $product_id = 0 ): void {
		$available = array_values(
			array_filter(
				$options,
				static fn ( ProductDeliveryOption $option ): bool => $option->is_available
			)
		);

		if ( [] === $available ) {
			echo '<p class="cetech-de-delivery-selector__notice">';
			echo esc_html( PickupScheduleSurfaces::reason_among( $options ) ?? __( 'Delivery is currently unavailable for this product.', 'cetech-woocommerce-delivery-engine' ) );
			echo '</p>';

			return;
		}

		$browsing  = $this->page_location();
		$requires  = $this->location_options instanceof LocationAwareDeliveryOptions
			? $this->location_options->delivery_requires_matching_location( $available )
			: false;
		$precision = $this->precision instanceof ShopperDeliveryLocationPrecision && $browsing instanceof MatchingLocation
			? $this->precision->evaluate( $browsing )
			: null;
		$needs_precision = $precision instanceof ShopperLocationPrecision && ! $precision->sufficient;
		$currency  = ShopCurrency::of_cart( 'GHS' );
		$visible   = $available;
		if ( $this->location_options instanceof LocationAwareDeliveryOptions && $requires ) {
			$visible = $this->location_options->filter(
				$available,
				$browsing,
				$currency,
				ProductPageQuoteContext::from_request( $product_id, 0, $this->current_quantity() )
			);
		}
		if ( $needs_precision ) {
			$visible = array_values(
				array_filter(
					$visible,
					static fn ( ProductDeliveryOption $option ): bool => FulfilmentChoice::StorePickup->value === $option->fulfilment_choice
				)
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- display-only repopulation of customer choice.
		$posted = isset( $_POST[ CartDeliverySelectionCapture::POST_FIELD ] )
			? ProductDeliveryOptionsBuilder::normalizeDisplayKey( wp_unslash( (string) $_POST[ CartDeliverySelectionCapture::POST_FIELD ] ) )
			: '';
		$capabilities  = ProductDeliveryFulfilmentCapabilities::from_options( $available );
		$active_choice = $this->active_choice( $available, $posted, $capabilities );
		$visible       = CustomerVisibleDeliveryOptionGate::selectable_pdp_cards( $visible );
		$groups        = ProductDeliveryOptionsBuilder::groupByChoice( $visible );

		// D2: a card is pre-selected only inside the active choice. Both choices valid means no pre-selection.
		$selected = '';
		if ( '' !== $active_choice && ! ( $needs_precision && FulfilmentChoice::Delivery->value === $active_choice ) ) {
			$pool     = $groups[ $active_choice ] ?? [];
			$selected = '' !== $posted && $this->display_key_has_choice( $pool, $posted )
				? $posted
				: ProductDeliveryOptionsBuilder::defaultDisplayKey( $pool );
		}
		$selected_option = $this->option_for_key( $visible, $selected );
		$selected        = $selected_option instanceof ProductDeliveryOption ? $selected : '';

		$locality = $browsing instanceof MatchingLocation ? $browsing->publicLocalityLabel() : '';
		$force_locality = $needs_precision && ShopperLocationPrecision::LEVEL_LOCALITY === $precision->required_level;
		$status_message = $needs_precision ? $precision->public_message : '';
		$collapsed      = $selected_option instanceof ProductDeliveryOption;

		echo '<fieldset class="cetech-de-product-delivery-selector cetech-de-product-delivery-selector--interactive" data-cetech-de-selector="1" data-product-id="' . esc_attr( (string) $product_id ) . '" data-cetech-de-active-choice="' . esc_attr( $active_choice ) . '" data-cetech-de-has-delivery="' . ( ! empty( $capabilities['has_delivery'] ) ? '1' : '0' ) . '" data-cetech-de-has-pickup="' . ( ! empty( $capabilities['has_pickup'] ) ? '1' : '0' ) . '"' . ( $collapsed ? ' data-cetech-de-collapsed="1"' : '' ) . '>';
		echo '<legend class="cetech-de-delivery-selector__title">' . esc_html( CustomerStorefrontCopy::delivery_and_pickup() ) . '</legend>';

		$this->render_selection_line( $selected_option, $locality );

		if ( $requires ) {
			$location_hidden = FulfilmentChoice::Delivery->value !== $active_choice;
			echo '<div class="cetech-de-delivery-selector__location"' . ( $location_hidden ? ' hidden' : '' ) . ' data-cetech-de-location-panel="1">';
			echo '<p class="cetech-de-matching-location__prompt">' . esc_html( CustomerStorefrontCopy::where_do_you_want_this_item() ) . '</p>';
			echo $this->location_fields( $browsing, $force_locality ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- renderer returns escaped HTML.
			echo '</div>';
		}
		if ( [] === $groups[ FulfilmentChoice::Delivery->value ] ) {
			$notice = PromisePublicProjection::hypothetical( [], false )['notice'];
			foreach ( $available as $option ) {
				if ( FulfilmentChoice::Delivery->value === $option->fulfilment_choice && $option->estimate_text === $notice ) {
					echo '<p role="note" data-cetech-de-promise-preliminary="1"><span class="cetech-de-delivery-option__estimate">' . esc_html( $notice ) . '</span></p>';
					break;
				}
			}
		}

		echo $this->pdp_context_input(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped

		echo '<div class="cetech-de-delivery-selector__status" role="status" aria-live="polite" data-cetech-de-status>';
		echo esc_html( $status_message );
		echo '</div>';
		echo '<div class="cetech-de-delivery-selector__options" data-cetech-de-options>';

		$this->render_choice_switch( $active_choice, $capabilities );

		if ( ! empty( $capabilities['has_delivery'] ) ) {
			$hidden = FulfilmentChoice::Delivery->value !== $active_choice;
			echo '<div class="cetech-de-delivery-option-group" data-cetech-de-choice-panel="' . esc_attr( FulfilmentChoice::Delivery->value ) . '" data-cetech-de-locality="' . esc_attr( $locality ) . '"' . ( $hidden ? ' hidden' : '' ) . '>';
			echo '<p class="cetech-de-delivery-option-group__heading">' . esc_html( CustomerStorefrontCopy::delivery_to( $locality ) ) . '</p>';
			foreach ( $groups[ FulfilmentChoice::Delivery->value ] as $option ) {
				$this->render_radio_option( $option, $selected, $hidden );
			}
			echo '</div>';
		}

		if ( ! empty( $capabilities['has_pickup'] ) ) {
			$hidden = FulfilmentChoice::StorePickup->value !== $active_choice;
			echo '<div class="cetech-de-delivery-option-group cetech-de-delivery-option-group--pickup" data-cetech-de-choice-panel="' . esc_attr( FulfilmentChoice::StorePickup->value ) . '"' . ( $hidden ? ' hidden' : '' ) . '>';
			echo '<p class="cetech-de-delivery-option-group__heading">' . esc_html( CustomerStorefrontCopy::store_pickup() ) . '</p>';
			foreach ( $groups[ FulfilmentChoice::StorePickup->value ] as $option ) {
				$this->render_radio_option( $option, $selected, $hidden );
			}
			echo '</div>';
		}

		echo '</div></fieldset>';
	}

	/**
	 * D2 gate: a posted card decides; otherwise the only valid choice is pre-selected; both valid means none.
	 *
	 * @param list<ProductDeliveryOption>                                                  $available
	 * @param array{has_delivery: bool, has_pickup: bool, available_choices: list<string>} $capabilities
	 */
	private function active_choice( array $available, string $posted, array $capabilities ): string {
		if ( '' !== $posted ) {
			foreach ( $available as $option ) {
				if ( $option->display_key === $posted ) {
					return $option->fulfilment_choice;
				}
			}
		}

		$choices = $capabilities['available_choices'] ?? [];

		return 1 === count( $choices ) ? (string) $choices[0] : '';
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	private function display_key_has_choice( array $options, string $display_key ): bool {
		foreach ( $options as $option ) {
			if ( $option->display_key === $display_key ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<ProductDeliveryOption> $options
	 */
	private function option_for_key( array $options, string $display_key ): ?ProductDeliveryOption {
		if ( '' === $display_key ) {
			return null;
		}

		foreach ( $options as $option ) {
			if ( $option->display_key === $display_key ) {
				return $option;
			}
		}

		return null;
	}

	/**
	 * D2 compact line for the selected card; rendered hidden until a card is chosen.
	 */
	private function render_selection_line( ?ProductDeliveryOption $option, string $locality ): void {
		$text = $option instanceof ProductDeliveryOption ? $this->selection_line_text( $option, $locality ) : '';

		echo '<div class="cetech-de-delivery-selection" data-cetech-de-selection-line="1"' . ( '' === $text ? ' hidden' : '' ) . '>';
		echo '<span class="cetech-de-delivery-selection__text" data-cetech-de-selection-text="1">' . esc_html( $text ) . '</span> ';
		echo '<button type="button" class="cetech-de-delivery-selection__change" data-cetech-de-change="1">' . esc_html( CustomerStorefrontCopy::change() ) . '</button>';
		echo '</div>';
	}

	private function selection_line_text( ProductDeliveryOption $option, string $locality ): string {
		$is_pickup = FulfilmentChoice::StorePickup->value === $option->fulfilment_choice;
		$price     = trim( (string) ( $option->price_text ?? '' ) );

		return CustomerStorefrontCopy::selection_line(
			$option->fulfilment_choice,
			[
				'delivery_offer_public_label' => $option->delivery_offer_public_label,
				'estimate_text'               => $option->estimate_text,
				'pickup_location_label'       => $option->pickup_location_label,
			],
			$is_pickup ? '' : $locality,
			'' !== $price ? $price : ( $is_pickup ? CustomerStorefrontCopy::free() : '' )
		);
	}

	/**
	 * D2 gate: both choices are always offered; an unconfigured one is disabled with its reason.
	 *
	 * @param array{has_delivery: bool, has_pickup: bool, available_choices: list<string>} $capabilities
	 */
	private function render_choice_switch( string $active_choice, array $capabilities = [ 'has_delivery' => true, 'has_pickup' => true ] ): void {
		$notes = [];
		echo '<div class="cetech-de-fulfilment-choice" role="radiogroup" aria-label="' . esc_attr( CustomerStorefrontCopy::delivery_and_pickup() ) . '">';
		foreach (
			[
				FulfilmentChoice::Delivery->value    => [ CustomerStorefrontCopy::delivery(), ! empty( $capabilities['has_delivery'] ) ],
				FulfilmentChoice::StorePickup->value => [ CustomerStorefrontCopy::store_pickup(), ! empty( $capabilities['has_pickup'] ) ],
			] as $value => [ $label, $enabled ]
		) {
			$id      = 'cetech-de-fulfilment-ui-' . sanitize_html_class( $value );
			$note_id = $id . '-note';
			$checked = $enabled && $active_choice === $value;
			if ( ! $enabled ) {
				$notes[ $note_id ] = CustomerStorefrontCopy::choice_not_available( $value );
			}
			echo '<p class="cetech-de-fulfilment-choice__option' . ( $enabled ? '' : ' cetech-de-fulfilment-choice__option--unavailable' ) . '">';
			echo '<label for="' . esc_attr( $id ) . '">';
			echo '<input type="radio" name="cetech_de_fulfilment_ui" id="' . esc_attr( $id ) . '" value="' . esc_attr( $value ) . '" data-cetech-de-choice-switch="1"' . ( $checked ? ' checked="checked"' : '' ) . ( $enabled ? '' : ' disabled="disabled" aria-describedby="' . esc_attr( $note_id ) . '"' ) . ' /> ';
			echo esc_html( $label );
			echo '</label></p>';
		}
		echo '</div>';
		foreach ( $notes as $note_id => $note ) {
			echo '<p class="cetech-de-fulfilment-choice__note" id="' . esc_attr( $note_id ) . '" data-cetech-de-choice-note="1">' . esc_html( $note ) . '</p>';
		}
	}

	private function render_display_option( ProductDeliveryOption $option ): void {
		$label = $option->delivery_offer_public_label ?? '';

		if ( '' === $label ) {
			return;
		}

		$class = $option->is_available
			? 'cetech-de-delivery-option'
			: 'cetech-de-delivery-option cetech-de-delivery-option--unavailable';

		echo '<li class="' . esc_attr( $class ) . '">';
		echo '<div class="cetech-de-delivery-option__body">';
		echo '<span class="cetech-de-delivery-option__label">' . esc_html( $label ) . '</span>';
		$this->render_estimate_line( $option );
		$this->render_price( $option );
		echo '</div>';

		if ( ! $option->is_available && null !== $option->unavailable_reason && '' !== $option->unavailable_reason ) {
			echo '<span class="cetech-de-delivery-option__unavailable-reason">' . esc_html( $option->unavailable_reason ) . '</span>';
		}

		echo '</li>';
	}

	/**
	 * Delivery information (embeds): the server's options for this product, priced for the shopper's
	 * location where one is known. Nothing here is a control; nothing is calculated in the browser.
	 */
	private function render_info_markup( WC_Product $product ): void {
		$variation_id = $product->is_type( 'variation' ) ? $product->get_id() : null;
		$product_id   = null !== $variation_id ? $product->get_parent_id() : $product->get_id();
		$decision     = $this->emergency_control?->product_decision( $product_id, $variation_id );
		if ( null !== $decision && ! $decision->allowed ) {
			do_action( ShopperPageCacheGuard::ACTION );
			$this->render_notice( EmergencyControlResponse::shopper_message( $decision ) );

			return;
		}

		if ( $product->is_type( 'variable' ) ) {
			$this->render_notice( __( 'Delivery options may update after selecting a product option.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}

		if ( ! $product->is_type( 'simple' ) && ! $product->is_type( 'variation' ) ) {
			return;
		}

		if ( ! $product->needs_shipping() ) {
			return;
		}

		$target_type = null !== $variation_id ? ProductTargetType::Variation->value : ProductTargetType::Product->value;
		$result      = $this->configuration_source->resolve( $target_type, (int) $product->get_id() )->result;
		if ( ! $result->success ) {
			return;
		}

		$available = array_values(
			array_filter(
				PickupScheduleSurfaces::for_page( $this->options_builder->buildFromResolution( $result ) ),
				static fn ( ProductDeliveryOption $option ): bool => $option->is_available
			)
		);
		if ( [] === $available ) {
			$this->render_notice( __( 'Delivery options are not available for this product.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}

		$location = $this->page_location();
		$shown    = $available;
		$locality = '';
		$status   = '';
		if ( $this->location_options instanceof LocationAwareDeliveryOptions && $location instanceof MatchingLocation && $this->location_options->delivery_requires_matching_location( $available ) ) {
			$currency  = ShopCurrency::of_cart( 'GHS' );
			$shown     = $this->location_options->filter( $available, $location, $currency, ProductPageQuoteContext::from_request( (int) $product->get_id(), 0, $this->current_quantity() ) );
			$locality  = $location->publicLocalityLabel();
			$precision = $this->precision instanceof ShopperDeliveryLocationPrecision ? $this->precision->evaluate( $location ) : null;
			if ( $precision instanceof ShopperLocationPrecision && ! $precision->sufficient ) {
				$status = $precision->public_message;
			} elseif ( [] === ProductDeliveryOptionsBuilder::groupByChoice( CustomerVisibleDeliveryOptionGate::selectable_pdp_cards( $shown ) )[ FulfilmentChoice::Delivery->value ] ) {
				$status = __( 'Delivery is not available to this location.', 'cetech-woocommerce-delivery-engine' );
			}
		}

		$groups = ProductDeliveryOptionsBuilder::groupByChoice( CustomerVisibleDeliveryOptionGate::selectable_pdp_cards( $shown ) );

		echo '<div class="cetech-de-product-delivery-selector cetech-de-product-delivery-info" data-cetech-de-info="1" data-product-id="' . esc_attr( (string) $product->get_id() ) . '">';
		echo '<h3 class="cetech-de-delivery-selector__title">' . esc_html( CustomerStorefrontCopy::delivery_and_pickup() ) . '</h3>';
		echo '<p class="cetech-de-delivery-option-group__heading" data-cetech-de-info-heading="1"' . ( '' === $locality ? ' hidden' : '' ) . '>' . esc_html( '' === $locality ? '' : CustomerStorefrontCopy::delivery_to( $locality ) ) . '</p>';
		echo '<p class="cetech-de-delivery-selector__status" role="status" aria-live="polite" data-cetech-de-info-status="1">' . esc_html( $status ) . '</p>';
		echo '<ul class="cetech-de-delivery-options" data-cetech-de-info-options="1">';
		foreach ( $groups[ FulfilmentChoice::Delivery->value ] as $option ) {
			$this->render_info_option( $option );
		}
		foreach ( $groups[ FulfilmentChoice::StorePickup->value ] as $option ) {
			$this->render_info_option( $option );
		}
		echo '</ul>';
		echo '</div>';
	}

	private function render_info_option( ProductDeliveryOption $option ): void {
		$is_pickup = FulfilmentChoice::StorePickup->value === $option->fulfilment_choice;
		if ( $is_pickup ) {
			$place = trim( (string) ( $option->pickup_location_label ?? '' ) );
			$place = '' !== $place ? $place : trim( (string) ( $option->delivery_offer_public_label ?? '' ) );
			$label = CustomerStorefrontCopy::pickup_at( $place );
		} else {
			$label = trim( (string) ( $option->delivery_offer_public_label ?? '' ) );
		}

		if ( '' === $label ) {
			return;
		}

		echo '<li class="cetech-de-delivery-option' . ( $is_pickup ? ' cetech-de-delivery-option--pickup' : '' ) . '" data-cetech-de-choice="' . esc_attr( sanitize_html_class( $option->fulfilment_choice ) ) . '">';
		echo '<span class="cetech-de-delivery-option__body">';
		echo '<span class="cetech-de-delivery-option__label">' . esc_html( $label ) . '</span>';
		if ( $is_pickup && null !== $option->pickup_address && '' !== $option->pickup_address ) {
			$address = PickupLocationAddressFormatter::format( $option->pickup_address );
			if ( '' !== $address ) {
				echo '<span class="cetech-de-delivery-option__meta">' . esc_html( $address ) . '</span>';
			}
		}
		$this->render_estimate_line( $option );
		if ( $is_pickup && '' === trim( (string) ( $option->price_text ?? '' ) ) ) {
			echo '<span class="cetech-de-delivery-option__price">' . esc_html( CustomerStorefrontCopy::free() ) . '</span>';
		} else {
			$this->render_price( $option );
		}
		echo '</span>';
		echo '</li>';
	}

	private function render_radio_option( ProductDeliveryOption $option, string $selected, bool $disabled = false ): void {
		$is_pickup = FulfilmentChoice::StorePickup->value === $option->fulfilment_choice;
		$label     = trim( (string) ( $option->delivery_offer_public_label ?? '' ) );
		if ( '' === $label && $is_pickup ) {
			$label = trim( (string) ( $option->pickup_location_label ?? '' ) );
			$label = '' !== $label ? $label : CustomerStorefrontCopy::store_pickup();
		}

		if ( '' === $label ) {
			return;
		}

		$input_id = 'cetech-de-delivery-option-' . sanitize_html_class( $option->display_key );
		$checked  = $selected === $option->display_key;
		$choice   = sanitize_html_class( $option->fulfilment_choice );

		echo '<p class="cetech-de-delivery-option cetech-de-delivery-option--radio cetech-de-delivery-option--card" data-cetech-de-choice="' . esc_attr( $choice ) . '">';
		echo '<label for="' . esc_attr( $input_id ) . '" class="cetech-de-delivery-option__label-wrap">';
		echo '<input type="radio" name="' . esc_attr( CartDeliverySelectionCapture::POST_FIELD ) . '" id="' . esc_attr( $input_id ) . '" value="' . esc_attr( $option->display_key ) . '"' . ( $checked ? ' checked="checked"' : '' ) . ( $disabled ? ' disabled="disabled"' : '' ) . ' required="required" />';
		echo '<span class="cetech-de-delivery-option__body">';
		echo '<span class="cetech-de-delivery-option__label">' . esc_html( $label ) . '</span>';
		if ( $is_pickup ) {
			$this->render_pickup_card_meta( $option );
		} else {
			$this->render_estimate_line( $option );
		}
		$this->render_price( $option );
		echo '</span>';
		echo '</label>';
		echo '</p>';
	}

	private function render_pickup_card_meta( ProductDeliveryOption $option ): void {
		if ( null !== $option->pickup_location_label && '' !== $option->pickup_location_label
			&& trim( (string) $option->delivery_offer_public_label ) !== trim( $option->pickup_location_label ) ) {
			echo '<span class="cetech-de-delivery-option__meta">' . esc_html( $option->pickup_location_label ) . '</span>';
		}

		if ( null !== $option->pickup_address && '' !== $option->pickup_address ) {
			$address = PickupLocationAddressFormatter::format( $option->pickup_address );
			if ( '' !== $address ) {
				echo '<span class="cetech-de-delivery-option__meta">' . esc_html( $address ) . '</span>';
			}
		}

		if ( null !== $option->estimate_text && '' !== trim( $option->estimate_text ) ) {
			echo '<span class="cetech-de-delivery-option__estimate">' . esc_html( CustomerStorefrontCopy::compact_estimate( $option->estimate_text ) ) . '</span>';
		}
	}

	private function render_pickup_details( ProductDeliveryOption $option ): void {
		if ( FulfilmentChoice::StorePickup->value !== $option->fulfilment_choice ) {
			return;
		}

		echo '<div class="cetech-de-pickup-details">';

		if ( null !== $option->pickup_location_label && '' !== $option->pickup_location_label ) {
			echo '<p class="cetech-de-pickup-details__row"><span class="cetech-de-pickup-details__label">' . esc_html( DeliveryPresentationLabels::pickup_location() ) . '</span> ';
			echo '<span class="cetech-de-pickup-details__value">' . esc_html( $option->pickup_location_label ) . '</span></p>';
		}

		if ( null !== $option->pickup_address && '' !== $option->pickup_address ) {
			$address = PickupLocationAddressFormatter::format( $option->pickup_address );
			if ( '' !== $address ) {
				echo '<p class="cetech-de-pickup-details__row"><span class="cetech-de-pickup-details__label">' . esc_html( DeliveryPresentationLabels::pickup_address() ) . '</span> ';
				echo '<span class="cetech-de-pickup-details__value">' . esc_html( $address ) . '</span></p>';
			}
		}

		if ( null !== $option->estimate_text && '' !== trim( $option->estimate_text ) ) {
			echo '<p class="cetech-de-pickup-details__row"><span class="cetech-de-pickup-details__label">' . esc_html( DeliveryPresentationLabels::estimate_label_for_choice( $option->fulfilment_choice, $option->estimate_text ) ) . '</span> ';
			echo '<span class="cetech-de-pickup-details__value">' . esc_html( DeliveryPresentationLabels::strip_estimated_prefix( $option->estimate_text ) ) . '</span></p>';
		}

		if ( null !== $option->pickup_instructions && '' !== $option->pickup_instructions ) {
			echo '<p class="cetech-de-pickup-details__row"><span class="cetech-de-pickup-details__label">' . esc_html( DeliveryPresentationLabels::pickup_instructions() ) . '</span> ';
			echo '<span class="cetech-de-pickup-details__value">' . esc_html( $option->pickup_instructions ) . '</span></p>';
		}

		echo '</div>';
	}

	private function render_price( ProductDeliveryOption $option ): void {
		$text = trim( (string) ( $option->price_text ?? '' ) );
		if ( '' === $text ) {
			return;
		}

		$basis = sanitize_key( (string) ( $option->price_basis ?? '' ) );
		$line  = FulfilmentChoice::StorePickup->value === $option->fulfilment_choice
			? $text
			: CustomerStorefrontCopy::delivery_fee_line( $text );
		echo '<span class="cetech-de-delivery-option__price" data-cetech-de-price="' . esc_attr( $text ) . '"' . ( '' !== $basis ? ' data-cetech-de-price-basis="' . esc_attr( $basis ) . '"' : '' ) . '>';
		echo esc_html( $line );
		echo '</span>';
	}

	private function current_quantity(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- display quote uses posted WooCommerce quantity.
		$qty = isset( $_REQUEST['quantity'] ) ? (int) wp_unslash( (string) $_REQUEST['quantity'] ) : 1;

		return $qty > 0 ? $qty : 1;
	}

	private function render_estimate_line( ProductDeliveryOption $option ): void {
		if ( null === $option->estimate_text || '' === trim( $option->estimate_text ) ) {
			return;
		}

		$line = CustomerStorefrontCopy::compact_estimate( $option->estimate_text );

		if ( '' === $line ) {
			return;
		}

		echo '<span class="cetech-de-delivery-option__estimate">' . esc_html( $line ) . '</span>';
	}

	private function render_notice( string $message ): void {
		echo '<div class="cetech-de-product-delivery-selector">';
		echo '<h3 class="cetech-de-delivery-selector__title">' . esc_html( CustomerStorefrontCopy::delivery_and_pickup() ) . '</h3>';
		echo '<p class="cetech-de-delivery-selector__notice">' . esc_html( $message ) . '</p>';
		echo '</div>';
	}

	private function pdp_context_input(): string {
		return '<input type="hidden" name="' . esc_attr( ClassicPdpContextPayload::POST_FIELD ) . '" value="" data-cetech-de-pdp-context="1" autocomplete="off" />';
	}
}
