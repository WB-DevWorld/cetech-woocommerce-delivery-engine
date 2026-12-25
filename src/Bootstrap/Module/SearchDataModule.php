<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\SearchData\CountryDeliveryAreas;
use CetechDeliveryEngine\Application\SearchData\ProductDeliveryTerms;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidator;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateCalculator;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Integrations\SearchData\DeliverySettingsState;
use CetechDeliveryEngine\Integrations\SearchData\ProductOfferShippingData;

/**
 * Delivery price and days in the product data for search engines.
 *
 * Behind `enable_search_delivery_details` (default off). With the switch off nothing is hooked.
 */
final class SearchDataModule implements PluginModule {

	public const SWITCH = 'enable_search_delivery_details';

	public function id(): string {
		return 'search_data';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			ProductDeliveryTerms::class,
			static fn ( ServiceContainer $c ): ProductDeliveryTerms => new ProductDeliveryTerms(
				static fn ( int $product_id, int $variation_id ): array => $c->get( CartDeliverySelectionCapture::class )->assess_product_selection( $product_id, $variation_id )['options'],
				$c->get( ProductDeliverySelectionValidator::class ),
				$c->get( DeliveryOfferRepositoryInterface::class ),
				$c->get( SelectedOfferShippingRateCalculator::class ),
				$c->get( RateQuoteEngine::class ),
				new CountryDeliveryAreas(
					$c->get( DestinationZoneRepositoryInterface::class ),
					$c->get( DestinationRuleRepositoryInterface::class ),
					$c->get( CoverageGroupRepositoryInterface::class ),
					$c->get( CanonicalLocationRepositoryInterface::class )
				)
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;

		// Without the plugin's own shipping prices there is nothing to publish.
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) || ! $flags->is_enabled( 'enable_woocommerce_shipping_rate_calculation' ) ) {
			return;
		}

		( new ProductOfferShippingData( static fn (): ProductDeliveryTerms => $container->get( ProductDeliveryTerms::class ), new DeliverySettingsState() ) )->register();
	}
}
