<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\ProductMessages;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageTexts;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageChoice;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use WC_Product;

/** The choice of messages on a product and on each variation. */
final class ProductMessageChoiceFields {

	private const FIELD = 'cetech_de_product_message_choice';

	public function __construct( private ProductMessageStore $store ) {
	}

	public function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render_for_product' ], 30 );
		add_action( 'woocommerce_product_after_variable_attributes', [ $this, 'render_for_variation' ], 15, 3 );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_product' ] );
		add_action( 'woocommerce_admin_process_variation_object', [ $this, 'save_variation' ], 10, 2 );
	}

	public function render_for_product(): void {
		$product = $GLOBALS['product_object'] ?? null;
		if ( $product instanceof WC_Product && self::allowed() ) {
			echo '<div class="options_group">';
			$this->render( $product, 'product' );
			echo '</div>';
		}
	}

	public function render_for_variation( mixed $loop, mixed $data, mixed $post ): void {
		$variation = $post instanceof \WP_Post ? wc_get_product( $post->ID ) : null;
		if ( $variation instanceof WC_Product && self::allowed() ) {
			$this->render( $variation, (string) absint( $loop ) );
		}
	}

	private function render( WC_Product $product, string $key ): void {
		$variation = 'product' !== $key;
		$id        = self::FIELD . '_' . $key;
		if ( StorefrontLanguage::settings_id( $variation ? 'variation' : 'product', $product->get_id() ) !== $product->get_id() ) {
			echo '<p class="form-field">' . esc_html__( 'Product messages: this translation shows the messages of the original product.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		$saved   = ProductMessages::saved_choice( $product );
		$options = [
			''                            => $variation ? __( 'Same as the product', 'cetech-woocommerce-delivery-engine' ) : __( 'Automatic: messages that fit this product', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageChoice::ADD     => __( 'Automatic, and the ones ticked below', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageChoice::ONLY    => __( 'Only the ones ticked below', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageChoice::NONE    => __( 'No messages', 'cetech-woocommerce-delivery-engine' ),
		];
		if ( $variation ) {
			$options = array_slice( $options, 0, 1, true ) + [ ProductMessageChoice::AUTOMATIC => __( 'Automatic: messages that fit this variation', 'cetech-woocommerce-delivery-engine' ) ] + $options;
		}
		echo '<p class="form-field' . ( $variation ? ' form-row form-row-full' : '' ) . '"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Product messages', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . '][mode]' ) . '" class="select short">';
		foreach ( $options as $mode => $label ) {
			echo '<option value="' . esc_attr( $mode ) . '"' . selected( (string) $saved?->mode, $mode, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p>';
		$messages = $this->store->all();
		if ( [] === $messages ) {
			echo '<p class="form-field"><a href="' . esc_url( ProductMessagesPage::url() ) . '">' . esc_html__( 'Add the first message', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';

			return;
		}
		echo '<fieldset class="form-field' . ( $variation ? ' form-row form-row-full' : '' ) . '"><legend>' . esc_html__( 'Messages to tick', 'cetech-woocommerce-delivery-engine' ) . '</legend><ul style="margin:0">';
		foreach ( $messages as $message ) {
			$line = ProductMessageTexts::line( '' === $message->text ? ProductMessageTexts::standard( $message->kind ) : $message->text, ProductMessageTexts::wait( $message->wait ) );
			echo '<li><label style="float:none;width:auto;margin:0"><input type="checkbox" name="' . esc_attr( self::FIELD . '[' . $key . '][ids][]' ) . '" value="' . esc_attr( $message->id ) . '"' . checked( in_array( $message->id, $saved->ids ?? [], true ), true, false ) . ' /> ' . esc_html( $line . ( $message->active ? '' : ' (' . __( 'off', 'cetech-woocommerce-delivery-engine' ) . ')' ) ) . '</label></li>';
		}
		echo '</ul></fieldset>';
	}

	public function save_product( mixed $product ): void {
		$this->save( $product, 'product' );
	}

	public function save_variation( mixed $variation, mixed $loop ): void {
		$this->save( $variation, (string) absint( $loop ) );
	}

	/** WooCommerce has checked the nonce and saves the product after this. */
	private function save( mixed $product, string $key ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked by WooCommerce; ProductMessageChoice accepts known values only.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : [];
		if ( ! $product instanceof WC_Product || ! isset( $posted[ $key ]['mode'] ) || ! self::allowed() ) {
			return;
		}
		$choice = ProductMessageChoice::of( $posted[ $key ]['mode'], $posted[ $key ]['ids'] ?? [] );
		null === $choice ? $product->delete_meta_data( ProductMessages::CHOICE_META ) : $product->update_meta_data( ProductMessages::CHOICE_META, $choice->to_array() );
	}

	private static function allowed(): bool {
		return ! AdminPageAccess::current_user_is_restricted() && current_user_can( ProductMessagesPage::CAPABILITY );
	}
}
