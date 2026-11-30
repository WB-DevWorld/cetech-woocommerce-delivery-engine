<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * A lead time: the minimum and maximum days, for a Delivery Area and fulfilment profile.
 *
 * A null area or profile means "any". The rule's default lead time has both null; a variant names
 * an area, a profile or both. The most specific variant wins: area and profile, then area only,
 * then profile only, then the default (lane L2a's `lead_time_variants`, format 2 policy).
 */
final readonly class PromiseRuleLeadTime {

	public function __construct(
		public ?int $delivery_area_id,
		public ?string $fulfilment_profile,
		public int $min_days,
		public int $max_days
	) {
		if ( null !== $delivery_area_id && $delivery_area_id < 1 ) {
			throw new \InvalidArgumentException( 'A Delivery Area id must be positive.' );
		}
		if ( null !== $fulfilment_profile && 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $fulfilment_profile ) ) {
			throw new \InvalidArgumentException( 'Invalid fulfilment profile.' );
		}
		if ( $min_days < 0 || $max_days < $min_days ) {
			throw new \InvalidArgumentException( 'A lead time needs 0 <= minimum <= maximum.' );
		}
	}

	public function is_default(): bool {
		return null === $this->delivery_area_id && null === $this->fulfilment_profile;
	}

	/** Identity of the row's match, used to refuse two rows for the same area and profile. */
	public function match_key(): string {
		return ( null === $this->delivery_area_id ? '*' : (string) $this->delivery_area_id ) . '|' . ( $this->fulfilment_profile ?? '*' );
	}
}
