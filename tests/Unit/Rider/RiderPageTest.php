<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Application\Rider\RiderDeliveryService;
use CetechDeliveryEngine\Application\Rider\RiderLinks;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\RateLimitStore;
use CetechDeliveryEngine\Presentation\Rider\RiderPage;
use CetechDeliveryEngine\Support\Logger;

final class RiderPageTest extends RiderTestCase {

	private RiderPage $page;

	/** @var array<int, string> */
	private array $tokens = [];

	protected function setUp(): void {
		parent::setUp();
		$store      = new class() implements RateLimitStore {
			/** @var array<string, int> */
			private array $counts = [];

			public function increment( string $key, int $ttl_seconds ): ?int {
				return $this->counts[ $key ] = ( $this->counts[ $key ] ?? 0 ) + 1;
			}
		};
		$this->page = new RiderPage( $this->links, $this->service, new PublicRateLimiter( $store, fn (): int => $this->now->getTimestamp(), 3, fn (): string => $this->secret ), new Logger() );
		foreach ( [ $this->kofi, $this->esi ] as $id ) {
			$url                 = (string) $this->links->start( $id, 1 );
			$this->tokens[ $id ] = substr( $url, strpos( $url, '=' ) + 1 );
		}
	}

	/** @param array<string, mixed> $get */
	private function open( int $rider_id, array $get = [] ): array {
		return $this->page->answer( 'GET', [ RiderLinks::QUERY => $this->tokens[ $rider_id ] ] + $get, [], '192.0.2.1' );
	}

	/** @param array<string, mixed> $fields */
	private function tap( int $rider_id, string $do, Shipment $shipment, array $fields = [] ): string {
		$answer = $this->page->answer( 'POST', [ RiderLinks::QUERY => $this->tokens[ $rider_id ] ], [ 'do' => $do, 'delivery' => (string) $shipment->id ] + $fields, '192.0.2.1' );
		self::assertSame( 303, $answer['status'] );
		self::assertStringStartsWith( 'https://example.test/?', (string) $answer['location'] );
		self::assertStringEndsWith( '#d' . $shipment->id, (string) $answer['location'] );
		preg_match( '/&message=([a-z_]+)/', (string) $answer['location'], $found );

		return $found[1] ?? '';
	}

	public function test_it_shows_what_the_rider_needs_at_the_door(): void {
		$this->delivery( 1, $this->kofi );
		$html = $this->open( $this->kofi )['html'];

		foreach ( [ 'Deliveries for Kofi', 'Order 1', '1 Example Road', '024 412 3456', 'href="tel:', 'https://wa.me/233244123456', 'Blue gate', '2 × Widget', 'Collect GHS 250.00 in cash', 'All of it: GHS 250.00', 'Could not deliver' ] as $text ) {
			self::assertStringContainsString( $text, $html );
		}
		self::assertStringNotContainsString( '<script', $html );
	}

	public function test_nothing_of_another_rider_or_of_a_waiting_delivery_is_in_the_page(): void {
		$this->delivery( 1, $this->esi );
		$this->delivery( 2, $this->kofi, ShipmentStatus::AwaitingFulfilment );
		$this->delivery( 3, null );
		$html = $this->open( $this->kofi )['html'];

		self::assertStringContainsString( 'Order 2', $html );
		foreach ( [ 'Example Road', '412 3456', 'Blue gate', 'Order 1', 'Order 3', 'Esi' ] as $text ) {
			self::assertStringNotContainsString( $text, $html );
		}
	}

	public function test_a_tap_on_another_riders_delivery_is_refused(): void {
		$theirs = $this->delivery( 1, $this->esi );

		self::assertSame( 'not_yours', $this->tap( $this->kofi, 'delivered', $theirs, [ 'cash' => 'full', 'due' => '250.00' ] ) );
		self::assertSame( 'not_yours', $this->tap( $this->kofi, 'failed', $theirs, [ 'reason' => 'refused' ] ) );
		self::assertSame( 'not_yours', $this->tap( $this->kofi, 'start', $theirs ) );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $theirs ) );
	}

	public function test_the_buttons_save_and_lead_back_to_the_list(): void {
		$shipment = $this->delivery( 1, $this->kofi, ShipmentStatus::Dispatched );
		self::assertSame( 'started', $this->tap( $this->kofi, 'start', $shipment ) );
		self::assertSame( 'failed', $this->tap( $this->kofi, 'failed', $shipment, [ 'reason' => 'no_answer', 'note' => '' ] ) );
		self::assertSame( 'started', $this->tap( $this->kofi, 'start', $shipment ) );
		self::assertSame( 'amount_missing', $this->tap( $this->kofi, 'delivered', $shipment, [ 'cash' => 'other', 'amount' => '', 'due' => '250.00' ] ) );
		self::assertSame( 'delivered', $this->tap( $this->kofi, 'delivered', $shipment, [ 'cash' => 'full', 'amount' => '3', 'due' => '250.00' ] ) );
		self::assertSame( '250.00', $this->riders->delivery( $shipment->id )?->cash_collected );

		$html = $this->open( $this->kofi, [ 'message' => 'delivered', 'at' => (string) $shipment->id ] )['html'];
		self::assertStringContainsString( 'Saved: delivered.', $html );
		self::assertStringContainsString( 'Cash to bring to the shop: GHS 250.00', $html );
		self::assertStringNotContainsString( 'Example Road', $html, 'The address goes once it is delivered.' );
	}

	public function test_strange_input_is_harmless(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		self::assertSame( 'not_possible', $this->tap( $this->kofi, 'delete', $shipment ) );
		self::assertSame( 'amount_changed', $this->tap( $this->kofi, 'delivered', $shipment, [ 'cash' => [ 'full' ], 'amount' => [ '1' ], 'due' => [ '1' ] ] ) );
		self::assertStringNotContainsString( 'class="notice', $this->open( $this->kofi, [ 'message' => '<b>x</b>' ] )['html'] );
		self::assertSame( 403, $this->page->answer( 'GET', [ RiderLinks::QUERY => [ $this->tokens[ $this->kofi ] ] ], [], '192.0.2.9' )['status'] );
	}

	public function test_text_from_the_order_and_the_rider_is_escaped(): void {
		$this->riders->update( $this->kofi, 'Kofi <b>K</b>', '', true );
		$this->delivery( 1, $this->kofi, order: [ 'customer_note' => '"><script>alert(1)</script>', 'order_number' => '<i>1</i>' ] );
		$html = $this->open( $this->kofi )['html'];

		foreach ( [ '<script', '<b>', '<i>' ] as $tag ) {
			self::assertStringNotContainsString( $tag, $html );
		}
	}

	public function test_every_answer_stays_out_of_caches_frames_and_search_engines(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		foreach (
			[
				$this->open( $this->kofi ),
				$this->page->answer( 'GET', [ RiderLinks::QUERY => 'x' ], [], '192.0.2.1' ),
				$this->page->answer( 'POST', [ RiderLinks::QUERY => $this->tokens[ $this->kofi ] ], [ 'do' => 'start', 'delivery' => (string) $shipment->id ], '192.0.2.1' ),
			] as $answer
		) {
			self::assertStringContainsString( 'no-store', $answer['headers']['Cache-Control'] );
			self::assertSame( 'no-referrer', $answer['headers']['Referrer-Policy'] );
			self::assertStringContainsString( 'noindex', $answer['headers']['X-Robots-Tag'] );
			self::assertSame( 'DENY', $answer['headers']['X-Frame-Options'] );
			self::assertStringContainsString( "default-src 'none'", $answer['headers']['Content-Security-Policy'] );
		}
	}

	public function test_a_stopped_link_shows_nothing_and_saves_nothing(): void {
		$shipment = $this->delivery( 1, $this->kofi );
		$this->links->stop( $this->kofi );
		$answer = $this->open( $this->kofi );

		self::assertSame( 403, $answer['status'] );
		self::assertStringNotContainsString( 'Kofi', $answer['html'] );
		self::assertSame( 403, $this->page->answer( 'POST', [ RiderLinks::QUERY => $this->tokens[ $this->kofi ] ], [ 'do' => 'delivered', 'delivery' => (string) $shipment->id, 'cash' => 'full', 'due' => '250.00' ], '192.0.2.1' )['status'] );
		self::assertSame( ShipmentStatus::OutForDelivery, $this->saved_status( $shipment ) );
	}

	public function test_guessing_links_is_slowed_down_without_stopping_real_riders(): void {
		for ( $i = 0; $i < 3; ++$i ) {
			self::assertSame( 403, $this->page->answer( 'GET', [ RiderLinks::QUERY => "guess{$i}" ], [], '192.0.2.1' )['status'] );
		}
		$answer = $this->page->answer( 'GET', [ RiderLinks::QUERY => 'guess' ], [], '192.0.2.1' );
		self::assertSame( [ 429, '60' ], [ $answer['status'], $answer['headers']['Retry-After'] ?? null ] );
		self::assertSame( 200, $this->open( $this->kofi )['status'], 'Riders of one phone network can share an address.' );
	}

	public function test_a_fault_gives_a_plain_message_and_no_details(): void {
		$this->secret = '';
		$log          = ini_set( 'error_log', '/dev/null' );
		$answer       = $this->open( $this->kofi );
		ini_set( 'error_log', (string) $log );

		self::assertSame( 503, $answer['status'] );
		self::assertStringNotContainsString( 'site key', $answer['html'] );
	}

	public function test_every_reason_is_offered(): void {
		$this->delivery( 1, $this->kofi );
		$html = $this->open( $this->kofi )['html'];
		foreach ( RiderDeliveryService::REASONS as $reason ) {
			self::assertStringContainsString( 'value="' . $reason . '"', $html );
		}
	}

	public function test_a_parcel_for_a_station_is_handed_to_the_station_and_leaves_the_list(): void {
		$shipment = $this->delivery( 1, $this->kofi, ShipmentStatus::Dispatched, option: 31 );
		update_option( StationDeliveryOptions::OPTION, [ 31 ] );
		$html = $this->open( $this->kofi )['html'];

		self::assertStringContainsString( 'Take this to the station', $html );
		self::assertStringContainsString( 'The station has it', $html );
		self::assertStringNotContainsString( 'I am on my way', $html );

		self::assertSame( 'at_station', $this->tap( $this->kofi, 'station', $shipment ) );
		self::assertSame( ShipmentStatus::InTransit, $this->shipments->findById( $shipment->id )?->status );
		self::assertStringNotContainsString( 'Order 1<', $this->open( $this->kofi )['html'] );
	}

	public function test_only_a_parcel_for_a_station_can_be_handed_to_one(): void {
		$shipment = $this->delivery( 1, $this->kofi, ShipmentStatus::Dispatched );

		self::assertSame( 'not_possible', $this->tap( $this->kofi, 'station', $shipment ) );
		self::assertSame( ShipmentStatus::Dispatched, $this->shipments->findById( $shipment->id )?->status );
	}
}
