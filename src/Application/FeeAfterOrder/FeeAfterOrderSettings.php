<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\FeeAfterOrder;

use CetechDeliveryEngine\Domain\FeeAfterOrder\DeclineRule;

/** The shop's choices for "delivery fee agreed after the order", in one option. */
final class FeeAfterOrderSettings {

	public const OPTION = 'cetech_de_fee_after_order';

	public const DEFAULT_VALID_DAYS = 3;

	public const MAX_VALID_DAYS = 60;

	/**
	 * @param list<int>    $offer_ids Delivery Options that may be ordered without a price. None means never.
	 * @param list<string> $countries Country codes. None means the shop's own country.
	 */
	public function __construct(
		public readonly array $offer_ids = [],
		public readonly array $countries = [],
		public readonly int $valid_days = self::DEFAULT_VALID_DAYS,
		public readonly DeclineRule $decline_rule = DeclineRule::Contact
	) {
	}

	public static function load(): self {
		return self::from_input( get_option( self::OPTION, [] ) );
	}

	public function save(): void {
		update_option(
			self::OPTION,
			[
				'offer_ids'    => $this->offer_ids,
				'countries'    => $this->countries,
				'valid_days'   => $this->valid_days,
				'decline_rule' => $this->decline_rule->value,
			],
			false
		);
	}

	/** Reads the stored value and a submitted form alike. Anything unknown falls back to the safe choice. */
	public static function from_input( mixed $input ): self {
		$input     = is_array( $input ) ? $input : [];
		$offers    = is_array( $input['offer_ids'] ?? null ) ? $input['offer_ids'] : [];
		$countries = is_array( $input['countries'] ?? null ) ? $input['countries'] : [];
		$days      = $input['valid_days'] ?? self::DEFAULT_VALID_DAYS;
		$rule      = $input['decline_rule'] ?? '';

		return new self(
			array_values( array_unique( array_filter( array_map( static fn ( mixed $id ): int => is_scalar( $id ) ? (int) $id : 0, $offers ), static fn ( int $id ): bool => $id > 0 ) ) ),
			array_values( array_unique( array_filter( array_map( static fn ( mixed $code ): string => is_string( $code ) ? strtoupper( trim( $code ) ) : '', $countries ), static fn ( string $code ): bool => 1 === preg_match( '/\A[A-Z]{2}\z/', $code ) ) ) ),
			is_numeric( $days ) ? max( 0, min( self::MAX_VALID_DAYS, (int) $days ) ) : self::DEFAULT_VALID_DAYS,
			DeclineRule::tryFrom( is_string( $rule ) ? $rule : '' ) ?? DeclineRule::Contact
		);
	}

	/** @return list<string> The countries where an option may be ordered without a price. */
	public function active_countries( string $shop_country ): array {
		return [] === $this->offer_ids ? [] : ( [] === $this->countries ? [ strtoupper( $shop_country ) ] : $this->countries );
	}

	/**
	 * Whether this option may be ordered for this place without a price. The place needs at least a
	 * region or a town, because staff cannot name a fee for a whole country.
	 *
	 * @param array<string, mixed> $destination
	 */
	public function covers( int $offer_id, array $destination, string $shop_country ): bool {
		$country = strtoupper( trim( (string) ( $destination['country'] ?? '' ) ) );

		return in_array( $offer_id, $this->offer_ids, true )
			&& '' !== $country
			&& in_array( $country, $this->active_countries( $shop_country ), true )
			&& '' !== trim( (string) ( $destination['state'] ?? '' ) . (string) ( $destination['city'] ?? '' ) );
	}
}
