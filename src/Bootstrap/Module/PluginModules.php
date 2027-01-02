<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Bootstrap\ServiceContainer;

/**
 * The fixed, lead-owned list of lane modules. Order matters: providers register before the
 * modules that consume them (promise rules before promise dates).
 */
final class PluginModules {

	/**
	 * @return list<PluginModule>
	 */
	public static function all(): array {
		return [
			new CurrencyModule(),
			new PromiseRulesModule(),
			new PromiseDatesModule(),
			new EmergencyPauseModule(),
			new EmbedsModule(),
			new RestApiModule(),
			new EventsModule(),
			new PickupScheduleModule(),
			new DeliveryStatusModule(),
			new WhatsAppOrderConfirmationModule(),
			new CleanStartModule(),
			new PrivacyModule(),
			new SearchDataModule(),
			new FeeAfterOrderModule(),
			new RiderPageModule(),
			new ProductMessagesModule(),
			new HolidaysModule(),
			new CompanyDaysModule(),
			new DeliveryLabelsModule(),
			new ReturnsModule(),
			new RefusedCheckoutEmailsModule(),
			new DeliveryReportModule(),
			new SavedPlacesModule(),
			new TranslationModule(),
			new CliModule(),
		];
	}

	/**
	 * @param list<PluginModule> $modules
	 */
	public static function register_all( ServiceContainer $container, array $modules ): void {
		self::assert_unique( $modules );
		$failures = self::failures( $container );
		foreach ( $modules as $module ) {
			try {
				$module->register( $container );
			} catch ( \Throwable $error ) {
				$failures->record( $module->id(), 'register', $error );
			}
		}
	}

	/**
	 * A module whose registration failed is not booted.
	 *
	 * @param list<PluginModule> $modules
	 */
	public static function boot_all( ServiceContainer $container, array $modules ): void {
		self::assert_unique( $modules );
		$failures = self::failures( $container );
		foreach ( $modules as $module ) {
			if ( $failures->has( $module->id() ) ) {
				continue;
			}
			try {
				$module->boot( $container );
			} catch ( \Throwable $error ) {
				$failures->record( $module->id(), 'boot', $error );
			}
		}
	}

	public static function failures( ServiceContainer $container ): ModuleFailures {
		if ( ! $container->has( ModuleFailures::class ) ) {
			$container->singleton( ModuleFailures::class, static fn (): ModuleFailures => new ModuleFailures() );
		}

		return $container->get( ModuleFailures::class );
	}

	/**
	 * @param list<PluginModule> $modules
	 */
	private static function assert_unique( array $modules ): void {
		$ids = [];
		foreach ( $modules as $module ) {
			$id = $module->id();
			if ( 1 !== preg_match( '/\A[a-z][a-z0-9_]{1,47}\z/', $id ) || isset( $ids[ $id ] ) ) {
				throw new \LogicException( 'Plugin module ids must be unique machine names.' );
			}
			$ids[ $id ] = true;
		}
	}
}
