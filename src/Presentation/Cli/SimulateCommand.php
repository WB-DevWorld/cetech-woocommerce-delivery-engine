<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleContext;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PromiseRulesModule;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryEngine\Domain\ValueObject\CurrencyCode;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * `wp cetech-de simulate`: asks the live delivery rules a question without a cart or an order.
 *
 * Each command calls the service the shop itself uses and adds no rule of its own.
 */
final class SimulateCommand extends CliCommand {

	private const SELECTOR_SWITCH = 'enable_product_delivery_selector';

	public static function commands(): array {
		return [ 'simulate product' => 'product', 'simulate area' => 'area', 'simulate price' => 'price', 'simulate date' => 'date' ];
	}

	/**
	 * Shows the delivery choices a shopper would see on a product page.
	 *
	 * It asks the shop exactly as a shopper's browser does. Like any shopper's request, it records
	 * the automatic resume when a checkout pause has reached its end time. It changes nothing else.
	 *
	 * ## OPTIONS
	 *
	 * <product>
	 * : Product ID.
	 *
	 * --country=<code>
	 * : Two-letter country code.
	 *
	 * [--variation=<id>]
	 * : Variation ID, required for a variable product.
	 *
	 * [--state=<state>]
	 * : State or region code.
	 *
	 * [--city=<city>]
	 * : City or town.
	 *
	 * [--postcode=<postcode>]
	 * : Postcode.
	 *
	 * [--quantity=<number>]
	 * : Quantity.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de simulate product 123 --country=GH --state=AA --city=Accra
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function product( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format    = $input->format();
				$product   = $input->id_argument( 0, 'The product ID' );
				$variation = $input->id( 'variation' ) ?? 0;
				$quantity  = $input->number( 'quantity', 1, 100000 );
				$location  = MatchingLocation::fromInput( self::address( $input ) );
				$parent    = $this->product_or_fail( $product );
				if ( 0 === $variation && $parent->is_type( 'variable' ) ) {
					throw new CliFailure( 'This product has variations. Add --variation=<id>.' );
				}
				if ( ! $this->service( FeatureFlags::class )->is_enabled( self::SELECTOR_SWITCH ) ) {
					throw new CliFailure( 'Delivery choices on product pages are switched off, so a shopper sees none. "simulate area" and "simulate price" work with the switch off.' );
				}

				$payload = $this->service( MatchingLocationOptionsEndpoint::class )->build_payload( $product, $variation, $location, $quantity );
				if ( in_array( $format, [ 'json', 'yaml' ], true ) ) {
					$this->out->record( $format, $payload );

					return 0;
				}
				$rows = [];
				foreach ( $payload['options'] as $option ) {
					$rows[] = [
						'choice'       => $option['fulfilment_choice'],
						'availability' => $option['fulfilment_availability'],
						'option'       => $option['delivery_offer_public_label'] ?? $option['pickup_location_label'],
						'price'        => $option['price_text'],
						'estimate'     => $option['estimate_text'],
						'default'      => $option['is_default'],
					];
				}
				$this->out->rows( $format, $rows, [ 'choice', 'availability', 'option', 'price', 'estimate', 'default' ] );
				$this->out->note( $format, trim( sprintf( 'Result: %s. %s', $payload['status'], $payload['message'] ) ) );

				return 0;
			}
		);
	}

	/**
	 * Shows which Delivery Areas an address falls in, in the order they are used.
	 *
	 * ## OPTIONS
	 *
	 * --country=<code>
	 * : Two-letter country code.
	 *
	 * [--state=<state>]
	 * : State or region code.
	 *
	 * [--city=<city>]
	 * : City or town.
	 *
	 * [--postcode=<postcode>]
	 * : Postcode.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de simulate area --country=GH --state=AA --city=Tema
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function area( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format  = $input->format();
				$address = self::address( $input );
				$rows    = [];
				foreach ( $this->service( DestinationZoneMatcher::class )->match_all( $address['country'], $address['state'], $address['city'], $address['postcode'] ) as $index => $zone ) {
					$rows[] = [
						'order'       => $index + 1,
						'id'          => (int) ( $zone['id'] ?? 0 ),
						'code'        => (string) ( $zone['internal_code'] ?? '' ),
						'name'        => (string) ( $zone['internal_name'] ?? '' ),
						'priority'    => (int) ( $zone['priority'] ?? 0 ),
						'is_fallback' => ! empty( $zone['is_fallback'] ),
					];
				}
				$this->out->rows( $format, $rows, [ 'order', 'id', 'code', 'name', 'priority', 'is_fallback' ] );
				if ( [] === $rows ) {
					$this->out->note( $format, 'No active Delivery Area covers this address, so delivery is not offered there.' );
				}

				return 0;
			}
		);
	}

	/**
	 * Shows the delivery price the Rate Cards give for one Delivery Option in one Delivery Area.
	 *
	 * ## OPTIONS
	 *
	 * --option=<id-or-code>
	 * : Delivery Option ID or internal code.
	 *
	 * --area=<id-or-code>
	 * : Delivery Area ID or internal code.
	 *
	 * [--quantity=<number>]
	 * : Quantity.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--product=<id>]
	 * : Product or variation ID, for prices by weight or size. Without it nothing is weighed.
	 *
	 * [--currency=<code>]
	 * : Three-letter currency code. Default: the shop currency.
	 *
	 * [--logistics-profile=<id>]
	 * : Logistics profile ID the item carries.
	 *
	 * [--supplier=<id>]
	 * : Supplier ID the item carries.
	 *
	 * [--origin=<id>]
	 * : Origin ID the item carries.
	 *
	 * [--order-amount=<amount>]
	 * : Price of all goods in the order, for the free delivery and minimum order rules.
	 *
	 * [--at=<time>]
	 * : Order time in the shop's time zone, as "2027-01-15 14:59". Default: now.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de simulate price --option=standard --area=accra --quantity=2
	 *     wp cetech-de simulate price --option=same-day --area=accra --order-amount=10000 --at="2027-01-15 14:59"
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function price( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format   = $input->format();
				$option   = $this->option_id( $input );
				$area     = $this->area_id( $input->required_text( 'area' ) );
				$quantity = $input->number( 'quantity', 1, 100000 );
				$currency = $input->text( 'currency', function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '' );
				try {
					$code = new CurrencyCode( $currency );
				} catch ( \InvalidArgumentException ) {
					throw new CliFailure( '--currency must be a three-letter code, for example GHS.' );
				}
				$result = $this->service( RateQuoteEngine::class )->quote(
					new RateQuoteRequest( $option, $area, $quantity, $code, $input->id( 'product' ), null, null, $input->id( 'logistics-profile' ), $input->id( 'supplier' ), $input->id( 'origin' ), null, null, $this->price_rule_context( $input ) )
				);
				$facts  = $result->toArray();
				$this->out->record(
					$format,
					[
						'priced'      => $facts['success'],
						'amount'      => $facts['amount'],
						'currency'    => $facts['currency'] ?? $code->value(),
						'quantity'    => $quantity,
						'charge_type' => $facts['charge_type'],
						'rate_card'   => $facts['matched_rate_card_code'],
						'reason'      => $facts['error_code'],
						'explanation' => $facts['message'],
					]
				);

				return $result->success ? 0 : 1;
			}
		);
	}

	/**
	 * Shows the promised delivery dates the published rules give for an order time.
	 *
	 * ## OPTIONS
	 *
	 * --option=<id-or-code>
	 * : Delivery Option ID or internal code.
	 *
	 * [--area=<id-or-code>]
	 * : Delivery Area ID or internal code.
	 *
	 * [--availability=<availability>]
	 * : Where the item is supplied from.
	 *
	 * [--at=<time>]
	 * : Order time in the shop's time zone, as "2027-01-15 14:30". Default: now.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp cetech-de simulate date --option=standard --area=accra --at="2027-01-15 14:30"
	 *
	 * @param list<string>               $args
	 * @param array<string, string|int|bool> $assoc
	 */
	public function date( array $args, array $assoc ): void {
		$this->run(
			$args,
			$assoc,
			function ( CliArguments $input ): int {
				$format       = $input->format();
				$option       = $this->option_id( $input );
				$area         = $input->text( 'area' );
				$zone         = '' === $area ? null : $this->area_id( $area );
				$availability = $input->choice( 'availability', array_map( static fn ( FulfilmentAvailability $a ): string => $a->value, FulfilmentAvailability::cases() ) );
				$at           = self::moment( $input->text( 'at' ) );
				if ( ! $this->service( FeatureFlags::class )->is_enabled( PromiseRulesModule::SWITCH ) ) {
					throw new CliFailure( 'Promised delivery dates are switched off, so shoppers see the estimate text instead.' );
				}
				// Promise rules look at the option, area and availability; the product id only has to be valid.
				$promise = $this->service( PromiseDateProvider::class )->promise_for(
					new PromiseDateRequest( 1, 0, PromiseDateRequest::CHOICE_DELIVERY, $option, $zone, null, $availability, $at )
				);
				$this->out->record(
					$format,
					[
						'promised'   => null !== $promise,
						'from'       => $promise?->from_date,
						'to'         => $promise?->to_date,
						'timezone'   => $promise?->timezone,
						'rule'       => $promise?->rule_reference,
						'ordered_at' => $at->format( \DateTimeInterface::ATOM ),
					]
				);
				if ( null === $promise ) {
					$this->out->note( $format, 'No published rule gives a date, so shoppers see the estimate text instead.' );
				}

				return 0;
			}
		);
	}

	/** @return array{country: string, state: string, city: string, postcode: string} */
	private static function address( CliArguments $input ): array {
		$country = strtoupper( $input->required_text( 'country' ) );
		if ( 1 !== preg_match( '/\A[A-Z]{2}\z/', $country ) ) {
			throw new CliFailure( '--country must be a two-letter code, for example GH.' );
		}

		return [
			'country'  => $country,
			'state'    => $input->text( 'state' ),
			'city'     => $input->text( 'city' ),
			'postcode' => $input->text( 'postcode' ),
		];
	}

	private function option_id( CliArguments $input ): int {
		return self::record_id( $this->service( DeliveryOfferRepositoryInterface::class ), $input->required_text( 'option' ), 'Delivery Option' );
	}

	private function area_id( string $reference ): int {
		return self::record_id( $this->service( DestinationZoneRepositoryInterface::class ), $reference, 'Delivery Area' );
	}

	/** A code wins over an ID, because a code may be all digits. */
	private static function record_id( DeliveryOfferRepositoryInterface|DestinationZoneRepositoryInterface $records, string $reference, string $label ): int {
		$row = $records->findByCode( $reference );
		if ( ! is_array( $row ) && 1 === preg_match( '/\A[1-9][0-9]{0,17}\z/', $reference ) ) {
			$row = $records->findById( (int) $reference );
		}
		$id = is_array( $row ) ? (int) ( $row['id'] ?? 0 ) : 0;
		if ( $id < 1 ) {
			throw new CliFailure( sprintf( '%s "%s" was not found.', $label, $reference ) );
		}

		return $id;
	}

	private function price_rule_context( CliArguments $input ): PriceRuleContext {
		$amount = $input->text( 'order-amount' );
		if ( '' !== $amount && 1 !== preg_match( '/\A[0-9]{1,12}(?:\.[0-9]{1,4})?\z/D', $amount ) ) {
			throw new CliFailure( '--order-amount must be an amount, for example 10000 or 10000.00.' );
		}

		return PriceRuleContext::for_order( '' === $amount ? null : $amount, self::moment( $input->text( 'at' ) ) );
	}

	private static function moment( string $value ): \DateTimeImmutable {
		$zone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		if ( '' === $value ) {
			return new \DateTimeImmutable( 'now', $zone );
		}
		$time = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $value, $zone );
		if ( false === $time || $time->format( 'Y-m-d H:i' ) !== $value ) {
			throw new CliFailure( '--at must look like "2027-01-15 14:30".' );
		}

		return $time;
	}
}
