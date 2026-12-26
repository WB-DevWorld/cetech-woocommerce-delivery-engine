<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliverySetup;

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOption;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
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

	private ?DeliveryMarketReader $market_reader = null;

	/**
	 * @param \Closure(): DeliveryMarketReader                                                                                             $market        What a setup offers in a place. Made on the first question, because the routes are registered in every API request.
	 * @param \Closure(string): array<string, mixed>                                                                                    $summary       The staff summary of one setup.
	 * @param \Closure(string): ?string                                                                                                 $revision      Changes when that setup changes.
	 * @param \Closure(int, int): array{requirement: string, options: list<ProductDeliveryOption>}                                       $assess        What a shopper must choose for a product and variation.
	 * @param \Closure(list<ProductDeliveryOption>, MatchingLocation, int, int, int): array{complete: bool, options: list<ProductDeliveryOption>} $at_place The choices, priced for a place and a quantity.
	 * @param \Closure(int, int): string                                                                                                 $settings_from One of SETTINGS_FROM.
	 * @param \Closure(int, int): ?string                                                                                                $setup_of      Key of the setup that the product uses.
	 * @param \Closure(int, int): ?string                                                                                                $reason        What staff still have to do, in words.
	 * @param \Closure(DeliveryFix, array<string, mixed>): array{task: string, label: string, who: list<string>, url: string}               $fix           Where staff put it right. The second value names the setup, product or variation.
	 * @param (\Closure(int): mixed)|null                                                                                                $product       Production uses wc_get_product().
	 */
	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly SiteWideDefaultsPolicyInterface $policy,
		private readonly \Closure $market,
		private readonly \Closure $summary,
		private readonly \Closure $revision,
		private readonly \Closure $assess,
		private readonly \Closure $at_place,
		private readonly \Closure $settings_from,
		private readonly \Closure $setup_of,
		private readonly \Closure $reason,
		private readonly \Closure $fix,
		?\Closure $product = null
	) {
		$this->product = $product ?? static fn ( int $id ): mixed => function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
	}

	/**
	 * The setup that a product without settings of its own gets, and what it offers: everywhere, or
	 * in a country or place.
	 *
	 * @return array<string, mixed>
	 */
	public function shop( ?MatchingLocation $place = null ): array {
		$default = $this->default_setup();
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

		$offers = self::READY === $state && null !== $default ? $this->market()->offers( $default, $place ) : null;
		$here   = null === $offers || null === $place ? null : ( $offers['complete'] ? self::served_by( array_column( $offers['choices'], 'fulfilment_choice' ) ) : self::PLACE_INCOMPLETE );
		$fix    = match ( true ) {
			self::SWITCHED_OFF === $state    => DeliveryFix::SwitchOn,
			self::NOT_SET_UP === $state      => null === $default ? DeliveryFix::FinishSetup : DeliveryFix::EditDefaultSetup,
			[] === ( $offers['choices'] ?? [] ) && null === $place => DeliveryFix::EditDefaultSetup,
			default                          => $this->place_fix( $here, $offers['area_reaches'] ?? false ),
		};

		return [
			'state'          => $state,
			'ready'          => self::READY === $state,
			'reason'         => self::shop_reason( $state, $fix, $here ),
			'fix'            => null === $fix ? null : ( $this->fix )( $fix, [ 'setup' => $default ] ),
			'default_setup'  => $default,
			'setups'         => $setups,
			'place'          => $here,
			'choices'        => $offers['choices'] ?? [],
			'delivery_areas' => array_map( static fn ( array $area ): array => array_diff_key( $area, [ 'id' => 0 ] ), $this->market()->areas() ),
		];
	}

	private function place_fix( ?string $place, bool $area_reaches ): ?DeliveryFix {
		if ( self::PLACE_NOT_SERVED !== $place && self::PLACE_PICKUP_ONLY !== $place ) {
			return null;
		}

		return $area_reaches ? DeliveryFix::DeliveryCharges : DeliveryFix::DeliveryAreas;
	}

	private static function shop_reason( string $state, ?DeliveryFix $fix, ?string $place ): ?string {
		return match ( true ) {
			self::SWITCHED_OFF === $state           => self::switched_off_text(),
			DeliveryFix::FinishSetup === $fix       => __( 'The delivery setup of this shop is not finished.', 'cetech-woocommerce-delivery-engine' ),
			DeliveryFix::EditDefaultSetup === $fix  => __( 'The shop’s delivery defaults have no active Delivery Option or Pickup Location.', 'cetech-woocommerce-delivery-engine' ),
			default                                 => self::place_reason( $place, $fix ),
		};
	}

	private static function place_reason( ?string $place, ?DeliveryFix $fix ): ?string {
		if ( self::PLACE_INCOMPLETE === $place ) {
			return __( 'Delivery there depends on the exact place. Give the region and the town.', 'cetech-woocommerce-delivery-engine' );
		}

		return match ( $fix ) {
			DeliveryFix::DeliveryAreas   => __( 'No Delivery Area reaches this place, so nothing is delivered there.', 'cetech-woocommerce-delivery-engine' ),
			DeliveryFix::DeliveryCharges => __( 'A Delivery Area may reach this place, but no Delivery Option has a price there, so nothing is delivered there.', 'cetech-woocommerce-delivery-engine' ),
			default                      => null,
		};
	}

	private static function switched_off_text(): string {
		return __( 'Delivery choices are switched off for the whole shop.', 'cetech-woocommerce-delivery-engine' );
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

		$from   = ( $this->settings_from )( $product_id, $variation_id );
		$fix    = $this->product_fix( $found['state'], $from ) ?? $this->place_fix( $here, null !== $place && $this->market()->reaches( $place ) );
		$reason = self::READY === $found['state'] ? self::place_reason( $here, $fix ) : $this->reason_for( $product_id, $variation_id, $found['state'] );

		return self::answer( $product_id, $variation_id, $found['state'], $reason, $this->link( $fix, $product_id, $variation_id ), $from, 'older_rules' === $from ? null : ( $this->setup_of )( $product_id, $variation_id ), $here, array_map( self::choice( ... ), $options ), [] );
	}

	/**
	 * @param list<int> $variations
	 *
	 * @return array<string, mixed>
	 */
	private function every_variation( int $product_id, array $variations ): array {
		$state     = [] === $variations ? self::NO_VARIATIONS : self::READY;
		$first     = 0;
		$from      = null;
		$not_ready = [];
		$sources   = [];
		foreach ( $variations as $id ) {
			$source    = ( $this->settings_from )( $product_id, $id );
			$sources[] = $source;
			$found = $this->one( $product_id, $id )['state'];
			if ( self::is_ready( $found ) ) {
				continue;
			}
			if ( [] === $not_ready ) {
				$state = $found;
				$first = $id;
				$from  = $source;
			}
			$not_ready[] = $id;
		}

		$fix = $this->product_fix( $state, $from );

		return self::answer( $product_id, 0, $state, $this->reason_for( $product_id, $first, $state ), $this->link( $fix, $product_id, $first ), self::closest( $sources ), null, null, [], $not_ready );
	}

	private function product_fix( string $state, ?string $settings_from ): ?DeliveryFix {
		return match ( $state ) {
			self::SWITCHED_OFF             => DeliveryFix::SwitchOn,
			self::NO_VARIATIONS            => DeliveryFix::AddVariations,
			self::NOT_SET_UP, self::BLOCKED => match ( $settings_from ) {
				'older_rules'          => DeliveryFix::OlderSettings,
				'product', 'variation' => DeliveryFix::ProductSettings,
				default                => null === $this->default_setup() ? DeliveryFix::FinishSetup : DeliveryFix::EditDefaultSetup,
			},
			default                        => null,
		};
	}

	/** @return array{task: string, label: string, who: list<string>, url: string}|null */
	private function link( ?DeliveryFix $fix, int $product_id, int $variation_id ): ?array {
		return null === $fix ? null : ( $this->fix )( $fix, [ 'setup' => ( $this->setup_of )( $product_id, $variation_id ) ?? $this->default_setup(), 'product_id' => $product_id, 'variation_id' => $variation_id ] );
	}

	private function market(): DeliveryMarketReader {
		return $this->market_reader ??= ( $this->market )();
	}

	private function default_setup(): ?string {
		return $this->policy->is_setup_complete() ? $this->policy->primary_profile_key() : null;
	}

	/** @param list<ProductDeliveryOption> $options */
	private static function served( array $options ): string {
		return self::served_by( array_map( static fn ( ProductDeliveryOption $option ): string => $option->is_available ? $option->fulfilment_choice : '', $options ) );
	}

	/** @param list<string> $choices */
	private static function served_by( array $choices ): string {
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
		return match ( $state ) {
			self::SWITCHED_OFF              => self::switched_off_text(),
			self::NO_VARIATIONS             => __( 'This product has no variations yet, so there is nothing to buy.', 'cetech-woocommerce-delivery-engine' ),
			self::NOT_SET_UP, self::BLOCKED => ( $this->reason )( $product_id, $variation_id ),
			default                         => null,
		};
	}

	private static function is_ready( string $state ): bool {
		return self::READY === $state || self::NOTHING_TO_DELIVER === $state;
	}

	/**
	 * @param array<string, mixed>|null  $fix
	 * @param list<array<string, mixed>> $choices
	 * @param list<int>                  $not_ready
	 *
	 * @return array<string, mixed>
	 */
	private static function answer( int $product_id, int $variation_id, string $state, ?string $reason, ?array $fix, ?string $settings_from, ?string $setup, ?string $place, array $choices, array $not_ready ): array {
		return [
			'product_id'           => $product_id,
			'variation_id'         => $variation_id > 0 ? $variation_id : null,
			'state'                => $state,
			'ready'                => self::is_ready( $state ),
			'reason'               => $reason,
			'fix'                  => $fix,
			'settings_from'        => $settings_from,
			'setup'                => $setup,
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

	private static function text( mixed $value ): ?string {
		$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';

		return '' === $value ? null : $value;
	}
}
