<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\Module\ReturnsModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkPage;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Frontend\DeliveryStatusPage;

/** The switch: off (as shipped) neither staff nor customers see anything about returns. */
final class ReturnsModuleTest extends ReturnTestCase {

	/** @return list<string> Hooks it added. */
	private function boot( bool $on, bool $admin = false, string $schema = '16', bool $shipments = true, bool $requests = false ): array {
		$GLOBALS['cetech_de_test_is_admin'] = $admin;
		$flags                              = new FeatureFlags();
		$flags->set( ReturnsModule::SWITCH, $on );
		$flags->set( 'enable_shipment_records', $shipments );
		$flags->set( ReturnsModule::REQUESTS_SWITCH, $requests );
		update_option( SchemaVersion::OPTION_NAME, $schema );
		$container = new ServiceContainer();
		foreach (
			[
				FeatureFlags::class                => $flags,
				ShipmentRepositoryInterface::class => $this->shipments,
				ShipmentWorkspaceQuery::class      => new ShipmentWorkspaceQuery( $this->shipments ),
				AdminActionHandler::class          => new AdminActionHandler( new AdminNoticeService() ),
			] as $id => $service
		) {
			$container->singleton( $id, static fn (): object => $service );
		}
		$GLOBALS['cetech_de_test_actions'] = [];
		PluginModules::register_all( $container, [ new ReturnsModule() ] );
		PluginModules::boot_all( $container, [ new ReturnsModule() ] );
		self::assertSame( [], PluginModules::failures( $container )->all() );

		return array_keys( $GLOBALS['cetech_de_test_actions'] );
	}

	public function test_it_ships_off_and_adds_nothing_while_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ ReturnsModule::SWITCH ] );
		self::assertSame( [], $this->boot( false ) );
		self::assertSame( [], $this->boot( false, admin: true ) );
	}

	public function test_on_it_adds_the_customer_part_and_the_screen_for_staff(): void {
		self::assertSame( [ 'wp_enqueue_scripts', 'woocommerce_order_details_after_order_table', DeliveryStatusPage::ORDER_ACTION ], $this->boot( true ) );
		self::assertSame( [ 'admin_menu', 'admin_init', ShipmentsPage::DETAIL_PANELS_ACTION, DeliveryWorkPage::NOTICES_ACTION ], $this->boot( true, admin: true ) );
	}

	public function test_customers_can_ask_only_with_their_own_switch(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ ReturnsModule::REQUESTS_SWITCH ] );
		self::assertSame( [], $this->boot( false, requests: true ) );
		self::assertSame( [ 'template_redirect', DeliveryStatusPage::POST_ACTION ], array_values( array_diff( $this->boot( true, requests: true ), $this->boot( true ) ) ) );
	}

	public function test_it_stays_off_without_shipment_records_or_with_an_older_database(): void {
		self::assertSame( [], $this->boot( true, schema: '15' ) );
		self::assertSame( [], $this->boot( true, shipments: false ) );
	}
}
