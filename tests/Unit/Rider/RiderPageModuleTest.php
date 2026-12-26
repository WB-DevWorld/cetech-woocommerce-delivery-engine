<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\Module\RiderPageModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\ShipmentGuide;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;

/** The switch: off (as shipped) a rider link is an ordinary visit and staff see no new screen. */
final class RiderPageModuleTest extends RiderTestCase {

	/** @return list<string> Hooks it added. */
	private function boot( bool $on, bool $admin = false, string $schema = '15', bool $shipments = true ): array {
		$GLOBALS['cetech_de_test_is_admin'] = $admin;
		$flags                              = new FeatureFlags();
		$flags->set( RiderPageModule::SWITCH, $on );
		$flags->set( 'enable_shipment_records', $shipments );
		update_option( SchemaVersion::OPTION_NAME, $schema );
		$container = new ServiceContainer();
		foreach (
			[
				FeatureFlags::class                 => $flags,
				Logger::class                       => new Logger(),
				ShipmentRepositoryInterface::class  => $this->shipments,
				ShipmentWorkspaceQuery::class       => $this->workspace,
				ShipmentStatusService::class        => new ShipmentStatusService( $this->shipments, new ShipmentOperationsIssueStore() ),
				CodAwaitingShipmentEvaluator::class => $this->evidence,
				AdminActionHandler::class           => new AdminActionHandler( new AdminNoticeService() ),
			] as $id => $service
		) {
			$container->singleton( $id, static fn (): object => $service );
		}
		$GLOBALS['cetech_de_test_actions'] = [];
		PluginModules::register_all( $container, [ new RiderPageModule() ] );
		PluginModules::boot_all( $container, [ new RiderPageModule() ] );
		self::assertSame( [], PluginModules::failures( $container )->all() );

		return array_keys( $GLOBALS['cetech_de_test_actions'] );
	}

	public function test_it_ships_off_and_adds_nothing_while_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ RiderPageModule::SWITCH ] );
		self::assertSame( [], $this->boot( false ) );
		self::assertSame( [], $this->boot( false, admin: true ) );
	}

	public function test_on_it_adds_the_page_for_riders_and_the_screen_for_staff(): void {
		self::assertSame( [ 'wp_loaded' ], $this->boot( true ) );
		self::assertSame( [ 'admin_menu', 'admin_init', ShipmentsPage::DETAIL_PANELS_ACTION, ShipmentGuide::TASK_TOOLS_ACTION ], $this->boot( true, admin: true ) );
	}

	public function test_it_stays_off_without_shipment_records_or_with_an_older_database(): void {
		self::assertSame( [], $this->boot( true, schema: '14' ) );
		self::assertSame( [], $this->boot( true, shipments: false ) );
	}
}
