<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Api;

use CetechDeliveryEngine\Application\Api\DeliveryOptions\DeliveryOptionsReadModel;
use CetechDeliveryEngine\Tests\Support\Rest\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Support\Rest\RestTestCase;

/**
 * Public Delivery Options: active, publicly labelled, in display order, label and description only.
 */
final class DeliveryOptionsReadModelTest extends RestTestCase {

	public function test_only_active_publicly_labelled_options_in_display_order(): void {
		$repository = new InMemoryDeliveryOfferRepository(
			[
				InMemoryDeliveryOfferRepository::row( 3, 'Next Day', 'Order by noon', 20 ),
				InMemoryDeliveryOfferRepository::row( 1, 'Standard Delivery', null, 50 ),
				InMemoryDeliveryOfferRepository::row( 2, 'Retired', 'Gone', 10, 'inactive' ),
				InMemoryDeliveryOfferRepository::row( 4, '   ', 'No public label', 5 ),
				InMemoryDeliveryOfferRepository::row( 5, 'Express', '<b>Fast</b>', 20 ),
			]
		);
		$page = ( new DeliveryOptionsReadModel( $repository ) )->page();

		self::assertSame(
			[
				[ 'id' => 3, 'label' => 'Next Day', 'description' => 'Order by noon' ],
				[ 'id' => 5, 'label' => 'Express', 'description' => 'Fast' ],
				[ 'id' => 1, 'label' => 'Standard Delivery', 'description' => null ],
			],
			$page->items
		);
		self::assertSame( 3, $page->total );
		self::assertSame( [ [ 'status' => 'active', 'limit' => 500 ] ], $repository->list_calls );
	}

	public function test_paging_slices_after_ordering(): void {
		$rows = [];
		for ( $id = 1; $id <= 5; $id++ ) {
			$rows[] = InMemoryDeliveryOfferRepository::row( $id, 'Option ' . $id, null, $id );
		}
		$page = ( new DeliveryOptionsReadModel( new InMemoryDeliveryOfferRepository( $rows ) ) )->page( 2, 2 );

		self::assertSame( [ 3, 4 ], array_column( $page->items, 'id' ) );
		self::assertSame( 5, $page->total );
		self::assertSame( 3, $page->total_pages() );
	}

	public function test_private_offer_columns_never_reach_the_payload(): void {
		$page = ( new DeliveryOptionsReadModel( new InMemoryDeliveryOfferRepository( [ InMemoryDeliveryOfferRepository::row( 7, 'Standard', 'Two days' ) ] ) ) )->page();
		$json = (string) wp_json_encode( $page->items );

		self::assertSame( [ 'id', 'label', 'description' ], array_keys( $page->items[0] ) );
		foreach ( [ 'INTERNAL-CODE', 'Internal name', 'private-route', 'private-service', 'Private Carrier', 'private-tax-class', 'manual' ] as $private ) {
			self::assertStringNotContainsString( $private, $json );
		}
	}
}
