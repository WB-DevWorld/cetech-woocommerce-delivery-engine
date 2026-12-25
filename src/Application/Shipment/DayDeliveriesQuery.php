<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use WC_Order;

/**
 * Sorts deliveries by the day they were promised for. Pickups are not deliveries and are left out.
 *
 * The day is the one frozen on the order. A delivery without one, or whose estimate staff changed
 * by hand (free text), has no day that can be read, so it is shown under "no fixed day" and never
 * guessed.
 */
final class DayDeliveriesQuery {

	public const VIEW_TODAY = 'today';
	public const VIEW_LATER = 'later';
	public const VIEW_DONE  = 'done';

	public const GROUP_LATE    = 'late';
	public const GROUP_TODAY   = 'today';
	public const GROUP_NO_DAY  = 'no_day';
	public const GROUP_LATER   = 'later';
	public const GROUP_DONE    = 'done';

	/** Orders are loaded for every open delivery, so the number is bounded. */
	public const LIMIT = 300;

	private const VIEW_GROUPS = [
		self::VIEW_TODAY => [ self::GROUP_LATE, self::GROUP_TODAY, self::GROUP_NO_DAY ],
		self::VIEW_LATER => [ self::GROUP_LATER ],
		self::VIEW_DONE  => [ self::GROUP_DONE ],
	];

	/** @var \Closure(): \DateTimeImmutable */
	private \Closure $clock;

	/** @var array<int, string> */
	private array $area_labels = [];

	/**
	 * @param (callable(): \DateTimeImmutable)|null $clock Only for tests; defaults to now in the site's time zone.
	 */
	public function __construct(
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly FrozenOrderPromiseReader $promises,
		private readonly DestinationZoneRepositoryInterface $zones,
		?callable $clock = null
	) {
		$this->clock = \Closure::fromCallable( $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', wp_timezone() ) );
	}

	/**
	 * @return list<string>
	 */
	public static function views(): array {
		return array_keys( self::VIEW_GROUPS );
	}

	public function now(): \DateTimeImmutable {
		return ( $this->clock )();
	}

	/**
	 * @param int|null $area_id Only this Delivery Area; 0 for deliveries without one; null for all.
	 */
	public function view( string $view, ?int $area_id = null ): DayDeliveries {
		$groups = self::VIEW_GROUPS[ $view ] ?? self::VIEW_GROUPS[ self::VIEW_TODAY ];
		$now    = $this->now();
		$found  = self::VIEW_DONE === $view
			? $this->shipments->findDeliveries( [ ShipmentStatus::Delivered ], self::LIMIT + 1, $now->setTime( 0, 0 )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) )
			: $this->shipments->findDeliveries( self::open_statuses(), self::LIMIT + 1 );
		$read   = array_slice( $found, 0, self::LIMIT );
		$orders = $this->workspace->orders_for( $read );
		$items  = [];
		$areas  = [];
		$rows   = array_fill_keys( $groups, [] );
		$kept   = [];

		foreach ( $read as $shipment ) {
			$promised = $this->promised_days( $shipment );
			$group    = $this->group( $shipment, $promised, $now->format( 'Y-m-d' ) );

			if ( ! isset( $rows[ $group ] ) ) {
				continue;
			}

			$area           = max( 0, (int) $shipment->destination_zone_id );
			$areas[ $area ] = $this->area_label( $area );

			if ( null === $area_id || $area_id === $area ) {
				$kept[] = [ $group, $shipment, $promised[1] ?? '', $area ];
			}
		}

		$items = $this->shipments->findItemsByShipmentIds( array_map( static fn ( array $entry ): int => $entry[1]->id, $kept ) );

		foreach ( $kept as [ $group, $shipment, $promised_to, $area ] ) {
			$rows[ $group ][] = $this->row( $shipment, $orders[ $shipment->order_id ] ?? null, $area, $items[ $shipment->id ] ?? [], $promised_to );
		}

		foreach ( $rows as $group => $list ) {
			usort( $list, self::compare( ... ) );
			$rows[ $group ] = $list;
		}

		asort( $areas, SORT_NATURAL | SORT_FLAG_CASE );

		return new DayDeliveries( array_filter( $rows ), $areas, count( $found ) > self::LIMIT );
	}

	/**
	 * @return list<ShipmentStatus>
	 */
	public static function open_statuses(): array {
		return array_values(
			array_filter(
				ShipmentStatus::cases(),
				static fn ( ShipmentStatus $status ): bool => $status->applies_to( '' ) && ! ShipmentStatusTransitionPolicy::is_terminal( $status )
			)
		);
	}

	/**
	 * @return array{0: string, 1: string}|null First and last promised day, or null without a fixed day.
	 */
	private function promised_days( Shipment $shipment ): ?array {
		$current = trim( (string) $shipment->eta_current );

		if ( '' !== $current && $current !== trim( (string) $shipment->eta_original ) ) {
			return null;
		}

		$promise = $this->promises->for_order( $shipment->order_id )[ $shipment->delivery_group_id ] ?? null;

		return null === $promise ? null : [ $promise->from_date, $promise->to_date ];
	}

	/**
	 * @param array{0: string, 1: string}|null $promised
	 */
	private function group( Shipment $shipment, ?array $promised, string $today ): string {
		if ( ShipmentStatus::Delivered === $shipment->status ) {
			return self::GROUP_DONE;
		}

		if ( null !== $promised && $promised[1] < $today ) {
			return self::GROUP_LATE;
		}

		// A rider who has it now is part of today, whatever day was promised.
		if ( ShipmentStatus::OutForDelivery === $shipment->status || ( null !== $promised && $promised[0] <= $today ) ) {
			return self::GROUP_TODAY;
		}

		return null === $promised ? self::GROUP_NO_DAY : self::GROUP_LATER;
	}

	/**
	 * @param list<\CetechDeliveryEngine\Domain\Shipment\ShipmentItem> $items
	 */
	private function row( Shipment $shipment, ?WC_Order $order, int $area, array $items, string $promised_to ): DayDeliveryRow {
		$ordered = $order?->get_date_created();

		return new DayDeliveryRow(
			$shipment,
			$this->workspace->order_number( $shipment, $order ),
			$this->workspace->order_edit_url( $order ),
			$this->workspace->customer_label( $order ),
			null === $order ? null : DeliveryContact::from_order( $order ),
			$area,
			$this->area_label( $area ),
			$items,
			$promised_to,
			$ordered instanceof \DateTimeInterface ? $ordered->format( 'Y-m-d' ) : '',
			null === $order ? null : self::unpaid_amount( $order )
		);
	}

	/** A delivery fee agreed after the order is in an order of its own and is collected with the goods. */
	private static function unpaid_amount( WC_Order $order ): ?float {
		$goods  = null === $order->get_date_paid() ? (float) $order->get_total() - (float) $order->get_total_refunded() : 0.0;
		$amount = $goods + FeeArrangementStore::fee_to_collect( $order );

		return $amount > 0 ? $amount : null;
	}

	private function area_label( int $area_id ): string {
		if ( ! isset( $this->area_labels[ $area_id ] ) ) {
			$zone  = $area_id > 0 ? $this->zones->findById( $area_id ) : null;
			$label = trim( (string) ( $zone['public_label'] ?? '' ) );
			$label = '' !== $label ? $label : trim( (string) ( $zone['internal_name'] ?? '' ) );

			$this->area_labels[ $area_id ] = '' !== $label ? $label : __( 'Area not known', 'cetech-woocommerce-delivery-engine' );
		}

		return $this->area_labels[ $area_id ];
	}

	/** One area after the other, so a rider's stops stand together; inside an area the oldest promise first. */
	private static function compare( DayDeliveryRow $a, DayDeliveryRow $b ): int {
		return strnatcasecmp( $a->area_label, $b->area_label )
			?: strcmp( $a->promised_to, $b->promised_to )
			?: $a->shipment->id <=> $b->shipment->id;
	}
}
