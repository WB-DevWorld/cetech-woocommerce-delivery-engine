<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysConnection;
use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysReader;
use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysStore;
use CetechDeliveryEngine\Application\CompanyDays\ShopDeliveryDays;
use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\CompanyDays\CompanyDays;
use CetechDeliveryEngine\Infrastructure\CompanyDays\CompanyDaysSchedule;
use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\Holidays\CompanyDaysSection;

/**
 * A shop that follows the closed and open days of its company in ERPNext.
 *
 * With `enable_company_days` off (the default) nothing is read, nothing is used and staff see nothing
 * of it: the shop's own list of holidays decides alone.
 */
final class CompanyDaysModule implements PluginModule {

	public const SWITCH = 'enable_company_days';

	public function id(): string {
		return 'company_days';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( CompanyDaysConnection::class, static fn (): CompanyDaysConnection => new CompanyDaysConnection() );
		$container->singleton( CompanyDaysStore::class, static fn (): CompanyDaysStore => new CompanyDaysStore() );
		$container->singleton( CompanyDaysReader::class, static fn ( ServiceContainer $c ): CompanyDaysReader => new CompanyDaysReader( $c->get( CompanyDaysConnection::class ), $c->get( CompanyDaysStore::class ), [ CompanyDaysSchedule::class, 'get' ] ) );
		$container->singleton( ShopDeliveryDays::class, static fn ( ServiceContainer $c ): ShopDeliveryDays => new ShopDeliveryDays( $c->get( HolidayStore::class ), static fn (): ?CompanyDays => self::switched_on( $c ) ? $c->get( CompanyDaysStore::class )->days() : null ) );
		$container->singleton( CompanyDaysSection::class, static fn ( ServiceContainer $c ): CompanyDaysSection => new CompanyDaysSection( $c->get( CompanyDaysConnection::class ), $c->get( CompanyDaysStore::class ), $c->get( CompanyDaysReader::class ), $c->get( AdminActionHandler::class ), $c->get( ConfigurationAuditLogger::class ) ) );
	}

	public function boot( ServiceContainer $container ): void {
		add_action(
			CompanyDaysSchedule::HOOK,
			static function () use ( $container ): void {
				if ( self::switched_on( $container ) && $container->get( CompanyDaysConnection::class )->exists() ) {
					$container->get( CompanyDaysReader::class )->read();
				} else {
					// At the end of the request: Action Scheduler plans the next run right after this callback.
					add_action( 'shutdown', [ CompanyDaysSchedule::class, 'clear' ], 100, 0 );
				}
			}
		);
		// Only staff and background requests plan the reading, so shoppers' pages do no extra query.
		if ( ! self::switched_on( $container ) || ! ( is_admin() || wp_doing_cron() ) ) {
			return;
		}
		if ( is_admin() ) {
			$container->get( CompanyDaysSection::class )->register();
		}
		if ( ! $container->get( CompanyDaysConnection::class )->exists() ) {
			return;
		}
		if ( ActionSchedulerReadiness::is_initialized() ) {
			CompanyDaysSchedule::ensure();
		} else {
			add_action( 'action_scheduler_init', [ CompanyDaysSchedule::class, 'ensure' ], 20, 0 );
		}
	}

	public static function switched_on( ServiceContainer $container ): bool {
		return $container->has( FeatureFlags::class ) && $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );
	}
}
