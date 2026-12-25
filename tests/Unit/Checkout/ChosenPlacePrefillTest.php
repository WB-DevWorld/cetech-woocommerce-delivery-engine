<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Checkout;

use CetechDeliveryEngine\Application\Checkout\ChosenPlacePrefill;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use PHPUnit\Framework\TestCase;

final class ChosenPlacePrefillTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$countries                    = new class() {
			/** @return array<string, string> */
			public function get_states( string $country ): array {
				return 'GH' === $country ? [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti' ] : [];
			}
		};
		$GLOBALS['cetech_de_test_wc'] = (object) [ 'countries' => $countries ];
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'] );
		parent::tearDown();
	}

	public function test_the_chosen_town_opens_the_form(): void {
		$customer = $this->customer();
		( new ChosenPlacePrefill() )->fill( $customer, [ $this->line( 'AH', 'Kumasi' ), $this->line( 'AH', 'Kumasi' ) ] );

		foreach ( [ 'shipping', 'billing' ] as $type ) {
			self::assertSame( [ 'GH', 'AH', 'Kumasi', '' ], $customer->place( $type ) );
		}
		self::assertSame( 1, $customer->saves );
	}

	public function test_an_address_with_a_street_stays(): void {
		$customer = $this->customer( [ 'billing_address_1' => '12 Ring Road', 'billing_state' => 'AA', 'billing_city' => 'Accra' ] );
		( new ChosenPlacePrefill() )->fill( $customer, [ $this->line( 'AH', 'Kumasi' ) ] );

		self::assertSame( [ 'GH', 'AA', 'Accra', '' ], $customer->place( 'billing' ) );
		self::assertSame( [ 'GH', 'AH', 'Kumasi', '' ], $customer->place( 'shipping' ) );
	}

	public function test_two_places_and_pickup_fill_nothing(): void {
		$customer = $this->customer();
		$prefill  = new ChosenPlacePrefill();
		$prefill->fill( $customer, [ $this->line( 'AH', 'Kumasi' ), $this->line( 'AA', 'Accra' ) ] );
		$prefill->fill( $customer, [ CustomerCartContext::pickup( 3 )->applyToCartItem( [] ) ] );
		$prefill->fill( $customer, [ [ 'product_id' => 9 ] ] );

		self::assertSame( [ 'GH', '', '', '' ], $customer->place( 'shipping' ) );
		self::assertSame( 0, $customer->saves );
	}

	public function test_a_region_alone_drops_the_town_of_another_region(): void {
		$customer = $this->customer( [ 'shipping_state' => 'AH', 'shipping_city' => 'Kumasi', 'shipping_postcode' => 'AK-039' ] );
		( new ChosenPlacePrefill() )->fill( $customer, [ $this->line( 'AA', '' ) ] );

		self::assertSame( [ 'GH', 'AA', '', '' ], $customer->place( 'shipping' ) );
	}

	public function test_a_region_alone_keeps_a_town_already_typed_for_it(): void {
		$customer = $this->customer( [ 'shipping_state' => 'AA', 'shipping_city' => 'Tema' ] );
		( new ChosenPlacePrefill() )->fill( $customer, [ $this->line( 'AA', '' ) ] );

		self::assertSame( [ 'GH', 'AA', 'Tema', '' ], $customer->place( 'shipping' ) );
	}

	public function test_a_region_the_form_does_not_list_is_left_empty(): void {
		$customer = $this->customer();
		( new ChosenPlacePrefill() )->fill( $customer, [ $this->line( '9d1c-region-key', 'Techiman' ) ] );

		self::assertSame( [ 'GH', '', 'Techiman', '' ], $customer->place( 'shipping' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function line( string $state, string $city ): array {
		$context = CustomerCartContext::delivery( 1, MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => $state, 'city' => $city ] ) );

		return $context->applyToCartItem( [ 'product_id' => 9 ] );
	}

	/**
	 * @param array<string, string> $props
	 */
	private function customer( array $props = [] ): object {
		return new class( $props + [ 'shipping_country' => 'GH', 'billing_country' => 'GH' ] ) {
			public int $saves = 0;

			/** @param array<string, string> $props */
			public function __construct( private array $props ) {
			}

			/** @param list<mixed> $args */
			public function __call( string $name, array $args ): ?string {
				$prop = substr( $name, 4 );
				if ( str_starts_with( $name, 'set_' ) ) {
					$this->props[ $prop ] = (string) $args[0];

					return null;
				}

				return $this->props[ $prop ] ?? '';
			}

			public function save(): void {
				++$this->saves;
			}

			/** @return list<string> */
			public function place( string $type ): array {
				return array_map( fn ( string $level ): string => $this->props[ "{$type}_{$level}" ] ?? '', [ 'country', 'state', 'city', 'postcode' ] );
			}
		};
	}
}
