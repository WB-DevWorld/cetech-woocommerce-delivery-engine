<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Shipment\DeliveryJourney;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkRow;
use CetechDeliveryEngine\Application\Shipment\OrderFinder;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusTransitionPolicy;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\DeliveryTaskText;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Admin\StaffReturn;
use CetechDeliveryEngine\Tests\Support\InMemoryDeliveryWorkReader;
use PHPUnit\Framework\TestCase;

/**
 * Staff always see where an order is, what to do now, what comes next and how to go back.
 */
final class DeliveryWorkTest extends TestCase {

	private WpdbShipmentRepository $repository;

	private ShipmentStatusService $status;

	private DeliveryWorkQuery $work;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']    = [ 'cetech_de_enable_shipment_records' => 1 ];
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_shipments' => true, 'update_shipment_status' => true ];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = 9;
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_redirects']  = [];
		$_POST = $_GET = $_REQUEST = [];

		$this->repository = ShipmentCreationFixtures::repository();
		$this->status     = new ShipmentStatusService( $this->repository, new ShipmentOperationsIssueStore() );
		$this->work       = new DeliveryWorkQuery( new InMemoryDeliveryWorkReader( $this->repository ), $this->repository, new ShipmentWorkspaceQuery( $this->repository ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_is_admin'], $GLOBALS['cetech_de_test_logged_in'] );
		$_POST = $_GET = $_REQUEST = [];
		parent::tearDown();
	}

	private function delivery( int $order, ShipmentStatus $status = ShipmentStatus::AwaitingFulfilment ): Shipment {
		$shipment = $this->repository->create( Shipment::create( $order, 'g-' . $order, $status, delivery_offer_public_label: 'Standard', shipment_number: $order . '-D1' ) );
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( $shipment->id, $order, 501, 1, 2, null, 'Blanket' ) ] );

		return $shipment;
	}

	private function pickup( int $order, ShipmentStatus $status = ShipmentStatus::AwaitingFulfilment ): Shipment {
		return $this->repository->create( Shipment::create( $order, 'p-' . $order, status: $status, fulfilment_choice: 'store_pickup', shipment_number: $order . '-P1' ) );
	}

	private function now( int $id ): DeliveryJourney {
		$shipment = $this->repository->findById( $id );
		self::assertInstanceOf( Shipment::class, $shipment );

		return DeliveryJourney::from_history( $shipment, $this->repository->findEvents( $id ) );
	}

	private function move( int $id, ShipmentStatus $to, string $reason = '' ): void {
		$result = $this->status->change( $id, $to, ShipmentStatusChangeRequest::staff_normal( $reason, 9 ) );
		self::assertTrue( $result->ok, $result->message );
	}

	private function page(): ShipmentsPage {
		return new ShipmentsPage( new FeatureFlags(), new ShipmentWorkspaceQuery( $this->repository ), new AdminActionHandler( new AdminNoticeService() ), null, $this->status, work: $this->work );
	}

	private function html( int $id, array $query = [] ): string {
		$_GET = $_REQUEST = [ 'shipment' => (string) $id ] + $query;
		ob_start();
		$this->page()->render();

		return (string) ob_get_clean();
	}

	/** @param array<string, string> $fields */
	private function post( string $action, int $id, array $fields = [] ): void {
		$_POST = $_REQUEST = $fields + [ 'cetech_de_action' => $action, 'cetech_de_nonce' => 'test-nonce-' . $action, 'shipment_id' => (string) $id ];
		try {
			$this->page()->handle_actions();
			self::fail( 'A handled action redirects.' );
		} catch ( \RuntimeException $exception ) {
			self::assertSame( 'cetech_de_test_redirect', $exception->getMessage() );
		}
		$_POST = $_REQUEST = [];
	}

	public function test_a_delivery_goes_through_four_steps_and_each_has_one_next_action(): void {
		$id = $this->delivery( 10 )->id;
		self::assertSame( [ 'check', 1, 'new' ], [ $this->now( $id )->step, $this->now( $id )->number(), $this->now( $id )->stage ] );
		self::assertSame( ShipmentStatus::Processing, $this->now( $id )->next_status() );

		$this->move( $id, ShipmentStatus::Processing );
		self::assertSame( [ 'pack', 'pack', null ], [ $this->now( $id )->step, $this->now( $id )->stage, $this->now( $id )->next_status() ] );

		self::assertTrue( $this->status->record_packed( $id, true, 9 )->ok );
		self::assertSame( [ 'send', 'send', ShipmentStatus::Dispatched ], [ $this->now( $id )->step, $this->now( $id )->stage, $this->now( $id )->next_status() ] );

		$this->move( $id, ShipmentStatus::Dispatched );
		self::assertSame( [ 'deliver', 'road' ], [ $this->now( $id )->step, $this->now( $id )->stage ] );
		self::assertFalse( $this->now( $id )->is_waiting() );

		$this->move( $id, ShipmentStatus::OutForDelivery );
		self::assertTrue( $this->now( $id )->is_waiting() );

		$this->move( $id, ShipmentStatus::Delivered );
		self::assertTrue( $this->now( $id )->is_finished() );
		self::assertTrue( $this->now( $id )->is_done( 'deliver' ) );
	}

	public function test_a_pickup_has_three_steps_and_is_never_packed_for_sending(): void {
		$id = $this->pickup( 11, ShipmentStatus::Processing )->id;
		self::assertSame( [ 'check', 'prepare', 'collect' ], $this->now( $id )->steps() );
		self::assertSame( ShipmentStatus::ReadyForCollection, $this->now( $id )->next_status() );
		self::assertFalse( $this->status->record_packed( $id, true, 9 )->ok );
	}

	public function test_the_next_action_is_always_one_the_status_rules_allow(): void {
		foreach ( ShipmentStatus::cases() as $status ) {
			foreach ( [ '', 'store_pickup' ] as $choice ) {
				if ( [] === ShipmentStatusTransitionPolicy::normal_targets( $status, $choice ) ) {
					continue;
				}
				$shipment = Shipment::create( 1, 'g', $status, fulfilment_choice: $choice, shipment_number: '1-D1' );
				$next     = DeliveryJourney::of( $shipment, true )->next_status();
				if ( null !== $next ) {
					self::assertContains( $next, ShipmentStatusTransitionPolicy::normal_targets( $status, $choice ), $status->value . ' ' . $choice );
				}
			}
		}
	}

	public function test_a_pickup_with_a_delivery_status_is_sent_to_the_correction_and_gets_no_false_button(): void {
		$html = $this->html( $this->pickup( 14, ShipmentStatus::Dispatched )->id );
		self::assertStringContainsString( 'This status does not fit a pickup.', $html );
		self::assertStringContainsString( 'cetech-de-correct-status', $html );
		self::assertStringNotContainsString( 'The goods are packed', $html );
	}

	public function test_packing_is_recorded_once_and_forgotten_when_the_goods_come_back(): void {
		$id = $this->delivery( 12, ShipmentStatus::Processing )->id;
		$this->status->record_packed( $id, true, 9 );
		$events = count( $this->repository->findEvents( $id ) );
		self::assertTrue( $this->status->record_packed( $id, true, 9 )->ok );
		self::assertCount( $events, $this->repository->findEvents( $id ) );

		$this->move( $id, ShipmentStatus::Dispatched );
		self::assertFalse( $this->status->record_packed( $id, true, 9 )->ok );
		$this->move( $id, ShipmentStatus::OutForDelivery );
		$this->move( $id, ShipmentStatus::FailedAttempt, 'Nobody home' );
		$this->move( $id, ShipmentStatus::ReturnedToStore, 'Brought back' );
		$this->move( $id, ShipmentStatus::Processing );
		self::assertSame( 'pack', $this->now( $id )->step );
	}

	public function test_a_delay_continues_where_it_stopped(): void {
		$id = $this->delivery( 13, ShipmentStatus::Dispatched )->id;
		$this->move( $id, ShipmentStatus::Delayed, 'Car broke' );
		$shipment = $this->repository->findById( $id );
		$before   = DeliveryJourney::before_delay( $shipment, $this->repository->findEvents( $id ) );
		self::assertSame( ShipmentStatus::Dispatched, $before );
		self::assertSame( [ 'deliver', 'problem', ShipmentStatus::Dispatched ], [ $this->now( $id )->step, $this->now( $id )->stage, $this->now( $id )->next_status( $before ) ] );
	}

	public function test_the_list_puts_problems_first_then_the_oldest_and_offers_another_order(): void {
		$old     = $this->delivery( 20 )->id;
		$new     = $this->delivery( 21 )->id;
		$problem = $this->delivery( 22, ShipmentStatus::FailedAttempt )->id;
		$this->delivery( 23, ShipmentStatus::Delivered );

		$rows = $this->work->page( DeliveryJourney::OPEN_STAGES, 1 );
		self::assertSame( [ $problem, $old, $new ], array_map( static fn ( DeliveryWorkRow $row ): int => $row->shipment->id, $rows ) );
		self::assertSame( 2, $this->work->counts()['new'] );
		self::assertSame( 1, $this->work->counts()['problem'] );
		self::assertSame( $new, $this->work->next( [ 'new' ], $old )?->shipment->id );
		self::assertNull( $this->work->next( [ 'problem' ], $problem ) );
		self::assertSame( 'Blanket', $rows[1]->items[0]->product_name_snapshot );
	}

	public function test_an_order_is_found_by_its_number_however_it_is_typed_and_by_its_customer(): void {
		$this->delivery( 54492 );
		$this->delivery( 700, ShipmentStatus::Delivered );
		$asked  = [];
		$finder = new OrderFinder(
			static function ( string $term ) use ( &$asked ): array {
				$asked[] = $term;

				return in_array( $term, [ 'Ama Mensah', '244000011' ], true ) ? [ 700, 701 ] : [];
			}
		);
		$work   = new DeliveryWorkQuery( new InMemoryDeliveryWorkReader( $this->repository ), $this->repository, new ShipmentWorkspaceQuery( $this->repository ), $finder );
		$found  = static fn ( string $typed ): array => array_map( static fn ( DeliveryWorkRow $row ): int => $row->shipment->order_id, $work->search( OrderFinder::clean( $typed ), 1 )['rows'] );

		foreach ( [ '54492', '#54492', 'Order 54492', 'order #54492', 'Commande 54492', '54492-D1', 'Order 54492-D1' ] as $typed ) {
			self::assertSame( [ 54492 ], $found( $typed ), $typed );
		}
		self::assertSame( [], $asked, 'An order number is not looked up among the customers.' );

		foreach ( [ 'Ama Mensah', '0244000011', '+233 24 400 0011' ] as $typed ) {
			self::assertSame( [ 700 ], $found( $typed ), $typed );
		}
		self::assertSame( [ 700, 701 ], $work->search( 'Ama Mensah', 1 )['order_ids'], 'An order that has no shipment yet is known too.' );
		self::assertSame( [], $found( 'Nobody' ) );
		self::assertSame( 'Order of Ama', OrderFinder::clean( ' Order of Ama ' ) );
	}

	public function test_a_shop_with_its_own_order_numbers_is_searched_by_them(): void {
		$this->delivery( 81 );
		$GLOBALS['cetech_de_test_filters']['woocommerce_shortcode_order_tracking_order_id'] = [ static fn ( $number ) => '2026005' === (string) $number ? 81 : $number ];

		try {
			self::assertSame( [ 81 ], ( new OrderFinder( static fn (): array => [] ) )->ids( '2026005' ) );
		} finally {
			unset( $GLOBALS['cetech_de_test_filters']['woocommerce_shortcode_order_tracking_order_id'] );
		}
	}

	public function test_the_page_says_where_what_who_and_how_to_go_back_and_looking_changes_nothing(): void {
		$id     = $this->delivery( 30, ShipmentStatus::Processing )->id;
		$events = count( $this->repository->findEvents( $id ) );
		$html   = $this->html( $id, [ StaffReturn::PARAM => 'work?stage=pack' ] );

		self::assertStringContainsString( 'Step 2 of 4', $html );
		self::assertStringContainsString( 'aria-current="step"', $html );
		self::assertStringContainsString( 'Who has it now', $html );
		self::assertStringContainsString( 'Back to Delivery Work', $html );
		self::assertStringContainsString( 'stage=pack', $html );
		preg_match_all( '/<[^>]*button-primary[^>]*>[^<]*/', $html, $primary );
		self::assertCount( 1, $primary[0], implode( "\n", $primary[0] ) );
		self::assertCount( $events, $this->repository->findEvents( $id ) );

		$looking = $this->html( $id, [ 'step' => 'check' ] );
		self::assertStringContainsString( 'only looking', $looking );
		self::assertCount( $events, $this->repository->findEvents( $id ) );
	}

	public function test_whoever_packs_sees_what_was_refunded_or_added_after_the_shipment_was_made(): void {
		$shipment = $this->repository->create( Shipment::create( 31, 'g-31', ShipmentStatus::AwaitingFulfilment, delivery_offer_public_label: 'Standard', shipment_number: '31-D1' ) );
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( $shipment->id, 31, 501, 3, 2, null, 'Tape' ) ] );
		$tape = new \WC_Order_Item_Product( [ 'id' => 501, 'name' => 'Tape', 'quantity' => 3 ] );

		$order = $GLOBALS['cetech_de_test_wc_orders'][31] = new \WC_Order( [ 'id' => 31, 'status' => 'processing', 'items' => [ $tape ] ] );
		self::assertStringNotContainsString( 'The order has changed', $this->html( $shipment->id ) );

		$order->set_refunded_qty( 501, -2 );
		$html = $this->html( $shipment->id );
		self::assertStringContainsString( 'The order has changed', $html );
		self::assertStringContainsString( '<strong>1 ×</strong> Tape', $html );
		self::assertStringContainsString( '(was 3)', $html );
		self::assertStringNotContainsString( 'on none of its shipments', $html );

		$GLOBALS['cetech_de_test_wc_orders'][31] = new \WC_Order( [ 'id' => 31, 'status' => 'processing', 'items' => [ $tape, new \WC_Order_Item_Product( [ 'id' => 502, 'name' => 'Drill', 'quantity' => 2 ] ) ] ] );
		self::assertStringContainsString( 'on none of its shipments: 2 × Drill', $this->html( $shipment->id ) );
		$GLOBALS['cetech_de_test_wc_orders'] = [];
	}

	public function test_somebody_who_may_only_look_gets_no_button_and_no_turn(): void {
		$GLOBALS['cetech_de_test_caps']['update_shipment_status'] = false;
		$html = $this->html( $this->delivery( 31 )->id );
		self::assertStringContainsString( 'You can look at this order.', $html );
		self::assertStringNotContainsString( 'It is your turn', $html );
		self::assertStringNotContainsString( 'The order is right', $html );
	}

	public function test_packed_needs_the_permission_and_a_valid_form(): void {
		$id = $this->delivery( 32, ShipmentStatus::Processing )->id;
		$this->post( ShipmentsPage::ACTION_PACKED, $id, [ 'cetech_de_nonce' => 'forged' ] );
		self::assertSame( 'pack', $this->now( $id )->step );

		$GLOBALS['cetech_de_test_caps']['update_shipment_status'] = false;
		$this->post( ShipmentsPage::ACTION_PACKED, $id );
		self::assertSame( 'pack', $this->now( $id )->step );
	}

	public function test_packed_from_the_page_opens_the_next_step_and_keeps_the_list(): void {
		$id = $this->delivery( 33, ShipmentStatus::Processing )->id;
		$this->post( ShipmentsPage::ACTION_PACKED, $id, [ 'packed' => '1', StaffReturn::PARAM => 'work?stage=pack' ] );
		self::assertSame( 'send', $this->now( $id )->step );
		$to = (string) ( is_array( end( $GLOBALS['cetech_de_test_redirects'] ) ) ? implode( ' ', end( $GLOBALS['cetech_de_test_redirects'] ) ) : end( $GLOBALS['cetech_de_test_redirects'] ) );
		self::assertStringContainsString( 'shipment=' . $id, $to );
		self::assertStringContainsString( StaffReturn::PARAM . '=', $to );
	}

	public function test_going_back_a_step_needs_a_reason_after_the_goods_left_and_none_while_packing(): void {
		$id = $this->delivery( 34, ShipmentStatus::Dispatched )->id;
		$this->post( ShipmentsPage::ACTION_RETURN_TO_STEP, $id, [ 'step' => 'send', 'expected_status' => 'dispatched' ] );
		self::assertSame( ShipmentStatus::Dispatched, $this->repository->findById( $id )?->status );

		$this->post( ShipmentsPage::ACTION_RETURN_TO_STEP, $id, [ 'step' => 'send', 'expected_status' => 'dispatched', 'status_reason' => 'Rider came back' ] );
		self::assertSame( ShipmentStatus::Processing, $this->repository->findById( $id )?->status );
		self::assertSame( 'send', $this->now( $id )->step );
	}

	public function test_the_way_back_keeps_filters_and_ignores_what_it_does_not_know(): void {
		$_REQUEST[ StaffReturn::PARAM ] = 'today?view=later&area=3&evil=https://example.org';
		$back = StaffReturn::from_request();
		self::assertSame( [ 'view' => 'later', 'area' => '3' ], $back->filters );
		self::assertStringContainsString( 'view=later', $back->url( 7 ) );
		self::assertStringEndsWith( '#cetech-de-row-7', $back->url( 7 ) );
		self::assertSame( "Back to Today's Deliveries", $back->label() );

		$_REQUEST[ StaffReturn::PARAM ] = 'https://example.org/';
		self::assertSame( StaffReturn::WORK, StaffReturn::from_request()->place );
		$_REQUEST[ StaffReturn::PARAM ] = [ 'x' ];
		self::assertSame( StaffReturn::WORK, StaffReturn::from_request()->place );
	}

	public function test_every_state_has_its_own_plain_words(): void {
		foreach ( ShipmentStatus::cases() as $status ) {
			foreach ( [ '', 'store_pickup' ] as $choice ) {
				$journey = DeliveryJourney::of( Shipment::create( 1, 'g', $status, fulfilment_choice: $choice, shipment_number: '1-D1' ) );
				foreach ( [ DeliveryTaskText::title( $journey ), DeliveryTaskText::instruction( $journey ), DeliveryTaskText::holder( $journey ), DeliveryTaskText::holder( $journey, 'Kofi', false ), DeliveryTaskText::open_button( $journey ), DeliveryTaskText::position( $journey ) ] as $text ) {
					self::assertNotSame( '', $text );
					self::assertStringNotContainsStringIgnoringCase( 'shipment', $text );
				}
			}
		}
	}
}
