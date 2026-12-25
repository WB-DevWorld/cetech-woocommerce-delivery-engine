<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnsRenderer;

final class CustomerReturnsRendererTest extends ReturnTestCase {

	private function html(): string {
		ob_start();
		( new CustomerReturnsRenderer( $this->returns, $this->policies ) )->render( $GLOBALS['cetech_de_test_wc_orders'][7] );

		return (string) ob_get_clean();
	}

	public function test_an_order_without_returns_or_policy_shows_nothing(): void {
		$this->shipment();
		self::assertSame( '', $this->html() );
	}

	public function test_the_customer_sees_where_it_stands_and_nothing_meant_for_staff(): void {
		$return = $this->record( $this->shipment(), [ self::DRILL => 2 ], to_customer: "Bring <u>the box</u>", to_staff: 'Looks like misuse' );
		$html   = $this->html();
		self::assertStringContainsString( 'Return R-1', $html );
		self::assertStringContainsString( 'Please bring the goods to our shop.', $html );
		self::assertStringContainsString( 'We pay for it.', $html );
		self::assertStringContainsString( 'Bring &lt;u&gt;the box', $html );
		self::assertStringContainsString( 'Drill &lt;b&gt;X&lt;/b&gt; × 2', $html );

		$return = $this->service->arrived( $return->id, $return->revision, [ self::DRILL => 1 ], [ self::DRILL => ItemCondition::Used ] );
		$html  .= $this->html();
		self::assertStringContainsString( 'We have the goods and are checking them.', $html );
		self::assertStringContainsString( 'What arrived', $html );
		$GLOBALS['cetech_de_test_wc_orders'][7]->set_refunds( [ new \WC_Order_Refund( [ 'id' => 55, 'amount' => '123.45' ] ) ] );
		$this->service->finish( $return->id, $return->revision, ReturnOutcome::Refunded, 55 );
		$html .= $this->html();
		self::assertStringContainsString( 'We made a refund for this return.', $html );
		foreach ( [ 'misuse', 'Used or opened', '123.45', 'Ama Test', 'Arrived damaged' ] as $private ) {
			self::assertStringNotContainsString( $private, $html );
		}
	}

	public function test_the_policy_of_the_order_is_shown_with_the_phone_number(): void {
		$this->policies->save( new ReturnPolicy( 7, true ), strtotime( '2026-12-10' ), 9 );
		( new ContactNumber() )->save( '030 000 0000' );
		$this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ) ] );
		self::assertStringContainsString( 'within 7 days', $this->html() );
		self::assertStringContainsString( 'call us on 030 000 0000', $this->html() );

		$this->setUp();
		$this->policies->save( new ReturnPolicy( 7, true ), strtotime( '2026-12-10' ), 9 );
		$this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2026-12-01' ) ] );
		self::assertSame( '', $this->html(), 'The order is older than the policy.' );
		$this->shipment( order: [ 'date_created' => new \DateTimeImmutable( '2026-12-18' ), 'status' => 'cancelled' ] );
		self::assertSame( '', $this->html() );
	}
}
