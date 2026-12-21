<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequestFactory;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Application\PromiseDates\PromiseSurfaceTexts;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionIntent;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * Fakes and fixtures for the promise-date surface tests. Clock: Saturday 28 November 2026, so
 * 1–3 December 2026 formats as "Delivery between Tue 1 Dec and Thu 3 Dec".
 */
final class PromiseDatesTestKit {

	public const NOW          = '2026-11-28 10:00:00';
	public const ZONE         = 'Africa/Accra';
	public const WINDOW_TEXT  = 'Delivery between Tue 1 Dec and Thu 3 Dec';
	public const ONE_DAY_TEXT = 'Delivery on Wed 2 Dec';
	public const M2_TEXT      = 'Estimated 3–6 business days';
	public const OFFER_ID     = 7;
	public const PRODUCT_ID   = 39705;
	public const GROUP_ID     = 'in_warehouse|delivery|7';

	public static function window(): PromiseDisplay {
		return PromiseDisplay::window( '2026-12-01', '2026-12-03', self::ZONE, 'test-rule:v1' );
	}

	public static function one_day(): PromiseDisplay {
		return PromiseDisplay::window( '2026-12-02', '2026-12-02', self::ZONE, 'test-rule:v2' );
	}

	public static function clock(): \DateTimeImmutable {
		return new \DateTimeImmutable( self::NOW, new \DateTimeZone( 'UTC' ) );
	}

	public static function formatter(): PromiseDateRangeFormatter {
		return new PromiseDateRangeFormatter( self::clock( ... ) );
	}

	/**
	 * @param array<string, PromiseDisplay> $frozen
	 * @param (\Closure(): bool)|null       $page_cacheable Whether the response may be page-cached; default: no (an AJAX option payload).
	 */
	public static function texts(
		?PromiseDateProvider $provider = null,
		array $frozen = [],
		bool $enabled = true,
		?PromiseDateRequestFactory $requests = null,
		?\Closure $page_cacheable = null
	): PromiseSurfaceTexts {
		return new PromiseSurfaceTexts(
			static fn (): bool => $enabled,
			$provider ?? new FakePromiseDateProvider( self::window() ),
			self::formatter(),
			new FakeFrozenOrderPromiseReader( $frozen ),
			$requests ?? self::requests(),
			$page_cacheable ?? static fn (): bool => false,
			self::clock( ... )
		);
	}

	/**
	 * Every destination in Ghana is Delivery Area 3; the browsing location is Accra; a variation's
	 * parent is PRODUCT_ID.
	 */
	public static function requests( int $quantity = 1 ): PromiseDateRequestFactory {
		return new PromiseDateRequestFactory(
			static fn ( array $destination ): ?int => 'GH' === strtoupper( (string) ( $destination['country'] ?? '' ) ) ? 3 : null,
			static fn (): ?array => [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 'postcode' => 'GA-123' ],
			static fn (): ?array => null,
			static fn ( int $variation_id ): int => self::PRODUCT_ID,
			static fn (): int => $quantity
		);
	}

	public static function install( ?PromiseSurfaceTexts $texts ): void {
		PromiseDateSurfaces::install( $texts );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function intent( string $choice = 'delivery', int $offer_id = self::OFFER_ID, int $product_id = self::PRODUCT_ID ): array {
		return [
			'contract_version'        => ProductDeliverySelectionIntent::CONTRACT_VERSION,
			'product_id'              => $product_id,
			'variation_id'            => null,
			'target_type'             => 'product',
			'target_id'               => $product_id,
			'display_key'             => 'in_warehouse:' . $choice . ':' . ( 'delivery' === $choice ? (string) $offer_id : 'pickup' ),
			'fulfilment_availability' => 'in_warehouse',
			'fulfilment_choice'       => $choice,
			'delivery_offer_id'       => 'delivery' === $choice ? $offer_id : null,
			'rule_id'                 => 11,
			'issued_at'               => '2026-11-28T10:00:00+00:00',
			'logistics_profile_id'    => 5,
		];
	}

	/**
	 * A captured cart line, Delivery to Accra (or Store Pickup), with the M2 summary it holds today.
	 *
	 * @return array<string, mixed>
	 */
	public static function cart_item( string $choice = 'delivery', int $quantity = 1, int $offer_id = self::OFFER_ID, int $product_id = self::PRODUCT_ID ): array {
		$pickup  = 'store_pickup' === $choice;
		$item    = [
			'key'          => 'abcd1234abcd1234',
			'product_id'   => $product_id,
			'variation_id' => 0,
			'variation'    => [],
			'quantity'     => $quantity,
			'data'         => new class() {
				public function get_name(): string {
					return 'Promise QA Lamp';
				}
			},
			CartDeliverySelectionCapture::CART_SELECTION_KEY => self::intent( $choice, $offer_id, $product_id ),
			CartDeliverySelectionCapture::CART_SUMMARY_KEY   => [
				'fulfilment_availability_label' => 'In warehouse',
				'fulfilment_choice_label'       => $pickup ? 'Store pickup' : 'Delivery',
				'delivery_offer_public_label'   => $pickup ? 'Main showroom' : 'Standard Delivery',
				'estimate_text'                 => $pickup ? 'Ready in 2 hours' : self::M2_TEXT,
				'pickup_location_label'         => $pickup ? 'Main showroom' : null,
				'pickup_address'                => null,
				'pickup_instructions'           => null,
			],
		];
		$context = $pickup
			? CustomerCartContext::pickup( 4 )
			: CustomerCartContext::delivery( $offer_id, MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 'postcode' => 'GA-123' ] ), null );

		return $context->applyToCartItem( $item );
	}

	public static function reset(): void {
		PromiseDateSurfaces::install( null );
	}
}
