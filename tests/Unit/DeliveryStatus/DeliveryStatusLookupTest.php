<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryStatus;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLookup;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsEraser;

final class DeliveryStatusLookupTest extends DeliveryStatusTestCase {

	private DeliveryStatusLookup $lookup;

	protected function setUp(): void {
		parent::setUp();
		$this->lookup = new DeliveryStatusLookup( $this->links, $this->shipments );
	}

	public function test_a_link_opens_only_its_own_order_and_does_not_hold_the_order_key(): void {
		$first  = $this->order( 41 );
		$second = $this->order( 42 );
		$url    = $this->links->url_for( $first );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );

		self::assertStringNotContainsString( 'wc_order_41', $url );
		self::assertSame( $first, $this->lookup->by_link( 41, $query['delivery_key'] ) );
		self::assertNull( $this->lookup->by_link( 42, $query['delivery_key'] ) );
		self::assertNull( $this->lookup->by_link( 41, '' ) );
		self::assertNull( $this->lookup->by_link( 99, $query['delivery_key'] ) );
		self::assertNotSame( $url, $this->links->url_for( $second ) );
	}

	public function test_there_is_no_link_while_a_switch_is_off_or_the_page_is_not_public(): void {
		$order = $this->order( 41 );

		foreach ( [ 'enable_delivery_status_page', 'enable_shipment_records' ] as $flag ) {
			$this->flags->set( $flag, false );
			self::assertSame( '', $this->links->url_for( $order ), $flag );
			$this->flags->set( $flag, true );
		}

		$GLOBALS['cetech_de_test_page_status'] = [ self::PAGE => 'draft' ];
		self::assertSame( '', $this->links->url_for( $order ) );
	}

	public function test_an_order_with_only_virtual_products_has_no_link(): void {
		$virtual = new class() {
			public function needs_shipping(): bool {
				return false;
			}
		};
		$order   = new \WC_Order( [ 'id' => 5, 'order_key' => 'k', 'items' => [ new \WC_Order_Item_Product( [ 'id' => 1, 'product' => $virtual ] ) ] ] );

		self::assertSame( '', $this->links->url_for( $order ) );
	}

	/** @dataProvider contacts */
	public function test_the_order_number_needs_the_email_or_phone_of_that_order( string $contact, bool $found ): void {
		$this->order( 41 );
		self::assertSame( $found, null !== $this->lookup->by_contact( ' #41 ', $contact ) );
	}

	public static function contacts(): array {
		return [
			[ 'ama@example.test', true ],
			[ ' AMA@example.TEST ', true ],
			[ '0244123456', true ],
			[ '+233 24 412 3456', true ],
			[ '00233244123456', true ],
			[ 'other@example.test', false ],
			[ '0244123457', false ],
			[ '3456', false ],
			[ '', false ],
			[ '@', false ],
		];
	}

	public function test_an_order_without_contact_details_is_never_found(): void {
		$this->order( 41, [ 'billing_email' => '', 'billing_phone' => '' ] );
		self::assertNull( $this->lookup->by_contact( '41', '' ) );
		self::assertNull( $this->lookup->by_contact( '41', '@' ) );
		self::assertNull( $this->lookup->by_contact( 'abc', 'ama@example.test' ) );
	}

	public function test_drafts_erased_and_old_orders_are_closed(): void {
		$this->order( 41, [ 'status' => 'checkout-draft' ] );
		$this->order( 42, [ 'meta' => [ '_anonymized' => 'yes' ] ] );
		$this->order( 43, [ 'meta' => [ DeliveryDetailsEraser::ERASED_META => '2026-12-01T00:00:00Z' ] ] );
		$this->order( 44, [ 'date_modified' => new \DateTimeImmutable( '-91 days' ) ] );
		$recent = $this->order( 45, [ 'date_modified' => new \DateTimeImmutable( '-89 days' ) ] );

		foreach ( [ 41, 42, 43, 44 ] as $id ) {
			self::assertNull( $this->lookup->by_contact( (string) $id, 'ama@example.test' ), (string) $id );
		}
		self::assertSame( $recent, $this->lookup->by_contact( '45', 'ama@example.test' ) );
	}

	public function test_a_recent_shipment_change_keeps_an_old_order_open(): void {
		$order = $this->order( 44, [ 'date_modified' => new \DateTimeImmutable( '-200 days' ) ] );
		$this->shipments->update( $this->shipment( $order )->withNotes( 'On its way', null ) );

		self::assertSame( $order, $this->lookup->by_contact( '44', 'ama@example.test' ) );
	}

	public function test_tries_are_limited_per_order_number_and_per_address(): void {
		$per_order = 0;
		for ( $i = 0; $i < 20; ++$i ) {
			// Different addresses, one order, written in different ways.
			$per_order += (int) $this->lookup->may_try( '10.0.0.' . $i, 0 === $i % 2 ? '41' : ' #41' );
		}
		$per_client = 0;
		for ( $i = 0; $i < 60; ++$i ) {
			$per_client += (int) $this->lookup->may_try( '10.9.9.9', (string) ( 500 + $i ) );
		}

		// A clock minute may end during the test.
		self::assertContains( $per_order, [ 5, 10 ] );
		self::assertContains( $per_client, [ 30, 60 ] );
	}
}
