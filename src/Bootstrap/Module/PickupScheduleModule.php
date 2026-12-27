<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotGate;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleTexts;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;
use CetechDeliveryEngine\Infrastructure\Persistence\PickupScheduleSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbPickupScheduleStore;
use CetechDeliveryEngine\Integrations\Pickup\PickupScheduleCheckoutHooks;
use CetechDeliveryEngine\Presentation\Admin\Pickup\OrderCollectionDayView;
use CetechDeliveryEngine\Presentation\Admin\Pickup\PickupScheduleSection;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromiseCartLineScope;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromisePageCacheGuard;
use CetechDeliveryEngine\Support\Logger;

/**
 * Owned by lane L6 (pickup hours, closures and capacity); see docs/m3-m8/L6-PICKUP-SCHEDULE.md.
 *
 * Staff can fill in schedules at any time. Customers see and are held to them only while
 * `enable_pickup_schedule` is on (default off).
 */
final class PickupScheduleModule implements PluginModule {

	public const SWITCH = 'enable_pickup_schedule';

	public const SHOWN_SESSION_KEY = 'cetech_de_pickup_days_shown';

	/** The latest orders this checkout session holds a collection day for. */
	public const ORDERS_SESSION_KEY = 'cetech_de_pickup_orders';

	private const ORDERS_KEPT = 5;

	public function id(): string {
		return 'pickup_schedule';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( PickupScheduleStore::class, static fn (): PickupScheduleStore => new WpdbPickupScheduleStore() );
		$container->singleton(
			PickupScheduleService::class,
			static fn ( ServiceContainer $c ): PickupScheduleService => new PickupScheduleService( $c->get( PickupScheduleStore::class ), static fn (): \DateTimeZone => wp_timezone(), self::own_orders( ... ), holidays: $c->has( HolidayStore::class ) ? [ $c->get( HolidayStore::class ), 'days_without_pickup' ] : null )
		);
		$container->singleton(
			PickupScheduleTexts::class,
			static fn ( ServiceContainer $c ): PickupScheduleTexts => new PickupScheduleTexts( $c->get( PickupScheduleService::class ), self::read_shown( ... ), self::write_shown( ... ) )
		);
		$container->singleton(
			PickupScheduleCheckoutHooks::class,
			static fn ( ServiceContainer $c ): PickupScheduleCheckoutHooks => new PickupScheduleCheckoutHooks( $c->get( PickupScheduleService::class ), $c->get( PickupScheduleTexts::class ), $c->get( Logger::class ), self::remember_order( ... ) )
		);
		$container->singleton(
			PickupScheduleSection::class,
			static fn ( ServiceContainer $c ): PickupScheduleSection => new PickupScheduleSection(
				$c->get( PickupScheduleStore::class ),
				$c->get( PickupScheduleService::class ),
				self::tables_ready( ... ),
				static fn (): bool => self::switched_on( $c )
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		PickupScheduleSurfaces::install( null );
		if ( ! self::tables_ready() ) {
			return;
		}

		$hooks = $container->get( PickupScheduleCheckoutHooks::class );
		$hooks->register_order_life();
		if ( is_admin() ) {
			( new OrderCollectionDayView() )->register();
		}
		if ( ! self::switched_on( $container ) ) {
			return;
		}

		PickupScheduleSurfaces::install( static fn (): PickupScheduleTexts => $container->get( PickupScheduleTexts::class ), self::may_be_page_cached( ... ) );
		$hooks->register_checkout();
		( new PromiseCartLineScope() )->register();
	}

	/** A page cache may store an ordinary page view. The cart, the checkout and any submitted form are never stored. */
	public static function may_be_page_cached(): bool {
		if ( is_admin() || PromisePageCacheGuard::is_uncached_request() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared only.
		if ( ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) || isset( $_GET['add-to-cart'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return false;
		}

		return ! did_action( 'wp' ) || ! ( ( function_exists( 'is_cart' ) && is_cart() ) || ( function_exists( 'is_checkout' ) && is_checkout() ) );
	}

	/** An order's locations are read from its saved delivery details, so without those no day could be held. */
	private static function switched_on( ServiceContainer $container ): bool {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;

		return null !== $flags && $flags->is_enabled( self::SWITCH ) && $flags->is_enabled( OrderDeliverySnapshotGate::SNAPSHOT_FLAG );
	}

	/** Null while there are no tables, so other features leave schedules alone. */
	public static function store_when_ready( ServiceContainer $container ): ?PickupScheduleStore {
		return self::tables_ready() && $container->has( PickupScheduleStore::class ) ? $container->get( PickupScheduleStore::class ) : null;
	}

	/** Until the database update has run there is nowhere to read or hold a day, so nothing changes. */
	private static function tables_ready(): bool {
		return version_compare( (string) get_option( SchemaVersion::OPTION_NAME, '0' ), PickupScheduleSchema::VERSION, '>=' );
	}

	/**
	 * The orders placed in this checkout session that are neither paid nor accepted, newest last.
	 *
	 * WooCommerce keeps the session on the server, per signed-in account or per guest cookie. An order is
	 * never matched by a typed email, because anybody can type one. An order of another account is left
	 * out, for a browser that more people use.
	 *
	 * @return list<int>
	 */
	public static function own_orders(): array {
		$session = self::session();
		if ( null === $session ) {
			return [];
		}
		$saved = $session->get( self::ORDERS_SESSION_KEY );
		$ids   = array_filter( array_map( 'intval', [ $session->get( 'store_api_draft_order' ), $session->get( 'order_awaiting_payment' ), ...( is_array( $saved ) ? array_filter( $saved, 'is_numeric' ) : [] ) ] ), static fn ( int $id ): bool => $id > 0 );

		return array_values(
			array_filter(
				array_unique( $ids ),
				static function ( int $id ): bool {
					$order = wc_get_order( $id );

					return $order instanceof \WC_Order && $order->has_status( PickupScheduleCheckoutHooks::NOT_ACCEPTED_YET ) && null === $order->get_date_paid()
						&& in_array( (int) $order->get_customer_id(), [ 0, get_current_user_id() ], true );
				}
			)
		);
	}

	/** Blocks checkout forgets an unpaid order as soon as the cart changes, so the session keeps its own short list. */
	public static function remember_order( int $order_id ): void {
		$session = self::session();
		if ( null === $session ) {
			return;
		}
		$saved = $session->get( self::ORDERS_SESSION_KEY );
		$ids   = [ ...array_diff( array_map( 'intval', is_array( $saved ) ? array_filter( $saved, 'is_numeric' ) : [] ), [ $order_id ] ), $order_id ];
		$session->set( self::ORDERS_SESSION_KEY, array_slice( $ids, -self::ORDERS_KEPT ) );
	}

	/** @return array<int, string> */
	private static function read_shown(): array {
		$shown = self::session()?->get( self::SHOWN_SESSION_KEY );

		return is_array( $shown ) ? $shown : [];
	}

	/** @param array<int, string> $shown */
	private static function write_shown( array $shown ): void {
		self::session()?->set( self::SHOWN_SESSION_KEY, [] === $shown ? null : $shown );
	}

	private static function session(): ?object {
		$session = function_exists( 'WC' ) && is_object( WC() ) ? ( WC()->session ?? null ) : null;

		return is_object( $session ) && method_exists( $session, 'get' ) && method_exists( $session, 'set' ) ? $session : null;
	}
}
