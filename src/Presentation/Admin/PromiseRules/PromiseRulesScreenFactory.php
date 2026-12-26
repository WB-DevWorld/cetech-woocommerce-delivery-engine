<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PromiseRulesModule;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDeliveryOfferRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDestinationZoneRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;

/**
 * Builds the guided screen lazily, so PromiseConfigurationPage keeps the constructor Plugin.php
 * already calls.
 *
 * A PromiseRulesScreenGateway or PromiseRulesCatalog bound in the service container (for example
 * by PromiseRulesModule once lane L2a's rule model exists) replaces the defaults without any
 * change to this screen.
 */
final class PromiseRulesScreenFactory {

	public static function create( PromiseConfigurationService $service, AdminActionHandler $actions, ?ServiceContainer $container = null ): PromiseRulesScreen {
		$container ??= self::container();

		$gateway = self::bound( $container, PromiseRulesScreenGateway::class );
		if ( ! $gateway instanceof PromiseRulesScreenGateway ) {
			$gateway = new NativePromiseRulesGateway( $service, self::customer_dates_reader( $container ) );
		}

		$catalog = self::bound( $container, PromiseRulesCatalog::class );
		if ( ! $catalog instanceof PromiseRulesCatalog ) {
			$offers  = self::bound( $container, DeliveryOfferRepositoryInterface::class );
			$zones   = self::bound( $container, DestinationZoneRepositoryInterface::class );
			$catalog = new RepositoryPromiseRulesCatalog(
				$offers instanceof DeliveryOfferRepositoryInterface ? $offers : new WpdbDeliveryOfferRepository(),
				$zones instanceof DestinationZoneRepositoryInterface ? $zones : new WpdbDestinationZoneRepository()
			);
		}

		$payment_dates = self::bound( $container, PaymentDateOptions::class );

		return new PromiseRulesScreen( $gateway, $catalog, $actions, payment_dates: $payment_dates instanceof PaymentDateOptions ? $payment_dates : null );
	}

	/** @return callable(): bool */
	private static function customer_dates_reader( ?ServiceContainer $container ): callable {
		return static function () use ( $container ): bool {
			$flags = self::bound( $container, FeatureFlags::class );

			return ( $flags instanceof FeatureFlags ? $flags : new FeatureFlags() )->is_enabled( PromiseRulesModule::SWITCH );
		};
	}

	private static function container(): ?ServiceContainer {
		try {
			return Plugin::instance()->container();
		} catch ( \Throwable ) {
			return null;
		}
	}

	private static function bound( ?ServiceContainer $container, string $id ): mixed {
		if ( null === $container ) {
			return null;
		}
		try {
			return $container->has( $id ) ? $container->get( $id ) : null;
		} catch ( \Throwable ) {
			return null;
		}
	}
}
