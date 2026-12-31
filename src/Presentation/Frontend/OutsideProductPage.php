<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;

/**
 * One switch for what the plugin shows by itself away from a product's own page: shop, category, tag
 * and search pages, related products, product rows on any page, and quick views.
 *
 * Off by default. It is not asked in the cart, at checkout, on orders or on the delivery status page,
 * because customers need their delivery details there. A block or shortcode that an editor puts on a
 * page stays; one inside a product's short description goes with the product, so it is asked there.
 */
final class OutsideProductPage {

	public const SWITCH = 'enable_displays_outside_product_page';

	public function __construct( private FeatureFlags $flags ) {
	}

	public function is_on(): bool {
		return $this->flags->is_enabled( self::SWITCH );
	}

	/** May the plugin show something of its own with this product, at this place in the page? */
	public function allows( int $product_id ): bool {
		return $this->is_on() || self::is_own_page( $product_id );
	}

	/** Is a short description being printed in a list or a quick view, where the plugin stays out? */
	public function hides_in_short_description(): bool {
		return doing_filter( 'woocommerce_short_description' ) && ! $this->allows( (int) get_the_ID() );
	}

	/** A quick view is loaded on its own, so it is not the product's page even when it opens there. */
	private static function is_own_page( int $product_id ): bool {
		return $product_id > 0 && function_exists( 'is_product' ) && is_product() && get_queried_object_id() === $product_id;
	}
}
