<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaceGuard;
use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesAccount;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesAssets;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesEndpoint;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesPrivacy;

/**
 * Signed-in customers save several delivery places and pick one; the rules that keep them from picking
 * the wrong one are in docs/operations/SAVED_PLACES.md.
 *
 * Off by default. WordPress's personal data tools are answered either way.
 */
final class SavedPlacesModule implements PluginModule {

	public const SWITCH = 'enable_saved_places';

	public function id(): string {
		return 'saved_places';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( SavedPlaces::class, static fn ( ServiceContainer $c ): SavedPlaces => new SavedPlaces( $c->has( CheckoutRegionMap::class ) ? $c->get( CheckoutRegionMap::class ) : null ) );
	}

	public function boot( ServiceContainer $container ): void {
		( new SavedPlacesPrivacy( $container->get( SavedPlaces::class ) ) )->register();

		if ( ! $container->get( FeatureFlags::class )->is_enabled( self::SWITCH ) || ! $container->get( CartDeliverySelectionCapture::class )->is_capture_enabled() ) {
			return;
		}

		$places = $container->get( SavedPlaces::class );
		( new SavedPlacesEndpoint(
			$places,
			$container->has( CheckoutRegionMap::class ) ? $container->get( CheckoutRegionMap::class ) : null,
			static fn ( MatchingLocation $place ): array => $container->get( BasketPlace::class )->move_all( $place )
		) )->register();
		( new SavedPlaceGuard( $places ) )->register();
		( new SavedPlacesAccount( $places ) )->register();
		( new SavedPlacesAssets( $places ) )->register();
	}
}
