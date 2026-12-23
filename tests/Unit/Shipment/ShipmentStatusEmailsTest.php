<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Shipment;

use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotIntegrity;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusChangeRequest;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusEmailContent;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Presentation\Email\Status\ShipmentStatusEmail;
use CetechDeliveryEngine\Presentation\Email\Status\ShipmentStatusEmails;
use PHPUnit\Framework\TestCase;

final class ShipmentStatusEmailsTest extends TestCase {

	private const EMAIL_GLOBALS = [
		'cetech_de_test_options',
		'cetech_de_test_actions',
		'cetech_de_test_filters',
		'cetech_de_test_wc_orders',
		'cetech_de_test_sent_emails',
		'cetech_de_test_disabled_emails',
	];

	/** @var array<string, mixed> */
	private array $saved_globals = [];

	private WpdbShipmentRepository $repository;

	private ShipmentStatusService $status;

	private ShipmentStatusEmailContent $content;

	protected function setUp(): void {
		parent::setUp();

		foreach ( self::EMAIL_GLOBALS as $name ) {
			$this->saved_globals[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]             = [];
		}

		$this->repository = ShipmentCreationFixtures::repository();
		$this->status     = new ShipmentStatusService( $this->repository, new ShipmentOperationsIssueStore() );
		$this->content    = new ShipmentStatusEmailContent(
			$this->repository,
			new CustomerOrderDeliverySummaryBuilder( new OrderDeliverySnapshotReader(), new OrderDeliverySnapshotIntegrity() ),
			new CashOnDeliveryGateways()
		);

		$emails = new ShipmentStatusEmails( new FeatureFlags(), new Requirements(), $this->content );
		self::assertCount( 6, $emails->add_emails( [] ) );
		self::assertSame( [ 'other', ShipmentStatusService::STATUS_RECORDED_ACTION ], $emails->add_action_name( [ 'other' ] ) );

		// WooCommerce's mailer turns the action into its "_notification" twin.
		add_action(
			ShipmentStatusService::STATUS_RECORDED_ACTION,
			static fn ( int $id, string $status ) => do_action( ShipmentStatusEmail::NOTIFICATION, $id, $status ),
			10,
			2
		);
	}

	protected function tearDown(): void {
		foreach ( $this->saved_globals as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}

		parent::tearDown();
	}

	public function test_nothing_is_added_while_the_switch_is_off(): void {
		$GLOBALS['cetech_de_test_filters'] = [];
		$flags                             = new FeatureFlags();
		$flags->set( 'enable_shipment_records', true );

		( new ShipmentStatusEmails( $flags, new Requirements(), $this->content ) )->register();

		self::assertSame( [], $GLOBALS['cetech_de_test_filters'] );
	}

	public function test_each_recorded_status_sends_its_own_email_once(): void {
		$shipment = $this->shipment( 5001, ShipmentStatus::Processing );

		foreach ( [
			[ ShipmentStatus::Dispatched, '', 'Your order 5001 has left our store' ],
			[ ShipmentStatus::InTransit, '', null ],
			[ ShipmentStatus::OutForDelivery, '', 'Your order 5001 is out for delivery' ],
			[ ShipmentStatus::FailedAttempt, 'Dog at the gate', 'We couldn’t deliver your order 5001' ],
			[ ShipmentStatus::Delayed, 'Rider is ill', 'Your order 5001 is delayed' ],
			[ ShipmentStatus::Delivered, 'Handed over', 'Your order 5001 was delivered' ],
		] as [ $to, $reason, $subject ] ) {
			$GLOBALS['cetech_de_test_sent_emails'] = [];
			self::assertTrue( $this->status->change( $shipment->id, $to, ShipmentStatusChangeRequest::staff_normal( $reason, 9 ) )->ok, $to->value );

			$sent = $GLOBALS['cetech_de_test_sent_emails'];
			self::assertSame( null === $subject ? [] : [ $subject ], array_column( $sent, 'subject' ), $to->value );

			if ( null !== $subject ) {
				self::assertSame( 'ama@example.test', $sent[0]['to'] );
				self::assertStringContainsString( 'Hi Ama,', $sent[0]['message'] );
				self::assertStringContainsString( 'Widget × 2', $sent[0]['message'] );
				self::assertTrue( '' === $reason || ! str_contains( $sent[0]['message'], $reason ), 'The internal reason stays private.' );
			}
		}
	}

	public function test_corrections_refusals_and_switched_off_emails_send_nothing(): void {
		$shipment = $this->shipment( 5002, ShipmentStatus::Processing );

		self::assertTrue( $this->status->change( $shipment->id, ShipmentStatus::Delivered, ShipmentStatusChangeRequest::staff_correction( 'Wrong record', 9 ) )->ok );
		self::assertFalse( $this->status->change( $shipment->id, ShipmentStatus::Dispatched, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->ok );

		$GLOBALS['cetech_de_test_disabled_emails'] = [ 'cetech_de_shipment_dispatched' ];
		$other                                     = $this->shipment( 5003, ShipmentStatus::Processing );
		self::assertTrue( $this->status->change( $other->id, ShipmentStatus::Dispatched, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->ok );

		self::assertSame( [], $GLOBALS['cetech_de_test_sent_emails'] );
	}

	public function test_a_late_email_is_dropped_when_the_record_moved_on(): void {
		$shipment = $this->shipment( 5004, ShipmentStatus::Delivered );

		do_action( ShipmentStatusEmail::NOTIFICATION, $shipment->id, 'out_for_delivery' );

		self::assertSame( [], $GLOBALS['cetech_de_test_sent_emails'] );
	}

	public function test_a_failing_listener_does_not_undo_the_status(): void {
		add_action( ShipmentStatusService::STATUS_RECORDED_ACTION, static fn () => throw new \RuntimeException( 'mail server down' ) );
		$shipment = $this->shipment( 5005, ShipmentStatus::Processing );

		self::assertTrue( $this->status->change( $shipment->id, ShipmentStatus::Dispatched, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->ok );
		self::assertSame( ShipmentStatus::Dispatched, $this->repository->findById( $shipment->id )?->status );
	}

	public function test_the_amount_shows_only_for_unpaid_pay_on_delivery_orders_covered_by_one_record(): void {
		$amount = fn ( int $id, array $order, array $extra_items = [] ): ?string => $this->row(
			$this->shipment( $id, ShipmentStatus::OutForDelivery, $order, $extra_items ),
			'Amount to pay on delivery'
		);

		self::assertSame( 'GHS 120.00', $amount( 5101, [] ) );
		self::assertSame( 'GHS 100.00', $amount( 5102, [ 'total_refunded' => 20 ] ) );
		self::assertNull( $amount( 5103, [ 'date_paid' => '2026-12-01 10:00:00' ] ) );
		self::assertNull( $amount( 5104, [ 'payment_method' => 'bacs' ] ) );
		self::assertNull( $amount( 5105, [], [ new \WC_Order_Item_Product( [ 'id' => 999, 'name' => 'Sent separately' ] ) ] ) );
	}

	public function test_delayed_email_never_invents_a_new_date(): void {
		$shipment = $this->shipment( 5201, ShipmentStatus::Delayed );

		self::assertSame( '3-5 days', $this->row( $shipment, 'Original estimate' ) );
		self::assertSame( 'We don’t have a new date yet.', $this->row( $shipment, 'Current estimate' ) );
		self::assertNull( $this->row( $shipment, 'Note from us' ) );
	}

	public function test_ready_for_collection_names_the_place(): void {
		$order    = $this->order( 5301 );
		$shipment = $this->repository->create(
			Shipment::create( 5301, 'in_store|store_pickup|p3', status: ShipmentStatus::ReadyForCollection, fulfilment_choice: 'store_pickup', delivery_offer_public_label: 'Main showroom', shipment_number: '5301-P1' )
		);

		do_action( ShipmentStatusEmail::NOTIFICATION, $shipment->id, 'ready_for_collection' );

		self::assertSame( 'Your order 5301 is ready to collect', $GLOBALS['cetech_de_test_sent_emails'][0]['subject'] );
		self::assertContains( [ 'key' => 'Collect from', 'value' => 'Main showroom' ], $this->content->rows( $order, $shipment ) );
	}

	public function test_the_store_can_reword_the_main_message(): void {
		$GLOBALS['cetech_de_test_options']['woocommerce_cetech_de_shipment_dispatched_settings'] = [ 'message' => "Order {order_number} is moving.\n\nCall <b>us</b> & ask." ];
		$emails   = ( new ShipmentStatusEmails( new FeatureFlags(), new Requirements(), $this->content ) )->add_emails( [] );
		$email    = $emails['CETECH_DE_DispatchedEmail'];
		$shipment = $this->shipment( 5501, ShipmentStatus::Dispatched );

		self::assertSame( [ 'enabled', 'subject', 'heading', 'message', 'additional_content', 'email_type' ], array_keys( $email->form_fields ) );

		$email->trigger( $shipment->id, 'dispatched' );
		$html = $GLOBALS['cetech_de_test_sent_emails'][0]['message'];

		self::assertStringContainsString( '<p>Order 5501 is moving.</p>', $html );
		self::assertStringContainsString( '<p>Call us &amp; ask.</p>', $html );
		self::assertStringNotContainsString( 'have been dispatched', $html );
		self::assertStringContainsString( 'Widget × 2', $html );
	}

	public function test_the_contact_number_is_shown_only_when_the_store_set_one(): void {
		$messages = function (): array {
			$emails = ( new ShipmentStatusEmails( new FeatureFlags(), new Requirements(), $this->content ) )->add_emails( [] );

			return array_map( static fn ( ShipmentStatusEmail $email ): string => $email->get_content_plain(), $emails );
		};
		$contact = new ContactNumber();

		self::assertStringNotContainsString( 'call or message', implode( $messages() ) );
		self::assertFalse( $contact->save( 'call Ama' ) );
		self::assertFalse( $contact->save( '123' ) );
		self::assertTrue( $contact->save( ' +233 20 000 0000 ' ) );

		$with = array_filter( $messages(), static fn ( string $text ): bool => str_contains( $text, 'call or message us on +233 20 000 0000, or reply to this email' ) );
		self::assertSame( [ 'CETECH_DE_DeliveredEmail', 'CETECH_DE_FailedAttemptEmail', 'CETECH_DE_ReadyForCollectionEmail' ], array_keys( $with ) );

		self::assertTrue( $contact->save( '' ) );
		self::assertSame( '', $contact->get() );
	}

	public function test_ready_for_collection_shows_the_last_day(): void {
		$GLOBALS['cetech_de_test_options']['date_format'] = 'Y-m-d';
		$order    = $this->order( 5302 );
		$shipment = $this->repository->create(
			Shipment::create( 5302, 'in_store|store_pickup|p3', status: ShipmentStatus::Processing, fulfilment_choice: 'store_pickup', shipment_number: '5302-P1' )
		);
		self::assertNull( array_column( $this->content->rows( $order, $shipment ), 'value', 'key' )['We’ll keep them until'] ?? null );

		$ready = $this->status->change( $shipment->id, ShipmentStatus::ReadyForCollection, ShipmentStatusChangeRequest::staff_normal( '', 9 ) )->shipment;

		self::assertNotNull( $ready );
		self::assertSame( gmdate( 'Y-m-d', time() + 7 * 86400 ), array_column( $this->content->rows( $order, $ready ), 'value', 'key' )['We’ll keep them until'] ?? null );
	}

	public function test_plain_text_and_preview_without_a_shipment_work(): void {
		$emails           = ( new ShipmentStatusEmails( new FeatureFlags(), new Requirements(), $this->content ) )->add_emails( [] );
		$preview          = $emails['CETECH_DE_DispatchedEmail'];
		$preview->object  = $this->order( 5401 );

		self::assertStringContainsString( 'They have not been delivered yet.', $preview->get_content_html() );
		self::assertStringNotContainsString( '<', $preview->get_content_plain() );
	}

	private function row( Shipment $shipment, string $key ): ?string {
		return array_column( $this->content->rows( wc_get_order( $shipment->order_id ), $shipment ), 'value', 'key' )[ $key ] ?? null;
	}

	/** @param array<string, mixed> $order */
	private function shipment( int $order_id, ShipmentStatus $status, array $order = [], array $extra_items = [] ): Shipment {
		$this->order( $order_id, $order, $extra_items );
		$shipment = $this->repository->create(
			Shipment::create( $order_id, 'in_store|delivery|1', status: $status, fulfilment_choice: 'delivery', eta_original: '3-5 days', shipment_number: $order_id . '-D1' )
		);
		$this->repository->replaceItems( $shipment->id, [ ShipmentItem::create( $shipment->id, $order_id, 701, 2, 10, null, 'Widget' ) ] );

		return $shipment;
	}

	/** @param array<string, mixed> $data */
	private function order( int $order_id, array $data = [], array $extra_items = [] ): \WC_Order {
		$order = new \WC_Order(
			array_merge(
				[
					'id'                 => $order_id,
					'billing_first_name' => 'Ama',
					'billing_email'      => 'ama@example.test',
					'payment_method'     => 'cod',
					'currency'           => 'GHS',
					'total'              => '120.00',
					'items'              => [ new \WC_Order_Item_Product( [ 'id' => 701, 'name' => 'Widget' ] ), ...$extra_items ],
				],
				$data
			)
		);
		$order->save();

		return $order;
	}
}
