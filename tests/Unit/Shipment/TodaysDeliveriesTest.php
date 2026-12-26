<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\DayDeliveries;
use CetechDeliveryEngine\Application\Shipment\DayDeliveriesQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryContact;
use CetechDeliveryEngine\Application\Shipment\ShipmentBulkStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Admin\TodaysDeliveriesPage;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use CetechDeliveryEngine\Tests\Support\InMemoryDeliveryWorkReader;
use PHPUnit\Framework\TestCase;
use WC_Order;

final class TodaysDeliveriesTest extends TestCase {

	private const TODAY = '2026-12-25';

	private WpdbShipmentRepository $repository;

	private FakeWpdb $wpdb;

	private DayDeliveriesQuery $query;

	private ShipmentStatusService $status;

	private TodaysDeliveriesPage $page;

	/** @var array<int, array<string, PromiseDisplay>> */
	private array $promises = [];

	private int $accra;

	private int $tema;

	protected function setUp(): void {
		parent::setUp();

		$GLOBALS['cetech_de_test_options']             = [];
		$GLOBALS['cetech_de_test_caps']                = [ 'manage_shipments' => true, 'update_shipment_status' => true ];
		$GLOBALS['cetech_de_test_is_admin']            = true;
		$GLOBALS['cetech_de_test_logged_in']           = true;
		$GLOBALS['cetech_de_test_user_id']             = 9;
		$GLOBALS['cetech_de_test_transients']          = [];
		$GLOBALS['cetech_de_test_redirects']           = [];
		$GLOBALS['cetech_de_test_wc_orders']           = [];
		$GLOBALS['cetech_de_test_wc_get_orders_omit_ids'] = [];
		$GLOBALS['cetech_de_test_wc']                  = (object) [
			'countries' => new class() {
				public function get_country_calling_code( string $country ): string {
					return [ 'GH' => '+233', 'US' => '+1' ][ $country ] ?? '';
				}
			},
		];
		$_POST = [];
		$_GET  = [];

		$this->wpdb = new FakeWpdb();
		$this->wpdb->create_table( 'wp_delivery_engine_shipments', [ [ 'idempotency_key' ], [ 'order_id', 'delivery_group_id' ] ] );
		$this->wpdb->create_table( 'wp_delivery_engine_shipment_items', [ [ 'shipment_id', 'order_item_id' ] ] );
		$this->wpdb->create_table( 'wp_delivery_engine_shipment_events' );
		$GLOBALS['wpdb'] = $this->wpdb;

		$zones            = new InMemoryDestinationZoneRepository();
		$this->accra      = $zones->save( [ 'internal_name' => 'accra', 'public_label' => 'Accra' ] );
		$this->tema       = $zones->save( [ 'internal_name' => 'Tema', 'public_label' => '' ] );
		$this->repository = new WpdbShipmentRepository();
		$this->status     = new ShipmentStatusService( $this->repository, new ShipmentOperationsIssueStore() );
		$promises         = &$this->promises;
		$this->query      = new DayDeliveriesQuery(
			$this->repository,
			new ShipmentWorkspaceQuery( $this->repository ),
			new class( $promises ) implements FrozenOrderPromiseReader {
				/** @param array<int, array<string, PromiseDisplay>> $promises */
				public function __construct( private array &$promises ) {
				}

				public function for_order( int $order_id ): array {
					return $this->promises[ $order_id ] ?? [];
				}
			},
			$zones,
			static fn (): \DateTimeImmutable => new \DateTimeImmutable( self::TODAY . ' 09:00:00', new \DateTimeZone( 'Africa/Accra' ) )
		);
		$this->page       = new TodaysDeliveriesPage(
			new FeatureFlags(),
			$this->query,
			new ShipmentBulkStatusService( $this->repository, $this->status ),
			new CodAwaitingShipmentQuery( new CodAwaitingShipmentStore(), ( new \ReflectionClass( CodAwaitingShipmentEvaluator::class ) )->newInstanceWithoutConstructor() ),
			new AdminActionHandler( new AdminNoticeService() ),
			new DeliveryWorkQuery( new InMemoryDeliveryWorkReader( $this->repository ), $this->repository, new ShipmentWorkspaceQuery( $this->repository ) )
		);
		update_option( 'cetech_de_enable_shipment_records', 1 );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'], $GLOBALS['cetech_de_test_is_admin'], $GLOBALS['cetech_de_test_logged_in'] );
		$_POST = [];
		$_GET  = [];
		parent::tearDown();
	}

	public function test_deliveries_are_sorted_by_the_day_frozen_on_the_order(): void {
		$this->delivery( 1, promised: [ '2026-12-22', '2026-12-24' ] );
		$this->delivery( 2, promised: [ '2026-12-24', '2026-12-26' ] );
		$this->delivery( 3 );
		$this->delivery( 4, promised: [ '2026-12-26', '2026-12-27' ] );

		self::assertSame( [ 'late' => [ 1 ], 'today' => [ 2 ], 'no_day' => [ 3 ] ], $this->orders( $this->query->view( 'today' ) ) );
		self::assertSame( [ 'later' => [ 4 ] ], $this->orders( $this->query->view( 'later' ) ) );
	}

	public function test_a_delivery_out_with_the_rider_belongs_to_today_before_its_promised_day(): void {
		$this->delivery( 1, ShipmentStatus::OutForDelivery, [ '2026-12-27', '2026-12-28' ] );
		$this->delivery( 2, ShipmentStatus::OutForDelivery );

		self::assertSame( [ 'today' => [ 2, 1 ] ], array_map( static fn ( array $ids ): array => $ids, $this->orders( $this->query->view( 'today' ) ) ) );
	}

	public function test_an_estimate_changed_by_staff_has_no_fixed_day(): void {
		$this->delivery( 1, promised: [ '2026-12-20', '2026-12-21' ], eta_current: 'After the holidays' );

		self::assertSame( [ 'no_day' => [ 1 ] ], $this->orders( $this->query->view( 'today' ) ) );
	}

	public function test_pickups_and_finished_records_are_left_out(): void {
		$this->delivery( 1, ShipmentStatus::ReadyForCollection, choice: 'store_pickup' );
		$this->delivery( 2, ShipmentStatus::Cancelled );
		$this->delivery( 3, ShipmentStatus::Delivered );

		self::assertSame( 0, $this->query->view( 'today' )->count() );
	}

	public function test_delivered_today_starts_at_midnight_of_the_shop(): void {
		$this->delivery( 1, ShipmentStatus::Delivered, delivered_at: '2026-12-24 23:59:59' );
		$this->delivery( 2, ShipmentStatus::Delivered, delivered_at: '2026-12-25 00:00:00' );

		self::assertSame( [ 'done' => [ 2 ] ], $this->orders( $this->query->view( 'done' ) ) );
	}

	public function test_area_filter_keeps_all_areas_to_choose_from_and_unknown_is_its_own(): void {
		$this->delivery( 1, area: $this->tema );
		$this->delivery( 2, area: $this->accra );
		$this->delivery( 3 );
		$this->delivery( 4, area: $this->accra );

		$all = $this->query->view( 'today' );
		self::assertSame( [ 'no_day' => [ 2, 4, 3, 1 ] ], $this->orders( $all ) );
		self::assertSame( [ $this->accra => 'Accra', 0 => 'Area not known', $this->tema => 'Tema' ], $all->areas );
		self::assertSame( $all->areas, $this->query->view( 'today', $this->accra )->areas );
		self::assertSame( [ 'no_day' => [ 2, 4 ] ], $this->orders( $this->query->view( 'today', $this->accra ) ) );
		self::assertSame( [ 'no_day' => [ 3 ] ], $this->orders( $this->query->view( 'today', 0 ) ) );
	}

	public function test_items_are_read_in_one_query_for_the_whole_list(): void {
		foreach ( range( 1, 5 ) as $order ) {
			$this->delivery( $order );
		}
		$this->wpdb->sql_log = [];
		$this->query->view( 'today' );

		self::assertCount( 1, preg_grep( '/shipment_items/', $this->wpdb->sql_log ) );
	}

	public function test_page_shows_where_to_go_whom_to_call_and_what_to_collect(): void {
		$this->delivery( 1, area: $this->accra );
		$html = $this->render();

		self::assertStringContainsString( 'Ama Test<br />12 Example Road<br />Osu', $html );
		self::assertStringContainsString( 'Accra', $html );
		self::assertStringContainsString( '024 412 3456', $html );
		self::assertStringContainsString( 'href="tel:+233244123456"', $html );
		self::assertStringContainsString( 'https://wa.me/233244123456?text=', $html );
		self::assertStringContainsString( '2 × Widget', $html );
		self::assertStringContainsString( 'Customer: Blue gate', $html );
		self::assertStringContainsString( 'Not paid yet:', $html );
		self::assertStringContainsString( 'data-cetech-de-print-day', $html );
	}

	public function test_labels_are_offered_only_when_they_are_switched_on(): void {
		$shipment = $this->delivery( 1 );
		self::assertStringNotContainsString( 'data-cetech-de-labels', $this->render() );
		update_option( 'cetech_de_enable_delivery_labels', 1 );
		self::assertStringContainsString( 'name="shipments" value="' . $shipment->id . '"', $this->render() );
	}

	public function test_a_paid_order_has_nothing_to_collect(): void {
		$this->delivery( 1, order: [ 'date_paid' => new \DateTimeImmutable( '2026-12-24' ) ] );

		self::assertStringNotContainsString( 'Not paid yet', $this->render() );
	}

	public function test_customer_text_is_escaped(): void {
		$this->delivery( 1, order: [ 'customer_note' => '<script>alert(1)</script>', 'shipping_phone' => '"><img src=x>', 'shipping_address' => 'A &lt;script&gt;x' ] );
		$html = $this->render();

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringNotContainsString( '<img', $html );
	}

	public function test_buttons_use_the_first_of_two_numbers_and_leave_out_what_is_not_certain(): void {
		$this->delivery( 1, order: [ 'billing_phone' => '0244123456 / 0201234567' ] );
		$this->delivery( 2, order: [ 'billing_phone' => '0302123456 ext 4' ] );
		$this->delivery( 3, order: [ 'billing_phone' => '0302 123 456', 'shipping_country' => '', 'billing_country' => '' ] );
		$html = $this->render();

		self::assertStringContainsString( '0244123456 / 0201234567', $html );
		self::assertSame( 2, preg_match_all( '/href="tel:([^"]+)"/', $html, $calls ) );
		self::assertSame( [ '+233244123456', '0302123456' ], $calls[1] );
		self::assertSame( 1, substr_count( $html, 'https://wa.me/' ) );
	}

	public function test_a_deleted_order_does_not_break_the_page(): void {
		$this->delivery( 1 );
		$GLOBALS['cetech_de_test_wc_orders'] = [];

		self::assertStringContainsString( 'No phone number on the order', $this->render() );
	}

	public function test_orders_that_wait_for_a_shipment_are_announced(): void {
		self::assertStringNotContainsString( 'not in this list yet', $this->render() );
		update_option( CodAwaitingShipmentStore::INDEX_OPTION, [ 71, 72 ] );

		self::assertStringContainsString( '2 cash on delivery orders are not in this list yet', $this->render() );
	}

	public function test_page_needs_the_shipments_permission(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'update_shipment_status' => true ];

		$this->expectExceptionMessage( 'wp_die' );
		$this->render();
	}

	public function test_page_is_closed_while_shipment_records_are_off(): void {
		update_option( 'cetech_de_enable_shipment_records', 0 );

		$this->expectExceptionMessage( 'wp_die' );
		$this->render();
	}

	public function test_without_the_status_permission_there_is_no_bulk_form(): void {
		$this->delivery( 1 );
		self::assertStringContainsString( 'Change status', $this->render() );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_shipments' => true ];

		self::assertStringNotContainsString( 'Change status', $this->render() );
	}

	public function test_bulk_change_moves_what_may_move_and_names_the_rest(): void {
		$ready   = $this->delivery( 1, ShipmentStatus::Dispatched );
		$already = $this->delivery( 2, ShipmentStatus::OutForDelivery );
		$waiting = $this->delivery( 3 );

		$notice = $this->post( [ $ready, $already, $waiting ], 'out_for_delivery', [ 'view' => 'later', 'area' => '0' ] );

		self::assertSame( ShipmentStatus::OutForDelivery, $this->repository->findById( $ready->id )?->status );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $this->repository->findById( $waiting->id )?->status );
		self::assertSame( 'warning', $notice['type'] );
		self::assertStringContainsString( '1 delivery is now "Out for delivery".', $notice['message'] );
		self::assertStringContainsString( '1 delivery was already', $notice['message'] );
		self::assertStringContainsString( $waiting->shipment_number . ': it is "Awaiting fulfilment"', $notice['message'] );
		self::assertStringNotContainsString( $ready->shipment_number, $notice['message'] );
		self::assertStringContainsString( 'view=later', $GLOBALS['cetech_de_test_redirects'][0] );
		self::assertStringContainsString( 'area=0', $GLOBALS['cetech_de_test_redirects'][0] );
	}

	public function test_a_failed_attempt_needs_its_reason(): void {
		$shipment = $this->delivery( 1, ShipmentStatus::OutForDelivery );

		self::assertSame( 'error', $this->post( [ $shipment ], 'failed_attempt' )['type'] );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->repository->findById( $shipment->id )?->status );

		self::assertSame( 'success', $this->post( [ $shipment ], 'failed_attempt', [ 'status_reason' => 'Nobody at home' ] )['type'] );
		self::assertSame( ShipmentStatus::FailedAttempt, $this->repository->findById( $shipment->id )?->status );
	}

	public function test_cancelling_and_pickup_statuses_are_refused_in_bulk(): void {
		$shipment = $this->delivery( 1, ShipmentStatus::Processing );

		foreach ( [ 'cancelled', 'collected', 'nonsense', '' ] as $target ) {
			self::assertSame( 'error', $this->post( [ $shipment ], $target, [ 'status_reason' => 'x' ] )['type'], $target );
		}
		self::assertSame( ShipmentStatus::Processing, $this->repository->findById( $shipment->id )?->status );
	}

	public function test_more_than_the_limit_changes_nothing(): void {
		$shipments = [];
		foreach ( range( 1, ShipmentBulkStatusService::LIMIT + 1 ) as $order ) {
			$shipments[] = $this->delivery( $order );
		}

		self::assertStringContainsString( 'Nothing was changed', $this->post( $shipments, 'processing' )['message'] );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $this->repository->findById( $shipments[0]->id )?->status );
	}

	/** @return iterable<string, array{array<string, true>, string}> */
	public static function refused_posts(): iterable {
		$nonce = 'test-nonce-' . TodaysDeliveriesPage::ACTION_BULK_STATUS;
		yield 'without the status permission' => [ [ 'manage_shipments' => true ], $nonce ];
		yield 'without the shipments permission' => [ [ 'update_shipment_status' => true ], $nonce ];
		yield 'with a forged nonce' => [ [ 'manage_shipments' => true, 'update_shipment_status' => true ], 'forged' ];
	}

	/** @param array<string, true> $caps */
	#[DataProvider( 'refused_posts' )]
	public function test_bulk_change_is_refused( array $caps, string $nonce ): void {
		$shipment                       = $this->delivery( 1 );
		$GLOBALS['cetech_de_test_caps'] = $caps;

		self::assertSame( 'error', $this->post( [ $shipment ], 'processing', [ 'cetech_de_nonce' => $nonce ] )['type'] );
		self::assertSame( ShipmentStatus::AwaitingFulfilment, $this->repository->findById( $shipment->id )?->status );
	}

	public function test_shipment_page_shows_address_and_phone_but_no_address_for_a_pickup(): void {
		$delivery = $this->delivery( 1 );
		$pickup   = $this->delivery( 2, choice: 'store_pickup' );
		$page     = new ShipmentsPage( new FeatureFlags(), new ShipmentWorkspaceQuery( $this->repository ) );
		$render   = static function ( Shipment $shipment ) use ( $page ): string {
			$_GET = [ 'shipment' => (string) $shipment->id ];
			ob_start();
			$page->render();
			return (string) ob_get_clean();
		};

		self::assertStringContainsString( '12 Example Road', $render( $delivery ) );
		self::assertStringContainsString( 'https://wa.me/233244123456', $render( $delivery ) );
		self::assertStringNotContainsString( '12 Example Road', $render( $pickup ) );
		self::assertStringContainsString( 'tel:+233244123456', $render( $pickup ) );
	}

	/** @return iterable<string, array{string, string, string}> */
	public static function numbers(): iterable {
		yield 'local with zero' => [ '024 412 3456', '+233', '233244123456' ];
		yield 'local without zero' => [ '244123456', '+233', '233244123456' ];
		yield 'plus' => [ '+233 24-412-3456', '+233', '233244123456' ];
		yield 'plus and local zero' => [ '+233 (0)24 412 3456', '+233', '233244123456' ];
		yield 'double zero' => [ '00233244123456', '+233', '233244123456' ];
		yield 'code without plus' => [ '233244123456', '+233', '233244123456' ];
		yield 'other country with plus' => [ '+44 20 7946 0958', '+233', '442079460958' ];
		yield 'other country, no code known' => [ '+44 20 7946 0958', '', '442079460958' ];
		yield 'United States' => [ '(202) 555-0143', '+1', '12025550143' ];
		yield 'no country' => [ '024 412 3456', '', '' ];
		yield 'two numbers' => [ '0244123456 / 0201234567', '+233', '' ];
		yield 'extension' => [ '0302123456 ext 4', '+233', '' ];
		yield 'too short' => [ '191', '+233', '' ];
		yield 'too long' => [ '024412345602441234', '+233', '' ];
		yield 'empty' => [ '', '+233', '' ];
	}

	#[DataProvider( 'numbers' )]
	public function test_phone_numbers_get_their_country_code( string $phone, string $code, string $expected ): void {
		self::assertSame( $expected, DeliveryContact::international_digits( $phone, $code ) );
	}

	/**
	 * @param array{0: string, 1: string}|null $promised
	 * @param array<string, mixed>             $order    Order fields that differ.
	 */
	private function delivery( int $order_id, ShipmentStatus $status = ShipmentStatus::AwaitingFulfilment, ?array $promised = null, ?string $eta_current = null, string $choice = 'delivery', ?int $area = null, ?string $delivered_at = null, array $order = [] ): Shipment {
		$shipment = $this->repository->create(
			Shipment::create(
				order_id: $order_id,
				delivery_group_id: 'g1',
				status: $status,
				fulfilment_choice: $choice,
				destination_zone_id: $area,
				currency_code: 'GHS',
				eta_original: '1-2 days',
				eta_current: $eta_current,
				delivered_at: $delivered_at,
				shipment_number: $order_id . '-D1'
			)
		);
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( $shipment->id, $order_id, 500 + $order_id, 2, 10, null, 'Widget' ) ] );

		if ( null !== $promised ) {
			$this->promises[ $order_id ] = [ 'g1' => PromiseDisplay::window( $promised[0], $promised[1], 'Africa/Accra', 'rule:1' ) ];
		}

		$GLOBALS['cetech_de_test_wc_orders'][ $order_id ] = new WC_Order(
			$order + [
				'id'                => $order_id,
				'billing_full_name' => 'Ama Test',
				'shipping_address'  => 'Ama Test<br/>12 Example Road<br/>Osu',
				'shipping_country'  => 'GH',
				'billing_country'   => 'GH',
				'billing_phone'     => '024 412 3456',
				'customer_note'     => 'Blue gate',
				'total'             => '250.00',
			]
		);

		return $shipment;
	}

	/** @return array<string, list<int>> */
	private function orders( DayDeliveries $day ): array {
		return array_map( static fn ( array $rows ): array => array_map( static fn ( object $row ): int => $row->shipment->order_id, $rows ), $day->groups );
	}

	private function render(): string {
		ob_start();
		try {
			$this->page->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * @param list<Shipment>        $shipments
	 * @param array<string, string> $fields
	 *
	 * @return array{type: string, message: string}
	 */
	private function post( array $shipments, string $target, array $fields = [] ): array {
		$GLOBALS['cetech_de_test_transients'] = [];
		$_POST = $fields + [
			'cetech_de_action' => TodaysDeliveriesPage::ACTION_BULK_STATUS,
			'cetech_de_nonce'  => 'test-nonce-' . TodaysDeliveriesPage::ACTION_BULK_STATUS,
			'shipment_ids'     => array_map( static fn ( Shipment $shipment ): string => (string) $shipment->id, $shipments ),
			'target_status'    => $target,
		];

		try {
			$this->page->handle_actions();
			self::fail( 'The change should end in a redirect.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'cetech_de_test_redirect', $exception->getMessage() );
		}

		$notice = get_transient( ( new \ReflectionClassConstant( AdminNoticeService::class, 'TRANSIENT_PREFIX' ) )->getValue() . '9' );
		self::assertIsArray( $notice );

		return $notice;
	}
}
