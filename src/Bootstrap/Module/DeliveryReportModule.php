<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Report\DeliveryReportService;
use CetechDeliveryEngine\Application\Report\DeliveryReportSource;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDeliveryReportSource;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportFigures;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportPage;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportSheet;
use CetechDeliveryEngine\Presentation\Admin\Report\DeliveryReportView;
use CetechDeliveryEngine\Support\Logger;

/**
 * The delivery report for staff. It only reads, and does nothing until someone opens it.
 *
 * It has no switch of its own: like Today's Deliveries it comes with shipment records.
 */
final class DeliveryReportModule implements PluginModule {

	public const SWITCH = 'enable_shipment_records';

	public function id(): string {
		return 'delivery_report';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( DeliveryReportSource::class, static fn (): DeliveryReportSource => new WpdbDeliveryReportSource() );
		$container->singleton(
			DeliveryReportPage::class,
			static function ( ServiceContainer $c ): DeliveryReportPage {
				$figures = new DeliveryReportFigures();

				return new DeliveryReportPage(
					new DeliveryReportService( $c->get( DeliveryReportSource::class ), static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', wp_timezone() ) ),
					new DeliveryReportView( $figures ),
					new DeliveryReportSheet( $figures ),
					$c->get( Logger::class )
				);
			}
		);
	}

	public function boot( ServiceContainer $container ): void {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;
		if ( null === $flags || ! $flags->is_enabled( self::SWITCH ) || ! is_admin() ) {
			return;
		}
		$container->get( DeliveryReportPage::class )->register();
	}
}
