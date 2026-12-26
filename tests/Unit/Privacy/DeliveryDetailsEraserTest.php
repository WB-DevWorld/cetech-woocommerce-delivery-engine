<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Privacy;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshot;
use CetechDeliveryEngine\Application\Order\QuoteNativeOrderFacts;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention;
use CetechDeliveryEngine\Application\Privacy\DeliveryRecordStore;
use CetechDeliveryEngine\Support\Logger;
use PHPUnit\Framework\TestCase;

/** What is removed from the plugin's tables is proven on a real shop: scripts/qualification/personal-data-erase.php. */
final class DeliveryDetailsEraserTest extends TestCase {

	private const NOW = 1_800_000_000;

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [];
	}

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_options'] = [];
	}

	public function test_an_order_loses_the_customer_and_keeps_the_delivery(): void {
		$line    = new \WC_Order_Item_Product( [ 'id' => 1, 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => '{"snapshot_version":"2","delivery_address":{"city":"Zzton"},"quoted_amount":"50.0000"}' ] ] );
		$damaged = new \WC_Order_Item_Product( [ 'id' => 2, 'meta' => [ OrderDeliverySnapshot::META_LINE_SNAPSHOT => '{"delivery_address":{"city":"Zzton"' ] ] );
		$plain   = new \WC_Order_Item_Product( [ 'id' => 3 ] );
		$order   = new \WC_Order( [ 'id' => 7, 'items' => [ $line, $damaged, $plain ], 'meta' => [ QuoteNativeOrderFacts::META_DRAFT => 'Zzton', '_cetech_de_whatsapp_consent' => [ 'agreed' => true ] ] ] );
		$store   = $this->store();

		$this->eraser( $store )->erase( $order );

		self::assertSame( [ 7 ], $store->erased );
		self::assertSame( '{"snapshot_version":"2","delivery_address":null,"quoted_amount":"50.0000"}', $line->get_meta( OrderDeliverySnapshot::META_LINE_SNAPSHOT ) );
		self::assertFalse( $damaged->meta_exists( OrderDeliverySnapshot::META_LINE_SNAPSHOT ), 'A record that cannot be read goes whole.' );
		self::assertFalse( $plain->meta_exists( OrderDeliverySnapshot::META_LINE_SNAPSHOT ) );
		self::assertFalse( $order->meta_exists( QuoteNativeOrderFacts::META_DRAFT ) );
		self::assertFalse( $order->meta_exists( '_cetech_de_whatsapp_consent' ) );
		self::assertSame( gmdate( 'Y-m-d\TH:i:s\Z', self::NOW ), $order->get_meta( DeliveryDetailsEraser::ERASED_META ) );
	}

	public function test_a_note_about_the_delivery_fee_goes_and_the_agreed_fee_stays(): void {
		$fee     = FeeArrangement::start( 1 )->offer( '45.00', 'For Zzton, call first', null, 2, 'user:1' )->accept( 1, 3, 'customer' );
		$order   = new \WC_Order( [ 'id' => 7, 'meta' => [ FeeArrangementStore::META => json_encode( $fee->to_array() ) ] ] );
		$damaged = new \WC_Order( [ 'id' => 8, 'meta' => [ FeeArrangementStore::META => '{"note":"Zzton"' ] ] );

		$this->eraser( $this->store() )->erase( $order );
		$this->eraser( $this->store() )->erase( $damaged );

		self::assertStringNotContainsString( 'Zzton', (string) $order->get_meta( FeeArrangementStore::META ) );
		self::assertSame( '45.00', FeeArrangementStore::read( $order )?->amount );
		self::assertSame( $fee->status, FeeArrangementStore::read( $order )?->status );
		self::assertFalse( $damaged->meta_exists( FeeArrangementStore::META ) );
	}

	public function test_a_failure_is_not_hidden_from_the_person_erasing(): void {
		$order = new \WC_Order( [ 'id' => 7 ] );
		try {
			$this->eraser( $this->store( fails_for: 7 ) )->erase( $order );
			self::fail( 'The failure was hidden.' );
		} catch ( \RuntimeException ) {
			self::assertFalse( $order->meta_exists( DeliveryDetailsEraser::ERASED_META ) );
		}
	}

	public function test_nothing_is_removed_by_age_until_a_time_is_chosen(): void {
		$store = $this->store( [ 1, 2 ] );

		foreach ( [ null, 0, 'soon', '11', -6 ] as $saved ) {
			$GLOBALS['cetech_de_test_options'] = null === $saved ? [] : [ DeliveryDetailsRetention::OPTION_NAME => $saved ];
			self::assertSame( 0, $this->eraser( $store )->erase_expired() );
		}
		self::assertSame( [], $store->cutoffs );
		self::assertSame( [], $store->erased );
	}

	public function test_removal_by_age_goes_through_every_order_once_and_past_a_failure(): void {
		( new DeliveryDetailsRetention() )->save( '12' );
		$store = $this->store( range( 1, 120 ), 60 );

		self::assertSame( 119, $this->eraser( $store )->erase_expired() );
		self::assertSame( range( 1, 120 ), $store->erased );
		self::assertSame( [ gmdate( 'Y-m-d H:i:s', strtotime( '-12 months', self::NOW ) ) ], array_values( array_unique( $store->cutoffs ) ) );
	}

	public function test_a_run_stops_in_time_for_the_next_one(): void {
		( new DeliveryDetailsRetention() )->save( 6 );
		$now   = self::NOW;
		$store = $this->store( range( 1, 50 ) );

		self::assertSame( 4, $this->eraser( $store, static function () use ( &$now ): int { return $now += 3; } )->erase_expired() );
	}

	public function test_only_a_listed_time_is_saved(): void {
		$retention = new DeliveryDetailsRetention();
		self::assertTrue( $retention->save( '24' ) );
		foreach ( [ '1', '24 ', 'abc', '', [ 12 ], null, 12.0, true ] as $refused ) {
			self::assertFalse( $retention->save( $refused ) );
		}
		self::assertSame( 24, $retention->months() );
		self::assertTrue( $retention->save( '63' ) );
		self::assertSame( '2021-09-25', $retention->cutoff( new \DateTimeImmutable( '2026-12-25' ) )?->format( 'Y-m-d' ), 'Five years and three months.' );
		self::assertTrue( $retention->save( '0' ) );
		self::assertNull( $retention->cutoff( new \DateTimeImmutable() ) );
	}

	/** @param (callable(): int)|null $clock */
	private function eraser( DeliveryRecordStore $store, ?callable $clock = null ): DeliveryDetailsEraser {
		return new DeliveryDetailsEraser( $store, new DeliveryDetailsRetention(), new Logger(), static fn ( int $id ): \WC_Order => new \WC_Order( [ 'id' => $id ] ), $clock ?? static fn (): int => self::NOW );
	}

	/** @param list<int> $finished */
	private function store( array $finished = [], int $fails_for = 0 ): DeliveryRecordStore {
		return new class( $finished, $fails_for ) implements DeliveryRecordStore {
			/** @var list<int> */
			public array $erased = [];

			/** @var list<string> */
			public array $cutoffs = [];

			/** @param list<int> $finished */
			public function __construct( private readonly array $finished, private readonly int $fails_for ) {
			}

			public function erase_order( int $order_id ): void {
				$this->erased[] = $order_id;
				if ( $order_id === $this->fails_for ) {
					throw new \RuntimeException( 'database' );
				}
			}

			public function remove_deleted_order( int $order_id ): bool {
				throw new \LogicException( 'Not used here.' );
			}

			public function finished_orders( string $before, int $after_id, int $limit ): array {
				$this->cutoffs[] = $before;

				return array_slice( array_values( array_filter( $this->finished, static fn ( int $id ): bool => $id > $after_id ) ), 0, $limit );
			}
		};
	}
}
