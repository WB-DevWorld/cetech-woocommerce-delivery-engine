<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\FeeAfterOrder;

use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContext;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\HistoricalShippingLineContext;
use CetechDeliveryEngine\Application\Shipment\ShipmentPlanResult;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use CetechDeliveryEngine\Tests\Unit\Shipment\ShipmentCreationFixtures;
use PHPUnit\Framework\TestCase;

final class FeeShipmentPlanTest extends TestCase {

	private const GROUP = 'in_warehouse|delivery|12';

	public function test_no_delivery_is_made_while_the_fee_is_open(): void {
		foreach ( [ null, FeeArrangement::start( 1 ), $this->offered(), $this->offered()->accept( 1, 3, 'customer' ) ] as $fee ) {
			$result = $this->plan( $fee );

			self::assertTrue( $result->ok );
			self::assertSame( [], $result->plans );
			self::assertSame( 1, $result->groups_waiting_for_fee );
		}
	}

	public function test_a_settled_fee_goes_onto_the_delivery(): void {
		$result = $this->plan( $this->offered()->accept( 1, 3, 'customer' )->settle( 4, 'woocommerce' ) );

		self::assertCount( 1, $result->plans );
		self::assertSame( 'delivery', $result->plans[0]->fulfilment_choice );
		self::assertSame( 45.0, (float) $result->plans[0]->customer_paid_shipping_amount );
		self::assertSame( 0, $result->groups_waiting_for_fee );
	}

	public function test_goods_the_customer_collects_become_a_pickup_at_the_chosen_place(): void {
		$result = $this->plan( $this->offered()->collect( [ 'id' => 4, 'name' => 'Example shop', 'address' => '1 Example Street' ], 3, 'customer' ) );

		self::assertCount( 1, $result->plans );
		self::assertSame( 'store_pickup', $result->plans[0]->fulfilment_choice );
		self::assertSame( 'Example shop, 1 Example Street', $result->plans[0]->delivery_offer_public_label );
		self::assertSame( '1001-P1', $result->plans[0]->shipment_number );
		self::assertSame( 0.0, (float) $result->plans[0]->customer_paid_shipping_amount );
	}

	private function offered(): FeeArrangement {
		return FeeArrangement::start( 1 )->offer( '45.00', '', null, 2, 'user:1' );
	}

	private function plan( ?FeeArrangement $fee ): ShipmentPlanResult {
		return ( new HistoricalShipmentPlanner() )->plan(
			new HistoricalOrderShipmentContext(
				1001,
				'1001',
				ShipmentCreationFixtures::package( [ ShipmentCreationFixtures::group( self::GROUP, '0.00' ) ], 'GBP', 4, '0.00' ),
				true,
				false,
				[ ShipmentCreationFixtures::line( self::GROUP ) ],
				[ new HistoricalShippingLineContext( self::GROUP, '0.00', 'delivery_engine_selected_offer', true ) ],
				true,
				$fee
			)
		);
	}
}
