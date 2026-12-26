<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Configuration\ContextualEntityService;
use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\Holidays\CompanyDaysSection;
use CetechDeliveryEngine\Presentation\Admin\Holidays\HolidaysPage;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleSnapshot;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleVersionSummary;

/**
 * The shop's holiday list. It has no switch: an empty list changes nothing.
 *
 * PromiseRulesModule and PickupScheduleModule read it for promised dates and collection days.
 */
final class HolidaysModule implements PluginModule {

	public function id(): string {
		return 'holidays';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( HolidayStore::class, static fn (): HolidayStore => new HolidayStore() );
		$container->singleton(
			HolidaysPage::class,
			static fn ( ServiceContainer $c ): HolidaysPage => new HolidaysPage(
				$c->get( HolidayStore::class ),
				$c->get( AdminActionHandler::class ),
				$c->get( ConfigurationAuditLogger::class ),
				static fn (): string => $c->get( ContextualEntityService::class )->store_country(),
				static fn ( array $dates ): array => self::notes( $c, $dates ),
				areas: static fn (): array => self::areas( $c ),
				company: CompanyDaysModule::switched_on( $c ) ? $c->get( CompanyDaysSection::class ) : null
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		if ( is_admin() ) {
			$container->get( HolidaysPage::class )->register();
		}
	}

	/** @return array<int, string> */
	private static function areas( ServiceContainer $container ): array {
		$out = [];
		foreach ( $container->has( DestinationZoneRepositoryInterface::class ) ? $container->get( DestinationZoneRepositoryInterface::class )->list( [ 'status' => 'active', 'limit' => 500 ] ) : [] as $row ) {
			$out[ (int) $row['id'] ] = (string) $row['internal_name'];
		}
		asort( $out );

		return $out;
	}

	/**
	 * What the published date rules mean for these dates. Never stops the page.
	 *
	 * @param list<string> $dates
	 * @return array{warnings: list<string>, closed: array<string, string>}
	 */
	private static function notes( ServiceContainer $container, array $dates ): array {
		$out = [ 'warnings' => [], 'closed' => [] ];
		if ( ! $container->has( FeatureFlags::class ) || ! $container->get( FeatureFlags::class )->is_enabled( PromiseRulesModule::SWITCH ) ) {
			$out['warnings'][] = __( 'Promised dates are off, so customers see no delivery dates and this list changes nothing for deliveries yet.', 'cetech-woocommerce-delivery-engine' );

			return $out;
		}
		try {
			$gateway  = $container->get( PromiseRulesScreenGateway::class );
			$versions = $gateway->list_versions();
			if ( ! $versions->is_accepted() ) {
				return $out;
			}
			$published = array_filter( $versions->value, static fn ( PromiseRuleVersionSummary $summary ): bool => PromiseRuleVersionSummary::PUBLISHED === $summary->state );
			if ( [] === $published ) {
				$out['warnings'][] = __( 'There is no published date rule yet, so this list changes nothing for deliveries. Make one under Delivery promises.', 'cetech-woocommerce-delivery-engine' );
			}
			foreach ( $published as $summary ) {
				$found = $gateway->load( $summary->key );
				if ( ! $found->is_accepted() || ! $found->value instanceof PromiseRuleSnapshot ) {
					continue;
				}
				foreach ( $found->value->rule->closures as $closure ) {
					foreach ( $dates as $date ) {
						if ( $closure->first_day <= $date && $date <= $closure->last_day ) {
							$out['closed'][ $date ] ??= $summary->name;
						}
					}
				}
			}
		} catch ( \Throwable ) {
			return $out;
		}

		return $out;
	}
}
