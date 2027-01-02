<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Api\DeliveryOptions\DeliveryOptionsReadModel;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliveryMarketReader;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupRevision;
use CetechDeliveryEngine\Application\Api\Idempotency\IdempotentWrites;
use CetechDeliveryEngine\Application\Api\Idempotency\WpdbIdempotencyStore;
use CetechDeliveryEngine\Application\Api\OrderDelivery\OrderDeliveryBlockReader;
use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeFeed;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentReadModel;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentWriteModel;
use CetechDeliveryEngine\Application\Api\Shipments\WpdbShipmentChangeFeed;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Configuration\Catalog\CatalogInheritanceClassifier;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationResolver;
use CetechDeliveryEngine\Application\Configuration\OperationalReadinessAssessor;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultSummary;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\CustomerContext\LocationAwareDeliveryOptions;
use CetechDeliveryEngine\Application\CustomerContext\LocationOfferQuoteProbe;
use CetechDeliveryEngine\Application\ProductFees\ProductFeesImport;
use CetechDeliveryEngine\Application\CustomerContext\ProductPageQuoteContext;
use CetechDeliveryEngine\Application\CustomerContext\ShopperDeliveryLocationPrecision;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\EffectiveConfigurationRequest;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\DeliveryFixLinks;
use CetechDeliveryEngine\Presentation\Admin\ReturnToCaller;
use CetechDeliveryEngine\Presentation\Rest\Controllers\DeliveryOptionsController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\DeliverySetupController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\OrderDeliveryController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ProductDeliveryController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ProductFeesController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ShipmentsController;
use CetechDeliveryEngine\Presentation\Rest\Controllers\ShipmentWritesController;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\WordPressRateLimitStore;
use CetechDeliveryEngine\Presentation\Rest\RequestIds;
use CetechDeliveryEngine\Presentation\Rest\RestApi;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;
use CetechDeliveryEngine\Presentation\Rest\RestResponseDecorator;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceKeyAuthentication;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceOrderResponse;

/**
 * Owned by lane L7 (REST API, then CLI); see docs/m3-m8/LANE-PLAN.md.
 * REST routes stay behind the `enable_rest_api` switch (default off).
 *
 * Switch off: no route, no filter, no hook; the plugin behaves exactly as before. Switch on:
 * - the `cetech-de/v1` routes on `rest_api_init`;
 * - the request id and error shape on `rest_post_dispatch` (own namespace only);
 * - the order delivery block on `woocommerce_rest_prepare_shop_order_object`;
 * - WooCommerce REST key authentication for `cetech-de/` request URIs. This one filter is added in
 *   register(), the earliest point a module has, because WooCommerce authenticates the key when
 *   WordPress first resolves the current user.
 */
final class RestApiModule implements PluginModule {

	public const SWITCH = 'enable_rest_api';

	public function id(): string {
		return 'rest_api';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( PublicGroupReference::class, static fn (): PublicGroupReference => new PublicGroupReference() );
		$container->singleton( ShipmentPublicView::class, static fn ( ServiceContainer $c ): ShipmentPublicView => new ShipmentPublicView( $c->get( PublicGroupReference::class ) ) );
		$container->singleton(
			OrderDeliveryBlockReader::class,
			static fn ( ServiceContainer $c ): OrderDeliveryBlockReader => new OrderDeliveryBlockReader(
				$c->get( OrderDeliverySnapshotReader::class ),
				$c->get( ShipmentRepositoryInterface::class ),
				$c->has( FrozenOrderPromiseReader::class ) ? $c->get( FrozenOrderPromiseReader::class ) : new NullFrozenOrderPromiseReader(),
				$c->get( PublicGroupReference::class ),
				$c->get( ShipmentPublicView::class ),
				null,
				null,
				$c->get( DestinationZoneRepositoryInterface::class )
			)
		);
		$container->singleton( ShipmentChangeFeed::class, static fn (): ShipmentChangeFeed => new WpdbShipmentChangeFeed() );
		$container->singleton(
			ShipmentReadModel::class,
			static fn ( ServiceContainer $c ): ShipmentReadModel => new ShipmentReadModel(
				$c->get( ShipmentRepositoryInterface::class ),
				$c->get( ShipmentChangeFeed::class ),
				$c->get( ShipmentPublicView::class )
			)
		);
		$container->singleton( IdempotentWrites::class, static fn (): IdempotentWrites => new IdempotentWrites( new WpdbIdempotencyStore() ) );
		$container->singleton(
			ShipmentWriteModel::class,
			static fn ( ServiceContainer $c ): ShipmentWriteModel => new ShipmentWriteModel(
				$c->get( FeatureFlags::class ),
				$c->get( ShipmentRepositoryInterface::class ),
				$c->get( ShipmentStatusService::class ),
				$c->get( ShipmentTrackingService::class ),
				$c->get( ShipmentService::class ),
				$c->get( CodAwaitingShipmentEvaluator::class ),
				$c->get( OrderDeliverySnapshotReader::class ),
				$c->get( ShipmentPublicView::class )
			)
		);
		$container->singleton( DeliveryOptionsReadModel::class, static fn ( ServiceContainer $c ): DeliveryOptionsReadModel => new DeliveryOptionsReadModel( $c->get( DeliveryOfferRepositoryInterface::class ) ) );
		$container->singleton( DeliverySetupReadModel::class, self::delivery_setup( ... ) );
		$container->singleton( PublicRateLimiter::class, static fn (): PublicRateLimiter => new PublicRateLimiter( new WordPressRateLimitStore() ) );
		$container->singleton( RestAuthorization::class, static fn ( ServiceContainer $c ): RestAuthorization => new RestAuthorization( $c->get( PublicRateLimiter::class ) ) );
		$container->singleton( RequestIds::class, static fn (): RequestIds => new RequestIds() );
		$container->singleton( RestResponseDecorator::class, static fn ( ServiceContainer $c ): RestResponseDecorator => new RestResponseDecorator( $c->get( RequestIds::class ) ) );
		$container->singleton(
			RestApi::class,
			static fn ( ServiceContainer $c ): RestApi => new RestApi(
				[
					new OrderDeliveryController( $c->get( RestAuthorization::class ), $c->get( OrderDeliveryBlockReader::class ) ),
					new ShipmentsController( $c->get( RestAuthorization::class ), $c->get( ShipmentReadModel::class ) ),
					new ShipmentWritesController( $c->get( RestAuthorization::class ), $c->get( ShipmentWriteModel::class ), $c->get( IdempotentWrites::class ) ),
					new DeliveryOptionsController( $c->get( RestAuthorization::class ), $c->get( DeliveryOptionsReadModel::class ) ),
					new DeliverySetupController( $c->get( RestAuthorization::class ), $c->get( DeliverySetupReadModel::class ) ),
					new ProductDeliveryController( $c->get( RestAuthorization::class ), $c->get( DeliverySetupReadModel::class ) ),
					new ProductFeesController( $c->get( RestAuthorization::class ), new ProductFeesImport() ),
				]
			)
		);
		$container->singleton( WooCommerceOrderResponse::class, static fn ( ServiceContainer $c ): WooCommerceOrderResponse => new WooCommerceOrderResponse( $c->get( OrderDeliveryBlockReader::class ) ) );
		$container->singleton( WooCommerceKeyAuthentication::class, static fn (): WooCommerceKeyAuthentication => new WooCommerceKeyAuthentication() );

		if ( self::switched_on( $container ) ) {
			add_filter(
				WooCommerceKeyAuthentication::FILTER,
				static fn ( mixed $value = false ): bool => $container->get( WooCommerceKeyAuthentication::class )->filter( $value ),
				10,
				1
			);
		}
	}

	public function boot( ServiceContainer $container ): void {
		if ( ! self::switched_on( $container ) ) {
			return;
		}
		if ( is_admin() ) {
			( new ReturnToCaller() )->register();
		}
		add_action(
			'rest_api_init',
			static function () use ( $container ): void {
				$container->get( RestApi::class )->register_routes();
			}
		);
		add_filter(
			'rest_post_dispatch',
			static fn ( mixed $response, mixed $server = null, mixed $request = null ): mixed => $container->get( RestResponseDecorator::class )->decorate( $response, $server, $request ),
			10,
			3
		);
		add_filter(
			WooCommerceOrderResponse::FILTER,
			static fn ( mixed $response, mixed $order = null, mixed $request = null ): mixed => $container->get( WooCommerceOrderResponse::class )->filter( $response, $order, $request ),
			10,
			3
		);
	}

	/** The shopper's own services, asked by a system that publishes products. */
	private static function delivery_setup( ServiceContainer $c ): DeliverySetupReadModel {
		return new DeliverySetupReadModel(
			$c->get( FeatureFlags::class ),
			$c->get( SiteWideDefaultsPolicyInterface::class ),
			static fn (): DeliveryMarketReader => self::delivery_market( $c ),
			static fn ( string $key ): array => $c->get( SiteWideDefaultSummary::class )->for_profile( $key ),
			static fn ( string $key ): ?string => ( new DeliverySetupRevision( $c->get( ScopedConfigurationRepositoryInterface::class ), $c->get( DeliveryOfferRepositoryInterface::class ), $c->get( PickupLocationRepositoryInterface::class ) ) )->of( $key ),
			static fn ( int $product_id, int $variation_id ): array => $c->get( CartDeliverySelectionCapture::class )->assess_product_selection( $product_id, $variation_id ),
			static fn ( array $options, MatchingLocation $place, int $product_id, int $variation_id, int $quantity ): array => [
				'complete' => $c->get( ShopperDeliveryLocationPrecision::class )->evaluate_price( $place )->sufficient,
				'options'  => $c->get( LocationAwareDeliveryOptions::class )->filter( $options, $place, ShopCurrency::of_cart(), ProductPageQuoteContext::from_request( $product_id, $variation_id, $quantity ), false ),
			],
			static function ( int $product_id, int $variation_id ) use ( $c ): string {
				$source = $c->get( ProductDeliveryConfigurationSourceInterface::class );
				if ( $variation_id > 0 ? ! $source->resolve( 'variation', $variation_id )->is_ecr() : ! $source->resolve( 'product', $product_id )->is_ecr() ) {
					return 'older_rules';
				}
				$scopes = $c->get( ScopedConfigurationRepositoryInterface::class );
				$custom = $c->get( CatalogInheritanceClassifier::class );
				if ( $variation_id > 0 && $custom->has_custom_fields( $scopes->findByScope( ConfigurationScopeType::Variation, $variation_id ) ) ) {
					return 'variation';
				}

				return $custom->has_custom_fields( $scopes->findByScope( ConfigurationScopeType::Product, $product_id ) ) ? 'product' : 'shop';
			},
			static function ( int $product_id, int $variation_id ) use ( $c ): ?string {
				$used = $c->get( EffectiveConfigurationResolver::class )->resolve( new EffectiveConfigurationRequest( $product_id, $variation_id > 0 ? $variation_id : null, '', $variation_id > 0 ? $product_id : null ) );
				$key  = $used->scalar( ConfigurationFieldKey::FULFILMENT_AVAILABILITY )?->value;

				return is_string( $key ) && '' !== $key ? $key : null;
			},
			static fn ( int $product_id, int $variation_id ): ?string => $c->get( OperationalReadinessAssessor::class )->reason_for( $product_id, $variation_id > 0 ? $variation_id : null ),
			DeliveryFixLinks::fix( ... )
		);
	}

	private static function delivery_market( ServiceContainer $c ): DeliveryMarketReader {
		return new DeliveryMarketReader(
			$c->get( ScopedConfigurationRepositoryInterface::class ),
			$c->get( DeliveryOfferRepositoryInterface::class ),
			$c->get( PickupLocationRepositoryInterface::class ),
			$c->get( DestinationZoneRepositoryInterface::class ),
			$c->get( DestinationRuleRepositoryInterface::class ),
			$c->get( CoverageGroupRepositoryInterface::class ),
			$c->get( CanonicalLocationRepositoryInterface::class ),
			$c->get( RateQuoteEngine::class ),
			static fn ( MatchingLocation $place ): bool => $c->get( ShopperDeliveryLocationPrecision::class )->evaluate_price( $place )->sufficient,
			static fn ( int $option_id, MatchingLocation $place ): bool => $c->get( LocationOfferQuoteProbe::class )->offer_quotes_for_location( $option_id, $place, ShopCurrency::of_cart() ),
			static fn ( int $option_id, string $country ): bool => FeeAfterOrder::covers( $option_id, [ 'country' => $country ] ),
			static fn (): string => ShopCurrency::of_cart()
		);
	}

	public static function switched_on( ServiceContainer $container ): bool {
		return $container->has( FeatureFlags::class ) && $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );
	}
}
