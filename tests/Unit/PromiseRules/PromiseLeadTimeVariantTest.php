<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequest;
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRuleSource, PromiseRulesDateProvider};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\{PromiseLeadTimeVariant, ServicePromisePolicy};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\TestCase;

/** Lead time per Delivery Area and fulfilment availability: format 2 policies (lead's decision 1). */
final class PromiseLeadTimeVariantTest extends TestCase {
	private static function days( int $min, int $max ): array {
		return [ 'format_version' => 1, 'min' => $min, 'max' => $max, 'unit' => 'business_days', 'calendar' => R::calendar()->reference()->private_facts() ];
	}

	private static function variant( ?int $zone, ?string $availability, int $min, int $max, string $component = 'delivery' ): array {
		return PromiseLeadTimeVariant::create( $zone, $availability, $component, self::days( $min, $max ) )->private_facts();
	}

	/** Default 2-4 days; area 5 is 1-2; in-store is 3-5; area 5 in-store is 1-1 (test figures). */
	private static function policy( ?array $variants = null ): ServicePromisePolicy {
		$variants ??= [ self::variant( 5, null, 1, 2 ), self::variant( null, 'in_store', 3, 5 ), self::variant( 5, 'in_store', 1, 1 ) ];
		return R::policy( PromiseRuleKeys::site_wide(), 2, 4, [ 'format_version' => ServicePromisePolicy::FORMAT_LEAD_TIME_VARIANTS, 'lead_time_variants' => $variants ] );
	}

	private static function duration_for( ServicePromisePolicy $policy, ?int $zone, ?string $availability ): array {
		$resolved = $policy->for_destination( $zone, $availability ); $facts = $resolved->private_facts();
		self::assertSame( 1, $facts['format_version'] ); self::assertArrayNotHasKey( 'lead_time_variants', $facts );
		return [ $facts['graph']['components'][0]['duration']['min'], $facts['graph']['components'][0]['duration']['max'] ];
	}

	public function test_format_1_policies_read_and_resolve_unchanged(): void {
		$policy = R::policy( PromiseRuleKeys::site_wide(), 2, 4 );
		self::assertSame( $policy, $policy->for_destination( 5, 'in_store' ) ); self::assertSame( [], $policy->lead_time_variants() );
		self::assertSame( $policy->digest(), ServicePromisePolicy::from_json( $policy->to_private_json() )->digest() );
		self::assertStringNotContainsString( 'lead_time_variants', $policy->to_private_json() );
		$this->expectException( \InvalidArgumentException::class ); R::policy( PromiseRuleKeys::site_wide(), 2, 4, [ 'lead_time_variants' => [ self::variant( 5, null, 1, 2 ) ] ] );
	}

	public function test_most_specific_variant_wins_then_the_policy_default(): void {
		$policy = self::policy();
		self::assertSame( [ 1, 1 ], self::duration_for( $policy, 5, 'in_store' ), 'area and availability' );
		self::assertSame( [ 1, 2 ], self::duration_for( $policy, 5, 'in_warehouse' ), 'area only' );
		self::assertSame( [ 3, 5 ], self::duration_for( $policy, 9, 'in_store' ), 'availability only' );
		self::assertSame( [ 3, 5 ], self::duration_for( $policy, null, 'in_store' ), 'unknown area' );
		self::assertSame( [ 1, 2 ], self::duration_for( $policy, 5, null ), 'unknown availability' );
		self::assertSame( [ 2, 4 ], self::duration_for( $policy, 9, 'in_warehouse' ), 'default' );
		self::assertSame( [ 2, 4 ], self::duration_for( $policy, null, null ), 'no facts' );
		self::assertSame( [ 1, 2 ], self::duration_for( self::policy( [ self::variant( 5, null, 1, 2 ), self::variant( null, 'in_store', 3, 5 ) ] ), 5, 'in_store' ), 'area outranks availability' );
	}

	public function test_variants_are_canonical_and_round_trip(): void {
		$a = self::policy(); $b = self::policy( array_reverse( $a->private_facts()['lead_time_variants'] ) );
		self::assertSame( $a->digest(), $b->digest() ); self::assertSame( $a->digest(), ServicePromisePolicy::from_json( $a->to_private_json() )->digest() );
		self::assertCount( 3, $a->lead_time_variants() ); self::assertSame( 2, $a->private_facts()['format_version'] );
		$variant = $a->lead_time_variants()[0]; self::assertSame( $variant->private_facts(), PromiseLeadTimeVariant::from_array( $variant->private_facts() )->private_facts() );
	}

	public function test_ambiguous_or_invalid_variants_are_refused_at_save_time(): void {
		$other = R::calendar( 'Europe/Paris' );
		$bad = [
			'duplicate match' => [ self::variant( 5, null, 1, 2 ), self::variant( 5, null, 3, 4 ) ],
			'unknown component' => [ self::variant( 5, null, 1, 2, 'preparation' ) ],
			'empty list' => [],
			'undeclared calendar' => [ PromiseLeadTimeVariant::create( 5, null, 'delivery', [ 'format_version' => 1, 'min' => 1, 'max' => 2, 'unit' => 'business_days', 'calendar' => \CetechDeliveryEngine\Domain\ServicePromise\BusinessCalendarVersion::from_array( [ 'calendar_id' => 'test-other-days' ] + $other->private_facts() )->reference()->private_facts() ] )->private_facts() ],
		];
		foreach ( $bad as $label => $variants ) {
			try { self::policy( $variants ); self::fail( $label ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
		}
		try { R::policy( PromiseRuleKeys::site_wide(), 2, 4, [ 'format_version' => 2 ] ); self::fail( 'format 2 without variants' ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
		foreach ( [ [ null, null ], [ 0, null ], [ null, 'In Store' ] ] as [ $zone, $availability ] ) {
			try { PromiseLeadTimeVariant::create( $zone, $availability, 'delivery', self::days( 1, 2 ) ); self::fail( 'variant' ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
		}
		try { PromiseLeadTimeVariant::create( 5, null, 'delivery', [ 'format_version' => 1, 'min' => 3, 'max' => 2, 'unit' => 'business_days', 'calendar' => R::calendar()->reference()->private_facts() ] ); self::fail( 'min above max' ); } catch ( \InvalidArgumentException ) { self::addToAssertionCount( 1 ); }
	}

	public function test_the_provider_uses_the_destination_variant(): void {
		$policy = self::policy(); $key = PromiseRuleKeys::site_wide();
		$assigned = new PromiseEffectiveAssignment( 'assigned', R::assigned( $key, $policy )->assignment(), $policy, [ R::calendar() ], RuleTime::parse( R::MONDAY_MORNING ), R::version_uuid( $policy ) );
		$source = new class( $assigned ) implements PromiseRuleSource {
			public function __construct( private PromiseEffectiveAssignment $site ) {}
			public function configuration(): ?array { return [ 'binding' => R::binding(), 'registry' => R::registry() ]; }
			public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array { return array_map( fn( array $key ): PromiseEffectiveAssignment => PromiseRuleKeys::site_wide() === $key ? $this->site : R::state( $key, 'absent' ), $keys ); }
		};
		$provider = new PromiseRulesDateProvider( $source, static fn(): bool => true, static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/London' ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture() );
		$ask = static fn( ?int $zone, ?string $availability ) => $provider->promise_for( new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, R::UNMAPPED_OFFER, $zone, null, $availability, new \DateTimeImmutable( R::MONDAY_MORNING, new \DateTimeZone( 'UTC' ) ) ) );
		self::assertSame( [ '2026-12-01', '2026-12-01' ], [ $ask( 5, 'in_store' )->from_date, $ask( 5, 'in_store' )->to_date ] );
		self::assertSame( [ '2026-12-01', '2026-12-02' ], [ $ask( 5, 'in_warehouse' )->from_date, $ask( 5, 'in_warehouse' )->to_date ] );
		self::assertSame( [ '2026-12-02', '2026-12-04' ], [ $ask( 9, 'in_warehouse' )->from_date, $ask( 9, 'in_warehouse' )->to_date ] );
		self::assertSame( 'promise:site:' . R::version_uuid( $policy ), $ask( 5, 'in_store' )->rule_reference );
	}
}
