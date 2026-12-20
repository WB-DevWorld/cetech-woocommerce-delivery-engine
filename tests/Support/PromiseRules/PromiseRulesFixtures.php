<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleKeys;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, ServicePromisePolicy};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding, PromiseSourceReceipt, PromiseStoredAssignment};
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;

/**
 * Test rules only: named as test rules, with lead times invented for the tests and not business
 * figures. Pure values; no database, clock or WordPress.
 */
final class PromiseRulesFixtures {
	public const SITE_KEY = 'site-1';
	public const OFFER = 12;
	public const PICKUP_OFFER = 13;
	public const UNMAPPED_OFFER = 99;
	public const MONDAY_MORNING = '2026-11-30 10:00:00.000000';
	public const MONDAY_AFTER_CUTOFF = '2026-11-30 15:00:00.000000';

	public static function binding(): PromiseSiteBinding { return PromiseSiteBinding::bind( 1, self::SITE_KEY ); }

	public static function registry(): PromiseNativeServiceRegistry {
		return new PromiseNativeServiceRegistry( [
			[ 'native_service_id' => self::OFFER, 'service_kind' => 'merchant', 'service_code' => 'test-courier', 'origin_endpoint' => 'test-origin', 'origin_kind' => 'origin', 'destination_endpoint' => 'customer-door', 'destination_kind' => 'doorstep' ],
			[ 'native_service_id' => self::PICKUP_OFFER, 'service_kind' => 'merchant', 'service_code' => 'test-pickup', 'origin_endpoint' => 'test-origin', 'origin_kind' => 'origin', 'destination_endpoint' => 'test-counter', 'destination_kind' => 'pickup' ],
		] );
	}

	/** @return array<string, mixed> */
	public static function offer_key(): array { return (array) PromiseRuleKeys::for_delivery_option( self::registry(), self::OFFER ); }

	/** Working days Monday to Friday 09:00-17:00 in London, closed on 25 December 2026. */
	public static function calendar( string $timezone = 'Europe/London' ): BusinessCalendarVersion {
		$weekly = [];
		foreach ( BusinessCalendarVersion::WEEKDAYS as $day ) { $weekly[ $day ] = in_array( $day, [ 'sat', 'sun' ], true ) ? [] : [ [ 'open' => '09:00', 'close' => '17:00' ] ]; }
		return BusinessCalendarVersion::from_array( [ 'format_version' => 1, 'site_id' => self::SITE_KEY, 'calendar_id' => 'test-working-days', 'version' => 1, 'timezone' => $timezone, 'tzdata_version' => timezone_version_get(), 'weekly_openings' => $weekly, 'closed_dates' => [ '2026-12-25' ], 'exception_openings' => [], 'sources' => [] ] );
	}

	/** A test rule for one assignment key: `min`-`max` business days, 14:00 cut-off, order-time anchor. */
	public static function policy( array $key, int $min, int $max, array $changes = [], ?BusinessCalendarVersion $calendar = null ): ServicePromisePolicy {
		$calendar ??= self::calendar(); $ref = $calendar->reference()->private_facts();
		$source = [ 'format_version' => 1, 'site_id' => self::SITE_KEY, 'source_id' => 'test-rule-source', 'version' => 1, 'digest' => hash( 'sha256', 'test-rule-source' ) ];
		$component = [ 'format_version' => 1, 'component_id' => 'delivery', 'role' => 'final_mile', 'duration' => [ 'format_version' => 1, 'min' => $min, 'max' => $max, 'unit' => 'business_days', 'calendar' => $ref ], 'operating_calendar' => null, 'completion_window_rule' => 'none', 'predecessors' => [], 'endpoint' => $key['endpoint'], 'endpoint_kind' => $key['endpoint_kind'], 'source' => $source ];
		return ServicePromisePolicy::from_array( array_replace( [
			'format_version' => 1, 'site_id' => self::SITE_KEY, 'policy_id' => 'test-rule-' . $key['service_code'], 'version' => 3, 'effective_from' => '2026-01-01 00:00:00.000000', 'effective_until' => null,
			'service' => [ 'format_version' => 1, 'kind' => $key['service_kind'], 'code' => $key['service_code'], 'customer_label' => 'Test rule' ], 'anchor' => 'order_accepted', 'endpoint' => $key['endpoint'], 'endpoint_kind' => $key['endpoint_kind'],
			'endpoint_terminal_component_ids' => [ 'delivery' ], 'scope' => [ 'kind' => 'global', 'target_id' => null ], 'promise_timezone' => $calendar->timezone(),
			'graph' => [ 'format_version' => 1, 'components' => [ $component ], 'terminal_component_ids' => [ 'delivery' ] ], 'calendars' => [ $ref ],
			'cutoff' => [ 'kind' => 'local_time', 'calendar' => $ref, 'time' => '14:00', 'missed_window_rule' => 'next_opening' ], 'day_constraint' => 'none', 'promise_required' => true,
			'late_payment_rule' => 'refuse_if_infeasible', 'capacity_mode' => 'none', 'capacity_source' => null,
		], $changes ) );
	}

	public static function assigned( array $key, ServicePromisePolicy $policy, ?array $calendars = null, string $at = self::MONDAY_MORNING ): PromiseEffectiveAssignment {
		return new PromiseEffectiveAssignment( 'assigned', self::stored( $key, 'assigned', $policy ), $policy, $calendars ?? [ self::calendar() ], RuleTime::parse( $at ), self::version_uuid( $policy ) );
	}

	/** A stable, valid version uuid derived from the test policy (never a real record). */
	public static function version_uuid( ServicePromisePolicy $policy ): string {
		$h = hash( 'sha256', 'test-version:' . $policy->reference()->policy_id() );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-4' . substr( $h, 13, 3 ) . '-8' . substr( $h, 17, 3 ) . '-' . substr( $h, 20, 12 );
	}

	/** `absent`, `inherit`, `disabled`, or `unavailable` (an assigned policy that is not published or not yet effective). */
	public static function state( array $key, string $state, string $at = self::MONDAY_MORNING ): PromiseEffectiveAssignment {
		$stored = match ( $state ) { 'absent' => null, 'unavailable' => self::stored( $key, 'assigned', self::policy( $key, 1, 2 ) ), default => self::stored( $key, $state, null ) };
		return new PromiseEffectiveAssignment( $state, $stored, null, [], RuleTime::parse( $at ) );
	}

	private static function stored( array $key, string $state, ?ServicePromisePolicy $policy ): PromiseStoredAssignment {
		$full = [ 'site_id' => 1, 'site_key' => self::SITE_KEY ] + $key; $ordered = [];
		foreach ( PromiseStoredAssignment::KEY_FIELDS as $field ) { $ordered[ $field ] = $full[ $field ]; }
		$updated = '2026-11-01 09:00:00.000000'; $reference = $policy?->reference();
		$receipt = PromiseSourceReceipt::from_array( [ 'format_version' => 1, 'site_id' => 1, 'site_key' => self::SITE_KEY, 'namespace_hash' => hash( 'sha256', 'namespace' ), 'intent_hash' => hash( 'sha256', 'intent' ), 'target_digest' => hash( 'sha256', 'target' ), 'author_user_id' => 7, 'authority_hash' => hash( 'sha256', 'authority' ), 'principal_hash' => hash( 'sha256', 'principal' ), 'reason' => 'Test rule assignment',
			'kind' => 'assignment', 'operation' => 'promise.assignment.set', 'accepted_at' => $updated, 'before_revision' => 1, 'after_revision' => 2, 'assignment_key_hash' => PromiseStoredAssignment::key_digest( $ordered ), 'mode' => $state, 'generation_before' => 0, 'generation_after' => 1,
			'policy_publication' => null === $reference ? null : [ 'reference' => $reference->private_facts(), 'publication_digest' => hash( 'sha256', 'publication' ), 'published_at' => '2026-10-31 09:00:00.000000' ] ] );
		$row = [ 'id' => 1 ] + $ordered + [ 'revision' => 2, 'generation' => 1, 'state' => $state, 'policy_object_id' => null === $reference ? null : 1, 'policy_version_id' => null === $reference ? null : 1, 'policy_reference_json' => $reference?->to_private_json(), 'created_at' => '2026-10-31 09:00:00.000000', 'updated_at' => $updated, 'source_receipt_json' => $receipt->to_private_json(), 'source_receipt_digest' => $receipt->digest() ];

		return PromiseStoredAssignment::from_row( $row, self::binding() );
	}
}
