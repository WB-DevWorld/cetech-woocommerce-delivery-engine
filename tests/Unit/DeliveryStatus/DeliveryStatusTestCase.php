<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryStatus;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentItem;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/delivery-status-wordpress-stubs.php';

/** A shop with the delivery status page switched on, and one order. */
abstract class DeliveryStatusTestCase extends TestCase {

	protected const PAGE = 77;

	private const GLOBALS_USED = [
		'cetech_de_test_options', 'cetech_de_test_wc_orders', 'cetech_de_test_transients', 'cetech_de_test_page_status',
		'cetech_de_test_current_page', 'cetech_de_test_wc', 'cetech_de_test_actions', 'cetech_de_test_filters',
	];

	/** @var array<string, mixed> */
	private array $saved = [];

	protected FeatureFlags $flags;

	protected WpdbShipmentRepository $shipments;

	protected DeliveryStatusLinks $links;

	protected function setUp(): void {
		parent::setUp();

		foreach ( self::GLOBALS_USED as $name ) {
			$this->saved[ $name ] = $GLOBALS[ $name ] ?? null;
			$GLOBALS[ $name ]     = [];
		}

		$GLOBALS['cetech_de_test_page_status']  = [ self::PAGE => 'publish' ];
		$GLOBALS['cetech_de_test_current_page'] = self::PAGE;
		$GLOBALS['cetech_de_test_wc']           = (object) [
			'countries' => new class() {
				public function get_country_calling_code( string $country ): string {
					return [ 'GH' => '+233', 'GB' => '+44' ][ $country ] ?? '';
				}
			},
		];

		$this->flags = new FeatureFlags();
		$this->flags->set( 'enable_shipment_records', true );
		$this->flags->set( DeliveryStatusLinks::FLAG, true );
		update_option( DeliveryStatusLinks::PAGE_OPTION, self::PAGE );
		$this->shipments = ShipmentCreationFixtures::repository();
		$this->links     = new DeliveryStatusLinks( $this->flags );
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $name => $value ) {
			$GLOBALS[ $name ] = $value;
		}
		$_POST = [];
		$_GET  = [];

		parent::tearDown();
	}

	/** @param array<string, mixed> $data */
	protected function order( int $id, array $data = [] ): \WC_Order {
		$order = new class( $data + [
			'id'                 => $id,
			'status'             => 'processing',
			'order_key'          => 'wc_order_' . $id,
			'billing_first_name' => 'Ama',
			'billing_last_name'  => 'Secretname',
			'billing_email'      => 'Ama@Example.test',
			'billing_phone'      => '024 412 3456',
			'billing_country'    => 'GH',
			'date_modified'      => new \DateTimeImmutable(),
		] ) extends \WC_Order {
			/** @var list<string> */
			public array $notes = [];

			public function add_order_note( string $note ): int {
				$this->notes[] = $note;

				return count( $this->notes );
			}
		};
		$order->add_product_item( 1, 2, 'Drill' );
		$order->save();

		return $order;
	}

	protected function shipment( \WC_Order $order, ShipmentStatus $status = ShipmentStatus::AwaitingFulfilment, string $choice = 'delivery', ?int $option = null ): Shipment {
		return $this->shipments->ensureCompleteAggregate(
			Shipment::create( $order->get_id(), 'group-' . $choice, $status, 'in_warehouse', $choice, delivery_offer_id: $option, delivery_offer_public_label: 'Next day', currency_code: 'GHS' ),
			[ ShipmentItem::create( 0, $order->get_id(), 1, 2, product_name_snapshot: 'Drill' ) ]
		)->shipment;
	}

	protected function whatsapp( bool $connected = true ): WhatsAppSettings {
		$this->flags->set( WhatsAppSettings::FLAG, true );
		$settings = new WhatsAppSettings( $this->flags );

		if ( $connected ) {
			self::assertTrue( $settings->save( '123456789012', 'test-access-key-0123456789', '' ) );
		}

		return $settings;
	}
}
