<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Support;

use CetechDeliveryEngine\Support\StorefrontOptionsBudget;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class StorefrontOptionsBudgetTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_an_address_over_its_budget_is_asked_to_wait_and_another_is_served(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/bulk-ajax-stubs.php';
		add_filter( 'cetech_de_storefront_options_per_minute', static fn (): int => 2 );

		self::assertSame( [ 0, 0, 429 ], [ $this->ask( '203.0.113.7' ), $this->ask( '203.0.113.7' ), $this->ask( '203.0.113.7' ) ] );
		self::assertSame( 0, $this->ask( '198.51.100.2' ) );
	}

	public function test_both_public_option_endpoints_use_it(): void {
		foreach ( [ 'CustomerContext/MatchingLocationOptionsEndpoint', 'Selector/VariationDeliveryOptionsEndpoint' ] as $file ) {
			self::assertStringContainsString( 'StorefrontOptionsBudget::enforce();', (string) file_get_contents( dirname( __DIR__, 3 ) . "/src/Application/{$file}.php" ), $file );
		}
	}

	private function ask( string $address ): int {
		$_SERVER['REMOTE_ADDR'] = $address;
		try {
			StorefrontOptionsBudget::enforce();

			return 0;
		} catch ( \RuntimeException ) {
			return (int) $GLOBALS['cetech_de_test_ajax_response']['status'];
		}
	}
}
