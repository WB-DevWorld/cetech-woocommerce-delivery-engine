<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotGate;
use CetechDeliveryEngine\Application\Pickup\OrderCollectionDays;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PickupScheduleModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Support\Logger;

/** The switch: off (as shipped) nothing is checked, held or shown. */
final class PickupScheduleModuleTest extends PickupScheduleTestCase {

	private const CHECKOUT = [ 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed', 'woocommerce_before_pay_action' ];

	private function boot( bool $on, string $schema = '14', bool $snapshots = true ): void {
		$flags = new FeatureFlags();
		$flags->set( PickupScheduleModule::SWITCH, $on );
		$flags->set( OrderDeliverySnapshotGate::SNAPSHOT_FLAG, $snapshots );
		update_option( SchemaVersion::OPTION_NAME, $schema );
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		$container->singleton( Logger::class, static fn (): Logger => new Logger() );
		$GLOBALS['cetech_de_test_actions'] = [];
		PluginModules::register_all( $container, [ new PickupScheduleModule() ] );
		PluginModules::boot_all( $container, [ new PickupScheduleModule() ] );
		self::assertSame( [], PluginModules::failures( $container )->all() );
	}

	public function test_it_ships_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ PickupScheduleModule::SWITCH ] );
	}

	public function test_off_no_checkout_is_touched_but_earlier_orders_still_give_days_back(): void {
		$this->boot( false );

		self::assertFalse( PickupScheduleSurfaces::active() );
		self::assertSame( [], array_intersect( self::CHECKOUT, array_keys( $GLOBALS['cetech_de_test_actions'] ) ) );
		self::assertArrayHasKey( 'woocommerce_order_status_changed', $GLOBALS['cetech_de_test_actions'] );
	}

	public function test_on_it_checks_after_the_delivery_details_are_saved(): void {
		$this->boot( true );

		self::assertTrue( PickupScheduleSurfaces::active() );
		foreach ( self::CHECKOUT as $hook ) {
			self::assertSame( 30, $GLOBALS['cetech_de_test_actions'][ $hook ][0]['priority'] ?? null, $hook );
		}
	}

	public function test_an_older_database_or_orders_without_details_keep_it_off(): void {
		$this->boot( true, '13' );
		self::assertSame( [], $GLOBALS['cetech_de_test_actions'] );
		self::assertFalse( PickupScheduleSurfaces::active() );

		$this->boot( true, snapshots: false );
		self::assertFalse( PickupScheduleSurfaces::active() );
	}

	public function test_a_normal_page_view_may_be_cached_and_a_submitted_form_may_not(): void {
		$before = $_SERVER['REQUEST_METHOD'] ?? null;
		try {
			$_SERVER['REQUEST_METHOD']       = 'POST';
			self::assertFalse( PickupScheduleModule::may_be_page_cached() );
			$_SERVER['REQUEST_METHOD']       = 'GET';
			$GLOBALS['cetech_de_test_is_admin'] = false;
			self::assertTrue( PickupScheduleModule::may_be_page_cached() );
		} finally {
			$_SERVER['REQUEST_METHOD'] = $before;
		}
	}

	public function test_only_unpaid_orders_of_this_session_and_account_are_the_customers_own(): void {
		$session = new class() {
			/** @var array<string, mixed> */
			public array $data = [];

			public function get( string $key ): mixed {
				return $this->data[ $key ] ?? null;
			}

			public function set( string $key, mixed $value ): void {
				$this->data[ $key ] = $value;
			}
		};
		$GLOBALS['cetech_de_test_wc'] = (object) [ 'session' => $session ];
		foreach ( [ 1 => 'pending', 2 => 'on-hold', 3 => 'processing', 4 => 'checkout-draft', 5 => 'cancelled', 6 => 'pending', 7 => 'pending', 8 => 'pending' ] as $id => $status ) {
			$order = self::order( $id, [ 4 => 'Main showroom' ], $status );
			$order->customer_id = 6 === $id ? 77 : 0;
			$order->date_paid   = 7 === $id ? '2026-12-01' : null;
			PickupScheduleModule::remember_order( $id );
		}

		self::assertSame( [ 4, 5, 6, 7, 8 ], $session->data[ PickupScheduleModule::ORDERS_SESSION_KEY ], 'The latest five.' );
		$session->data[ PickupScheduleModule::ORDERS_SESSION_KEY ] = [ 1, 2, 3, 4, 5, 6, 7, 999, 'x' ];
		self::assertSame( [ 1, 4 ], PickupScheduleModule::own_orders(), 'Not paid, on hold, cancelled, unknown or of another account.' );
		$session->data = [ 'order_awaiting_payment' => 8 ];
		self::assertSame( [ 8 ], PickupScheduleModule::own_orders() );
		$GLOBALS['cetech_de_test_wc'] = null;
		self::assertSame( [], PickupScheduleModule::own_orders() );
	}

	public function test_everything_it_stores_is_registered(): void {
		$json = (string) wp_json_encode( DataLifecycleManifest::definitions() );
		foreach ( [ 'pickup_schedules', 'pickup_reservations', OrderCollectionDays::META_KEY, PickupScheduleModule::SHOWN_SESSION_KEY, PickupScheduleModule::ORDERS_SESSION_KEY ] as $key ) {
			self::assertStringContainsString( $key, $json );
		}
	}
}
