<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\Order\{OrderDeliveryLineSnapshot, PromiseOrderFreeze, PromiseOrderFreezeReader, PromiseOrderFreezeSnapshot};
use CetechDeliveryEngine\Application\PromiseDates\{FrozenOrderPromiseReader, NullFrozenOrderPromiseReader, PromiseDateProvider, PromiseDateRangeFormatter, PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Application\PromiseRules\FrozenShipmentEstimate;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PromiseRulesModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\FrozenPromiseOrderMetaBox;
use PHPUnit\Framework\TestCase;

/** Freeze at placement, the frozen reader, the staff view and shipment reconciliation (L2a deliverable 3). */
final class PromiseOrderFreezeTest extends TestCase {
	private const PLACED = '2026-11-30 10:00:00';

	protected function tearDown(): void { unset( $GLOBALS['cetech_de_test_options'], $GLOBALS['cetech_de_test_actions'], $GLOBALS['cetech_de_test_caps'] ); }

	/** Test windows by Delivery Option id; null means no rule applies. */
	private function provider( array $by_offer ): PromiseDateProvider {
		return new class( $by_offer ) implements PromiseDateProvider {
			/** @var list<PromiseDateRequest> */
			public array $requests = [];
			public function __construct( private array $by_offer ) {}
			public function promise_for( PromiseDateRequest $request ): ?PromiseDisplay {
				$this->requests[] = $request; $window = $this->by_offer[ $request->delivery_offer_id ] ?? null;
				return null === $window ? null : PromiseDisplay::window( $window[0], $window[1], 'Europe/London', 'promise:offer-' . $request->delivery_offer_id . ':' . $window[2] );
			}
		};
	}

	private static function line( string $group, ?int $offer, string $choice = 'delivery' ): OrderDeliveryLineSnapshot {
		return new OrderDeliveryLineSnapshot( contract_version: '1', snapshot_version: '1', product_id: 41, variation_id: null, fulfilment_availability: 'in_warehouse', fulfilment_choice: $choice, delivery_offer_id: $offer, delivery_offer_public_label: 'Test option', delivery_offer_public_description: null, estimate_text: '2-4 working days', rule_id: null, destination_zone_id: 5, quantity: 2, currency_code: 'GBP', quoted_amount: null, quote_status: 'quoted', rate_card_id: null, rate_card_code: null, snapshotted_at: '2026-11-30 09:59:00', delivery_group_id: $group );
	}

	private static function order( string $status = 'processing', array $meta = [] ): \WC_Order {
		return new \WC_Order( [ 'id' => 77, 'status' => $status, 'date_created' => new \DateTimeImmutable( self::PLACED, new \DateTimeZone( 'UTC' ) ), 'meta' => $meta ] );
	}

	private function freeze( PromiseDateProvider $provider, array $lines, bool $enabled = true ): PromiseOrderFreeze {
		return new PromiseOrderFreeze( $provider, static fn(): bool => $enabled, static fn(): string => 'tz-2025.2-c1', static fn(): array => $lines );
	}

	private static function uuid( string $seed ): string { $h = hash( 'sha256', $seed ); return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 ); }

	public function test_placement_freezes_one_window_per_group_with_the_runtime(): void {
		$provider = $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ], 14 => [ '2026-12-03', '2026-12-03', self::uuid( 'b' ) ] ] );
		$order = self::order();
		self::assertTrue( $this->freeze( $provider, [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ), self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 14 ), self::line( 'in_warehouse|delivery|2-l3-s1|m_0f1e2d3c4b5a6978', 12 ) ] )->freeze( $order ) );
		$raw = $order->get_meta( FrozenOrderPromiseReader::META_KEY );
		self::assertSame( [ 'format', 'groups', 'runtime' ], array_keys( json_decode( $raw, true ) ) );
		$frozen = PromiseOrderFreezeSnapshot::decode( $raw );
		self::assertSame( 'tz-2025.2-c1', $frozen['runtime'] );
		// A group ships together: latest start and latest end of its lines.
		self::assertSame( [ '2026-12-03', '2026-12-04', 'promise:offer-12:' . self::uuid( 'a' ) ], [ $frozen['groups']['in_warehouse|delivery|1|d82e40d783c5fcdd']->from_date, $frozen['groups']['in_warehouse|delivery|1|d82e40d783c5fcdd']->to_date, $frozen['groups']['in_warehouse|delivery|1|d82e40d783c5fcdd']->rule_reference ] );
		self::assertSame( [ '2026-12-02', '2026-12-04' ], [ $frozen['groups']['in_warehouse|delivery|2-l3-s1|m_0f1e2d3c4b5a6978']->from_date, $frozen['groups']['in_warehouse|delivery|2-l3-s1|m_0f1e2d3c4b5a6978']->to_date ] );
		// Evaluated at the order's creation time, with the line's facts.
		self::assertSame( '2026-11-30 10:00:00', $provider->requests[0]->at->format( 'Y-m-d H:i:s' ) );
		self::assertSame( [ 5, 'in_warehouse', 2 ], [ $provider->requests[0]->destination_zone_id, $provider->requests[0]->fulfilment_availability, $provider->requests[0]->quantity ] );
		$reader = new PromiseOrderFreezeReader( static fn( int $id ): ?\WC_Order => 77 === $id ? $order : null );
		self::assertSame( [ 'in_warehouse|delivery|1|d82e40d783c5fcdd', 'in_warehouse|delivery|2-l3-s1|m_0f1e2d3c4b5a6978' ], array_keys( $reader->for_order( 77 ) ) ); self::assertEquals( $frozen['groups']['in_warehouse|delivery|1|d82e40d783c5fcdd'], $reader->for_order( 77 )['in_warehouse|delivery|1|d82e40d783c5fcdd'] );
	}

	public function test_written_once_and_never_recomputed(): void {
		$order = self::order(); $first = $this->freeze( $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] ), [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] );
		self::assertTrue( $first->freeze( $order ) ); $raw = $order->get_meta( FrozenOrderPromiseReader::META_KEY );
		$changed = $this->provider( [ 12 => [ '2026-12-09', '2026-12-11', self::uuid( 'c' ) ] ] );
		self::assertFalse( $this->freeze( $changed, [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] )->freeze( $order ) ); self::assertSame( $raw, $order->get_meta( FrozenOrderPromiseReader::META_KEY ) ); self::assertSame( [], $changed->requests );
		$unreadable = self::order( 'processing', [ FrozenOrderPromiseReader::META_KEY => '{"format":9}' ] );
		self::assertFalse( $first->freeze( $unreadable ) ); self::assertSame( '{"format":9}', $unreadable->get_meta( FrozenOrderPromiseReader::META_KEY ) );
	}

	public function test_a_resumed_unpaid_checkout_gets_the_window_of_that_moment(): void {
		$old = $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] ); $lines = [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ];
		$resume = function ( \WC_Order $order, ?callable $has_shipment ) use ( $lines ): array {
			$new = $this->provider( [ 12 => [ '2026-12-09', '2026-12-11', self::uuid( 'c' ) ] ] );
			$freeze = new PromiseOrderFreeze( $new, static fn(): bool => true, static fn(): string => 'tz-2025.2-c1', static fn(): array => $lines, static fn(): \DateTimeImmutable => new \DateTimeImmutable( '2026-12-07 09:00:00', new \DateTimeZone( 'UTC' ) ), $has_shipment );
			return [ $freeze->freeze( $order ), PromiseOrderFreezeSnapshot::decode( $order->get_meta( FrozenOrderPromiseReader::META_KEY ) )['groups']['in_warehouse|delivery|1|d82e40d783c5fcdd']->to_date ?? null, $new->requests ];
		};
		$none = static fn( int $order_id ): bool => 77 !== $order_id;
		foreach ( [ 'pending', 'failed' ] as $status ) {
			$order = self::order( $status ); self::assertTrue( $this->freeze( $old, $lines )->freeze( $order ) );
			[ $written, $to, $requests ] = $resume( $order, $none );
			self::assertTrue( $written, $status ); self::assertSame( '2026-12-11', $to );
			self::assertSame( '2026-12-07 09:00:00', $requests[0]->at->format( 'Y-m-d H:i:s' ), 'Not the time the order was first created.' );
		}
		$gone = static fn(): bool => throw new \RuntimeException( 'storage down' );
		foreach ( [ [ 'processing', $none ], [ 'on-hold', $none ], [ 'completed', $none ], [ 'pending', static fn(): bool => true ], [ 'pending', $gone ], [ 'pending', null ] ] as [ $status, $has_shipment ] ) {
			$order = self::order( $status ); $this->freeze( $old, $lines )->freeze( $order );
			self::assertSame( [ false, '2026-12-04', [] ], $resume( $order, $has_shipment ), $status );
		}
		$unreadable = self::order( 'pending', [ FrozenOrderPromiseReader::META_KEY => '{"format":9}' ] );
		self::assertFalse( $resume( $unreadable, $none )[0] ); self::assertSame( '{"format":9}', $unreadable->get_meta( FrozenOrderPromiseReader::META_KEY ) );
	}

	public function test_drafts_switch_off_and_non_orders_are_not_frozen(): void {
		$provider = $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] );
		$draft = self::order( PromiseOrderFreeze::DRAFT_STATUS );
		self::assertFalse( $this->freeze( $provider, [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] )->freeze( $draft ) ); self::assertSame( '', $draft->get_meta( FrozenOrderPromiseReader::META_KEY ) );
		$off = self::order();
		self::assertFalse( $this->freeze( $provider, [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ], false )->freeze( $off ) ); self::assertSame( '', $off->get_meta( FrozenOrderPromiseReader::META_KEY ) );
		self::assertFalse( $this->freeze( $provider, [] )->freeze( 77 ) ); self::assertSame( [], $provider->requests );
	}

	public function test_groups_without_a_complete_promise_keep_the_m2_text_and_the_order_is_marked_evaluated(): void {
		$provider = $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] );
		$order = self::order();
		$this->freeze( $provider, [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ), self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 99 ), self::line( 'in_warehouse|delivery|2-l3-s1|m_0f1e2d3c4b5a6978', 12, 'store_pickup' ), self::line( 'g-3', null ), self::line( '', 12 ) ] )->freeze( $order );
		$frozen = PromiseOrderFreezeSnapshot::decode( $order->get_meta( FrozenOrderPromiseReader::META_KEY ) );
		self::assertSame( [], $frozen['groups'] ); self::assertCount( 2, $provider->requests, 'Pickup and unknown options are never asked.' );
	}

	public function test_classic_hook_and_registration(): void {
		$order = self::order(); $freeze = $this->freeze( $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] ), [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] );
		$freeze->freeze_classic( 77, [], $order ); self::assertNotSame( '', $order->get_meta( FrozenOrderPromiseReader::META_KEY ) );
		$freeze->register();
		self::assertSame( 20, $GLOBALS['cetech_de_test_actions']['woocommerce_checkout_order_processed'][0]['priority'] );
		self::assertSame( 3, $GLOBALS['cetech_de_test_actions']['woocommerce_checkout_order_processed'][0]['args'] );
		self::assertSame( 20, $GLOBALS['cetech_de_test_actions']['woocommerce_store_api_checkout_order_processed'][0]['priority'] );
	}

	public function test_unknown_or_malformed_snapshots_read_as_empty(): void {
		$good = PromiseOrderFreezeSnapshot::encode( [ 'in_warehouse|delivery|1|d82e40d783c5fcdd' => PromiseDisplay::window( '2026-12-02', '2026-12-04', 'Europe/London', 'promise:site:' . self::uuid( 'a' ) ) ], 'tz-2025.2-c1' );
		self::assertNotNull( PromiseOrderFreezeSnapshot::decode( $good ) );
		$bad = [ '', 'not json', '{"format":2,"groups":{},"runtime":"tz-2025.2-c1"}', '{"groups":{},"format":1,"runtime":"tz-2025.2-c1"}', '{"format":1,"groups":{"g 1":{}},"runtime":"tz-2025.2-c1"}', '{"format":1,"groups":[],"runtime":"bad id!"}', str_replace( '2026-12-04', '2026-11-01', $good ), [ 'format' => 1 ], 42 ];
		foreach ( $bad as $raw ) {
			self::assertNull( PromiseOrderFreezeSnapshot::decode( $raw ) );
			self::assertSame( [], ( new PromiseOrderFreezeReader( static fn(): \WC_Order => self::order( 'processing', [ FrozenOrderPromiseReader::META_KEY => $raw ] ) ) )->for_order( 77 ) );
		}
		self::assertSame( [], ( new PromiseOrderFreezeReader( static fn(): mixed => throw new \RuntimeException( 'gone' ) ) )->for_order( 77 ) );
		self::assertSame( [], ( new PromiseOrderFreezeReader( static fn(): mixed => null ) )->for_order( 0 ) );
		self::assertSame( [], PromiseOrderFreezeSnapshot::decode( PromiseOrderFreezeSnapshot::encode( [], 'tz-2025.2-c1' ) )['groups'] );
	}

	public function test_shipment_original_estimate_is_the_frozen_promise(): void {
		$order = self::order(); $this->freeze( $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] ), [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] )->freeze( $order );
		$formatter = new PromiseDateRangeFormatter( static fn(): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-30' ) );
		$estimate = new FrozenShipmentEstimate( new PromiseOrderFreezeReader( static fn(): \WC_Order => $order ), $formatter );
		self::assertSame( 'Delivery between Wed 2 Dec and Fri 4 Dec', $estimate->original_text( 77, 'in_warehouse|delivery|1|d82e40d783c5fcdd', '2-4 working days' ) );
		self::assertSame( '2-4 working days', $estimate->original_text( 77, 'g-9', '2-4 working days' ), 'A group without a frozen promise keeps the M2 text.' );
		self::assertSame( '2-4 working days', ( new FrozenShipmentEstimate( new NullFrozenOrderPromiseReader(), $formatter ) )->original_text( 77, 'in_warehouse|delivery|1|d82e40d783c5fcdd', '2-4 working days' ), 'Switch off.' );
	}

	public function test_staff_order_view_shows_the_frozen_value_to_staff_only(): void {
		$order = self::order(); $this->freeze( $this->provider( [ 12 => [ '2026-12-02', '2026-12-04', self::uuid( 'a' ) ] ] ), [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] )->freeze( $order );
		$box = new FrozenPromiseOrderMetaBox( new PromiseOrderFreezeReader( static fn( int $id ): ?\WC_Order => 77 === $id ? $order : null ), new PromiseDateRangeFormatter( static fn(): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-30' ) ) );
		self::assertSame( '', $box->html( 77 ), 'No capability, no output.' );
		$GLOBALS['cetech_de_test_caps']['edit_shop_order'] = true;
		$html = $box->html( 77 );
		self::assertStringContainsString( 'Delivery between Wed 2 Dec and Fri 4 Dec', $html ); self::assertStringContainsString( 'promise:offer-12:' . self::uuid( 'a' ), $html ); self::assertStringContainsString( 'tz-2025.2-c1', $html );
		self::assertStringContainsString( 'No promised delivery date was frozen', $box->html( 78 ) );
		$empty = self::order(); $this->freeze( $this->provider( [] ), [ self::line( 'in_warehouse|delivery|1|d82e40d783c5fcdd', 12 ) ] )->freeze( $empty );
		self::assertStringContainsString( 'no promise rule applied', ( new FrozenPromiseOrderMetaBox( new PromiseOrderFreezeReader( static fn(): \WC_Order => $empty ), new PromiseDateRangeFormatter() ) )->html( 77 ) );
	}

	public function test_module_binds_the_frozen_reader_and_hooks_only_while_the_switch_is_on(): void {
		foreach ( [ false, true ] as $on ) {
			unset( $GLOBALS['cetech_de_test_actions'] );
			$GLOBALS['cetech_de_test_options'][ ( new FeatureFlags() )->option_name( PromiseRulesModule::SWITCH ) ] = $on ? '1' : '0';
			$container = new ServiceContainer(); $container->singleton( FeatureFlags::class, static fn(): FeatureFlags => new FeatureFlags() );
			$module = new PromiseRulesModule(); $module->register( $container ); $module->boot( $container );
			self::assertInstanceOf( $on ? PromiseOrderFreezeReader::class : NullFrozenOrderPromiseReader::class, $container->get( FrozenOrderPromiseReader::class ) );
			self::assertSame( $on, isset( $GLOBALS['cetech_de_test_actions']['woocommerce_store_api_checkout_order_processed'] ) );
			self::assertSame( $on, isset( $GLOBALS['cetech_de_test_actions']['woocommerce_checkout_order_processed'] ) );
			self::assertInstanceOf( FrozenShipmentEstimate::class, $container->get( FrozenShipmentEstimate::class ) );
		}
	}
}
