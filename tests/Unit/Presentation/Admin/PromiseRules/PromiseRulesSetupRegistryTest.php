<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleKeys;
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesSetupRegistry;
use PHPUnit\Framework\TestCase;

final class PromiseRulesSetupRegistryTest extends TestCase {

	/** An entry made in the technical editor; its exact facts must survive a guided save. */
	private static function technical_entry( int $id, string $kind = 'doorstep' ): array {
		return [ 'native_service_id' => $id, 'service_kind' => 'built_in', 'service_code' => 'standard', 'origin_endpoint' => 'test-origin', 'origin_kind' => 'origin', 'destination_endpoint' => 'test-' . $kind, 'destination_kind' => $kind ];
	}

	public function test_guided_entry_is_a_valid_doorstep_registry_entry_that_is_not_the_site_wide_key(): void {
		$entry = PromiseRulesSetupRegistry::guided_entry( 4 );
		self::assertSame( [ 'native_service_id' => 4, 'service_kind' => 'merchant', 'service_code' => 'delivery-option-4', 'origin_endpoint' => 'store-origin', 'origin_kind' => 'origin', 'destination_endpoint' => 'delivery-option-4-doorstep', 'destination_kind' => 'doorstep' ], $entry );
		$registry = new PromiseNativeServiceRegistry( [ $entry ] );
		self::assertFalse( $registry->is_empty(), 'The existing registry accepts the guided entry.' );
		self::assertNotSame( 'site_wide', $entry['service_code'] );
		self::assertNotSame( 'site-wide-doorstep', $entry['destination_endpoint'] );
		$this->expectException( \InvalidArgumentException::class );
		PromiseRulesSetupRegistry::guided_entry( 0 );
	}

	public function test_the_promised_date_provider_finds_a_rule_key_for_every_guided_entry(): void {
		$registry = new PromiseNativeServiceRegistry( PromiseRulesSetupRegistry::merge( [], [ 4, 9 ], [ 4, 9 ] ) );
		foreach ( [ 4, 9 ] as $id ) {
			$key = PromiseRuleKeys::for_delivery_option( $registry, $id );
			self::assertSame( [ 'scope_kind' => 'global', 'scope_id' => 0, 'service_kind' => 'merchant', 'service_code' => 'delivery-option-' . $id, 'endpoint' => 'delivery-option-' . $id . '-doorstep', 'endpoint_kind' => 'doorstep' ], $key );
			self::assertNotSame( PromiseRuleKeys::site_wide(), $key );
			self::assertCount( 2, PromiseRuleKeys::candidates( $registry, $id ), 'The option rule first, then the site-wide rule.' );
		}
		self::assertNull( PromiseRuleKeys::for_delivery_option( $registry, 5 ) );
	}

	public function test_merge_adds_ticked_removes_unticked_and_keeps_everything_else_exactly(): void {
		$existing = [ self::technical_entry( 9 ), self::technical_entry( 2, 'pickup' ), self::technical_entry( 7 ) ];
		$merged   = PromiseRulesSetupRegistry::merge( $existing, [ 4, 9 ], [ 4, 7, 9 ] );

		self::assertSame( [ 2, 4, 9 ], PromiseRulesSetupRegistry::covered_ids( $merged ) );
		self::assertSame( self::technical_entry( 2, 'pickup' ), $merged[0], 'An entry the screen did not offer is kept byte for byte.' );
		self::assertSame( PromiseRulesSetupRegistry::guided_entry( 4 ), $merged[1], 'A newly ticked option gets the guided entry.' );
		self::assertSame( self::technical_entry( 9 ), $merged[2], 'A ticked option keeps its existing entry.' );
		new PromiseNativeServiceRegistry( $merged );
	}

	public function test_merge_refuses_an_option_that_was_not_offered_or_an_unreadable_entry(): void {
		try {
			PromiseRulesSetupRegistry::merge( [], [ 5 ], [ 4 ] );
			self::fail( 'An option that was not offered is refused.' );
		} catch ( \InvalidArgumentException ) {
			self::assertTrue( true );
		}
		$this->expectException( \InvalidArgumentException::class );
		PromiseRulesSetupRegistry::merge( [ [ 'native_service_id' => '4' ] ], [ 4 ], [ 4 ] );
	}

	public function test_revision_tokens_round_trip_and_refuse_anything_else(): void {
		self::assertSame( 'setup-0', PromiseRulesSetupRegistry::revision_token( 0 ) );
		self::assertSame( 12, PromiseRulesSetupRegistry::revision_from_token( PromiseRulesSetupRegistry::revision_token( 12 ) ) );
		foreach ( [ '', 'setup-', 'setup-01', 'setup--1', 'rev-12', 'setup-1x' ] as $bad ) {
			self::assertNull( PromiseRulesSetupRegistry::revision_from_token( $bad ), $bad );
		}
	}

	public function test_from_status_reads_the_adoption_status_and_never_guesses(): void {
		self::assertNull( PromiseRulesSetupRegistry::from_status( [ 'enabled' => false, 'revision' => 0, 'ready' => false, 'active' => false, 'available' => false ] ) );

		$empty = PromiseRulesSetupRegistry::from_status( [ 'format' => 1, 'profile' => 'service_promise_v1', 'enabled' => false, 'revision' => 0, 'binding' => null, 'registry' => [ 'format' => 1, 'entries' => [] ], 'ready' => false, 'active' => false, 'available' => true ] );
		self::assertSame( [ [], 'setup-0', false, false ], [ $empty->delivery_option_ids, $empty->revision, $empty->configured, $empty->checkout_adoption_on ] );

		$stored = PromiseRulesSetupRegistry::from_status( [ 'enabled' => true, 'revision' => 3, 'binding' => [ 'format_version' => 1, 'site_id' => 1, 'site_key' => 'store' ], 'registry' => [ 'format' => 1, 'entries' => [ self::technical_entry( 9 ), PromiseRulesSetupRegistry::guided_entry( 4 ) ] ], 'available' => true ] );
		self::assertSame( [ [ 4, 9 ], 'setup-3', true, true ], [ $stored->delivery_option_ids, $stored->revision, $stored->configured, $stored->checkout_adoption_on ] );
		self::assertTrue( $stored->covers( 9 ) );
		self::assertFalse( $stored->covers( 5 ) );
	}
}
