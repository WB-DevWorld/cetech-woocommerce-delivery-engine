<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * "Render component X for product Y": everything a shortcode or block may ask for.
 *
 * Post content stores only this (never a price, a date or an option), so the server decides
 * what the component shows at render time.
 */
final class DeliveryEmbedContext {

	public const SOURCE_SHORTCODE = 'shortcode';

	public const SOURCE_BLOCK = 'block';

	/**
	 * @param int    $product_id         Explicit product (0 = the current product).
	 * @param bool   $product_id_invalid An explicit product id was given but is not a positive integer.
	 * @param string $layout             Allowlisted layout hint.
	 * @param int    $context_product_id A product supplied by the block context (Query Loop).
	 */
	private function __construct(
		public readonly int $product_id,
		public readonly bool $product_id_invalid,
		public readonly string $layout,
		public readonly string $source,
		public readonly int $context_product_id = 0
	) {
	}

	/**
	 * @param array<string, mixed>|string $atts WordPress passes '' when a shortcode has no attributes.
	 */
	public static function from_shortcode( array|string $atts ): self {
		$atts = is_array( $atts ) ? array_change_key_case( $atts, CASE_LOWER ) : [];
		[ $product_id, $invalid ] = self::product_id( $atts['product_id'] ?? null );

		return new self( $product_id, $invalid, EmbedNames::layout( $atts['layout'] ?? null ), self::SOURCE_SHORTCODE );
	}

	/**
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param array<string, mixed> $context    Block context (`postId`, `postType`).
	 */
	public static function from_block( array $attributes, array $context = [] ): self {
		[ $product_id, $invalid ] = self::product_id( $attributes['productId'] ?? null );
		$context_product = 0;
		if ( 'product' === ( $context['postType'] ?? '' ) && is_numeric( $context['postId'] ?? null ) ) {
			$context_product = max( 0, (int) $context['postId'] );
		}

		return new self( $product_id, $invalid, EmbedNames::layout( $attributes['layout'] ?? null ), self::SOURCE_BLOCK, $context_product );
	}

	public static function for_current_product( string $source = self::SOURCE_SHORTCODE ): self {
		return new self( 0, false, EmbedNames::LAYOUT_DEFAULT, $source );
	}

	/**
	 * Absent, empty or 0 means "the current product"; anything else must be a positive integer.
	 *
	 * @return array{0: int, 1: bool}
	 */
	private static function product_id( mixed $raw ): array {
		if ( null === $raw || '' === $raw || 0 === $raw || '0' === $raw ) {
			return [ 0, false ];
		}

		if ( is_int( $raw ) ) {
			return $raw > 0 ? [ $raw, false ] : [ 0, true ];
		}

		$value = is_string( $raw ) ? trim( $raw ) : '';
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,18}\z/', $value ) ) {
			return [ 0, true ];
		}

		$id = (int) $value;

		return $id > 0 ? [ $id, false ] : [ 0, true ];
	}
}
