<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Order\OrderDeliveryLineSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleService;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleTexts;
use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Tests\Support\Pickup\InMemoryPickupScheduleStore;
use PHPUnit\Framework\TestCase;

/** Location 4 takes one order a day, today or tomorrow. The clock stands at Tuesday 1 December 2026, 10:00 UTC. */
abstract class PickupScheduleTestCase extends TestCase {

	protected InMemoryPickupScheduleStore $store;
	protected PickupScheduleService $service;
	protected PickupScheduleTexts $texts;
	protected \DateTimeImmutable $now;

	/** @var array<int, string> */
	protected array $shown = [];

	/** @var list<int> The customer's own unpaid orders. */
	protected array $own_orders = [];

	/** @var array<string, mixed> */
	private array $saved = [];

	protected function setUp(): void {
		parent::setUp();
		foreach ( [ 'cetech_de_test_options', 'cetech_de_test_actions', 'cetech_de_test_wc_orders', 'cetech_de_test_notices', 'cetech_de_test_redirects', 'cetech_de_test_wc' ] as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
			$GLOBALS[ $key ]     = [];
		}
		$GLOBALS['cetech_de_test_wc']      = null;
		$GLOBALS['cetech_de_test_options'] = [ 'time_format' => 'H:i' ];
		$this->now     = new \DateTimeImmutable( '2026-12-01 10:00:00', new \DateTimeZone( 'UTC' ) );
		$this->store   = new InMemoryPickupScheduleStore( new PickupSchedule( 4, weekly: array_fill_keys( PickupSchedule::DAYS, [ '09:00', '17:00' ] ), daily_capacity: 1, preparation_days: 0, booking_window_days: 1 ) );
		$this->service = $this->new_service();
		$this->texts   = $this->new_texts( $this->service );
	}

	protected function tearDown(): void {
		PickupScheduleSurfaces::install( null );
		foreach ( $this->saved as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		parent::tearDown();
	}

	/** As on a new page request: nothing remembered from the last one. */
	protected function new_service(): PickupScheduleService {
		return new PickupScheduleService( $this->store, static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ), fn (): array => $this->own_orders, fn (): \DateTimeImmutable => $this->now );
	}

	protected function new_texts( PickupScheduleService $service ): PickupScheduleTexts {
		return new PickupScheduleTexts( $service, fn (): array => $this->shown, function ( array $shown ): void {
			$this->shown = $shown;
		} );
	}

	protected function install( bool $page_cacheable = false ): void {
		$texts = $this->new_texts( $this->new_service() );
		PickupScheduleSurfaces::install( static fn (): PickupScheduleTexts => $texts, static fn (): bool => $page_cacheable );
	}

	/** Takes every day at location 4. */
	protected function fill(): void {
		foreach ( [ 901, 902 ] as $order_id ) {
			$this->new_service()->secure( $order_id, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		}
	}

	protected static function planned( string $date ): string {
		return PickupScheduleTexts::planned( new PickupCollectionDay( $date, 'UTC', '09:00', '17:00' ) );
	}

	/** @param array<int, string> $locations Name keyed by Pickup Location id; 0 is a delivery line. */
	protected static function order( int $id, array $locations, string $status = 'pending' ): PickupTestOrder {
		$items = [];
		foreach ( $locations as $location_id => $name ) {
			$pickup  = $location_id > 0;
			$line    = new OrderDeliveryLineSnapshot( contract_version: '1', snapshot_version: '2', product_id: 41, variation_id: null, fulfilment_availability: 'in_store', fulfilment_choice: $pickup ? 'store_pickup' : 'delivery', delivery_offer_id: $pickup ? null : 7, delivery_offer_public_label: $pickup ? $name : 'Standard Delivery', delivery_offer_public_description: null, estimate_text: 'Ready in 2 hours', rule_id: null, destination_zone_id: null, quantity: 1, currency_code: 'GHS', quoted_amount: null, quote_status: 'selection_only', rate_card_id: null, rate_card_code: null, snapshotted_at: '2026-12-01T10:00:00+00:00', delivery_group_id: 'g-' . $location_id, pickup_location_label: $pickup ? $name : null, customer_context_version: 1, pickup_location_id: $pickup ? $location_id : null );
			$items[] = new \WC_Order_Item_Product( [ 'id' => 100 + $location_id, 'name' => 'Lamp', 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => (string) wp_json_encode( $line->toArray() ), OrderDeliverySnapshot::META_LINE_SNAPSHOT_VERSION => '2' ] ] );
		}
		$order = new PickupTestOrder( [ 'id' => $id, 'status' => $status, 'items' => $items ] );
		$order->save();

		return $order;
	}
}

final class PickupTestOrder extends \WC_Order {

	/** @var list<string> */
	public array $notes = [];

	public int $customer_id = 0;

	public ?string $date_paid = null;

	public function get_customer_id(): int {
		return $this->customer_id;
	}

	public function get_date_paid( $context = 'view' ): ?string {
		unset( $context );

		return $this->date_paid;
	}

	public function needs_payment(): bool {
		return in_array( $this->get_status(), [ 'pending', 'failed' ], true );
	}

	public function get_checkout_payment_url(): string {
		return 'https://example.test/checkout/order-pay/' . $this->get_id();
	}

	public function add_order_note( string $note ): int {
		$this->notes[] = $note;

		return count( $this->notes );
	}
}
