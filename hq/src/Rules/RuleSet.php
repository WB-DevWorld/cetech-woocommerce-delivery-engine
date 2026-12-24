<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Rules;

use CetechDeliveryEngine\Domain\Enum\DestinationRuleMatchMode;
use CetechDeliveryEngine\Domain\Enum\DestinationRuleType;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\RateCardChargeType;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\Input;
use CetechDeliveryHq\Contract\MinorMoney;
use CetechDeliveryHq\Master\MasterSets;

/**
 * One published set of delivery rules, read only. Prices, countries, currencies and areas are data
 * in this document; none of them is written in code.
 *
 * It is checked completely when it is read, so a set with a mistake can never be published and then
 * price an order. Its rows are handed to the engine's own area matcher and rate engine.
 */
final class RuleSet {

	public const FORMAT = 'cetech-hq-rules/1';

	public const SERVICE_LEVELS = [ 'express', 'same_day', 'next_day', 'standard', 'relaxed' ];

	/** @var array<string, array{enabled: bool, currencies: list<string>, countries: list<string>, quote_minutes: int, tax_inclusive: ?bool, sellers: list<string>, delivery_company: ?string}> */
	private array $channels = [];

	/** @var array<int, array<string, mixed>> Engine zone rows by id. */
	private array $zones = [];

	/** @var array<int, list<array<string, mixed>>> Engine destination rule rows by zone id. */
	private array $zone_rules = [];

	/** @var array<string, array<string, mixed>> */
	private array $offers = [];

	/** @var list<array<string, mixed>> Engine rate card rows. */
	private array $rate_cards = [];

	/** @var array<int, ?MinorMoney> By rate card id: the order value from which its delivery is free. */
	private array $free_from = [];

	/** @var array<string, array{offers: list<string>, needs_packed_weight: bool, needs_flags: bool, staff_quote: bool, max_pieces: ?int, profile: ?string}> */
	private array $classes = [];

	/** @var array<string, array{never_offers: list<string>, staff_quote: bool}> By flag, such as "flammable". */
	private array $flag_rules = [];

	/** @var array<string, list<string>> Offer ids by product code. */
	private array $products = [];

	/** @var array<string, int> */
	private array $profile_ids = [];

	/** @var array<string, int> */
	private array $origin_ids = [];

	private function __construct(
		public readonly string $version,
		public readonly string $published_at,
		/** @var array<string, mixed> */
		private readonly array $document
	) {
	}

	/**
	 * @param array<string, mixed> $document
	 *
	 * @throws HqProblem When anything in the document is wrong.
	 */
	public static function from_array( array $document ): self {
		$input = new Input( $document, [ 'format', 'version', 'published_at', 'channels', 'areas', 'offers', 'rate_cards', 'delivery_classes', 'flag_rules', 'products' ] );
		if ( self::FORMAT !== $input->text( 'format' ) ) {
			throw HqProblem::invalid( 'The rule set format is not ' . self::FORMAT . '.' );
		}
		$published = $input->moment( 'published_at' ) ?? throw HqProblem::invalid( 'published_at is required.' );
		$set       = new self( $input->required_text( 'version' ), $published->format( 'Y-m-d\TH:i:s\Z' ), $document );
		$set->read_channels( $input );
		$set->read_areas( $input );
		$set->read_offers( $input );
		$set->read_rate_cards( $input );
		$set->read_classes( $input );
		$set->read_flag_rules( $input );
		$set->read_products( $input );

		return $set;
	}

	/**
	 * @return array{enabled: bool, currencies: list<string>, countries: list<string>, quote_minutes: int, tax_inclusive: ?bool, sellers: list<string>, delivery_company: ?string}|null
	 */
	public function channel( string $code ): ?array {
		return $this->channels[ $code ] ?? null;
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	public function zones(): array {
		return $this->zones;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function zone_rules( int $zone_id ): array {
		return $this->zone_rules[ $zone_id ] ?? [];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function offer( string $offer_id ): ?array {
		return $this->offers[ $offer_id ] ?? null;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function rate_cards(): array {
		return $this->rate_cards;
	}

	public function free_from( int $rate_card_id ): ?MinorMoney {
		return $this->free_from[ $rate_card_id ] ?? null;
	}

	/**
	 * What somebody should look at before publishing. None of it is a mistake.
	 *
	 * @return list<string>
	 */
	public function warnings(): array {
		$found = [];
		foreach ( $this->channels as $code => $channel ) {
			if ( count( $channel['sellers'] ) > 1 && null === $channel['delivery_company'] ) {
				$found[] = "Channel $code has several sellers and no delivery_company. When one delivery holds goods of two sellers and neither owns the place it leaves from, HQ names no company for the charge, and staff have to decide.";
			}
		}

		return $found;
	}

	/**
	 * @return array{offers: list<string>, needs_packed_weight: bool, needs_flags: bool, staff_quote: bool, max_pieces: ?int, profile: ?string}|null
	 */
	public function delivery_class( ?string $code ): ?array {
		return null === $code ? null : ( $this->classes[ $code ] ?? null );
	}

	/**
	 * The offers a product can have, the default one first: its own list, else its class's list.
	 *
	 * @return list<string>
	 */
	public function offers_for( string $product_code, string $class ): array {
		return $this->products[ $product_code ] ?? $this->classes[ $class ]['offers'] ?? [];
	}

	/**
	 * What a product's flags forbid for its delivery. Every flag counts, so the strictest rule wins.
	 *
	 * @param list<string> $flags
	 *
	 * @return array{never_offers: list<string>, staff_quote: bool}
	 */
	public function flag_limits( array $flags ): array {
		$limits = [ 'never_offers' => [], 'staff_quote' => false ];
		foreach ( array_intersect_key( $this->flag_rules, array_flip( $flags ) ) as $rule ) {
			$limits['never_offers'] = [ ...$limits['never_offers'], ...$rule['never_offers'] ];
			$limits['staff_quote']  = $limits['staff_quote'] || $rule['staff_quote'];
		}

		return $limits;
	}

	public function profile_id( ?string $profile ): ?int {
		return null === $profile ? null : ( $this->profile_ids[ $profile ] ?? null );
	}

	public function origin_number( ?string $origin_id ): ?int {
		return null === $origin_id ? null : ( $this->origin_ids[ $origin_id ] ?? null );
	}

	/**
	 * The document as one channel may read it: no other channel's settings.
	 *
	 * @return array<string, mixed>
	 */
	public function for_channel( string $channel ): array {
		$document             = $this->document;
		$document['channels'] = [ $channel => $this->document['channels'][ $channel ] ];

		return $document;
	}

	public function hash(): string {
		return hash( 'sha256', CanonicalJson::encode( $this->document ) );
	}

	private function read_channels( Input $input ): void {
		foreach ( $this->map( $input, 'channels', [ 'enabled', 'currencies', 'countries', 'quote_minutes', 'tax_inclusive', 'sellers', 'delivery_company' ] ) as $code => $row ) {
			$currencies = $row->texts( 'currencies', 50 ) ?? [];
			$countries  = $row->texts( 'countries', 250 ) ?? [];
			self::all_match( $currencies, '/\A[A-Z]{3}\z/', "Channel $code: currencies" );
			self::all_match( $countries, '/\A[A-Z]{2}\z/', "Channel $code: countries" );
			if ( [] === $currencies || [] === $countries ) {
				throw HqProblem::invalid( "Channel $code needs at least one currency and one country." );
			}
			$sellers = $row->texts( 'sellers', 50 ) ?? [];
			self::all_match( $sellers, '/\A\S(?:.*\S)?\z/u', "Channel $code: sellers" );
			$this->channels[ $code ] = [
				'enabled'          => $row->flag( 'enabled' ) ?? false,
				'currencies'       => $currencies,
				'countries'        => $countries,
				'quote_minutes'    => $row->whole_number( 'quote_minutes', 1, 1440 ) ?? throw HqProblem::invalid( "Channel $code needs quote_minutes." ),
				'tax_inclusive'    => $row->flag( 'tax_inclusive' ),
				// The first one sells every line that names no seller.
				'sellers'          => array_values( array_unique( $sellers ) ),
				'delivery_company' => $row->text( 'delivery_company' ),
			];
		}
	}

	private function read_areas( Input $input ): void {
		foreach ( $this->map( $input, 'areas', [ 'name', 'priority', 'everywhere_else', 'rules' ] ) as $code => $row ) {
			$id    = count( $this->zones ) + 1;
			$rules = [];
			foreach ( $row->objects( 'rules', [ 'type', 'value', 'match' ], 1000 ) ?? [] as $rule ) {
				$rules[] = [
					'rule_type'  => $rule->one_of( 'type', array_column( DestinationRuleType::cases(), 'value' ) ) ?? throw HqProblem::invalid( "Area $code has a rule without a type." ),
					'rule_value' => $rule->required_text( 'value' ),
					'match_mode' => $rule->one_of( 'match', array_column( DestinationRuleMatchMode::cases(), 'value' ) ) ?? DestinationRuleMatchMode::Exact->value,
				];
			}
			$fallback = $row->flag( 'everywhere_else' ) ?? false;
			// An area with no rules would never match, and one that is both would be a contradiction.
			if ( $fallback === ( [] !== $rules ) ) {
				throw HqProblem::invalid( "Area $code needs either rules or everywhere_else, not both." );
			}
			$this->zones[ $id ]      = [
				'id'            => $id,
				'internal_code' => $code,
				'internal_name' => $row->required_text( 'name' ),
				'priority'      => $row->whole_number( 'priority', 0, 100000 ) ?? 100,
				'is_fallback'   => $fallback ? 1 : 0,
				'status'        => RecordStatus::Active->value,
			];
			$this->zone_rules[ $id ] = $rules;
		}
	}

	private function read_offers( Input $input ): void {
		foreach ( $this->map( $input, 'offers', [ 'label', 'description', 'fulfilment_choice', 'service_level', 'promise_text', 'pickup_point_id' ] ) as $code => $row ) {
			$choice = $row->one_of( 'fulfilment_choice', array_column( FulfilmentChoice::cases(), 'value' ) ) ?? throw HqProblem::invalid( "Offer $code needs a fulfilment_choice." );
			$point  = $row->text( 'pickup_point_id' );
			if ( null !== $point && FulfilmentChoice::StorePickup->value !== $choice ) {
				throw HqProblem::invalid( "Offer $code is a delivery and cannot name a pickup point." );
			}
			$this->offers[ $code ] = [
				'id'                => count( $this->offers ) + 1,
				'offer_id'          => $code,
				'label'             => $row->required_text( 'label' ),
				'description'       => $row->text( 'description', 1000 ),
				'fulfilment_choice' => $choice,
				'service_level'     => $row->one_of( 'service_level', self::SERVICE_LEVELS ),
				'promise_text'      => $row->text( 'promise_text' ),
				'pickup_point_id'   => $point,
			];
		}
	}

	private function read_rate_cards( Input $input ): void {
		$areas = array_column( $this->zones, 'id', 'internal_code' );
		foreach ( $this->map( $input, 'rate_cards', [ 'offer_id', 'area', 'currency', 'charge_type', 'amount', 'priority', 'profile', 'origin_id', 'valid_from', 'valid_to', 'free_from' ] ) as $code => $row ) {
			$offer    = $this->offers[ $row->required_text( 'offer_id' ) ] ?? throw HqProblem::invalid( "Rate card $code names an offer that does not exist." );
			$area     = $areas[ $row->required_text( 'area' ) ] ?? throw HqProblem::invalid( "Rate card $code names an area that does not exist." );
			$currency = $row->currency( 'currency' ) ?? throw HqProblem::invalid( "Rate card $code needs a currency." );
			if ( FulfilmentChoice::Delivery->value !== $offer['fulfilment_choice'] ) {
				throw HqProblem::invalid( "Rate card $code prices a pickup. Pickup is never charged." );
			}
			try {
				$amount    = MinorMoney::exact( $row->required_text( 'amount' ), $currency );
				$free_from = $row->has( 'free_from' ) ? MinorMoney::exact( $row->required_text( 'free_from' ), $currency ) : null;
			} catch ( \InvalidArgumentException $error ) {
				throw HqProblem::invalid( "Rate card $code: " . $error->getMessage() );
			}
			// From nothing would make every order free, which is a price of 0.00 and should say so.
			if ( 0 === $free_from?->minor ) {
				throw HqProblem::invalid( "Rate card $code: free_from must be more than nothing." );
			}
			$from = $row->moment( 'valid_from' );
			$to   = $row->moment( 'valid_to' );
			if ( null !== $from && null !== $to && $to <= $from ) {
				throw HqProblem::invalid( "Rate card $code ends before it starts." );
			}
			$id                     = count( $this->rate_cards ) + 1;
			$this->free_from[ $id ] = $free_from;
			$this->rate_cards[]     = [
				'id'                   => $id,
				'internal_code'        => $code,
				'delivery_offer_id'    => $offer['id'],
				'destination_zone_id'  => $area,
				'base_currency'        => $currency,
				'charge_type'          => $row->one_of( 'charge_type', array_column( RateCardChargeType::cases(), 'value' ) ) ?? throw HqProblem::invalid( "Rate card $code needs a charge_type." ),
				'base_amount'          => $amount->text(),
				'priority'             => $row->whole_number( 'priority', 0, 100000 ) ?? 100,
				'logistics_profile_id' => self::number_of( $this->profile_ids, $row->text( 'profile' ) ),
				'supplier_id'          => null,
				'origin_id'            => self::number_of( $this->origin_ids, $row->text( 'origin_id' ) ),
				'effective_from'       => $from?->format( 'Y-m-d H:i:s' ),
				'effective_to'         => $to?->format( 'Y-m-d H:i:s' ),
				'status'               => RecordStatus::Active->value,
			];
		}
	}

	private function read_classes( Input $input ): void {
		foreach ( $this->map( $input, 'delivery_classes', [ 'offers', 'needs_packed_weight', 'needs_flags', 'staff_quote', 'max_pieces', 'profile' ] ) as $code => $row ) {
			$this->classes[ $code ] = [
				'offers'              => $this->known_offers( $row, "Delivery class $code" ),
				'needs_packed_weight' => $row->flag( 'needs_packed_weight' ) ?? false,
				'needs_flags'         => $row->flag( 'needs_flags' ) ?? false,
				'staff_quote'         => $row->flag( 'staff_quote' ) ?? false,
				'max_pieces'          => $row->whole_number( 'max_pieces', 1, 1000000 ),
				'profile'             => $row->text( 'profile' ),
			];
		}
	}

	private function read_flag_rules( Input $input ): void {
		if ( ! $input->has( 'flag_rules' ) ) {
			return;
		}
		foreach ( $this->map( $input, 'flag_rules', [ 'never_offers', 'staff_quote' ] ) as $flag => $row ) {
			if ( ! in_array( $flag, MasterSets::FLAGS, true ) ) {
				throw HqProblem::invalid( "flag_rules has a flag that does not exist: $flag." );
			}
			$never = $this->known_offers( $row, "Flag rule $flag", 'never_offers' );
			foreach ( $never as $offer ) {
				if ( FulfilmentChoice::Delivery->value !== $this->offers[ $offer ]['fulfilment_choice'] ) {
					throw HqProblem::invalid( "Flag rule $flag names a pickup. Use pickup_allowed on the product for that." );
				}
			}
			$staff_quote = $row->flag( 'staff_quote' ) ?? false;
			// A rule that forbids nothing is a mistake somebody would rely on.
			if ( [] === $never && ! $staff_quote ) {
				throw HqProblem::invalid( "Flag rule $flag needs never_offers or staff_quote." );
			}
			$this->flag_rules[ $flag ] = [ 'never_offers' => $never, 'staff_quote' => $staff_quote ];
		}
	}

	private function read_products( Input $input ): void {
		if ( ! $input->has( 'products' ) ) {
			return;
		}
		foreach ( $this->map( $input, 'products', [ 'offers' ] ) as $code => $row ) {
			$this->products[ $code ] = $this->known_offers( $row, "Product $code" );
		}
	}

	/**
	 * @return list<string>
	 */
	private function known_offers( Input $row, string $what, string $key = 'offers' ): array {
		$offers = $row->texts( $key, 100 ) ?? [];
		foreach ( $offers as $offer ) {
			if ( ! isset( $this->offers[ $offer ] ) ) {
				throw HqProblem::invalid( "$what names an offer that does not exist: $offer." );
			}
		}

		return array_values( array_unique( $offers ) );
	}

	/**
	 * @param list<string> $known
	 *
	 * @return array<string, Input>
	 */
	private function map( Input $input, string $key, array $known ): array {
		$raw = $this->document[ $key ] ?? null;
		if ( ! is_array( $raw ) || ( [] !== $raw && array_is_list( $raw ) ) ) {
			throw HqProblem::invalid( "$key must be an object keyed by code." );
		}
		$rows = [];
		foreach ( $raw as $code => $row ) {
			$code = (string) $code;
			if ( '' === trim( $code ) || strlen( $code ) > 140 || ! is_array( $row ) ) {
				throw HqProblem::invalid( "$key has an entry without a usable code or body." );
			}
			$rows[ $code ] = new Input( $row, $known, "$key.$code" );
		}

		return $rows;
	}

	/**
	 * @param list<string> $values
	 */
	private static function all_match( array $values, string $pattern, string $what ): void {
		foreach ( $values as $value ) {
			if ( 1 !== preg_match( $pattern, $value ) ) {
				throw HqProblem::invalid( "$what has a code that is not valid: $value." );
			}
		}
	}

	/**
	 * @param array<string, int> $numbers
	 */
	private static function number_of( array &$numbers, ?string $code ): ?int {
		return null === $code ? null : $numbers[ $code ] ??= count( $numbers ) + 1;
	}
}
