<?php
/**
 * Server render of the cetech-de/shopping-destination block (DE-CTX-007). Advisory only: it sets
 * the default for new delivery choices and never changes items already in the cart.
 *
 * @var array<string, mixed> $attributes
 * @var WP_Block|null        $block
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

echo \CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedBlocks::render( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the component service.
	'shopping-destination',
	isset( $attributes ) && is_array( $attributes ) ? $attributes : [],
	[],
	function_exists( 'get_block_wrapper_attributes' ) ? (string) get_block_wrapper_attributes() : ''
);
