<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\ProductMessages;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageTexts;
use CetechDeliveryEngine\Application\ProductMessage\ShownProductMessage;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Presentation\Frontend\OutsideProductPage;
use WC_Product;
use WC_Product_Variable;

/**
 * Puts the messages into the shop's pages.
 *
 * Themes and page builders leave out some of WooCommerce's places. So a product page and a product in a
 * list each have two, the second used only when the first was not there. The shortcode is for a layout
 * that has neither.
 */
final class ProductMessageHooks {

	public const SHORTCODE = 'cetech_de_product_messages';

	public const HANDLE = 'cetech-de-product-messages';

	/** A product with more variations than this shows the messages of the product itself. */
	private const MAX_VARIATIONS = 100;

	/** @var array<int, true> Products whose own messages are on this page already. */
	private array $on_page = [];

	/** The product in a list whose messages were printed last. */
	private int $last_in_list = 0;

	/** The same for lists made of blocks. WooCommerce runs the classic places there too, after the blocks. */
	private int $last_in_blocks = 0;

	public function __construct( private ProductMessages $messages, private OutsideProductPage $outside = new OutsideProductPage( new FeatureFlags() ) ) {
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'register_assets' ] );

		add_action( 'woocommerce_single_product_summary', [ $this, 'print_on_product' ], 11 );
		add_action( 'woocommerce_before_add_to_cart_form', [ $this, 'print_on_product' ], 5 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', [ $this, 'before_block' ], 10, 3 );
		add_filter( 'woocommerce_get_item_data', [ $this, 'in_cart' ], 20, 2 );

		if ( ! $this->outside->is_on() ) {
			return;
		}
		add_action( 'woocommerce_before_shop_loop_item', [ $this, 'start_list_item' ], 0 );
		add_action( 'woocommerce_after_shop_loop_item_title', [ $this, 'print_in_list' ], 11 );
		add_action( 'woocommerce_after_shop_loop_item', [ $this, 'print_in_list' ], 4 );
		add_filter( 'render_block_woocommerce/product-price', [ $this, 'after_list_price' ], 10, 3 );
		add_filter( 'render_block_woocommerce/product-template', [ $this, 'end_list' ] );
		add_filter( 'woocommerce_blocks_product_grid_item_html', [ $this, 'in_product_grid' ], 10, 3 );
	}

	public function register_assets(): void {
		$url     = defined( 'CETECH_DE_URL' ) ? CETECH_DE_URL : '';
		$version = defined( 'CETECH_DE_VERSION' ) ? CETECH_DE_VERSION : '1';
		wp_register_style( self::HANDLE, $url . 'assets/frontend/product-messages.css', [], $version );
		wp_register_script( self::HANDLE, $url . 'assets/frontend/product-messages.js', [], $version, [ 'in_footer' => true, 'strategy' => 'defer' ] );
		// In the head where products are the page, so nothing jumps. Elsewhere it is added with the first message.
		if ( $this->messages->anything_to_show() && ( $this->outside->is_on() ? is_woocommerce() || is_front_page() : is_product() ) ) {
			wp_enqueue_style( self::HANDLE );
		}
	}

	public function print_on_product(): void {
		$product = $GLOBALS['product'] ?? null;
		if ( ! $product instanceof WC_Product || ! $this->outside->allows( $product->get_id() ) ) {
			return;
		}
		echo $this->on_product( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ProductMessageView.
	}

	/** Block themes: the newer add-to-cart block has none of the places above. */
	public function before_block( mixed $content, mixed $block = null, mixed $instance = null ): mixed {
		$id = $instance instanceof \WP_Block ? (int) ( $instance->context['postId'] ?? 0 ) : 0;

		return is_string( $content ) && '' !== $content && $id > 0 && $this->outside->allows( $id ) ? $this->on_product( wc_get_product( $id ) ) . $content : $content;
	}

	/** @param array<string, mixed>|string $attributes */
	public function shortcode( mixed $attributes ): string {
		if ( $this->outside->hides_in_short_description() ) {
			return '';
		}
		$id = is_array( $attributes ) ? absint( $attributes['product_id'] ?? 0 ) : 0;

		return $this->on_product( $id > 0 ? wc_get_product( $id ) : ( $GLOBALS['product'] ?? wc_get_product( get_the_ID() ) ) );
	}

	private function on_product( mixed $product ): string {
		if ( ! $product instanceof WC_Product || isset( $this->on_page[ $product->get_id() ] ) || 'publish' !== $product->get_status() && ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return '';
		}
		$this->on_page[ $product->get_id() ] = true;

		return $this->html( $this->messages->for_product( $product, ProductMessage::ON_PRODUCT ), $product instanceof WC_Product_Variable ? $this->by_variation( $product ) : [], $product->get_id() );
	}

	/** @return array<int, list<ShownProductMessage>> */
	private function by_variation( WC_Product_Variable $product ): array {
		if ( ! $this->messages->anything_to_show() ) {
			return [];
		}
		$ids = $product->get_visible_children();
		if ( count( $ids ) > self::MAX_VARIATIONS ) {
			return [];
		}
		_prime_post_caches( $ids, false, true );
		$differs   = $this->messages->can_differ_by_variation();
		$own       = self::ids( $this->messages->for_product( $product, ProductMessage::ON_PRODUCT ) );
		$different = [];
		foreach ( $ids as $id ) {
			// Without a condition that can differ, only a choice made on the variation counts. That is in the meta loaded above.
			if ( ! $differs && ! metadata_exists( 'post', $id, ProductMessages::CHOICE_META ) ) {
				continue;
			}
			$variation = wc_get_product( $id );
			$messages  = $variation instanceof WC_Product ? $this->messages->for_product( $variation, ProductMessage::ON_PRODUCT ) : [];
			if ( self::ids( $messages ) !== $own ) {
				$different[ $id ] = $messages;
			}
		}

		return $different;
	}

	/**
	 * @param list<ShownProductMessage> $messages
	 *
	 * @return list<string>
	 */
	private static function ids( array $messages ): array {
		return array_map( static fn ( ShownProductMessage $shown ): string => $shown->message->id, $messages );
	}

	public function start_list_item(): void {
		$this->last_in_list = 0;
	}

	public function end_list( mixed $content ): mixed {
		$this->last_in_list   = 0;
		$this->last_in_blocks = 0;

		return $content;
	}

	public function print_in_list(): void {
		$product = $GLOBALS['product'] ?? null;
		// In a list made of blocks the price block comes later and has the better place. This is for a list without prices.
		$in_blocks = doing_filter( 'render_block' );
		if ( $product instanceof WC_Product && $product->get_id() === $this->last_in_blocks || $in_blocks && doing_action( 'woocommerce_after_shop_loop_item_title' ) ) {
			return;
		}
		echo $this->in_list( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in ProductMessageView.
	}

	/** Lists made of blocks. The price block is also used on the product page, where it belongs to no list. */
	public function after_list_price( mixed $content, mixed $block = null, mixed $instance = null ): mixed {
		$context = $instance instanceof \WP_Block ? $instance->context : [];
		if ( ! is_string( $content ) || ! isset( $context['postId'], $context['queryId'] ) ) {
			return $content;
		}
		$this->last_in_blocks = (int) $context['postId'];
		$attributes           = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];
		$align                = $attributes['textAlign'] ?? $attributes['style']['typography']['textAlign'] ?? '';
		$messages             = $this->in_list( wc_get_product( $this->last_in_blocks ) );

		return $content . ( in_array( $align, [ 'center', 'right' ], true ) && '' !== $messages ? '<div class="has-text-align-' . $align . '">' . $messages . '</div>' : $messages );
	}

	/** WooCommerce's older lists, such as "Newest products". */
	public function in_product_grid( mixed $html, mixed $data = null, mixed $product = null ): mixed {
		$price = is_object( $data ) && is_string( $data->price ?? null ) ? $data->price : '';
		$at    = is_string( $html ) && '' !== $price ? strpos( $html, $price ) : false;
		if ( false === $at ) {
			return $html;
		}
		$this->last_in_list = 0;

		return substr_replace( $html, $price . $this->in_list( $product ), $at, strlen( $price ) );
	}

	private function in_list( mixed $product ): string {
		if ( ! $product instanceof WC_Product || $product->get_id() === $this->last_in_list ) {
			return '';
		}
		$this->last_in_list = $product->get_id();

		return $this->html( $this->messages->for_product( $product, ProductMessage::ON_LISTS ), [], $product->get_id(), true );
	}

	/** Cart, mini-cart and checkout, in the Classic pages and in the blocks. */
	public function in_cart( mixed $rows, mixed $cart_item = null ): mixed {
		$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
		if ( ! is_array( $rows ) || ! $product instanceof WC_Product ) {
			return $rows;
		}
		$lines = array_map( static fn ( ShownProductMessage $shown ): string => $shown->line(), $this->messages->for_product( $product, ProductMessage::ON_CART ) );
		if ( [] !== $lines ) {
			$rows[] = [ 'key' => ProductMessageTexts::heading(), 'value' => esc_html( ProductMessageTexts::together( $lines ) ) ];
		}

		return $rows;
	}

	/**
	 * @param list<ShownProductMessage>             $messages
	 * @param array<int, list<ShownProductMessage>> $by_variation
	 */
	private function html( array $messages, array $by_variation, int $product_id, bool $compact = false ): string {
		$html = ProductMessageView::render( $messages, $by_variation, $product_id, $compact );
		if ( '' !== $html ) {
			wp_enqueue_style( self::HANDLE );
			if ( str_contains( $html, 'data-cetech-de-' ) ) {
				wp_enqueue_script( self::HANDLE );
			}
		}

		return $html;
	}
}
