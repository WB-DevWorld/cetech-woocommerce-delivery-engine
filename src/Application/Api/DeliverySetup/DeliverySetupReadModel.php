<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliverySetup;

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use WC_Product;

/**
 * Read model for `GET /delivery-setup` and `GET /products/{id}/delivery`: what a system that
 * publishes products must know before it puts one on sale here.
 *
 * It asks the services that a shopper's own page asks, so "ready" here and "can be bought" there
 * cannot differ. It has no rule of its own and changes nothing.
 */
final class DeliverySetupReadModel {

	public const READY = 'ready';

	/** A service or a download: it is sold without a delivery choice. */
	public const NOTHING_TO_DELIVER = 'nothing_to_deliver';

	/** Neither the shop's default setup nor the product's own gives a delivery choice. */
	public const NOT_SET_UP = 'not_set_up';

	/** There are settings, but nothing a shopper can choose now, so it cannot be bought. */
	public const BLOCKED = 'blocked';

	/** Delivery choices on product pages are switched off for the whole shop. */
	public const SWITCHED_OFF = 'switched_off';

	/** A variable product without variations. */
	public const NO_VARIATIONS = 'no_variations';

	public const SHOP_STATES = [ self::READY, self::NOT_SET_UP, self::SWITCHED_OFF ];

	public const PRODUCT_STATES = [ self::READY, self::NOTHING_TO_DELIVER, self::NOT_SET_UP, self::BLOCKED, self::SWITCHED_OFF, self::NO_VARIATIONS ];

	/** Where the settings come from. */
	public const SETTINGS_FROM = [ 'shop', 'product', 'variation', 'older_rules' ];

	public const PLACE_SERVED = 'served';

	/** Nothing is delivered there, but the shopper can collect. */
	public const PLACE_PICKUP_ONLY = 'pickup_only';

	public const PLACE_NOT_SERVED = 'not_served';

	public const PLACE_INCOMPLETE = 'incomplete';

	public const PLACE_STATES = [ self::PLACE_SERVED, self::PLACE_PICKUP_ONLY, self::PLACE_NOT_SERVED, self::PLACE_INCOMPLETE ];

	private const SELECTOR_SWITCH = 'enable_product_delivery_selector';

	/** @var \Closure(int): mixed */
	private \Closure $product;

	/**
	 * @param \Closure(string): array<string, mixed>                                                                                    $summary       The staff summary of one setup.
	 * @param \Closure(string): ?string                                                                                                 $revision      Changes when that setup changes.
	 * @param \Closure(int, int): array{requirement: string, options: list<ProductDeliveryOption>}                                       $assess        What a shopper must choose for a product and variation.
	 * @param \Closure(list<ProductDeliveryOption>, MatchingLocation, int, int, int): array{complete: bool, options: list<ProductDeliveryOption>} $at_place The choices, priced for a place and a quantity.
	 * @param \Closure(int, int): string                                                                                                 $settings_from One of SETTINGS_FROM.
	 * @param \Closure(int, int): ?string                                                                                                $reason        What staff still have to do, in words.
	 * @param (\Closure(int): mixed)|null                                                                                                $product       Production uses wc_get_product().
	 */
	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly SiteWideDefaultsPolicyInterface $policy,
		private readonly DestinationZoneRepositoryInterface $areas,
		private readonly \Closure $summary,
		private readonly \Closure $revision,
		private readonly \Closure $assess,
		private readonly \Closure $at_place,
		private readonly \Closure $settings_from,
		private readonly \Closure $reason,
		?\Closure $product = null
	) {
		$this->product = $product ?? static fn ( int $id ): mixed => function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
	}

	/**
	 * The setup that a product without settings of its own gets.
	 *
	 * @return array<string, mixed>
	 */
	public function shop(): array {
		$default = $this->policy->is_setup_complete() ? $this->policy->primary_profile_key() : null;
		$setups  = [];
		$ready   = false;
		foreach ( $this->policy->active_profile_keys() as $key ) {
			$summary    = ( $this->summary )( $key );
			$configured = ! empty( $summary['configured'] );
			$ready      = $ready || ( $configured && $key === $default );
			$setups[]   = [
				'key'                => $key,
				'revision'           => ( $this->revision )( $key ),
				'label'              => (string) $summary['label'],
				'is_default'         => $key === $default,
				'configured'         => $configured,
				'delivery_method'    => $configured ? self::text( $summary['delivery_method'] ?? null ) : null,
				'delivery_options'   => $configured ? self::text( $summary['delivery_options'] ?? null ) : null,
				'estimated_delivery' => self::text( $summary['estimated_delivery'] ?? null ),
			];
		}
		$state = $this->flags->is_enabled( self::SELECTOR_SWITCH ) ? ( $ready ? self::READY : self::NOT_SET_UP ) : self::SWITCHED_OFF;

		return [
			'state'          => $state,
			'ready'          => self::READY === $state,
			'default_setup'  => $default,
			'setups'         => $setups,
			'delivery_areas' => $this->areas(),
		];
	}

	/**
	 * @return array<string, mixed>|null Null when there is no such product, or the variation is not one of its own.
	 */
	public function product( int $product_id, int $variation_id = 0, ?MatchingLocation $place = null, int $quantity = 1 ): ?array {
		$product = ( $this->product )( $product_id );
		if ( ! $product instanceof WC_Product || $product->is_type( 'variation' ) ) {
			return null;
		}
		$variations = $product->is_type( 'variable' ) ? array_map( intval( ... ), $product->get_children() ) : [];
		if ( $variation_id > 0 && ! in_array( $variation_id, $variations, true ) ) {
			return null;
		}
		if ( $product->is_type( 'variable' ) && 0 === $variation_id ) {
			return $this->every_variation( $product_id, $variations );
		}

		$found   = $this->one( $product_id, $variation_id );
		$options = $found['options'];
		$here    = null;
		if ( self::READY === $found['state'] && null !== $place && $place->isPresent() ) {
			$at      = ( $this->at_place )( $options, $place, $product_id, $variation_id, max( 1, $quantity ) );
			$options = $at['options'];
			$here    = $at['complete'] ? self::served( $options ) : self::PLACE_INCOMPLETE;
		}

		return self::answer( $product_id, $variation_id, $found['state'], $this->reason_for( $product_id, $variation_id, $found['state'] ), ( $this->settings_from )( $product_id, $variation_id ), $here, array_map( self::choice( ... ), $options ), [] );
	}

	/**
	 * @param list<int> $variations
	 *
	 * @return array<string, mixed>
	 */
	private function every_variation( int $product_id, array $variations ): array {
		$state     = [] === $variations ? self::NO_VARIATIONS : self::READY;
		$first     = 0;
		$not_ready = [];
		$sources   = [];
		foreach ( $variations as $id ) {
			$sources[] = ( $this->settings_from )( $product_id, $id );
			$found = $this->one( $product_id, $id )['state'];
			if ( self::is_ready( $found ) ) {
				continue;
			}
			if ( [] === $not_ready ) {
				$state = $found;
				$first = $id;
			}
			$not_ready[] = $id;
		}

		return self::answer( $product_id, 0, $state, 0 === $first ? null : $this->reason_for( $product_id, $first, $state ), self::closest( $sources ), null, [], $not_ready );
	}

	/** @param list<ProductDeliveryOption> $options */
	private static function served( array $options ): string {
		$choices = array_map( static fn ( ProductDeliveryOption $option ): string => $option->is_available ? $option->fulfilment_choice : '', $options );

		return match ( true ) {
			in_array( FulfilmentChoice::Delivery->value, $choices, true )    => self::PLACE_SERVED,
			in_array( FulfilmentChoice::StorePickup->value, $choices, true ) => self::PLACE_PICKUP_ONLY,
			default                                                          => self::PLACE_NOT_SERVED,
		};
	}

	/** @return array{state: string, options: list<ProductDeliveryOption>} */
	private function one( int $product_id, int $variation_id ): array {
		$item = ( $this->product )( $variation_id > 0 ? $variation_id : $product_id );
		if ( $item instanceof WC_Product && ! $item->needs_shipping() ) {
			return [ 'state' => self::NOTHING_TO_DELIVER, 'options' => [] ];
		}
		if ( ! $this->flags->is_enabled( self::SELECTOR_SWITCH ) ) {
			return [ 'state' => self::SWITCHED_OFF, 'options' => [] ];
		}
		$found = ( $this->assess )( $product_id, $variation_id );
		$state = match ( $found['requirement'] ) {
			'required' => self::READY,
			'blocked'  => self::BLOCKED,
			default    => self::NOT_SET_UP,
		};

		return [ 'state' => $state, 'options' => $found['options'] ];
	}

	/**
	 * The most particular source among the variations. The parent itself is never sold, so it isn't asked.
	 *
	 * @param list<string> $sources
	 */
	private static function closest( array $sources ): ?string {
		foreach ( [ 'variation', 'older_rules', 'product', 'shop' ] as $source ) {
			if ( in_array( $source, $sources, true ) ) {
				return $source;
			}
		}

		return null;
	}

	private function reason_for( int $product_id, int $variation_id, string $state ): ?string {
		return in_array( $state, [ self::NOT_SET_UP, self::BLOCKED ], true ) ? ( $this->reason )( $product_id, $variation_id ) : null;
	}

	private static function is_ready( string $state ): bool {
		return self::READY === $state || self::NOTHING_TO_DELIVER === $state;
	}

	/**
	 * @param list<array<string, mixed>> $choices
	 * @param list<int>                  $not_ready
	 *
	 * @return array<string, mixed>
	 */
	private static function answer( int $product_id, int $variation_id, string $state, ?string $reason, ?string $settings_from, ?string $place, array $choices, array $not_ready ): array {
		return [
			'product_id'           => $product_id,
			'variation_id'         => $variation_id > 0 ? $variation_id : null,
			'state'                => $state,
			'ready'                => self::is_ready( $state ),
			'reason'               => $reason,
			'settings_from'        => $settings_from,
			'place'                => $place,
			'choices'              => $choices,
			'variations_not_ready' => $not_ready,
		];
	}

	/** @return array<string, mixed> */
	private static function choice( ProductDeliveryOption $option ): array {
		return [
			'fulfilment_choice'  => $option->fulfilment_choice,
			'delivery_option_id' => $option->delivery_offer_id,
			'label'              => self::text( $option->delivery_offer_public_label ),
			'description'        => self::text( $option->delivery_offer_public_description ),
			'estimate'           => self::text( $option->estimate_text ),
			'price'              => null === $option->price_amount ? null : [
				'amount'   => '' === $option->price_amount ? null : $option->price_amount,
				'currency' => (string) $option->price_currency,
				'basis'    => (string) $option->price_basis,
				'text'     => self::text( $option->price_text ),
			],
			'is_available'       => $option->is_available,
			'is_default'         => $option->is_default,
		];
	}

	/** @return list<array{code: string, name: string}> */
	private function areas(): array {
		$found = [];
		$after = 0;
		do {
			$page = $this->areas->page_after( $after, 100, [ 'status' => RecordStatus::Active->value ] );
			foreach ( $page as $row ) {
				$after   = max( $after, (int) ( $row['id'] ?? 0 ) );
				$found[] = [ 'code' => (string) ( $row['internal_code'] ?? '' ), 'name' => self::text( $row['public_label'] ?? null ) ?? self::text( $row['internal_name'] ?? null ) ?? '' ];
			}
		} while ( 100 === count( $page ) );

		return $found;
	}

	private static function text( mixed $value ): ?string {
		$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';

		return '' === $value ? null : $value;
	}
}
