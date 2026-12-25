<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Order;

use CetechDeliveryEngine\Application\PromiseDates\{FrozenOrderPromiseReader, PromiseDateProvider, PromiseDateRequest, PromiseDisplay};

/**
 * Freezes the promised window per delivery group when an order is placed (authorization
 * decision 6; lane L2a deliverable 3).
 *
 * - Runs on `woocommerce_checkout_order_processed` (Classic) and
 *   `woocommerce_store_api_checkout_order_processed` (Blocks), after the line snapshots are written,
 *   and only while `enable_promised_dates` is on.
 * - Draft orders (`checkout-draft`) are never frozen; they may still change.
 * - Write once, with one exception: an order that already carries `_cetech_de_promise_snapshot`
 *   (even an unreadable one) is never written again, and nothing recomputes it from current rules.
 * - The exception is a resumed checkout. WooCommerce reuses an unpaid order (`pending` or `failed`)
 *   when the shopper places it again, perhaps days later, and replaces its lines. A readable value
 *   is then evaluated again at that moment, unless the order already has a shipment.
 * - PromiseDateAfterPayment holds the only other exception: a payment that came too late.
 * - Per group: every delivery line must have a promise, and the group promise is the latest
 *   start and latest end of its lines (a group ships together). A group with a pickup line, an
 *   unknown Delivery Option or a line without a promise is left out, so it keeps the M2 text.
 * - The first value is evaluated at the order's creation time and written even when no group has a
 *   promise, which marks the order as evaluated.
 * - It never throws into checkout.
 */
final class PromiseOrderFreeze {

	public const DRAFT_STATUS = 'checkout-draft';

	/** WooCommerce resumes a checkout only for an order in one of these statuses. */
	private const RESUMABLE_STATUSES = [ 'pending', 'failed' ];

	private \Closure $enabled;
	private \Closure $runtime_id;
	private \Closure $line_snapshots;
	private \Closure $clock;
	private ?\Closure $has_shipment;

	/**
	 * @param callable(): bool                                          $enabled        The `enable_promised_dates` switch.
	 * @param callable(): string                                        $runtime_id     The process runtime id (PromiseRuntimeIdentity).
	 * @param (callable(\WC_Order): list<OrderDeliveryLineSnapshot>)|null $line_snapshots Only for tests; defaults to the saved line snapshots.
	 * @param (callable(): \DateTimeImmutable)|null                     $clock          Only for tests; used when the order has no creation date or is resumed.
	 * @param (callable(int): bool)|null                                $has_shipment   Whether the order already has a shipment; without it a frozen value is never replaced.
	 */
	public function __construct( private PromiseDateProvider $provider, callable $enabled, callable $runtime_id, ?callable $line_snapshots = null, ?callable $clock = null, ?callable $has_shipment = null ) {
		$this->enabled = \Closure::fromCallable( $enabled );
		$this->runtime_id = \Closure::fromCallable( $runtime_id );
		$this->line_snapshots = \Closure::fromCallable( $line_snapshots ?? [ self::class, 'saved_line_snapshots' ] );
		$this->clock = \Closure::fromCallable( $clock ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
		$this->has_shipment = null === $has_shipment ? null : \Closure::fromCallable( $has_shipment );
	}

	public function register(): void {
		// After OrderDeliverySnapshotPersister (priority 10) and before the emergency final check.
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'freeze_classic' ], 20, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'freeze' ], 20, 1 );
	}

	public function freeze_classic( mixed $order_id, mixed $posted_data = null, mixed $order = null ): void {
		unset( $posted_data );
		try {
			if ( ! $order instanceof \WC_Order && function_exists( 'wc_get_order' ) ) { $order = wc_get_order( (int) $order_id ); }
			if ( $order instanceof \WC_Order ) { $this->freeze( $order ); }
		} catch ( \Throwable ) {
			return;
		}
	}

	/** @return bool True when this call wrote the frozen value. */
	public function freeze( mixed $order ): bool {
		try {
			if ( ! $order instanceof \WC_Order || true !== ( $this->enabled )() || self::DRAFT_STATUS === $order->get_status() ) { return false; }
			$existing = $order->get_meta( FrozenOrderPromiseReader::META_KEY, true );
			$resumed = null !== $existing && false !== $existing && '' !== $existing && [] !== $existing;
			if ( $resumed && ! $this->may_replace( $order, $existing ) ) { return false; }
			$at = $resumed ? ( $this->clock )() : ( self::placed_at( $order ) ?? ( $this->clock )() );
			$groups = self::group_promises( ( $this->line_snapshots )( $order ), $at, $this->provider );
			$order->update_meta_data( FrozenOrderPromiseReader::META_KEY, PromiseOrderFreezeSnapshot::encode( $groups, ( $this->runtime_id )() ) );
			$order->save();

			return true;
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function may_replace( \WC_Order $order, mixed $existing ): bool {
		return null !== $this->has_shipment
			&& in_array( $order->get_status(), self::RESUMABLE_STATUSES, true )
			&& null !== PromiseOrderFreezeSnapshot::decode( $existing )
			&& false === ( $this->has_shipment )( $order->get_id() );
	}

	/**
	 * @param list<OrderDeliveryLineSnapshot> $lines
	 * @return array<string, PromiseDisplay> Keyed by delivery group id.
	 */
	public static function group_promises( array $lines, \DateTimeImmutable $at, PromiseDateProvider $provider ): array {
		$promises = []; $blocked = [];
		foreach ( $lines as $line ) {
			if ( ! $line instanceof OrderDeliveryLineSnapshot ) { continue; }
			$group = $line->delivery_group_id;
			if ( null === $group || '' === $group ) { continue; }
			$promise = null;
			if ( PromiseDateRequest::CHOICE_DELIVERY === $line->fulfilment_choice && null !== $line->delivery_offer_id && $line->delivery_offer_id > 0 && $line->product_id > 0 ) {
				try {
					$availability = 1 === preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $line->fulfilment_availability ) ? $line->fulfilment_availability : null;
					$zone = null !== $line->destination_zone_id && $line->destination_zone_id > 0 ? $line->destination_zone_id : null;
					$promise = $provider->promise_for( new PromiseDateRequest( $line->product_id, max( 0, (int) $line->variation_id ), PromiseDateRequest::CHOICE_DELIVERY, $line->delivery_offer_id, $zone, null, $availability, $at, max( 1, $line->quantity ) ) );
				} catch ( \Throwable ) {
					$promise = null;
				}
			}
			if ( null === $promise ) { $blocked[ $group ] = true; continue; }
			$promises[ $group ][] = $promise;
		}

		$out = [];
		foreach ( $promises as $group => $list ) {
			if ( isset( $blocked[ $group ] ) ) { continue; }
			$combined = self::combine( $list );
			if ( null !== $combined ) { $out[ (string) $group ] = $combined; }
		}
		ksort( $out, SORT_STRING );

		return $out;
	}

	/** @return list<OrderDeliveryLineSnapshot> */
	public static function saved_line_snapshots( \WC_Order $order ): array {
		$reader = new OrderDeliverySnapshotReader(); $out = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) { continue; }
			$snapshot = $reader->read_line( $item )->snapshot;
			if ( null !== $snapshot ) { $out[] = $snapshot; }
		}

		return $out;
	}

	/** @param list<PromiseDisplay> $list */
	private static function combine( array $list ): ?PromiseDisplay {
		$latest = $list[0]; $from = $latest->from_date;
		foreach ( $list as $promise ) {
			if ( $promise->timezone !== $latest->timezone ) { return null; }
			if ( $promise->from_date > $from ) { $from = $promise->from_date; }
			if ( $promise->to_date > $latest->to_date ) { $latest = $promise; }
		}

		return PromiseDisplay::window( $from, max( $from, $latest->to_date ), $latest->timezone, $latest->rule_reference );
	}

	private static function placed_at( \WC_Order $order ): ?\DateTimeImmutable {
		$created = $order->get_date_created();
		if ( ! $created instanceof \DateTimeInterface ) { return null; }

		return \DateTimeImmutable::createFromInterface( $created )->setTimezone( new \DateTimeZone( 'UTC' ) );
	}
}
