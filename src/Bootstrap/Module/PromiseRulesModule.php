<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\CompanyDays\ShopDeliveryDays;
use CetechDeliveryEngine\Application\Order\{PromiseDateAfterPayment, PromiseOrderFreeze, PromiseOrderFreezeReader};
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullPromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseRules\DateRulesClockCheck;
use CetechDeliveryEngine\Application\PromiseRules\FrozenShipmentEstimate;
use CetechDeliveryEngine\Application\PromiseRules\OrderByPromiseDates;
use CetechDeliveryEngine\Application\PromiseRules\PromiseRulesDateProvider;
use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleWindowCalculator;
use CetechDeliveryEngine\Application\PromiseRules\PromiseSiteTimezone;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Integrations\PromiseRules\{ConfigurationServicePromiseRuleStore, EnginePromiseRulesGateway, RememberedPromiseRuleSource, StoredPromiseRuleSource};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{DateRulesClockNotice, FrozenPromiseOrderMetaBox, NativePromiseRulesGateway, PromiseRulesScreenGateway};

/**
 * Owned by lane L2 (promise rules, engine and order freeze); see docs/m3-m8/LANE-PLAN.md.
 * Customer-visible runtime stays behind the `enable_promised_dates` switch (default off).
 */
final class PromiseRulesModule implements PluginModule {

	public const SWITCH = 'enable_promised_dates';

	public function id(): string {
		return 'promise_rules';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( PromiseRuleWindowCalculator::class, static fn ( ServiceContainer $c ): PromiseRuleWindowCalculator => $c->has( ShopDeliveryDays::class ) ? new PromiseRuleWindowCalculator( [ $c->get( ShopDeliveryDays::class ), 'closed' ], [ $c->get( ShopDeliveryDays::class ), 'open' ] ) : new PromiseRuleWindowCalculator() );
		// Switch off (or no switch service): no rule applies and every surface keeps the M2 duration.
		$container->singleton( PromiseDateProvider::class, static fn ( ServiceContainer $c ): PromiseDateProvider => self::switched_on( $c ) ? self::rules_provider( $c ) : new NullPromiseDateProvider() );
		$container->singleton( FrozenOrderPromiseReader::class, static fn ( ServiceContainer $c ): FrozenOrderPromiseReader => self::switched_on( $c ) ? $c->get( PromiseOrderFreezeReader::class ) : new NullFrozenOrderPromiseReader() );
		$container->singleton( PromiseOrderFreezeReader::class, static fn (): PromiseOrderFreezeReader => new PromiseOrderFreezeReader() );
		$container->singleton( PromiseOrderFreeze::class, static fn ( ServiceContainer $c ): PromiseOrderFreeze => new PromiseOrderFreeze(
			$c->get( PromiseDateProvider::class ),
			static fn (): bool => self::switched_on( $c ),
			static fn (): string => ( new NativePromiseRuntimeCapture() )->capture()['runtime_id'],
			has_shipment: $c->has( ShipmentRepositoryInterface::class ) ? static fn ( int $order_id ): bool => [] !== $c->get( ShipmentRepositoryInterface::class )->findByOrderId( $order_id ) : null
		) );
		$container->singleton( PromiseDateAfterPayment::class, static fn ( ServiceContainer $c ): PromiseDateAfterPayment => new PromiseDateAfterPayment(
			$c->get( PaymentDateOptions::class ),
			$c->get( PromiseDateProvider::class ),
			self::formatter( $c ),
			static fn (): string => ( new NativePromiseRuntimeCapture() )->capture()['runtime_id'],
			static fn ( string $method ): bool => ( new CashOnDeliveryGateways() )->includes( $method ),
			static fn ( int $order_id ): bool => [] !== $c->get( ShipmentRepositoryInterface::class )->findByOrderId( $order_id )
		) );
		// While the switch is off the reader is the Null one, so the planner keeps its M2 estimate text.
		$container->singleton( FrozenShipmentEstimate::class, static fn ( ServiceContainer $c ): FrozenShipmentEstimate => new FrozenShipmentEstimate( $c->get( FrozenOrderPromiseReader::class ), self::formatter( $c ) ) );
		// Lane L2b's staff rules screen (PromiseRulesScreenFactory) resolves its gateway from this binding.
		// Admin-only and staff-driven: staff author rules before customer dates are switched on.
		$container->singleton( PromiseRulesScreenGateway::class, static function ( ServiceContainer $c ): PromiseRulesScreenGateway {
			$service = $c->get( PromiseConfigurationService::class );
			$connections = $c->has( OperationConnectionFactory::class ) ? $c->get( OperationConnectionFactory::class ) : new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory();
			return new EnginePromiseRulesGateway( new ConfigurationServicePromiseRuleStore( $service ), new NativePromiseRulesGateway( $service, static fn (): bool => self::switched_on( $c ) ), $connections, calculator: $c->get( PromiseRuleWindowCalculator::class ) );
		} );
		$container->singleton( FrozenPromiseOrderMetaBox::class, static fn ( ServiceContainer $c ): FrozenPromiseOrderMetaBox => new FrozenPromiseOrderMetaBox( $c->get( PromiseOrderFreezeReader::class ), self::formatter( $c ) ) );
	}

	/** Freeze at placement and the staff order view exist only while the switch is on. */
	public function boot( ServiceContainer $container ): void {
		if ( ! self::switched_on( $container ) || ! function_exists( 'add_action' ) ) { return; }
		$container->get( PromiseOrderFreeze::class )->register();
		if ( $container->has( PaymentDateOptions::class ) && $container->has( ShipmentRepositoryInterface::class ) ) { $container->get( PromiseDateAfterPayment::class )->register(); }
		if ( function_exists( 'is_admin' ) && is_admin() ) {
			$container->get( FrozenPromiseOrderMetaBox::class )->register();
			if ( $container->has( DeliveryOfferRepositoryInterface::class ) ) {
				( new DateRulesClockNotice( new DateRulesClockCheck( new StoredPromiseRuleSource( self::connections( $container ) ), static fn (): array => self::options_in_use( $container ) ) ) )->register();
			}
		}
	}

	private static function formatter( ServiceContainer $container ): PromiseDateRangeFormatter {
		return $container->has( PromiseDateRangeFormatter::class ) ? $container->get( PromiseDateRangeFormatter::class ) : new PromiseDateRangeFormatter();
	}

	private static function switched_on( ServiceContainer $container ): bool {
		try {
			return $container->has( FeatureFlags::class ) && true === $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @return list<int> Delivery Options that are switched on. */
	private static function options_in_use( ServiceContainer $container ): array {
		$rows = $container->get( DeliveryOfferRepositoryInterface::class )->list( [ 'status' => RecordStatus::Active->value ] );

		return array_values( array_map( static fn ( array $row ): int => (int) $row['id'], $rows ) );
	}

	private static function connections( ServiceContainer $container ): OperationConnectionFactory {
		return $container->has( OperationConnectionFactory::class ) ? $container->get( OperationConnectionFactory::class ) : new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory();
	}

	private static function rules_provider( ServiceContainer $container ): PromiseDateProvider {
		$dates = new PromiseRulesDateProvider(
			new RememberedPromiseRuleSource( new StoredPromiseRuleSource( self::connections( $container ) ) ),
			static fn (): bool => self::switched_on( $container ),
			// Fixed offsets are normalized (+00:00 is UTC); a zone the engine cannot use gives no promise.
			static fn (): \DateTimeZone => PromiseSiteTimezone::site() ?? throw new \RuntimeException( 'The site time zone cannot be used for promised dates.' ),
			static fn (): array => ( new NativePromiseRuntimeCapture() )->capture(),
			$container->get( PromiseRuleWindowCalculator::class ),
			in_use: $container->has( DeliveryOfferRepositoryInterface::class ) ? static fn (): array => self::options_in_use( $container ) : null
		);

		return new OrderByPromiseDates(
			$dates,
			static fn ( PromiseDateRequest $request ): bool => null !== $request->delivery_offer_id && $container->has( RateQuoteEngine::class )
				&& $container->get( RateQuoteEngine::class )->order_by_has_passed( $request->delivery_offer_id, $request->destination_zone_id, $request->at->setTimezone( wp_timezone() ) )
		);
	}
}
