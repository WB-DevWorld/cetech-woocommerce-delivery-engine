<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolver;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequestFactory;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseSurfaceTexts;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\CanonicalResolutionContext;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromiseCartLineScope;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromisePageCacheGuard;

/**
 * Owned by lane L1 (promise dates on customer surfaces); see docs/m3-m8/LANE-PLAN.md.
 * Customer-visible runtime stays behind the `enable_promised_dates` switch (default off).
 *
 * With the switch off boot() installs nothing and adds no hook, so every surface keeps the M2
 * text. With it on, the customer surfaces read their promised window from PromiseSurfaceTexts.
 */
final class PromiseDatesModule implements PluginModule {

	public const SWITCH = 'enable_promised_dates';

	public function id(): string {
		return 'promise_dates';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( PromiseDateRangeFormatter::class, static fn (): PromiseDateRangeFormatter => new PromiseDateRangeFormatter() );

		$container->singleton(
			PromiseDateRequestFactory::class,
			static fn ( ServiceContainer $c ): PromiseDateRequestFactory => new PromiseDateRequestFactory(
				static fn ( array $destination ): ?int => $c->has( PackageDestinationZoneResolver::class )
					? $c->get( PackageDestinationZoneResolver::class )->resolve_zone_id( $destination )
					: null,
				static fn (): ?array => self::shopper_destination( $c )
			)
		);

		$container->singleton( PaymentDateOptions::class, static fn (): PaymentDateOptions => new PaymentDateOptions() );

		$container->singleton(
			PromiseSurfaceTexts::class,
			static fn ( ServiceContainer $c ): PromiseSurfaceTexts => new PromiseSurfaceTexts(
				static fn (): bool => self::switched_on( $c ),
				$c->get( PromiseDateProvider::class ),
				$c->get( PromiseDateRangeFormatter::class ),
				$c->get( FrozenOrderPromiseReader::class ),
				$c->get( PromiseDateRequestFactory::class ),
				[ PromisePageCacheGuard::class, 'may_be_page_cached' ],
				from_payment: static fn ( ?int $option ): bool => $c->get( PaymentDateOptions::class )->includes( $option ),
				awaits_payment: [ self::class, 'awaits_payment' ]
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		if ( ! self::switched_on( $container ) ) {
			PromiseDateSurfaces::install( null );

			return;
		}

		// Resolved on first use, so a request that shows no delivery copy builds nothing.
		PromiseDateSurfaces::install( static fn (): PromiseSurfaceTexts => $container->get( PromiseSurfaceTexts::class ) );
		( new PromiseCartLineScope() )->register();
	}

	/** A placed order without a paid date. Cash on delivery waits for no payment. */
	public static function awaits_payment( int $order_id ): bool {
		$order = wc_get_order( $order_id );

		return $order instanceof \WC_Order
			&& $order->has_status( [ 'pending', 'on-hold', 'failed' ] )
			&& null === $order->get_date_paid()
			&& ! ( new CashOnDeliveryGateways() )->includes( (string) $order->get_payment_method() );
	}

	private static function switched_on( ServiceContainer $container ): bool {
		if ( ! $container->has( FeatureFlags::class ) ) {
			return false;
		}

		$flags = $container->get( FeatureFlags::class );

		return $flags instanceof FeatureFlags && $flags->is_enabled( self::SWITCH );
	}

	/**
	 * The place asked for in this request, or else the product-page browsing location, as the destination the location-aware options use.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function shopper_destination( ServiceContainer $container ): ?array {
		$location = PromiseDateSurfaces::asked_location()
			?? ( $container->has( CustomerBrowsingLocationStore::class ) ? $container->get( CustomerBrowsingLocationStore::class )->get() : null );
		if ( ! $location instanceof MatchingLocation || ! $location->isPresent() ) {
			return null;
		}

		$destination                       = $location->toWcPackageDestination();
		// A typed town counts exactly as at the checkout, so both show the same price.
		$destination['resolution_context'] = CanonicalResolutionContext::WooCommerceDestination->value;

		return $destination;
	}
}
