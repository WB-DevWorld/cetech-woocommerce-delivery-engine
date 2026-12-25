<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryQuote;

use CetechDeliveryEngine\Application\DeliveryQuote\QuoteProviderInterface;
use CetechDeliveryEngine\Application\DeliveryQuote\QuoteProviderRegistry;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteContext;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteTerms;
use CetechDeliveryEngine\Tests\Support\DeliveryQuote\QuoteFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/DeliveryQuote/QuoteFixtures.php';

final class ProviderRegistryTest extends TestCase {
	public function test_native_precise_tax_and_independent_display_precision_are_not_coerced(): void {
		$data = QuoteFixtures::terms()->private_facts(); $group = &$data['groups'][0];
		foreach ( [ 'list', 'final', 'tax', 'total' ] as $field ) { $group[$field]['precision'] = 6; }
		$group['tax']['amount'] = '0.123456'; $group['total']['amount'] = '12.623456'; $group['promotion']['amount']['precision'] = 6;
		$group['native_tax_receipt']['exempt'] = false; $group['native_tax_receipt']['tax_status'] = 'taxable'; $group['native_tax_receipt']['rates'] = [ [ 'rate_id' => 7, 'amount' => $group['tax'] ] ]; $group['native_tax_receipt']['rounded_tax']['amount'] = '0.12';
		$group['native_money_receipt']['native_total'] = $group['total']; $group['native_money_receipt']['display_total']['amount'] = '12.62'; unset( $group );
		$registry = new QuoteProviderRegistry( [ $this->provider( QuoteTerms::from_array( $data ) ) ] ); $captured = $registry->capture( 'fixture_v1', 1, 'fixture_v1', 1, QuoteFixtures::context() )->private_facts()['groups'][0];
		self::assertSame( 6, $captured['tax']['precision'] ); self::assertSame( '0.123456', $captured['tax']['amount'] ); self::assertSame( '0.12', $captured['native_tax_receipt']['rounded_tax']['amount'] ); self::assertSame( 2, $captured['native_tax_receipt']['rounded_tax']['precision'] ); self::assertSame( '12.62', $captured['native_money_receipt']['display_total']['amount'] ); self::assertSame( '12.623456', $captured['total']['amount'] );
	}
	public function test_route_zero_cost_zero_and_unknown_promotion_remain_distinct_without_defaults(): void {
		$base = QuoteFixtures::terms()->private_facts(); $explicit = $base;
		$explicit['groups'][0]['route'] = [ 'state' => 'known', 'distance' => '0', 'distance_unit' => 'km', 'duration_seconds' => '0', 'provider' => [ 'code' => 'fixture_route_v1', 'version' => 1 ] ];
		$explicit['groups'][0]['cost'] = [ 'state' => 'known', 'amount' => [ 'amount' => '0', 'currency' => 'GHS', 'precision' => 2 ], 'provider' => [ 'code' => 'fixture_cost_v1', 'version' => 1 ] ];
		$recorded = QuoteTerms::from_array( $explicit ); self::assertNotSame( QuoteFixtures::terms()->digest(), $recorded->digest() ); self::assertSame( 'not_recorded', $base['groups'][0]['route']['state'] ); self::assertSame( 'unavailable', $base['groups'][0]['cost']['state'] );
		self::assertSame( '0', $recorded->private_facts()['groups'][0]['route']['distance'] ); self::assertSame( '0.00', $recorded->private_facts()['groups'][0]['cost']['amount']['amount'] );
		$unknown = $base; $unknown['groups'][0]['promotion'] = [ 'state' => 'unavailable', 'reason' => 'promotion_context_unavailable' ]; $terms = QuoteTerms::from_array( $unknown );
		self::assertFalse( $terms->checkout_acceptable() ); self::assertNotSame( QuoteFixtures::terms()->digest(), $terms->digest() ); self::assertSame( [ 'state' => 'unavailable', 'amount' => null ], $terms->display_money()[0]['promotion'] ); self::assertFalse( QuoteFixtures::issue( terms: $terms )->usable_at( QuoteFixtures::time() ) );
	}
	public function test_duplicate_provider_identity_refuses_instead_of_shadowing_a_capture(): void {
		$provider = $this->provider(); $this->expectException( \InvalidArgumentException::class ); new QuoteProviderRegistry( [ $provider, $this->provider() ] );
	}
	private function provider( ?QuoteTerms $terms = null ): QuoteProviderInterface {
		return new class( $terms ?? QuoteFixtures::terms() ) implements QuoteProviderInterface {
			public int $captures = 0; public bool $failure = false;
			public function __construct( private readonly QuoteTerms $terms ) {}
			public function code(): string { return 'fixture_v1'; } public function version(): int { return 1; } public function profile(): string { return 'fixture_v1'; } public function profile_version(): int { return 1; }
			public function evidence_providers(): array { return [ 'fixture_none_v1' => [ 1 ], 'fixture_cost_v1' => [ 1 ], 'fixture_route_v1' => [ 1 ] ]; }
			public function capture( QuoteContext $context ): QuoteTerms { ++$this->captures; if ( $this->failure ) { throw new \RuntimeException( 'PRIVATE-QUOTE-PROVIDER address=secret token=secret' ); } return $this->terms; }
		};
	}
}
