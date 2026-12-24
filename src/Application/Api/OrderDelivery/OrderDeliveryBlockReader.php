<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\OrderDelivery;

use CetechDeliveryEngine\Application\Api\PublicGroupReference;
use CetechDeliveryEngine\Application\Api\Shipments\ShipmentPublicView;
use CetechDeliveryEngine\Application\Order\OrderDeliveryGroupSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliveryLineSnapshot;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\Shipping\DeliveryGroupIdentity;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * The published, versioned delivery block of one order (DE-API-001/002/009; Commerce Bridge note §3).
 *
 * One entry per delivery group, built only from what the order already holds:
 * - the Delivery Engine shipping lines (the customer-paid amount and tax are the line's own);
 * - the frozen order and line snapshots (fulfilment choice, Delivery Option label, the pickup
 *   location's public name and address);
 * - the shipment records of the order;
 * - the frozen promised window, when one was frozen;
 * - the Delivery Area the order was priced for (the frozen area id decides which one; its code and
 *   name are read from the area record, so a later rename shows the new name) and the town name.
 * Nothing is recalculated from current configuration, and no internal id leaves the server.
 */
final class OrderDeliveryBlockReader {

	public const VERSION = 1;

	private const CHOICES = [ 'delivery', 'store_pickup' ];

	/** @var \Closure(int): mixed */
	private \Closure $order_loader;

	private readonly OrderShippingLineReader $lines;

	/** @var array<int, array{code: string, name: ?string}|null> Areas already read in this request. */
	private array $areas = [];

	/**
	 * @param (callable(int): mixed)|null $order_loader Production uses wc_get_order().
	 */
	public function __construct(
		private readonly OrderDeliverySnapshotReader $snapshots,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly FrozenOrderPromiseReader $promises,
		private readonly PublicGroupReference $references,
		private readonly ShipmentPublicView $shipment_view,
		?OrderShippingLineReader $lines = null,
		?callable $order_loader = null,
		private readonly ?DestinationZoneRepositoryInterface $zones = null
	) {
		$this->lines        = $lines ?? new OrderShippingLineReader();
		$this->order_loader = null === $order_loader
			? ( static fn ( int $id ): mixed => ( function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null ) )
			: \Closure::fromCallable( $order_loader );
	}

	/**
	 * @return array<string, mixed>|null Null when no WooCommerce order has this id.
	 */
	public function for_order_id( int $order_id ): ?array {
		if ( $order_id <= 0 ) {
			return null;
		}
		$order = ( $this->order_loader )( $order_id );

		return $order instanceof \WC_Order && $order->get_id() === $order_id ? $this->for_order( $order ) : null;
	}

	/**
	 * @return array{version: int, order_id: int, currency: string, groups: list<array<string, mixed>>}
	 */
	public function for_order( \WC_Order $order ): array {
		$order_id = (int) $order->get_id();
		$currency = strtoupper( (string) $order->get_currency() );

		$package_groups = [];
		foreach ( $this->snapshots->read_package( $order )->snapshot?->groups ?? [] as $group ) {
			$package_groups[ $group->group_id ] = $group;
		}
		$line_facts = $this->line_facts( $order );
		$shipments  = [];
		foreach ( $this->shipments->findByOrderId( $order_id ) as $shipment ) {
			$shipments[ $shipment->delivery_group_id ][] = $shipment;
		}
		$promises = $this->promises->for_order( $order_id );

		// Entries in display order: the shipping lines first (one charge each), then snapshot
		// groups without a line, then shipment groups without either.
		$entries = [];
		$covered = [];
		foreach ( $this->lines->delivery_engine_lines( $order ) as $line ) {
			$entries[] = [ $line->group_id, $line ];
			if ( null !== $line->group_id ) {
				$covered[ $line->group_id ] = true;
			}
		}
		$orphans = array_filter( $package_groups, static fn ( OrderDeliveryGroupSnapshot $g ): bool => ! isset( $covered[ $g->group_id ] ) );
		uasort( $orphans, static fn ( OrderDeliveryGroupSnapshot $a, OrderDeliveryGroupSnapshot $b ): int => $a->display_index <=> $b->display_index );
		foreach ( $orphans as $group ) {
			$entries[]                  = [ $group->group_id, null ];
			$covered[ $group->group_id ] = true;
		}
		foreach ( array_keys( $shipments ) as $group_id ) {
			$group_id = (string) $group_id;
			if ( ! isset( $covered[ $group_id ] ) ) {
				$entries[]            = [ $group_id, null ];
				$covered[ $group_id ] = true;
			}
		}

		$groups = [];
		foreach ( $entries as [ $group_id, $line ] ) {
			$groups[] = $this->group(
				$order_id,
				$currency,
				$group_id,
				$line,
				null === $group_id ? null : ( $package_groups[ $group_id ] ?? null ),
				null === $group_id ? [] : ( $line_facts[ $group_id ] ?? [] ),
				null === $group_id ? [] : ( $shipments[ $group_id ] ?? [] ),
				null === $group_id ? null : ( $promises[ $group_id ] ?? null )
			);
		}

		return [
			'version'  => self::VERSION,
			'order_id' => $order_id,
			'currency' => $currency,
			'groups'   => $groups,
		];
	}

	/**
	 * @param array{labels?: list<string>, choices?: list<string>, pickup_name?: string, pickup_address?: string, area_id?: int, town?: string} $facts
	 * @param list<Shipment>                                                                                                                         $shipments
	 *
	 * @return array<string, mixed>
	 */
	private function group(
		int $order_id,
		string $currency,
		?string $group_id,
		?OrderShippingLine $line,
		?OrderDeliveryGroupSnapshot $package_group,
		array $facts,
		array $shipments,
		mixed $promise
	): array {
		$choice = $this->choice( $group_id, $package_group, $facts, $shipments );
		$label  = $line?->title;
		if ( null === $label || '' === $label ) {
			$label = self::text( $package_group?->shipping_method_label );
		}
		$option = self::text( $facts['labels'][0] ?? null );
		if ( null === $option && [] !== $shipments && ! $shipments[0]->isPickup() ) {
			$option = self::text( $shipments[0]->delivery_offer_public_label );
		}
		$pickup = null;
		if ( 'store_pickup' === $choice && ( isset( $facts['pickup_name'] ) || isset( $facts['pickup_address'] ) ) ) {
			$pickup = [
				'name'    => $facts['pickup_name'] ?? null,
				'address' => $facts['pickup_address'] ?? null,
			];
		}

		return [
			'group_ref'         => null !== $group_id
				? $this->references->for_group( $order_id, $group_id )
				: $this->references->for_shipping_line( $order_id, (int) $line?->id ),
			'shipping_line_id'  => $line?->id,
			'fulfilment_choice' => $choice,
			'label'             => '' === (string) $label ? null : $label,
			'delivery_option'   => $option,
			'amount'            => $line?->total,
			'tax'               => $line?->total_tax,
			'currency'          => $currency,
			'pickup_location'   => $pickup,
			'delivery_area'     => 'delivery' === $choice ? $this->area( $facts['area_id'] ?? $this->shipment_area_id( $shipments ) ) : null,
			'place'             => 'delivery' === $choice && isset( $facts['town'] ) ? [ 'name' => $facts['town'] ] : null,
			'promised_window'   => $promise instanceof PromiseDisplay
				? [
					'from'     => $promise->from_date,
					'to'       => $promise->to_date,
					'timezone' => $promise->timezone,
				]
				: null,
			'shipments'         => array_map( fn ( Shipment $s ): array => $this->shipment_view->reference( $s ), $shipments ),
		];
	}

	/**
	 * @param array{choices?: list<string>} $facts
	 * @param list<Shipment>                $shipments
	 */
	private function choice( ?string $group_id, ?OrderDeliveryGroupSnapshot $package_group, array $facts, array $shipments ): ?string {
		$candidates = [ $package_group?->fulfilment_choice ];
		if ( null !== $group_id ) {
			$candidates[] = DeliveryGroupIdentity::parse( $group_id )['choice'] ?? null;
		}
		$recorded = array_values( array_unique( $facts['choices'] ?? [] ) );
		if ( 1 === count( $recorded ) ) {
			$candidates[] = $recorded[0];
		}
		if ( [] !== $shipments ) {
			$candidates[] = $shipments[0]->fulfilment_choice;
		}
		foreach ( $candidates as $candidate ) {
			if ( in_array( $candidate, self::CHOICES, true ) ) {
				return $candidate;
			}
		}

		return null;
	}

	/**
	 * @param list<Shipment> $shipments
	 */
	private function shipment_area_id( array $shipments ): ?int {
		foreach ( $shipments as $shipment ) {
			if ( null !== $shipment->destination_zone_id && $shipment->destination_zone_id > 0 ) {
				return $shipment->destination_zone_id;
			}
		}

		return null;
	}

	/**
	 * The code and name of a Delivery Area; null when the area no longer exists.
	 *
	 * @return array{code: string, name: ?string}|null
	 */
	private function area( ?int $area_id ): ?array {
		if ( null === $area_id || null === $this->zones ) {
			return null;
		}
		if ( ! array_key_exists( $area_id, $this->areas ) ) {
			$row  = $this->zones->findById( $area_id );
			$code = self::text( isset( $row['internal_code'] ) ? (string) $row['internal_code'] : null );

			$this->areas[ $area_id ] = null === $code ? null : [
				'code' => $code,
				'name' => self::text( isset( $row['public_label'] ) ? (string) $row['public_label'] : null )
					?? self::text( isset( $row['internal_name'] ) ? (string) $row['internal_name'] : null ),
			];
		}

		return $this->areas[ $area_id ];
	}

	/**
	 * Public facts per group from the frozen line snapshots. Of the delivery address and matching
	 * location only the town name is read; street, postcode, recipient, phone and location
	 * identities never are, nor are rule and rate-card ids. The area id is used only to look up the
	 * area's code and name.
	 *
	 * @return array<string, array{labels?: list<string>, choices?: list<string>, pickup_name?: string, pickup_address?: string, area_id?: int, town?: string}>
	 */
	private function line_facts( \WC_Order $order ): array {
		$facts = [];
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$snapshot = $this->snapshots->read_line( $item )->snapshot;
			$group_id = $snapshot?->delivery_group_id;
			if ( null === $snapshot || null === $group_id || '' === $group_id ) {
				continue;
			}
			$facts[ $group_id ] ??= [];
			$label = self::text( $snapshot->delivery_offer_public_label );
			if ( null !== $label ) {
				$facts[ $group_id ]['labels'][] = $label;
			}
			$facts[ $group_id ]['choices'][] = $snapshot->fulfilment_choice;
			if ( 'delivery' === $snapshot->fulfilment_choice ) {
				if ( null !== $snapshot->destination_zone_id ) {
					$facts[ $group_id ]['area_id'] ??= $snapshot->destination_zone_id;
				}
				$town = $this->town( $order, $snapshot );
				if ( null !== $town ) {
					$facts[ $group_id ]['town'] ??= $town;
				}
			}
			if ( 'store_pickup' === $snapshot->fulfilment_choice ) {
				$name    = self::text( $snapshot->pickup_location_label );
				$address = self::text( $snapshot->pickup_address );
				if ( null !== $name && ! isset( $facts[ $group_id ]['pickup_name'] ) ) {
					$facts[ $group_id ]['pickup_name'] = $name;
				}
				if ( null !== $address && ! isset( $facts[ $group_id ]['pickup_address'] ) ) {
					$facts[ $group_id ]['pickup_address'] = $address;
				}
			}
		}

		return $facts;
	}

	/**
	 * The town this line was delivered to. A line without a per-item destination (snapshot version
	 * 1) went to the order's own address, so the order's town is used for it.
	 */
	private function town( \WC_Order $order, OrderDeliveryLineSnapshot $snapshot ): ?string {
		foreach ( [ $snapshot->delivery_address, $snapshot->matching_location ] as $place ) {
			$town = is_string( $place['city'] ?? null ) ? self::text( $place['city'] ) : null;
			if ( null !== $town ) {
				return $town;
			}
		}
		if ( null !== $snapshot->customer_context_version ) {
			return null;
		}

		return self::text( (string) $order->get_shipping_city() ) ?? self::text( (string) $order->get_billing_city() );
	}

	private static function text( ?string $value ): ?string {
		$value = trim( wp_strip_all_tags( (string) $value ) );

		return '' === $value ? null : $value;
	}
}
