<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotIntegrity;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\ShipmentEtaService;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusEmailContent;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Email\Status\OutForDeliveryEmail;
use CetechDeliveryEngine\Presentation\Email\Status\ShipmentStatusEmail;
use CetechDeliveryEngine\Presentation\Frontend\CustomerShipmentRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A delivery that ends at a bus or parcel station speaks of the station, to staff and to the customer.
 * Every other delivery reads as before.
 */
final class StationDeliveryTest extends TestCase {

	private const STATION = 31;

	private const GLOBALS = [ 'cetech_de_test_options', 'cetech_de_test_caps', 'cetech_de_test_actions', 'cetech_de_test_wc_orders', 'cetech_de_test_sent_emails', 'cetech_de_test_transients', 'cetech_de_test_redirects', 'cetech_de_test_is_admin', 'cetech_de_test_logged_in', 'cetech_de_test_user_id', 'cetech_de_test_is_view_order' ];

	/** @var array<string, mixed> */
	private array $saved = [];

	private WpdbShipmentRepository $repository;

	private ShipmentStatusService $status;

	protected function setUp(): void {
		parent::setUp();
		foreach ( self::GLOBALS as $name ) {
			$this->saved[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]     = [];
		}
		$GLOBALS['cetech_de_test_options']       = [ 'cetech_de_enable_shipment_records' => 1, StationDeliveryOptions::OPTION => [ self::STATION ] ];
		$GLOBALS['cetech_de_test_caps']          = [ '*' => true, 'view_order' => true ];
		$GLOBALS['cetech_de_test_is_admin']      = true;
		$GLOBALS['cetech_de_test_logged_in']     = true;
		$GLOBALS['cetech_de_test_is_view_order'] = true;
		$GLOBALS['cetech_de_test_user_id']       = 9;
		$_POST = $_GET = $_REQUEST = [];

		$this->repository = ShipmentCreationFixtures::repository();
		$this->status     = new ShipmentStatusService( $this->repository, new ShipmentOperationsIssueStore() );
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		$_POST = $_GET = $_REQUEST = [];
		parent::tearDown();
	}

	private function shipment( ShipmentStatus $status, int $option = self::STATION, string $note = 'Kumasi, Asafo station', string $choice = 'delivery' ): Shipment {
		$GLOBALS['cetech_de_test_wc_orders'][71] = new \WC_Order( [ 'id' => 71, 'order_number' => '71', 'status' => 'processing', 'billing_first_name' => 'Ama', 'billing_email' => 'ama@example.test', 'billing_phone' => '0244123456', 'shipping_address' => '1 Example Road', 'customer_note' => $note ] );
		$shipment = $this->repository->create( Shipment::create( 71, 'g', $status, fulfilment_choice: $choice, delivery_offer_id: $option, delivery_offer_public_label: 'Bus station', eta_original: 'Monday to Saturday', shipment_number: '71-D1' ) );
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( $shipment->id, 71, 701, 1, 10, null, 'Widget' ) ] );

		return $shipment;
	}

	private function page(): ShipmentsPage {
		return new ShipmentsPage( new FeatureFlags(), new ShipmentWorkspaceQuery( $this->repository ), new AdminActionHandler( new AdminNoticeService() ), null, $this->status, eta: new ShipmentEtaService( $this->repository ) );
	}

	private function staff( Shipment $shipment ): string {
		$_GET = $_REQUEST = [ 'shipment' => (string) $shipment->id ];
		ob_start();
		$this->page()->render();

		return (string) ob_get_clean();
	}

	private function customer( bool $steps = false ): string {
		$query    = new CustomerShipmentQuery( new FeatureFlags(), $this->repository );
		$renderer = new CustomerShipmentRenderer( new FeatureFlags(), new Requirements(), $query );
		ob_start();
		$renderer->render_cards( $query->cards_for_order( $GLOBALS['cetech_de_test_wc_orders'][71], $steps ) );

		return (string) ob_get_clean();
	}

	private function eta( Shipment $shipment, string $date, string $text ): string {
		$action = ShipmentsPage::ACTION_UPDATE_ETA;
		$_POST  = $_REQUEST = [ 'cetech_de_action' => $action, 'cetech_de_nonce' => 'test-nonce-' . $action, 'shipment_id' => (string) $shipment->id, 'eta_date' => $date, 'eta_current' => $text, 'eta_reason' => 'Holiday' ];
		try {
			$this->page()->handle_actions();
			self::fail( 'A handled action redirects.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'cetech_de_test_redirect', $exception->getMessage() );
		}
		$_POST = $_REQUEST = [];

		return (string) json_encode( $GLOBALS['cetech_de_test_transients'] );
	}

	/** @return iterable<string, array{ShipmentStatus, list<string>, list<string>}> */
	public static function station_words(): iterable {
		yield 'left the shop' => [ ShipmentStatus::Dispatched, [ 'Record when the station has the parcel', 'The station has the parcel', 'on the way to the station', 'Deliver through the station', 'Estimated arrival at the station' ], [ 'rider is on the way', 'Out for delivery', 'It is with a courier' ] ];
		yield 'at the station' => [ ShipmentStatus::InTransit, [ 'With the station', 'The station has the goods', 'The customer has the goods' ], [ 'rider is on the way', 'courier or bus station' ] ];
		yield 'recorded as out for delivery' => [ ShipmentStatus::OutForDelivery, [ 'On the way to the station', 'The parcel is on the way to the station' ], [ 'A rider is on the way to the customer', 'The rider has the goods' ] ];
	}

	/**
	 * @param list<string> $shown
	 * @param list<string> $hidden
	 */
	#[DataProvider( 'station_words' )]
	public function test_staff_read_about_the_station( ShipmentStatus $status, array $shown, array $hidden ): void {
		$html = $this->staff( $this->shipment( $status ) );
		// The correction list holds every recorded status by its own name.
		$html = (string) preg_replace( '#<option.*?</option>#s', '', $html );

		foreach ( $shown as $text ) {
			self::assertStringContainsString( $text, $html );
		}
		foreach ( $hidden as $text ) {
			self::assertStringNotContainsString( $text, $html );
		}
	}

	public function test_the_station_comes_after_the_shop_and_every_other_delivery_stays_as_it_was(): void {
		$station = DeliveryJourney::of( $this->shipment( ShipmentStatus::Dispatched ) );
		self::assertSame( ShipmentStatus::InTransit, $station->next_status() );
		self::assertFalse( $station->offers( ShipmentStatus::OutForDelivery ) );
		self::assertSame( ShipmentStatus::InTransit, DeliveryJourney::status_at( DeliveryJourney::DELIVER, $station->station ) );

		update_option( StationDeliveryOptions::OPTION, [] );
		$home = DeliveryJourney::of( $this->shipment( ShipmentStatus::Dispatched ) );
		self::assertSame( ShipmentStatus::OutForDelivery, $home->next_status() );
		self::assertTrue( $home->offers( ShipmentStatus::InTransit ) );
		self::assertSame( ShipmentStatus::OutForDelivery, DeliveryJourney::status_at( DeliveryJourney::DELIVER ) );
	}

	public function test_a_pickup_never_ends_at_a_station(): void {
		self::assertFalse( StationDeliveryOptions::serves( $this->shipment( ShipmentStatus::ReadyForCollection, choice: 'store_pickup' ) ) );
	}

	public function test_the_customer_reads_about_the_station(): void {
		$shipment = $this->shipment( ShipmentStatus::OutForDelivery );
		$html     = $this->customer();
		self::assertStringContainsString( 'Estimated arrival at the station', $html );
		self::assertStringContainsString( 'Your items are on the way to the station.', $html );
		foreach ( [ 'your address', 'Out for delivery', 'on the way to you' ] as $text ) {
			self::assertStringNotContainsString( $text, $html );
		}

		$this->status->change( $shipment->id, ShipmentStatus::Delivered, ShipmentStatusChangeRequest::staff_normal( '', 9 ) );
		self::assertStringContainsString( 'Delivered', $this->customer( true ) );

		update_option( StationDeliveryOptions::OPTION, [ self::STATION + 1 ] );
		self::assertStringContainsString( 'Estimated delivery to your address', $this->customer() );
	}

	public function test_the_email_speaks_of_the_station_only_for_a_station(): void {
		new OutForDeliveryEmail( new ShipmentStatusEmailContent( $this->repository, new CustomerOrderDeliverySummaryBuilder( new OrderDeliverySnapshotReader(), new OrderDeliverySnapshotIntegrity() ), new CashOnDeliveryGateways() ) );
		do_action( ShipmentStatusEmail::NOTIFICATION, $this->shipment( ShipmentStatus::OutForDelivery )->id, 'out_for_delivery' );
		update_option( StationDeliveryOptions::OPTION, [] );
		do_action( ShipmentStatusEmail::NOTIFICATION, 1, 'out_for_delivery' );

		self::assertSame( [ 'Your order 71 is on the way to the station', 'Your order 71 is out for delivery' ], array_column( $GLOBALS['cetech_de_test_sent_emails'], 'subject' ) );
	}

	public function test_staff_see_the_station_the_customer_wrote_or_that_none_is_there(): void {
		$html = $this->staff( $this->shipment( ShipmentStatus::AwaitingFulfilment ) );
		self::assertStringContainsString( 'Station, as the customer wrote it', $html );
		self::assertStringContainsString( 'Kumasi, Asafo station', $html );
		self::assertStringNotContainsString( 'did not write which station', $html );

		$GLOBALS['cetech_de_test_wc_orders'] = [];
		$this->repository                    = ShipmentCreationFixtures::repository();
		$html = $this->staff( $this->shipment( ShipmentStatus::AwaitingFulfilment, note: '' ) );
		self::assertStringContainsString( 'The customer did not write which station.', $html );
		self::assertStringContainsString( 'Nothing written. Call the customer and ask which station.', $html );
	}

	public function test_a_picked_date_reaches_the_customer_as_a_day_with_its_date(): void {
		$shipment = $this->shipment( ShipmentStatus::Dispatched );
		$this->eta( $shipment, '2026-12-28', 'Monday' );

		self::assertSame( 'Monday 28 December 2026', $this->repository->findById( $shipment->id )?->eta_current );
		self::assertSame( 'Monday to Saturday', $this->repository->findById( $shipment->id )?->eta_original );
		self::assertStringContainsString( 'Monday 28 December 2026', $this->customer() );
	}

	public function test_a_day_without_a_date_is_saved_with_a_warning_and_a_wrong_date_is_not_saved(): void {
		$shipment = $this->shipment( ShipmentStatus::Dispatched );
		self::assertStringContainsString( 'without a date', $this->eta( $shipment, '', 'Monday' ) );
		self::assertSame( 'Monday', $this->repository->findById( $shipment->id )?->eta_current );

		$GLOBALS['cetech_de_test_transients'] = [];
		self::assertStringContainsString( 'That date is not valid', $this->eta( $shipment, '2026-02-31', '' ) );
		self::assertSame( 'Monday', $this->repository->findById( $shipment->id )?->eta_current );

		$GLOBALS['cetech_de_test_transients'] = [];
		self::assertStringNotContainsString( 'without a date', $this->eta( $shipment, '', '28 to 30 December' ) );
	}
}
