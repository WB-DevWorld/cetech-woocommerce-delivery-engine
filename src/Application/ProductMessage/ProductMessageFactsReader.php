<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Configuration\CatalogReadinessSignal;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageFacts;
use WC_Product;

/**
 * Reads what messages can depend on: WooCommerce's categories and stock, and the availability type from
 * the delivery settings that the product page and the checkout use.
 *
 * Working out the type costs several database reads. A list of products keeps its answers for an hour, or
 * until delivery settings change. A product's own page, the cart and an order always ask again.
 */
final class ProductMessageFactsReader {

	public const TYPES_TRANSIENT = 'cetech_de_message_types';

	private const KEEP_SECONDS = 3600;

	private const KEEP_PRODUCTS = 2000;

	/** @var array<int, list<string>>|null */
	private ?array $kept = null;

	private bool $kept_changed = false;

	/**
	 * @param \Closure(): ProductDeliveryConfigurationSourceInterface $settings         As the shop uses them.
	 * @param \Closure(): ProductDeliveryConfigurationSourceInterface $product_settings For a product with variations while none is chosen: its own level.
	 */
	public function __construct( private \Closure $settings, private \Closure $product_settings, private FeatureFlags $flags ) {
	}

	public function register(): void {
		add_action( CatalogReadinessSignal::ACTION, [ self::class, 'forget_types' ] );
		add_action( 'woocommerce_update_product', [ self::class, 'forget_types' ] );
		add_action( 'shutdown', [ $this, 'keep_types' ] );
	}

	public static function forget_types(): void {
		delete_transient( self::TYPES_TRANSIENT );
	}

	public function read( WC_Product $product, bool $in_list = false ): ProductMessageFacts {
		return new ProductMessageFacts(
			fn (): array => $this->categories( $product ),
			static fn (): string => self::stock( $product ),
			fn (): array => $in_list ? $this->kept_types( $product ) : $this->types( $product )
		);
	}

	/** @return list<int> */
	private function categories( WC_Product $product ): array {
		$owner = $product->is_type( 'variation' ) ? wc_get_product( $product->get_parent_id() ) : $product;
		$ids   = $owner instanceof WC_Product ? StorefrontLanguage::settings_category_ids( array_map( 'intval', $owner->get_category_ids() ) ) : [];
		foreach ( $ids as $id ) {
			$ids = [ ...$ids, ...array_map( 'intval', get_ancestors( $id, 'product_cat', 'taxonomy' ) ) ];
		}

		return array_values( array_unique( $ids ) );
	}

	private static function stock( WC_Product $product ): string {
		if ( ! $product->is_in_stock() ) {
			return ProductMessage::OUT_OF_STOCK;
		}

		return $product->is_on_backorder( 1 ) ? ProductMessage::BACKORDER : ProductMessage::IN_STOCK;
	}

	/** @return list<string> */
	private function types( WC_Product $product ): array {
		if ( $product->is_virtual() || ! $product->is_type( [ 'simple', 'variable', 'variation' ] ) ) {
			return [];
		}
		// The shop's own lookup has no answer for a product whose size or colour is not chosen yet.
		$own_level = $product->is_type( 'variable' ) && $this->flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG );
		$target    = $product->is_type( 'variation' ) ? 'variation' : 'product';
		$id        = $own_level ? StorefrontLanguage::settings_id( $target, $product->get_id() ) : $product->get_id();
		$found     = ( $own_level ? $this->product_settings : $this->settings )()->resolve( $target, $id )->result;

		return $found->success ? array_map( 'strval', array_keys( $found->chosen_rules ) ) : [];
	}

	/** @return list<string> */
	private function kept_types( WC_Product $product ): array {
		if ( null === $this->kept ) {
			$kept       = get_transient( self::TYPES_TRANSIENT );
			$this->kept = is_array( $kept ) ? array_filter( $kept, 'is_array' ) : [];
		}
		$id = $product->get_id();
		if ( ! isset( $this->kept[ $id ] ) ) {
			$types = $this->types( $product );
			if ( count( $this->kept ) >= self::KEEP_PRODUCTS ) {
				return $types;
			}
			$this->kept[ $id ]  = $types;
			$this->kept_changed = true;
		}

		return $this->kept[ $id ];
	}

	public function keep_types(): void {
		if ( $this->kept_changed && null !== $this->kept ) {
			set_transient( self::TYPES_TRANSIENT, $this->kept, self::KEEP_SECONDS );
			$this->kept_changed = false;
		}
	}
}
