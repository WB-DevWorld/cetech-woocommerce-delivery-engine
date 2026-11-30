<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ServicePromise;

/**
 * One lead-time variant of a format-2 promise policy (lead's decision 1, lane L2a).
 *
 * Replaces the duration of one graph component for orders delivered to one Delivery Area, for one
 * fulfilment availability (for example `in_store` or `in_warehouse`), or for both. At least one of
 * the two must be named: a variant for "any area, any availability" would duplicate the policy's
 * own default and is refused. Lane L2b builds these from the staff screen with create().
 *
 * Matching (ServicePromisePolicy::for_destination()): per component, area and availability, then
 * area only, then availability only, then the component's own duration.
 */
final readonly class PromiseLeadTimeVariant implements \JsonSerializable {
	public const FORMAT = 1;
	private const FIELDS = [ 'format_version', 'destination_zone_id', 'fulfilment_availability', 'component_id', 'duration' ];

	private function __construct( private string $json ) {}

	/**
	 * @param int|null    $destination_zone_id     A Delivery Area id, or null for any area.
	 * @param string|null $fulfilment_availability For example `in_store`, or null for any availability.
	 * @param array       $duration                PromiseDuration facts: `format_version`, `min`, `max`, `unit`, `calendar`.
	 */
	public static function create( ?int $destination_zone_id, ?string $fulfilment_availability, string $component_id, array $duration ): self {
		return self::from_array( [ 'format_version' => self::FORMAT, 'destination_zone_id' => $destination_zone_id, 'fulfilment_availability' => $fulfilment_availability, 'component_id' => $component_id, 'duration' => $duration ] );
	}

	public static function from_array( array $data ): self {
		$data = PromiseJson::detach( $data, PromiseLimits::RECORD_BYTES ); PromiseShape::fields( $data, self::FIELDS );
		if ( self::FORMAT !== $data['format_version'] ) { PromiseShape::invalid(); }
		if ( null !== $data['destination_zone_id'] ) { PromiseShape::integer( $data['destination_zone_id'], 1 ); }
		if ( null !== $data['fulfilment_availability'] && ( ! is_string( $data['fulfilment_availability'] ) || 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $data['fulfilment_availability'] ) ) ) { PromiseShape::invalid(); }
		if ( null === $data['destination_zone_id'] && null === $data['fulfilment_availability'] ) { PromiseShape::invalid(); }
		PromiseShape::id( $data['component_id'] );
		$data['duration'] = PromiseDuration::from_array( PromiseShape::object( $data['duration'] ) )->private_facts();
		$ordered = []; foreach ( self::FIELDS as $field ) { $ordered[ $field ] = $data[ $field ]; }

		return new self( PromiseJson::encode( $ordered, PromiseLimits::RECORD_BYTES ) );
	}

	public function private_facts(): array { return PromiseJson::decode( $this->json, PromiseLimits::RECORD_BYTES ); }
	public function destination_zone_id(): ?int { return $this->private_facts()['destination_zone_id']; }
	public function fulfilment_availability(): ?string { return $this->private_facts()['fulfilment_availability']; }
	public function component_id(): string { return $this->private_facts()['component_id']; }
	public function duration(): PromiseDuration { return PromiseDuration::from_array( $this->private_facts()['duration'] ); }

	/** The match key that must be unique within one policy. */
	public function match_key(): string { $facts = $this->private_facts(); return $facts['component_id'] . '|' . ( $facts['destination_zone_id'] ?? '*' ) . '|' . ( $facts['fulfilment_availability'] ?? '*' ); }

	/**
	 * How specifically it matches a destination: 3 for area and availability, 2 for area only,
	 * 1 for availability only, null when it does not apply. Unknown request facts never match.
	 */
	public function specificity( ?int $destination_zone_id, ?string $fulfilment_availability ): ?int {
		$facts = $this->private_facts(); $zone = $facts['destination_zone_id']; $availability = $facts['fulfilment_availability'];
		if ( null !== $zone && $zone !== $destination_zone_id ) { return null; }
		if ( null !== $availability && $availability !== $fulfilment_availability ) { return null; }
		return null !== $zone ? ( null !== $availability ? 3 : 2 ) : 1;
	}

	public function jsonSerialize(): never { throw new \LogicException( 'An explicitly authorized service promise projection is required.' ); }
	public function __serialize(): never { throw new \LogicException( 'Private service promise values cannot be implicitly serialized.' ); }
	public function __unserialize( array $data ): never { throw new \LogicException( 'Private service promise values require an explicit validated factory.' ); }
}
