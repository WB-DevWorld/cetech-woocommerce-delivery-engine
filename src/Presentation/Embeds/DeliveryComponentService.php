<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

use CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\EmbedsModule;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Frontend\CartCustomerContextEditorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\MatchingLocationFieldRenderer;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use WC_Product;

/**
 * One component service for every placement (DE-EMBED-001): shortcodes and blocks render the
 * delivery selector, the delivery information and the shopping destination through here, reusing
 * the product page's server rendering. Nothing is calculated in the browser.
 *
 * Placement rules:
 * - The interactive selector exists only on the product's own page, once per product, and only a
 *   render of the visible page may take it (post content, the short description, a widget, a block
 *   or the block template). The first such placement wins; a selector that loses, sits on another
 *   page or renders somewhere hidden shows the delivery information.
 * - When the page places an embed selector for the product, the product-page hook yields to it.
 * - Nothing renders while WooCommerce builds the product's structured data (JSON-LD): its
 *   `do_shortcode()` of the description must neither take the selector nor carry delivery text.
 * - An interactive selector outside the add-to-cart form carries a form bridge marker; the
 *   product-page script then associates its inputs with that form (HTML `form` attribute).
 */
final class DeliveryComponentService {

	private int $visible_depth = 0;

	private int $structured_data_depth = 0;

	private int $destination_instances = 0;

	private bool $script_localized = false;

	private bool $place_picker_enqueued = false;

	private \Closure $personal_page;

	/**
	 * @param (callable(): void)|null $personal_page Marks a page that shows the shopper's own location as not cacheable.
	 */
	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private ProductDeliverySelectorRenderer $renderer,
		private ShoppingDestinationStore $destination,
		?callable $personal_page = null
	) {
		$this->personal_page = null !== $personal_page
			? \Closure::fromCallable( $personal_page )
			: static function (): void {
				self::mark_page_personal();
			};
	}

	public function is_enabled(): bool {
		return $this->feature_flags->is_enabled( EmbedsModule::SWITCH )
			&& $this->feature_flags->is_enabled( 'enable_product_delivery_selector' )
			&& $this->requirements->is_woocommerce_active();
	}

	/** Called by the embeds module once its switch is on. */
	public function register(): void {
		$this->renderer->set_placement_guard( fn ( WC_Product $product ): bool => ! $this->page_places_selector( $product ) );
		$this->renderer->set_default_location_provider( fn (): ?MatchingLocation => $this->destination->get() );
		add_action( 'woocommerce_single_product_summary', [ $this, 'suspend_for_structured_data' ], EmbedNames::STRUCTURED_DATA_PRIORITY - 1 );
		add_action( 'woocommerce_single_product_summary', [ $this, 'resume_after_structured_data' ], EmbedNames::STRUCTURED_DATA_PRIORITY + 1 );
	}

	public function suspend_for_structured_data(): void {
		++$this->structured_data_depth;
	}

	public function resume_after_structured_data(): void {
		$this->structured_data_depth = max( 0, $this->structured_data_depth - 1 );
	}

	public function render( string $component, DeliveryEmbedContext $context ): string {
		if ( ! EmbedNames::is_component( $component ) || ! $this->is_enabled() || $this->in_structured_data_pass() ) {
			return '';
		}

		return match ( $component ) {
			EmbedNames::COMPONENT_SELECTOR => $this->selector( $context ),
			EmbedNames::COMPONENT_INFO     => $this->info( $context ),
			default                        => $this->shopping_destination( $context ),
		};
	}

	/** Our blocks render in the page itself: their render callback is a visible render. */
	public function render_visible( string $component, DeliveryEmbedContext $context ): string {
		++$this->visible_depth;
		try {
			return $this->render( $component, $context );
		} finally {
			--$this->visible_depth;
		}
	}

	/**
	 * WooCommerce's structured data pass: the suspension window around its priority on the
	 * product summary, or WC_Structured_Data anywhere on the call stack (a theme may move it).
	 */
	public function in_structured_data_pass(): bool {
		if ( $this->structured_data_depth > 0 ) {
			return true;
		}

		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) {
			if ( isset( $frame['class'] ) && 0 === strcasecmp( (string) $frame['class'], 'WC_Structured_Data' ) ) {
				return true;
			}
		}

		return false;
	}

	/** Is this render part of the visible page (post content, short description, widget, block, block template)? */
	public function in_visible_render(): bool {
		if ( $this->visible_depth > 0 ) {
			return true;
		}

		if ( function_exists( 'doing_filter' ) ) {
			foreach ( EmbedNames::VISIBLE_FILTERS as $filter ) {
				if ( doing_filter( $filter ) ) {
					return true;
				}
			}
		}

		// Shortcodes typed into a block theme's template run through do_shortcode() there, outside any filter.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) {
			if ( ! isset( $frame['class'] ) && 'get_the_block_template_html' === ( $frame['function'] ?? '' ) ) {
				return true;
			}
		}

		return false;
	}

	/** Does the current product page place an embed selector for this product (description, short description or block template)? */
	public function page_places_selector( WC_Product $product ): bool {
		$product_id = (int) $product->get_id();
		$sources    = [];
		foreach ( [ 'get_description', 'get_short_description' ] as $method ) {
			if ( method_exists( $product, $method ) ) {
				$sources[] = (string) $product->{$method}();
			}
		}
		$template = $GLOBALS['_wp_current_template_content'] ?? null;
		if ( is_string( $template ) ) {
			$sources[] = $template;
		}

		foreach ( $sources as $content ) {
			if ( '' !== $content && self::content_places_selector( $content, $product_id ) ) {
				return true;
			}
		}

		return false;
	}

	public static function content_places_selector( string $content, int $product_id ): bool {
		if ( str_contains( $content, '[' . EmbedNames::SHORTCODE_SELECTOR ) ) {
			preg_match_all( '/\[' . preg_quote( EmbedNames::SHORTCODE_SELECTOR, '/' ) . '(?=[\s\]\/])([^\]]*)\]/', $content, $matches );
			foreach ( $matches[1] as $attributes ) {
				if ( self::targets_product( DeliveryEmbedContext::from_shortcode( self::parse_shortcode_attributes( (string) $attributes ) ), $product_id ) ) {
					return true;
				}
			}
		}

		if ( str_contains( $content, 'wp:' . EmbedNames::BLOCK_SELECTOR ) ) {
			preg_match_all( '/<!--\s+wp:' . preg_quote( EmbedNames::BLOCK_SELECTOR, '/' ) . '(?:\s+(\{.*?\}))?\s+\/?-->/s', $content, $matches );
			foreach ( $matches[1] as $json ) {
				$attributes = '' !== $json ? json_decode( (string) $json, true ) : [];
				if ( self::targets_product( DeliveryEmbedContext::from_block( is_array( $attributes ) ? $attributes : [] ), $product_id ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/** Pages that show the shopper's own location must not be served to someone else from a page cache. */
	public static function mark_page_personal(): void {
		if ( function_exists( 'wc_maybe_define_constant' ) ) {
			wc_maybe_define_constant( 'DONOTCACHEPAGE', true );

			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
	}

	private function selector( DeliveryEmbedContext $context ): string {
		$product = $this->resolve_product( $context );
		if ( null === $product ) {
			return '';
		}

		$product_id = (int) $product->get_id();
		if ( $this->is_page_product( $product ) && $this->in_visible_render() && $this->renderer->claim_embed_selector( $product_id ) ) {
			$interactive = $this->feature_flags->is_enabled( 'enable_cart_delivery_selection_capture' );
			$inner       = $this->renderer->product_markup_html( $product, $interactive, true );

			return $this->wrap( EmbedNames::COMPONENT_SELECTOR, 'selector', $context, $product_id, $inner, $interactive );
		}

		return $this->info_markup( $product, $context, EmbedNames::COMPONENT_SELECTOR );
	}

	private function info( DeliveryEmbedContext $context ): string {
		$product = $this->resolve_product( $context );

		return null === $product ? '' : $this->info_markup( $product, $context, EmbedNames::COMPONENT_INFO );
	}

	private function info_markup( WC_Product $product, DeliveryEmbedContext $context, string $component ): string {
		return $this->wrap( $component, 'info', $context, (int) $product->get_id(), $this->renderer->delivery_info_html( $product ), false );
	}

	private function shopping_destination( DeliveryEmbedContext $context ): string {
		$location = $this->destination->get();
		$instance = 'cetech-de-destination-' . ( ++$this->destination_instances );
		$panel_id = $instance . '-panel';
		$label    = $location instanceof MatchingLocation ? $location->publicLocalityLabel() : '';
		$fields   = MatchingLocationFieldRenderer::render( $location, $instance, false, false, true, false );
		// Own field names: the picker never posts as an add-to-cart location, wherever it is placed.
		$fields = str_replace( 'name="cetech_de_matching_', 'name="' . EmbedNames::DESTINATION_FIELD_PREFIX, $fields );

		$html  = '<div class="cetech-de-shopping-destination" data-cetech-de-destination="1" data-cetech-de-destination-set="' . ( '' !== $label ? '1' : '0' ) . '">';
		$html .= '<p class="cetech-de-shopping-destination__summary">';
		$html .= '<span class="cetech-de-shopping-destination__label">' . esc_html( EmbedCopy::deliver_to() ) . '</span> ';
		$html .= '<span class="cetech-de-shopping-destination__value" data-cetech-de-destination-value="1">' . esc_html( '' !== $label ? $label : EmbedCopy::choose_location() ) . '</span> ';
		$html .= '<button type="button" class="cetech-de-shopping-destination__change" aria-expanded="false" aria-controls="' . esc_attr( $panel_id ) . '" data-cetech-de-destination-toggle="1">' . esc_html( CustomerStorefrontCopy::change() ) . '</button>';
		$html .= '</p>';
		$html .= '<div class="cetech-de-shopping-destination__panel" id="' . esc_attr( $panel_id ) . '" data-cetech-de-destination-panel="1" hidden>';
		$html .= $fields;
		$html .= '<p class="cetech-de-shopping-destination__note">' . esc_html( EmbedCopy::destination_note() ) . '</p>';
		$html .= '<button type="button" class="button cetech-de-shopping-destination__save" data-cetech-de-destination-save="1">' . esc_html( EmbedCopy::save() ) . '</button>';
		$html .= '<p class="cetech-de-shopping-destination__status" role="status" aria-live="polite" data-cetech-de-destination-status="1"></p>';
		$html .= '</div></div>';

		$this->enqueue_assets( true );
		if ( '' !== $label ) {
			( $this->personal_page )();
		}

		return $this->wrapper( EmbedNames::COMPONENT_DESTINATION, 'destination', $context, 0, false ) . $html . '</div>';
	}

	private function wrap( string $component, string $mode, DeliveryEmbedContext $context, int $product_id, string $inner, bool $bridge ): string {
		if ( '' === trim( $inner ) ) {
			return '';
		}

		$this->enqueue_assets( false );
		if ( $this->renderer->shopper_location() instanceof MatchingLocation ) {
			( $this->personal_page )();
		}

		return $this->wrapper( $component, $mode, $context, $product_id, $bridge ) . $inner . '</div>';
	}

	private function wrapper( string $component, string $mode, DeliveryEmbedContext $context, int $product_id, bool $bridge ): string {
		$slug = str_replace( '_', '-', $component );

		return '<div class="cetech-de-embed cetech-de-embed--' . esc_attr( $slug ) . ' cetech-de-embed--layout-' . esc_attr( $context->layout ) . '"'
			. ' data-cetech-de-embed="' . esc_attr( $component ) . '"'
			. ' data-cetech-de-embed-mode="' . esc_attr( $mode ) . '"'
			. ' data-cetech-de-layout="' . esc_attr( $context->layout ) . '"'
			. ( $product_id > 0 ? ' data-product-id="' . esc_attr( (string) $product_id ) . '"' : '' )
			. ( $bridge ? ' data-cetech-de-form-bridge="' . esc_attr( (string) $product_id ) . '"' : '' )
			. '>';
	}

	private function resolve_product( DeliveryEmbedContext $context ): ?WC_Product {
		if ( $context->product_id_invalid || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}

		$id = $context->product_id;
		if ( $id <= 0 ) {
			$id = $context->context_product_id > 0 ? $context->context_product_id : $this->current_post_id();
		}
		if ( $id <= 0 ) {
			return null;
		}

		$product = wc_get_product( $id );
		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		return $this->is_visible( $product ) ? $product : null;
	}

	/** Never render another shopper's view of an unpublished product. */
	private function is_visible( WC_Product $product ): bool {
		$chain = [ $product ];
		if ( $product->is_type( 'variation' ) && $product->get_parent_id() > 0 ) {
			$parent = wc_get_product( $product->get_parent_id() );
			if ( ! $parent instanceof WC_Product ) {
				return false;
			}
			$chain[] = $parent;
		}

		foreach ( $chain as $item ) {
			if ( ! method_exists( $item, 'get_status' ) ) {
				continue;
			}
			$status = (string) $item->get_status();
			if ( 'publish' !== $status && ! ( function_exists( 'current_user_can' ) && current_user_can( 'read_post', (int) $item->get_id() ) ) ) {
				return false;
			}
		}

		return true;
	}

	private function is_page_product( WC_Product $product ): bool {
		if ( ! function_exists( 'is_product' ) || ! is_product() || $product->is_type( 'variation' ) ) {
			return false;
		}

		$page = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : $this->current_post_id();

		return $page > 0 && $page === (int) $product->get_id();
	}

	private function current_post_id(): int {
		if ( ! function_exists( 'get_the_ID' ) ) {
			return 0;
		}

		$id = get_the_ID();

		return is_int( $id ) && $id > 0 ? $id : 0;
	}

	private static function targets_product( DeliveryEmbedContext $context, int $product_id ): bool {
		return ! $context->product_id_invalid && ( 0 === $context->product_id || $product_id === $context->product_id );
	}

	/**
	 * @return array<string, string>
	 */
	private static function parse_shortcode_attributes( string $text ): array {
		$attributes = [];
		preg_match_all( '/([A-Za-z_][A-Za-z0-9_-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'\]]+))/', $text, $matches, PREG_SET_ORDER );
		foreach ( $matches as $match ) {
			$attributes[ strtolower( $match[1] ) ] = (string) ( '' !== ( $match[2] ?? '' ) ? $match[2] : ( '' !== ( $match[3] ?? '' ) ? $match[3] : ( $match[4] ?? '' ) ) );
		}

		return $attributes;
	}

	private function enqueue_assets( bool $place_picker ): void {
		$version = defined( 'CETECH_DE_VERSION' ) ? (string) CETECH_DE_VERSION : '0';
		$base    = defined( 'CETECH_DE_URL' ) ? (string) CETECH_DE_URL : '';

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( ProductDeliverySelectorRenderer::STYLE_HANDLE, $base . 'assets/frontend/product-delivery-selector.css', [], $version );
			wp_enqueue_style( EmbedNames::STYLE_HANDLE, $base . 'assets/embeds/delivery-embeds.css', [ ProductDeliverySelectorRenderer::STYLE_HANDLE ], $version );
		}

		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( EmbedNames::SCRIPT_HANDLE, $base . 'assets/embeds/delivery-embeds.js', [], $version, true );
			if ( ! $this->script_localized && function_exists( 'wp_localize_script' ) ) {
				wp_localize_script( EmbedNames::SCRIPT_HANDLE, EmbedNames::SCRIPT_CONFIG_OBJECT, $this->script_config() );
				$this->script_localized = true;
			}
		}

		if ( $place_picker ) {
			$this->enqueue_place_picker( $base, $version );
		}
	}

	/**
	 * The destination reuses the cart editor's place picker (Country, Region, City / Town search on
	 * the storefront geography endpoints). On the cart page that script is already loaded and configured.
	 */
	private function enqueue_place_picker( string $base, string $version ): void {
		$handle = CartCustomerContextEditorRenderer::SCRIPT_HANDLE;
		if ( $this->place_picker_enqueued || ! function_exists( 'wp_enqueue_script' ) ) {
			return;
		}
		$this->place_picker_enqueued = true;
		if ( function_exists( 'wp_script_is' ) && wp_script_is( $handle, 'enqueued' ) ) {
			return;
		}

		wp_enqueue_script( $handle, $base . 'assets/frontend/cart-customer-context-editor.js', [], $version, true );
		if ( function_exists( 'wp_localize_script' ) ) {
			wp_localize_script(
				$handle,
				'cetechDeCartContextEditor',
				[
					'ajaxUrl'   => function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '',
					'geography' => [
						'childrenAction' => StorefrontGeographyEndpoint::CHILDREN_ACTION,
						'searchAction'   => StorefrontGeographyEndpoint::SEARCH_ACTION,
						'childrenNonce'  => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( StorefrontGeographyEndpoint::CHILDREN_ACTION ) : '',
						'searchNonce'    => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( StorefrontGeographyEndpoint::SEARCH_ACTION ) : '',
					],
					'i18n'      => [
						'select'   => __( 'Select…', 'cetech-woocommerce-delivery-engine' ),
						'loadMore' => __( 'Load more', 'cetech-woocommerce-delivery-engine' ),
					],
				]
			);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function script_config(): array {
		return [
			'ajaxUrl'           => function_exists( 'admin_url' ) ? admin_url( 'admin-ajax.php' ) : '',
			'optionsAction'     => EmbedNames::OPTIONS_ACTION,
			'optionsNonce'      => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( EmbedNames::OPTIONS_ACTION ) : '',
			'destinationAction' => EmbedNames::DESTINATION_ACTION,
			'destinationNonce'  => function_exists( 'wp_create_nonce' ) ? wp_create_nonce( EmbedNames::DESTINATION_ACTION ) : '',
			'maxItems'          => EmbedNames::MAX_BATCH_ITEMS,
			'i18n'              => [
				'deliveryTo'      => CustomerStorefrontCopy::delivery_to( '%s' ),
				'deliveryFee'     => CustomerStorefrontCopy::delivery_fee(),
				'free'            => CustomerStorefrontCopy::free(),
				'pickupAt'        => CustomerStorefrontCopy::pickup_at( '%s' ),
				'storePickup'     => CustomerStorefrontCopy::store_pickup(),
				'loading'         => __( 'Updating delivery options…', 'cetech-woocommerce-delivery-engine' ),
				'error'           => __( 'Delivery options are temporarily unavailable. Please try again.', 'cetech-woocommerce-delivery-engine' ),
				'unavailableHere' => __( 'Delivery is not available to this location.', 'cetech-woocommerce-delivery-engine' ),
				'saved'           => EmbedCopy::destination_saved(),
				'saveFailed'      => EmbedCopy::destination_save_failed(),
				'needCountry'     => EmbedCopy::destination_needs_country(),
			],
		];
	}
}
