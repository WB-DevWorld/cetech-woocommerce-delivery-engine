<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Support;

use CetechDeliveryEngine\Support\ClientRequestBudget;
use PHPUnit\Framework\TestCase;

final class ClientRequestBudgetTest extends TestCase {

	protected function tearDown(): void {
		$GLOBALS['cetech_de_test_transients'] = [];
	}

	public function test_steady_traffic_from_one_address_starts_again_every_minute(): void {
		$GLOBALS['cetech_de_test_transients'] = [];
		$now    = 1_800_000_000;
		$budget = new ClientRequestBudget( 'test_rl_', 3, static function () use ( &$now ): int { return $now; } );

		$answers = [];
		for ( $second = 0; $second < 120; $second += 10 ) {
			$now       = 1_800_000_000 + $second;
			$answers[] = $budget->allow( '203.0.113.7' );
		}

		self::assertSame( [ true, true, true, false, false, false, true, true, true, false, false, false ], $answers );
		self::assertCount( 1, $GLOBALS['cetech_de_test_transients'], 'One stored counter per address.' );
		self::assertTrue( $budget->allow( '198.51.100.2' ), 'Another address has its own budget.' );
	}

	public function test_a_request_that_does_not_fit_is_not_counted(): void {
		$GLOBALS['cetech_de_test_transients'] = [ 'test_rl_' . md5( 'a' ) => 60 ];
		$budget = new ClientRequestBudget( 'test_rl_', 10, static fn (): int => 1_800_000_000 );

		self::assertTrue( $budget->allow( 'a', 8 ), 'A counter in the old format counts as empty.' );
		self::assertFalse( $budget->allow( 'a', 3 ) );
		self::assertTrue( $budget->allow( 'a', 2 ) );
		self::assertFalse( $budget->allow( 'a' ) );
	}
}
