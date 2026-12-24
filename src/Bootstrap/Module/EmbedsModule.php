<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryComponentService;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedBlocks;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedOptionsEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedShortcodes;
use CetechDeliveryEngine\Presentation\Embeds\EmbedLocationPolicy;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationPrivacy;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationStore;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;

/**
 * Owned by lane L5 (embeds, then mobile layouts); see docs/m3-m8/LANE-PLAN.md.
 * Shortcodes and blocks stay behind the `enable_delivery_embeds` switch (default off).
 *
 * With the switch off, the only thing added is the three shortcode tags, each rendering an empty
 * string so a page never shows raw `[...]` text. No block, script, endpoint or product-page change.
 * WordPress's personal data tools are answered either way: a destination saved while the switch was
 * on stays stored after it is turned off.
 */
final class EmbedsModule implements PluginModule {

	public const SWITCH = 'enable_delivery_embeds';

	public function id(): string {
		return 'delivery_embeds';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			EmbedLocationPolicy::class,
			static fn ( ServiceContainer $c ): EmbedLocationPolicy => new EmbedLocationPolicy(
				$c->has( CanonicalLocationResolver::class ) ? $c->get( CanonicalLocationResolver::class ) : null
			)
		);
		$container->singleton(
			ShoppingDestinationStore::class,
			static fn ( ServiceContainer $c ): ShoppingDestinationStore => new ShoppingDestinationStore( $c->get( EmbedLocationPolicy::class ) )
		);
		$container->singleton(
			DeliveryComponentService::class,
			static fn ( ServiceContainer $c ): DeliveryComponentService => new DeliveryComponentService(
				$c->get( FeatureFlags::class ),
				$c->get( Requirements::class ),
				$c->get( ProductDeliverySelectorRenderer::class )
			)
		);
		$container->singleton(
			DeliveryEmbedShortcodes::class,
			static fn ( ServiceContainer $c ): DeliveryEmbedShortcodes => new DeliveryEmbedShortcodes( $c->get( DeliveryComponentService::class ) )
		);
		$container->singleton(
			DeliveryEmbedBlocks::class,
			static fn ( ServiceContainer $c ): DeliveryEmbedBlocks => new DeliveryEmbedBlocks(
				$c->get( DeliveryComponentService::class ),
				dirname( __DIR__, 3 ) . '/' . EmbedNames::BLOCKS_RELATIVE_DIR
			)
		);
		$container->singleton(
			DeliveryEmbedOptionsEndpoint::class,
			static function ( ServiceContainer $c ): DeliveryEmbedOptionsEndpoint {
				$components = $c->get( DeliveryComponentService::class );

				return new DeliveryEmbedOptionsEndpoint(
					static fn (): bool => $components->is_enabled(),
					static fn ( int $product_id, int $variation_id, ?MatchingLocation $location, int $quantity ): array => $c->get( MatchingLocationOptionsEndpoint::class )->build_payload( $product_id, $variation_id, $location, $quantity ),
					$c->get( CustomerBrowsingLocationStore::class ),
					$c->get( EmbedLocationPolicy::class )
				);
			}
		);
		$container->singleton(
			ShoppingDestinationEndpoint::class,
			static function ( ServiceContainer $c ): ShoppingDestinationEndpoint {
				$components = $c->get( DeliveryComponentService::class );

				return new ShoppingDestinationEndpoint(
					static fn (): bool => $components->is_enabled(),
					$c->get( ShoppingDestinationStore::class ),
					$c->get( CustomerBrowsingLocationStore::class ),
					$c->get( EmbedLocationPolicy::class )
				);
			}
		);
	}

	public function boot( ServiceContainer $container ): void {
		$container->get( DeliveryEmbedShortcodes::class )->register();
		( new ShoppingDestinationPrivacy() )->register();

		if ( ! $container->get( FeatureFlags::class )->is_enabled( self::SWITCH ) ) {
			return;
		}

		$container->get( DeliveryComponentService::class )->register();
		$container->get( DeliveryEmbedBlocks::class )->register();
		$container->get( DeliveryEmbedOptionsEndpoint::class )->register();
		$container->get( ShoppingDestinationEndpoint::class )->register();
	}
}
