<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Pickup;

use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Shipping\PickupZoneDestination;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Which shipping zone WooCommerce finds for a pickup package. Separate processes, because WooCommerce's zone lookup is replaced. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class PickupZoneDestinationTest extends TestCase {

	private const METHOD = 'delivery_engine_selected_offer';

	public function test_the_shop_address_is_used_when_only_the_shops_zone_has_the_method(): void {
		$found = $this->resolve( [ '' => [ 'flat_rate' ], 'GH' => [ 'flat_rate', self::METHOD ] ] );

		self::assertSame( [ 'country' => 'GH', 'state' => 'AA', 'city' => '', 'postcode' => 'GA-1', 'address' => '', 'address_2' => '' ], $found );
	}

	public function test_a_shop_that_works_today_keeps_the_blank_address(): void {
		self::assertSame( '', $this->resolve( [ '' => [ self::METHOD ], 'GH' => [ self::METHOD ] ] )['country'] );
		self::assertSame( '', $this->resolve( [ '' => [ self::METHOD ], 'GH' => [] ] )['country'] );
	}

	public function test_without_the_method_anywhere_nothing_is_made_up(): void {
		self::assertSame( '', $this->resolve( [ '' => [], 'GH' => [ 'flat_rate' ] ] )['country'] );
	}

	/**
	 * @param array<string, list<string>> $zones Method ids per country; '' is "Locations not covered by your other zones".
	 * @return array<string, string>
	 */
	private function resolve( array $zones ): array {
		$GLOBALS['cetech_de_test_zones'] = $zones;
		if ( ! function_exists( 'wc_get_shipping_zone' ) ) {
			eval( 'class WC_Shipping_Method {}' );
			eval( 'function wc_get_shipping_zone( $package ) { return new class( $GLOBALS["cetech_de_test_zones"][ $package["destination"]["country"] ] ) { public function __construct( private array $ids ) {} public function get_shipping_methods( $enabled ) { return array_map( static fn( $id ) => (object) [ "id" => $id ], $this->ids ); } }; }' );
		}
		$GLOBALS['cetech_de_test_wc'] = (object) [
			'countries' => new class() {
				public function get_base_country(): string { return 'GH'; }
				public function get_base_state(): string { return 'AA'; }
				public function get_base_postcode(): string { return 'GA-1'; }
			},
		];

		return PickupZoneDestination::resolve( CustomerCartContext::pickup( 4 )->toWcPackageDestination() );
	}
}
