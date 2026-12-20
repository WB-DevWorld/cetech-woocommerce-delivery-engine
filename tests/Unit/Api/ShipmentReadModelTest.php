<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\ApiRequestError;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeCursor;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeFeed;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentChangeRequest;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentReadModel;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Tests\Support\Rest\RestOrderFixtures;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `GET /shipments` paging and cursor, and `GET /shipments/{id}`, over the real shipment repository
 * (FakeWpdb) and an ordering feed that the test controls.
 */
final class ShipmentReadModelTest extends RestTestCase {

	private ShipmentRepositoryInterface $shipments;

	/** @var list<int> */
	private array $ids = [];

	protected function setUp(): void {
		parent::setUp();
		$this->shipments = ShipmentCreationFixtures::repository();
		for ( $n = 1; $n <= 5; $n++ ) {
			$this->ids[] = $this->shipments->create( RestOrderFixtures::shipment( 1000 + $n, 'in_warehouse|delivery|' . $n, ShipmentStatus::Dispatched, $n ) )->id;
		}
	}

	public function test_cursor_walks_every_record_once_and_ends_with_a_null_cursor(): void {
		$model = $this->model( $this->feed() );
		$seen  = [];
		$cursor = null;
		$pages  = 0;
		do {
			$page   = $model->changes( ShipmentChangeRequest::from_input( null, $cursor, 1, 2 ) );
			$seen   = array_merge( $seen, array_column( $page->items, 'id' ) );
			$cursor = $page->next_cursor;
			self::assertSame( 5, $page->total );
			self::assertSame( 3, $page->total_pages() );
			++$pages;
		} while ( null !== $cursor && $pages < 10 );

		self::assertSame( $this->ids, $seen );
		self::assertSame( 3, $pages );
	}

	public function test_page_paging_without_a_cursor(): void {
		$page = $this->model( $this->feed() )->changes( ShipmentChangeRequest::from_input( null, null, 3, 2 ) );

		self::assertSame( [ $this->ids[4] ], array_column( $page->items, 'id' ) );
		self::assertNull( $page->next_cursor, 'The last page has no next cursor.' );
	}

	public function test_cursor_comes_from_the_ordered_position_not_from_a_record_changed_meanwhile(): void {
		$feed = $this->feed();
		// The repository now holds a newer updated_at for the second record than the feed ordered by.
		$page   = $this->model( $feed )->changes( ShipmentChangeRequest::from_input( null, null, 1, 2 ) );
		$cursor = ShipmentChangeCursor::decode( (string) $page->next_cursor );

		self::assertSame( $this->ids[1], $cursor->id );
		self::assertSame( '2026-11-20 10:00:01', $cursor->updated_at );
		self::assertNotSame( $cursor->updated_at, $this->shipments->findById( $this->ids[1] )?->updated_at );
	}

	public function test_a_record_removed_between_reads_is_skipped_and_the_cursor_still_advances(): void {
		$feed = $this->feed( [ 999999 ] );
		$page = $this->model( $feed )->changes( ShipmentChangeRequest::from_input( null, null, 1, 2 ) );

		self::assertSame( [ $this->ids[0] ], array_column( $page->items, 'id' ) );
		self::assertSame( 999999, ShipmentChangeCursor::decode( (string) $page->next_cursor )->id );
	}

	public function test_get_returns_the_detail_with_items_and_null_when_unknown(): void {
		$order_id = RestOrderFixtures::ORDER_ID;
		[ $first ] = RestOrderFixtures::store_shipments( $this->shipments, $order_id );
		$model     = $this->model( $this->feed() );
		$detail    = $model->get( $first->id );

		self::assertSame( '50386-D1', $detail['shipment_number'] ?? null );
		self::assertSame( [ [ 'order_item_id' => 701, 'product_id' => 1601, 'variation_id' => null, 'quantity' => 2, 'name' => 'Kente cloth' ] ], $detail['items'] );
		self::assertSame( 'https://tracking.example.test/TRK-1', $detail['tracking_url'] );
		self::assertSame( '4-6 business days', $detail['estimate_text'] );
		self::assertSame( '2026-11-21T08:00:00Z', $detail['dispatched_at'] );
		self::assertSame( self::references()->for_group( $order_id, RestOrderFixtures::first_group_id() ), $detail['group_ref'], 'Joins the order block.' );
		self::assertNull( $model->get( 424242 ) );
		self::assertNull( $model->get( 0 ) );
	}

	/**
	 * @return iterable<string, array{0: ?string, 1: ?string, 2: int, 3: int, 4: string}>
	 */
	public static function refused_requests(): iterable {
		yield 'no offset' => [ '2026-11-20T10:00:00', null, 1, 20, ApiRequestError::INVALID_CHANGED_SINCE ];
		yield 'not a date' => [ 'yesterday', null, 1, 20, ApiRequestError::INVALID_CHANGED_SINCE ];
		yield 'rolled-over day' => [ '2026-02-30T10:00:00Z', null, 1, 20, ApiRequestError::INVALID_CHANGED_SINCE ];
		yield 'sql in date' => [ "2026-11-20T10:00:00Z' OR 1=1", null, 1, 20, ApiRequestError::INVALID_CHANGED_SINCE ];
		yield 'cursor with id zero' => [ null, rtrim( strtr( base64_encode( '1|2026-11-20 10:00:00|0' ), '+/', '-_' ), '=' ), 1, 20, ApiRequestError::INVALID_CURSOR ];
		yield 'cursor with padding' => [ null, base64_encode( '1|2026-11-20 10:00:00|7' ), 1, 20, ApiRequestError::INVALID_CURSOR ];
		yield 'cursor of another version' => [ null, rtrim( strtr( base64_encode( '2|2026-11-20 10:00:00|7' ), '+/', '-_' ), '=' ), 1, 20, ApiRequestError::INVALID_CURSOR ];
		yield 'garbage cursor' => [ null, '!!!', 1, 20, ApiRequestError::INVALID_CURSOR ];
		yield 'cursor with page' => [ null, ( new ShipmentChangeCursor( '2026-11-20 10:00:00', 3 ) )->encode(), 2, 20, ApiRequestError::INVALID_PAGING ];
		yield 'per_page above max' => [ null, null, 1, 101, ApiRequestError::INVALID_PAGING ];
		yield 'page zero' => [ null, null, 0, 20, ApiRequestError::INVALID_PAGING ];
	}

	#[DataProvider( 'refused_requests' )]
	public function test_invalid_requests_are_refused_with_a_stable_code( ?string $since, ?string $cursor, int $page, int $per_page, string $code ): void {
		try {
			ShipmentChangeRequest::from_input( $since, $cursor, $page, $per_page );
			self::fail( 'Accepted an invalid request.' );
		} catch ( ApiRequestError $error ) {
			self::assertSame( $code, $error->error_code );
		}
	}

	public function test_rfc3339_offsets_and_fractions_convert_to_the_utc_second(): void {
		self::assertSame( '2026-11-20 09:30:00', ShipmentChangeRequest::utc( '2026-11-20T10:30:00+01:00' ) );
		self::assertSame( '2026-11-20 10:30:00', ShipmentChangeRequest::utc( '2026-11-20T10:30:00.987Z' ) );
		self::assertSame( '2026-11-20 10:30:00', ShipmentChangeRequest::utc( '2026-11-20t10:30:00z' ) );
		self::assertSame( '2026-11-20 10:30:00', ShipmentChangeRequest::from_input( '2026-11-20T10:30:00Z', null )->since );
	}

	public function test_cursor_round_trips_and_is_url_safe(): void {
		$cursor = new ShipmentChangeCursor( '2026-11-20 10:00:00', 42 );

		self::assertMatchesRegularExpression( '/\A[A-Za-z0-9_-]+\z/', $cursor->encode() );
		self::assertEquals( $cursor, ShipmentChangeCursor::decode( $cursor->encode() ) );
	}

	/**
	 * A feed over the stored ids with fixed, ascending ordering times (seconds 00..04).
	 *
	 * @param list<int> $extra Ids ordered after the stored ones that the repository does not hold.
	 */
	private function feed( array $extra = [] ): ShipmentChangeFeed {
		$positions = [];
		foreach ( [ ...$this->ids, ...$extra ] as $index => $id ) {
			$positions[] = [ 'id' => $id, 'updated_at' => sprintf( '2026-11-20 10:00:%02d', $index ) ];
		}
		if ( [] !== $extra ) {
			// Put the missing record second, so the first page is [stored, missing].
			$positions = [ $positions[0], $positions[ count( $positions ) - 1 ], ...array_slice( $positions, 1, -1 ) ];
			$positions[1]['updated_at'] = '2026-11-20 10:00:00';
		}

		return new class( $positions ) implements ShipmentChangeFeed {
			/** @param list<array{id: int, updated_at: string}> $positions */
			public function __construct( private readonly array $positions ) {
			}

			public function count( ?string $since ): int {
				return count( $this->positions );
			}

			public function positions( ?string $since, ?ShipmentChangeCursor $after, int $offset, int $limit ): array {
				$rows = $this->positions;
				if ( null !== $after ) {
					$rows   = array_values( array_filter( $rows, static fn ( array $p ): bool => [ $p['updated_at'], $p['id'] ] > [ $after->updated_at, $after->id ] ) );
					$offset = 0;
				}

				return array_slice( $rows, $offset, $limit );
			}
		};
	}

	private function model( ShipmentChangeFeed $feed ): ShipmentReadModel {
		return new ShipmentReadModel( $this->shipments, $feed, new ShipmentPublicView( self::references() ) );
	}
}
