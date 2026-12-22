<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Events;

use CetechDeliveryEngine\Application\Events\EventWorker;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\EventsModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Events\EventWorkerSchedule;
use CetechDeliveryEngine\Infrastructure\Events\OptionEventCursorStore;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;

/** The switch: off (as shipped) nothing listens to checkout and nothing is recorded or sent. */
final class EventsModuleTest extends RestTestCase {

	private const CHECKOUT_HOOKS = [ 'woocommerce_checkout_order_created', 'woocommerce_store_api_checkout_order_processed', 'shutdown' ];

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_actions'] = [];
	}

	public function test_switched_off_only_the_inert_background_callback_is_added(): void {
		$this->boot( false );

		self::assertSame( [ EventWorkerSchedule::HOOK ], array_keys( $GLOBALS['cetech_de_test_actions'] ) );
		$GLOBALS['wpdb'] = null;
		do_action( EventWorkerSchedule::HOOK );
		self::assertSame( [ EventWorkerSchedule::class, 'clear' ], $GLOBALS['cetech_de_test_actions']['shutdown'][0]['callback'], 'Cleared after Action Scheduler has planned the next run.' );
		self::assertArrayNotHasKey( OptionEventCursorStore::OPTION, $GLOBALS['cetech_de_test_options'] );
	}

	public function test_switched_on_it_listens_after_the_snapshot_is_written(): void {
		$this->boot( true );

		foreach ( self::CHECKOUT_HOOKS as $hook ) {
			self::assertCount( 1, $GLOBALS['cetech_de_test_actions'][ $hook ] ?? [], $hook );
			self::assertSame( 100, $GLOBALS['cetech_de_test_actions'][ $hook ][0]['priority'] ?? null, $hook );
		}
	}

	public function test_an_older_database_records_and_sends_nothing(): void {
		$container = $this->boot( true );
		update_option( SchemaVersion::OPTION_NAME, '12' );
		$GLOBALS['wpdb'] = null;

		self::assertNull( $container->get( EventWorker::class )->run() );
		self::assertArrayNotHasKey( OptionEventCursorStore::OPTION, $GLOBALS['cetech_de_test_options'] );
	}

	public function test_the_switch_and_the_cursor_are_registered(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ EventsModule::SWITCH ] );
		$json = (string) wp_json_encode( DataLifecycleManifest::definitions() );
		self::assertStringContainsString( OptionEventCursorStore::OPTION, $json );
	}

	private function boot( bool $on ): ServiceContainer {
		$flags = new FeatureFlags();
		$flags->set( EventsModule::SWITCH, $on );
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		$container->singleton( Logger::class, static fn (): Logger => new Logger() );
		$container->singleton( OrderDeliverySnapshotReader::class, static fn (): OrderDeliverySnapshotReader => new OrderDeliverySnapshotReader() );
		$shipments = ShipmentCreationFixtures::repository();
		$container->singleton( ShipmentRepositoryInterface::class, static fn (): ShipmentRepositoryInterface => $shipments );
		$GLOBALS['cetech_de_test_actions'] = [];
		PluginModules::register_all( $container, [ new EventsModule() ] );
		PluginModules::boot_all( $container, [ new EventsModule() ] );
		self::assertSame( [], PluginModules::failures( $container )->all() );

		return $container;
	}
}
