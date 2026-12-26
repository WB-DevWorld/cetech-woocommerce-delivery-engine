<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotIntegrity;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Pickup\OrderCollectionDays;
use CetechDeliveryEngine\Application\Pickup\PickupScheduleSurfaces;
use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Pickup\PickupCollectionDay;
use CetechDeliveryEngine\Integrations\Blocks\BlocksPublicPayload;
use CetechDeliveryEngine\Presentation\Admin\Pickup\OrderCollectionDayView;
use CetechDeliveryEngine\Presentation\Frontend\CheckoutDeliveryPlanRenderer;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use CetechDeliveryEngine\Presentation\Shared\DeliveryPresentationLabels;
use CetechDeliveryEngine\Tests\Unit\PromiseDates\PromiseDatesTestKit;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryPickupLocationRepository;

/** What customers and staff read. Without schedules every text is the one shown before. */
final class PickupScheduleSurfacesTest extends PickupScheduleTestCase {

	private const READY = 'Ready in 2 hours';

	private function option( int $location_id = 4 ): ProductDeliveryOption {
		$pickups = new InMemoryPickupLocationRepository();
		$pickups->seed( $location_id, [ 'status' => 'active', 'location_name' => 'Main showroom', 'readiness_estimate' => self::READY ] );
		$rule = new ResolvedProductDeliveryRule( 1, 'product', 101, null, 2, 'in_store', 'store_pickup', [], null, null, null, 100, $location_id );

		return ( new ProductDeliveryOptionsBuilder( new InMemoryDeliveryOfferRepository(), $pickups ) )->buildFromResolution( new ProductRuleResolutionResult( true, null, 'product', 101, null, [], '', [ $rule ], [ 'in_store' => $rule ], [], [], [], null ) )[0];
	}

	private static function cart_text(): string {
		return (string) BlocksPublicPayload::cart_item( PromiseDatesTestKit::cart_item( 'store_pickup' ), null, null, 'abcd1234abcd1234' )['estimate_text'];
	}

	public function test_switched_off_nothing_changes_even_when_the_location_is_full(): void {
		$this->fill();

		self::assertTrue( $this->option()->is_available );
		self::assertSame( self::READY, self::cart_text() );
	}

	public function test_a_location_with_nothing_set_reads_as_before(): void {
		$this->install();
		$with = $this->option( 9 )->toArray();
		PickupScheduleSurfaces::install( null );

		self::assertSame( $this->option( 9 )->toArray(), $with );
	}

	public function test_a_planned_day_is_never_labelled_as_ready(): void {
		$rows = static fn ( string $estimate ): array => array_column( DeliveryPresentationLabels::format_public_summary_rows( [ 'estimate_text' => $estimate ], 'store_pickup' ), 'key' );

		self::assertSame( [ 'Collection' ], $rows( 'Planned for Wed 2 Dec, 09:00–17:00' ) );
		self::assertSame( [ 'Ready for pickup' ], $rows( self::READY ) );
		self::assertSame( 'Collection: Planned for Wed 2 Dec', DeliveryPresentationLabels::format_product_estimate_line( 'Planned for Wed 2 Dec', 'store_pickup' ) );
	}

	public function test_a_product_with_only_a_full_location_says_why(): void {
		self::assertNull( PickupScheduleSurfaces::reason_among( [ $this->option() ] ) );
		$this->fill();
		$this->install();

		self::assertSame( 'Every collection day at Main showroom is taken at the moment.', PickupScheduleSurfaces::reason_among( [ $this->option() ] ) );
	}

	public function test_a_full_location_is_listed_with_its_reason_but_cannot_be_chosen(): void {
		$this->fill();
		$this->install();
		$option = $this->option();

		self::assertFalse( $option->is_available );
		self::assertSame( 'Every collection day at Main showroom is taken at the moment.', $option->unavailable_reason );
	}

	public function test_a_page_that_may_be_cached_never_says_full(): void {
		$this->fill();
		$this->install( page_cacheable: true );

		self::assertTrue( $this->option()->is_available );
	}

	public function test_cart_and_checkout_show_one_planned_day_and_remember_it(): void {
		$this->install();
		$item = PromiseDatesTestKit::cart_item( 'store_pickup' );

		self::assertSame( self::planned( '2026-12-01' ), self::cart_text() );
		self::assertStringContainsString( '09:00–17:00', self::cart_text() );
		self::assertSame( self::cart_text(), CustomerStorefrontCopy::delivery_plan( [ 'k' => $item ] )[0]['lines'][0]['estimate'] );
		self::assertSame( [ 4 => '2026-12-01' ], $this->shown );
	}

	public function test_the_checkout_box_is_redrawn_with_the_next_day_once_the_shown_one_is_taken(): void {
		$flags = new FeatureFlags();
		foreach ( [ 'enable_cart_delivery_selection_capture', 'enable_checkout_delivery_selection_validation' ] as $flag ) {
			$flags->set( $flag, true );
		}
		$item                         = PromiseDatesTestKit::cart_item( 'store_pickup' );
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'cart' => new class( $item ) {
				/** @param array<string, mixed> $item */
				public function __construct( private array $item ) {
				}

				/** @return array<string, array<string, mixed>> */
				public function get_cart(): array {
					return [ 'abcd1234abcd1234' => $this->item ];
				}
			},
		];
		$box = new CheckoutDeliveryPlanRenderer( $flags, new Requirements() );
		$this->install();
		self::assertStringContainsString( self::planned( '2026-12-01' ), $box->refresh_fragment( [] )['.cetech-de-delivery-plan'] );

		$this->new_service()->secure( 901, [ 4 ], [], new \DateTimeImmutable( '+1 hour' ) );
		$this->install();
		$fragments = $box->refresh_fragment( [ '.other' => 'kept' ] );

		self::assertSame( 'kept', $fragments['.other'] );
		self::assertStringContainsString( self::planned( '2026-12-02' ), $fragments['.cetech-de-delivery-plan'] );
		self::assertStringNotContainsString( self::planned( '2026-12-01' ), $fragments['.cetech-de-delivery-plan'] );
	}

	public function test_the_product_page_shows_the_same_day_as_the_cart(): void {
		$this->install();
		$option = $this->option();
		$shown  = PickupScheduleSurfaces::for_page( [ $option ] )[0];

		self::assertSame( self::cart_text(), $shown->estimate_text );
		self::assertSame( self::planned( '2026-12-01' ), $shown->estimate_text );
		self::assertSame( self::READY, $option->estimate_text, 'What the cart keeps of the option stays as it was.' );
		self::assertSame( [ 'estimate_text' => $shown->estimate_text ] + $option->toArray(), [ 'estimate_text' => $shown->estimate_text ] + $shown->toArray() );
	}

	public function test_a_product_page_that_may_be_cached_points_to_the_cart_also_when_the_location_is_full(): void {
		$this->install( page_cacheable: true );
		self::assertSame( 'Collection day shown in the cart', PickupScheduleSurfaces::for_page( [ $this->option() ] )[0]->estimate_text );

		$this->fill();
		$this->install( page_cacheable: true );
		self::assertSame( 'Collection day shown in the cart', PickupScheduleSurfaces::for_page( [ $this->option() ] )[0]->estimate_text );
	}

	public function test_the_product_page_keeps_the_readiness_text_where_no_day_is_known(): void {
		$keeps = fn ( int $location_id = 4 ): ?string => PickupScheduleSurfaces::for_page( [ $this->option( $location_id ) ] )[0]->estimate_text;
		self::assertSame( self::READY, $keeps(), 'Switched off.' );

		foreach ( [ false, true ] as $cacheable ) {
			$this->install( page_cacheable: $cacheable );
			self::assertSame( self::READY, $keeps( 9 ), 'A location without a schedule.' );
			$this->store->broken = true;
			self::assertSame( self::READY, $keeps(), 'A schedule that cannot be read.' );
			$this->store->broken = false;
		}
	}

	public function test_an_alternative_the_customer_has_not_chosen_is_not_remembered(): void {
		$this->install();

		self::assertSame( self::planned( '2026-12-01' ), PickupScheduleSurfaces::planned_for_alternative( 4 ) );
		self::assertSame( [], $this->shown );
	}

	public function test_a_schedule_that_cannot_be_read_keeps_the_page_as_it_was(): void {
		$this->install();
		$this->store->broken = true;

		self::assertTrue( $this->option()->is_available );
		self::assertSame( self::READY, self::cart_text() );
	}

	public function test_a_delivery_line_is_never_touched(): void {
		$this->fill();
		$this->install();
		$item = PromiseDatesTestKit::cart_item();

		self::assertNull( PickupScheduleSurfaces::planned_for_cart_item( $item ) );
		self::assertNull( PickupScheduleSurfaces::unavailable_for_cart_item( $item, [] ) );
	}

	public function test_the_cart_says_which_location_is_taken_and_what_to_do(): void {
		$this->fill();
		$this->install();

		self::assertSame( 'Every collection day at Main showroom is taken at the moment. Choose another option in your cart. You do not need to remove the product.', PickupScheduleSurfaces::unavailable_for_cart_item( PromiseDatesTestKit::cart_item( 'store_pickup' ), [ 'pickup_location_label' => 'Main showroom' ] ) );
	}

	public function test_a_placed_order_shows_its_own_day_to_customer_and_staff_with_the_switch_off(): void {
		$order   = self::order( 1, [ 4 => 'Main <b>showroom</b>' ], 'processing' );
		$builder = new CustomerOrderDeliverySummaryBuilder( new OrderDeliverySnapshotReader(), new OrderDeliverySnapshotIntegrity() );
		self::assertStringContainsString( self::READY, (string) wp_json_encode( $builder->build( $order ), JSON_UNESCAPED_UNICODE ) );

		OrderCollectionDays::write( $order, [ 4 => new PickupCollectionDay( '2026-12-02', 'UTC', '09:00', '17:00' ) ] );
		self::assertStringContainsString( self::planned( '2026-12-02' ), (string) wp_json_encode( $builder->build( $order ), JSON_UNESCAPED_UNICODE ) );
		ob_start();
		( new OrderCollectionDayView() )->render( $order );
		$staff = (string) ob_get_clean();
		self::assertStringContainsString( '09:00–17:00', $staff );
		self::assertStringNotContainsString( '<b>', $staff );

		OrderCollectionDays::write( $order, OrderCollectionDays::read( $order ), false );
		self::assertStringContainsString( self::READY, (string) wp_json_encode( $builder->build( $order ), JSON_UNESCAPED_UNICODE ) );
	}

	public function test_a_damaged_record_on_an_order_is_ignored(): void {
		$order = self::order( 1, [ 4 => 'Main showroom' ] );
		foreach ( [ 'not json', '[]', '{"format":2,"held":true,"locations":{}}', '{"format":1,"held":true,"locations":{"4":{"date":"soon"}}}' ] as $value ) {
			$order->update_meta_data( OrderCollectionDays::META_KEY, $value );
			self::assertSame( [], OrderCollectionDays::read( $order ) );
		}
	}
}
