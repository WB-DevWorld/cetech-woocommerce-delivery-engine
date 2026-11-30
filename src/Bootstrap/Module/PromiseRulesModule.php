<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullFrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\NullPromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseRules\PromiseRulesDateProvider;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Integrations\PromiseRules\StoredPromiseRuleSource;
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;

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
		// Switch off (or no switch service): no rule applies and every surface keeps the M2 duration.
		$container->singleton( PromiseDateProvider::class, static fn ( ServiceContainer $c ): PromiseDateProvider => self::switched_on( $c ) ? self::rules_provider( $c ) : new NullPromiseDateProvider() );
		$container->singleton( FrozenOrderPromiseReader::class, static fn (): FrozenOrderPromiseReader => new NullFrozenOrderPromiseReader() );
	}

	public function boot( ServiceContainer $container ): void {
	}

	private static function switched_on( ServiceContainer $container ): bool {
		try {
			return $container->has( FeatureFlags::class ) && true === $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );
		} catch ( \Throwable ) {
			return false;
		}
	}

	private static function rules_provider( ServiceContainer $container ): PromiseDateProvider {
		$connections = $container->has( OperationConnectionFactory::class ) ? $container->get( OperationConnectionFactory::class ) : new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory();

		return new PromiseRulesDateProvider(
			new StoredPromiseRuleSource( $connections ),
			static fn (): bool => self::switched_on( $container ),
			static fn (): \DateTimeZone => function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ),
			static fn (): array => ( new NativePromiseRuntimeCapture() )->capture()
		);
	}
}
