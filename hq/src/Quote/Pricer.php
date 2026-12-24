<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Quote;

use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolver;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\MinorMoney;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Rules\RuleSetAreaRules;
use CetechDeliveryHq\Rules\RuleSetAreas;
use CetechDeliveryHq\Rules\RuleSetRateCards;
use CetechDeliveryHq\Store\MasterStore;

/**
 * Prices a cart from one published rule set. The areas are matched and the amounts found by the
 * engine's own classes, so HQ and the WooCommerce plugin cannot disagree about a price rule.
 *
 * It fails closed: whatever cannot be priced is named with its reason and never becomes 0.00.
 */
final class Pricer {

	public const REASONS = [ 'outside_area', 'no_offer', 'needs_staff_quote', 'missing_product_facts', 'product_unknown' ];

	private readonly PackageDestinationZoneResolver $areas;

	private readonly RateQuoteEngine $rates;

	public function __construct( private readonly RuleSet $rules, private readonly MasterStore $masters ) {
		$this->areas = new PackageDestinationZoneResolver( new DestinationZoneMatcher( new RuleSetAreas( $rules ), new RuleSetAreaRules( $rules ) ) );
		$this->rates = new RateQuoteEngine( new RuleSetRateCards( $rules ) );
	}

	/**
	 * @return array{groups: list<array<string, mixed>>, unpriced: list<array{line_key: string, reason: string}>, total: MinorMoney}
	 */
	public function price( QuoteRequest $request ): array {
		$zones    = $this->zones( $request );
		$unpriced = [];
		$grouped  = [];
		$choices  = array_map( fn ( array $line ): array|string => $this->choose( $line, $zones, $request ), $request->lines );
		$too_many = $this->too_many( $choices, $request->lines );
		foreach ( $request->lines as $key => $line ) {
			$choice = isset( $too_many[ $key ] ) ? 'needs_staff_quote' : $choices[ $key ];
			$key    = (string) $key;
			if ( is_string( $choice ) ) {
				$unpriced[] = [ 'line_key' => $key, 'reason' => $choice ];
				continue;
			}
			// One charge for each offer, delivery profile and origin, as in the engine (rule D1).
			$group = self::group_id( $choice['offers'][0], $choice['profile'], $choice['origin'] );
			$grouped[ $group ]['choice']    ??= $choice;
			$grouped[ $group ]['line_keys'][] = $key;
			$grouped[ $group ]['quantity']    = ( $grouped[ $group ]['quantity'] ?? 0 ) + $line['quantity'];
			$grouped[ $group ]['common']      = isset( $grouped[ $group ]['common'] )
				? array_values( array_intersect( $grouped[ $group ]['common'], $choice['offers'] ) )
				: $choice['offers'];
		}

		$groups = [];
		$total  = MinorMoney::zero( $request->currency );
		foreach ( $grouped as $group_id => $group ) {
			$choice = $group['choice'];
			$offers = [];
			foreach ( $group['common'] as $offer_id ) {
				$price = $this->amount( $offer_id, $group['quantity'], $choice['profile'], $choice['origin'], $zones, $request );
				if ( null !== $price ) {
					$offers[ $offer_id ] = $this->offer( $offer_id, $price, $request->channel );
				}
			}
			$chosen = $choice['offers'][0];
			if ( ! isset( $offers[ $chosen ] ) ) {
				foreach ( $group['line_keys'] as $key ) {
					$unpriced[] = [ 'line_key' => $key, 'reason' => 'no_offer' ];
				}
				continue;
			}
			$price = MinorMoney::exact( $offers[ $chosen ]['price']['amount'], $request->currency );
			$total = $total->plus( $price );
			$row   = [ 'group_id' => $group_id, 'line_keys' => $group['line_keys'] ];
			if ( null !== $choice['origin'] ) {
				$row['origin_id'] = $choice['origin'];
			}
			$company = $this->charged_by( $request, $group['line_keys'], $choice['origin'] );
			if ( null !== $company ) {
				$row['charged_by'] = $company;
			}
			$groups[] = $row + [
				'offer'        => $offers[ $chosen ],
				'price'        => $offers[ $chosen ]['price'],
				'alternatives' => array_values( array_diff_key( $offers, [ $chosen => true ] ) ),
			];
		}

		return [ 'groups' => $groups, 'unpriced' => $unpriced, 'total' => $total ];
	}

	/**
	 * Every offer for one product at one destination, delivery and pickup alike.
	 *
	 * @return array{offers: list<array<string, mixed>>, reason: ?string}
	 */
	public function options( QuoteRequest $request ): array {
		$zones  = $this->zones( $request );
		$line   = array_values( $request->lines )[0];
		$offers = [];
		$reason = null;
		foreach ( FulfilmentChoice::cases() as $choice ) {
			$found = $this->choose( [ 'fulfilment_choice' => $choice->value ] + $line, $zones, $request );
			if ( [] !== $this->too_many( [ $found ], [ $line ] ) ) {
				$found = 'needs_staff_quote';
			}
			if ( is_string( $found ) ) {
				$reason ??= $found;
				continue;
			}
			foreach ( $found['offers'] as $offer_id ) {
				$price = $this->amount( $offer_id, $line['quantity'], $found['profile'], $found['origin'], $zones, $request );
				if ( null !== $price ) {
					$offers[] = $this->offer( $offer_id, $price, $request->channel );
				}
			}
		}

		return [ 'offers' => $offers, 'reason' => [] === $offers ? ( $reason ?? 'no_offer' ) : null ];
	}

	/**
	 * The offers a line can have, the chosen one first, or the reason it has none.
	 *
	 * @param array{product_code: string, quantity: int, fulfilment_choice: ?string, offer_id: ?string} $line
	 * @param list<int> $zones
	 *
	 * @return array{offers: non-empty-list<string>, class: string, delivery: bool, profile: ?string, origin: ?string}|string
	 */
	private function choose( array $line, array $zones, QuoteRequest $request ): array|string {
		$facts = $this->masters->item( 'products', $line['product_code'] );
		if ( null === $facts ) {
			return 'product_unknown';
		}
		if ( $facts['disabled'] ?? false ) {
			return 'no_offer';
		}
		$class = $this->rules->delivery_class( $facts['delivery_class'] ?? null );
		if ( null === $class ) {
			return 'missing_product_facts';
		}
		$listed = $this->rules->offers_for( $line['product_code'], $facts['delivery_class'] );
		$wanted = $line['offer_id'];
		if ( null !== $wanted && ! in_array( $wanted, $listed, true ) ) {
			return 'no_offer';
		}
		// With no choice from the customer, the default offer decides between delivery and pickup.
		// An address HQ cannot deliver to must not turn into a free pickup without anyone asking.
		$lead   = $wanted ?? $listed[0] ?? null;
		$choice = $line['fulfilment_choice'] ?? ( null === $lead ? null : $this->rules->offer( $lead )['fulfilment_choice'] );
		$usable = array_values( array_filter( $listed, fn ( string $id ): bool => $choice === $this->rules->offer( $id )['fulfilment_choice'] ) );
		if ( [] === $usable || ( null !== $wanted && ! in_array( $wanted, $usable, true ) ) ) {
			return 'no_offer';
		}

		if ( FulfilmentChoice::Delivery->value === $choice ) {
			$limits = $this->rules->flag_limits( $facts['flags'] ?? [] );
			if ( $class['staff_quote'] || $limits['staff_quote'] ) {
				return 'needs_staff_quote';
			}
			if ( ( $class['needs_packed_weight'] && ! isset( $facts['packed_weight_kg'] ) ) || ( $class['needs_flags'] && ! isset( $facts['flags'] ) ) ) {
				return 'missing_product_facts';
			}
			if ( [] === $zones ) {
				return 'outside_area';
			}
			// Only now, so that goods with no delivery left do not turn into a pickup nobody asked for.
			$usable = array_values( array_diff( $usable, $limits['never_offers'] ) );
		} elseif ( false === ( $facts['pickup_allowed'] ?? null ) ) {
			return 'no_offer';
		}

		$origin = $facts['origin_id'] ?? null;
		$priced = array_values( array_filter( $usable, fn ( string $id ): bool => null !== $this->amount( $id, $line['quantity'], $class['profile'], $origin, $zones, $request ) ) );
		if ( [] === $priced || ( null !== $wanted && ! in_array( $wanted, $priced, true ) ) ) {
			return 'no_offer';
		}
		if ( null !== $wanted ) {
			$priced = array_values( array_unique( [ $wanted, ...$priced ] ) );
		}

		return [
			'offers'   => $priced,
			'class'    => $facts['delivery_class'],
			'delivery' => FulfilmentChoice::Delivery->value === $choice,
			'profile'  => $class['profile'],
			'origin'   => $origin,
		];
	}

	/**
	 * The lines whose class allows fewer pieces than the cart sends from one origin. The pieces are
	 * added up over the lines, so splitting an order into lines does not get round the limit.
	 *
	 * @param array<int|string, array<string, mixed>|string> $choices By line, as choose() gave them.
	 * @param array<int|string, array<string, mixed>>        $lines
	 *
	 * @return array<int|string, true>
	 */
	private function too_many( array $choices, array $lines ): array {
		$pieces = [];
		$by_run = [];
		foreach ( $choices as $key => $choice ) {
			if ( is_string( $choice ) || ! $choice['delivery'] ) {
				continue;
			}
			$run                                 = CanonicalJson::encode( [ $choice['class'], $choice['origin'] ] );
			$pieces[ $run ]                      = ( $pieces[ $run ] ?? 0 ) + $lines[ $key ]['quantity'];
			$by_run[ $run ]['max']             ??= $this->rules->delivery_class( $choice['class'] )['max_pieces'];
			$by_run[ $run ]['line_keys'][ $key ] = true;
		}
		$found = [];
		foreach ( $by_run as $run => $goods ) {
			if ( null !== $goods['max'] && $pieces[ $run ] > $goods['max'] ) {
				$found += $goods['line_keys'];
			}
		}

		return $found;
	}

	/**
	 * The company that books a group's delivery charge: the channel's delivery company, else the owner
	 * of the origin when it sells a line of the group, else the only seller. Null means that none of
	 * these fits. The price is certain all the same, so that never stops a customer: staff decide.
	 *
	 * @param list<string> $line_keys
	 */
	private function charged_by( QuoteRequest $request, array $line_keys, ?string $origin ): ?string {
		$company = $this->rules->channel( $request->channel )['delivery_company'] ?? null;
		if ( null !== $company ) {
			return $company;
		}
		$sellers = array_values( array_unique( array_map( static fn ( string $key ): ?string => $request->lines[ $key ]['seller'], $line_keys ) ) );
		$owner   = null === $origin ? null : ( $this->masters->item( 'origins', $origin )['company'] ?? null );
		if ( null !== $owner && in_array( $owner, $sellers, true ) ) {
			return $owner;
		}

		return 1 === count( $sellers ) ? $sellers[0] : null;
	}

	/**
	 * The price of one offer, or null when it cannot be had. Matched areas are tried in order, and
	 * only "no rate card here" moves on to the next, as in the engine.
	 *
	 * @param list<int> $zones
	 */
	private function amount( string $offer_id, int $quantity, ?string $profile, ?string $origin, array $zones, QuoteRequest $request ): ?MinorMoney {
		$offer = $this->rules->offer( $offer_id );
		if ( FulfilmentChoice::StorePickup->value === $offer['fulfilment_choice'] ) {
			if ( null !== $offer['pickup_point_id'] ) {
				$point = $this->masters->item( 'pickup_points', $offer['pickup_point_id'] );
				if ( null === $point || ( $point['disabled'] ?? false ) ) {
					return null;
				}
			}

			return MinorMoney::zero( $request->currency );
		}
		foreach ( $zones as $zone ) {
			$result = $this->rates->quote(
				new RateQuoteRequest(
					delivery_offer_id: $offer['id'],
					destination_zone_id: $zone,
					quantity: $quantity,
					currency: new CurrencyCode( $request->currency ),
					logistics_profile_id: $this->rules->profile_id( $profile ),
					origin_id: $this->rules->origin_number( $origin )
				)
			);
			if ( $result->success && null !== $result->amount ) {
				$free_from = $this->rules->free_from( (int) $result->matched_rate_card_id );

				return null !== $free_from && true === $request->subtotal?->reaches( $free_from )
					? MinorMoney::zero( $request->currency )
					: MinorMoney::rounded( $result->amount->amount(), $request->currency );
			}
			if ( RateQuoteEngine::ERROR_NO_MATCHING_RATE_CARD !== $result->error_code ) {
				return null;
			}
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function offer( string $offer_id, MinorMoney $price, string $channel ): array {
		$offer = $this->rules->offer( $offer_id );
		$row   = [
			'offer_id'          => $offer_id,
			'label'             => $offer['label'],
			'fulfilment_choice' => $offer['fulfilment_choice'],
			'price'             => $price->to_array( $this->rules->channel( $channel )['tax_inclusive'] ?? null ),
		];
		foreach ( [ 'description', 'service_level', 'pickup_point_id' ] as $field ) {
			if ( null !== $offer[ $field ] ) {
				$row[ $field ] = $offer[ $field ];
			}
		}
		if ( null !== $offer['promise_text'] ) {
			$row['promise'] = [ 'text' => $offer['promise_text'] ];
		}

		return $row;
	}

	/**
	 * @return list<int>
	 */
	private function zones( QuoteRequest $request ): array {
		if ( ! in_array( $request->destination['country'], $this->rules->channel( $request->channel )['countries'] ?? [], true ) ) {
			return [];
		}

		return $this->areas->resolve_zone_ids(
			[
				'country'  => $request->destination['country'],
				'state'    => $request->destination['region'] ?? '',
				'city'     => $request->destination['town'] ?? '',
				'postcode' => $request->destination['postcode'] ?? '',
			]
		);
	}

	/** The same offer, profile and origin always give the same group id inside a quote. */
	private static function group_id( string $offer_id, ?string $profile, ?string $origin ): string {
		return 'g_' . substr( hash( 'sha256', CanonicalJson::encode( [ $offer_id, $profile, $origin ] ) ), 0, 16 );
	}
}
