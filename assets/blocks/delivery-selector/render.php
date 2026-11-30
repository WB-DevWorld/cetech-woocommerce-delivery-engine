<?php
/**
 * Server render of the cetech-de/delivery-selector block (DE-EMBED-001).
 *
 * The saved block holds only the product id and a layout hint; the component service renders the
 * rest at request time and escapes it.
 *
 * @var array<string, mixed> $attributes
 * @var WP_Block|null        $block
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

echo \CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedBlocks::render( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the component service.
	'delivery-selector',
	isset( $attributes ) && is_array( $attributes ) ? $attributes : [],
	isset( $block ) && is_object( $block ) && isset( $block->context ) && is_array( $block->context ) ? $block->context : [],
	function_exists( 'get_block_wrapper_attributes' ) ? (string) get_block_wrapper_attributes() : ''
);
