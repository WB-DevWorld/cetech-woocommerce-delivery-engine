<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;

/**
 * WooCommerce's Blocks cart and checkout write "Free" next to every delivery without a cost. That is
 * wrong while the fee is still to be agreed, and Blocks has no setting for it, so its own word is changed.
 */
final class BlocksFeeWording {

	private const HANDLE = 'cetech-de-blocks-fee-wording';

	public function register(): void {
		add_action( 'woocommerce_blocks_enqueue_cart_block_scripts_before', [ $this, 'enqueue' ] );
		add_action( 'woocommerce_blocks_enqueue_checkout_block_scripts_before', [ $this, 'enqueue' ] );
	}

	public function enqueue(): void {
		wp_enqueue_script( self::HANDLE, CETECH_DE_URL . 'assets/frontend/blocks-fee-wording.js', [ 'wp-data', 'wp-hooks', 'wp-i18n' ], CETECH_DE_VERSION, [ 'in_footer' => false ] );
		wp_add_inline_script(
			self::HANDLE,
			'window.cetechDeFeeWording = ' . wp_json_encode(
				[
					'metaKey' => FeeAfterOrder::RATE_META_KEY,
					'later'   => __( 'Agreed after your order', 'cetech-woocommerce-delivery-engine' ),
					'mixed'   => __( 'No charge now', 'cetech-woocommerce-delivery-engine' ),
				]
			) . ';',
			'before'
		);
	}
}
