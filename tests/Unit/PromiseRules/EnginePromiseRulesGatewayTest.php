<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRulesDateProvider};
use CetechDeliveryEngine\Domain\Operation\{OperationConnectionFactory, OperationSession};
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures;
use CetechDeliveryEngine\Domain\ServicePromise\ServicePromisePolicy;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseAssignmentCommand;
use CetechDeliveryEngine\Integrations\PromiseRules\EnginePromiseRulesGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleClosure, PromiseRuleDraft, PromiseRuleForm, PromiseRuleLeadTime, PromiseRulePreview, PromiseRulePreviewQuery, PromiseRuleScope, PromiseRuleSnapshot, PromiseRulesResult, PromiseRulesScreenGateway, PromiseRuleVersionSummary};
use CetechDeliveryEngine\Tests\Support\PromiseRules\InMemoryPromiseRuleStore;
use PHPUnit\Framework\TestCase;

/** Lane L2a's engine gateway for lane L2b's rules screen, over an in-memory lifecycle. */
final class EnginePromiseRulesGatewayTest extends TestCase {
	private InMemoryPromiseRuleStore $store;
	private bool $access = true;

	protected function setUp(): void { $this->store = ( new InMemoryPromiseRuleStore() )->with_options( 12 ); $this->access = true; }

	private function gateway(): EnginePromiseRulesGateway {
		$setup = new class( fn(): bool => $this->access ) implements PromiseRulesScreenGateway {
			public function __construct( private \Closure $access ) {}
			public function can_access(): bool { return ( $this->access )(); }
			public function supports( string $operation ): bool { return self::SETUP === $operation; }
			public function customer_dates_on(): bool { return true; }
			public function list_versions(): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function load( string $version_key ): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function save_draft( PromiseRuleDraft $rule, string $expected_revision, string $change_note ): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function publish( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function retire( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function preview( PromiseRuleDraft $rule, PromiseRulePreviewQuery $query ): PromiseRulesResult { return PromiseRulesResult::unavailable(); }
			public function setup(): PromiseRulesResult { return PromiseRulesResult::accepted( 'setup' ); }
			public function save_setup( array $chosen, array $offered, string $expected_revision ): PromiseRulesResult { return PromiseRulesResult::accepted( 'saved' ); }
		};
		$connections = new class implements OperationConnectionFactory { public function open(): OperationSession { throw new \RuntimeException( 'No published rules are stored in this test.' ); } };
		return new EnginePromiseRulesGateway( $this->store, $setup, $connections, fn(): \DateTimeImmutable => new \DateTimeImmutable( $this->store->now, new \DateTimeZone( 'UTC' ) ) );
	}

	/** Test figures only: Mon-Fri, 14:00 cut-off, 2-4 working days, area 5 is 1-2. */
	private static function draft( ?PromiseRuleScope $scope = null, string $from = '2026-11-01 00:00', array $cutoffs = [ 'mon' => '14:00', 'tue' => '14:00', 'wed' => '14:00', 'thu' => '14:00', 'fri' => '14:00' ], string $zone = 'Europe/London' ): PromiseRuleDraft {
		return new PromiseRuleDraft( 'Test standard rule', $scope ?? PromiseRuleScope::site(), [ 'mon', 'tue', 'wed', 'thu', 'fri' ], $cutoffs, [ new PromiseRuleClosure( '2026-12-25', '2026-12-26', 'Test closure' ) ], PromiseRuleDraft::UNIT_WORKING_DAYS,
			new PromiseRuleLeadTime( null, null, 2, 4 ), [ new PromiseRuleLeadTime( 5, null, 1, 2 ) ], $from, null, $zone );
	}

	public function test_supports_every_operation_and_lead_time_variants_and_delegates_setup(): void {
		$gateway = $this->gateway();
		foreach ( [ ...PromiseRulesScreenGateway::OPERATIONS, PromiseRulesScreenGateway::LEAD_TIME_VARIANTS ] as $operation ) { self::assertTrue( $gateway->supports( $operation ), $operation ); }
		self::assertSame( 'setup', $gateway->setup()->value ); self::assertSame( 'saved', $gateway->save_setup( [ 12 ], [ 12 ], 'setup-1' )->value );
	}

	public function test_save_creates_a_published_calendar_and_a_draft_rule_with_compare_and_swap(): void {
		$result = $this->gateway()->save_draft( self::draft(), '', 'First test rule' );
		self::assertTrue( $result->is_accepted() ); $summary = $result->value;
		self::assertInstanceOf( PromiseRuleVersionSummary::class, $summary );
		self::assertSame( [ 'site:v1', 1, PromiseRuleVersionSummary::DRAFT, 'Test standard rule', '2026-11-01 00:00', 'r2', 'First test rule' ], [ $summary->key, $summary->version, $summary->state, $summary->name, $summary->effective_from, $summary->revision, $summary->change_note ] );
		self::assertCount( 4, $this->store->operations );
		self::assertMatchesRegularExpression( '/\Apromise\.version\.create calendar:guided-site-v1-cal-([0-9a-f]{8}):v1\z/D', $this->store->operations[0] );
		$calendar = substr( explode( ' ', $this->store->operations[0] )[1], 0, -3 );
		self::assertSame( [ 'promise.version.seal ' . $calendar . ':v1', 'promise.version.publish ' . $calendar . ':v1', 'promise.version.create policy:guided-site:v1' ], array_slice( $this->store->operations, 1 ) );
		self::assertSame( 'published', $this->store->objects[ $calendar ]['versions'][1]['state'], 'The calendar is published at save time.' );
		$policy = ServicePromisePolicy::from_json( $this->store->objects['policy:guided-site']['versions'][1]['body_json'] );
		self::assertSame( 2, $policy->private_facts()['format_version'] ); self::assertSame( 'site_wide', $policy->service()->private_facts()['code'] );
		// Stale or missing revisions are conflicts, with the newer version.
		$stale = $this->gateway()->save_draft( self::draft(), '', 'Again from scratch' );
		self::assertSame( PromiseRulesResult::CONFLICT, $stale->state ); self::assertSame( 'site:v1', $stale->latest?->key );
		self::assertSame( PromiseRulesResult::CONFLICT, $this->gateway()->save_draft( self::draft(), 'r1', 'Old' )->state );
		// One open version per rule (the real lifecycle): a second save while version 1 is a draft gets a plain message.
		$before = count( $this->store->objects ); $operations = count( $this->store->operations );
		$held = $this->gateway()->save_draft( self::draft(), 'r2', 'Second' );
		self::assertSame( PromiseRulesResult::INVALID, $held->state );
		self::assertSame( 'Version 1 is still a draft. Publish version 1, or retire it, before saving another version of this rule.', $held->field_errors[ PromiseRuleForm::id( 'name' ) ] );
		self::assertSame( [ $before, $operations ], [ count( $this->store->objects ), count( $this->store->operations ) ], 'Nothing is stored, not even a calendar.' );
		// Once version 1 is retired the slot is free again.
		self::assertTrue( $this->gateway()->retire( 'site:v1', 'r2', 'Start again' )->is_accepted() );
		self::assertSame( 'site:v2', $this->gateway()->save_draft( self::draft(), 'r3', 'Second' )->value->key );
	}

	public function test_a_scheduled_version_holds_the_slot_and_cannot_be_published_from_the_screen(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' );
		$this->store->objects['policy:guided-site']['versions'][1]['state'] = 'scheduled'; // as left by an older build
		$held = $this->gateway()->save_draft( self::draft(), 'r2', 'Second' );
		self::assertSame( 'Version 1 is scheduled. Scheduled versions are not available yet: retire version 1, then save the rule again.', $held->field_errors[ PromiseRuleForm::id( 'name' ) ] );
		$publish = $this->gateway()->publish( 'site:v1', 'r2', 'Activate' );
		self::assertSame( PromiseRulesResult::INVALID, $publish->state ); self::assertStringContainsString( 'retire version 1', $publish->field_errors[ PromiseRuleForm::id( 'publish-reason' ) ] );
		self::assertSame( [], $this->store->assignments );
	}

	public function test_a_refused_rule_after_its_calendar_was_stored_does_not_block_the_next_save(): void {
		$this->store->refuse_operation = 'promise.version.create policy:';
		self::assertSame( PromiseRulesResult::INVALID, $this->gateway()->save_draft( self::draft(), '', 'Refused' )->state );
		self::assertSame( [], $this->store->objects['policy:guided-site']['versions'] ?? [], 'No rule version was stored.' );
		$retry = $this->gateway()->save_draft( self::draft(), '', 'Retry' );
		self::assertTrue( $retry->is_accepted() ); self::assertSame( 'site:v1', $retry->value->key );
		$calendars = array_values( array_filter( array_keys( $this->store->objects ), static fn( string $id ): bool => str_starts_with( $id, 'calendar:guided-site-v1-cal-' ) ) );
		self::assertCount( 2, $calendars, 'Each save has its own calendar; the refused one is an unused orphan.' );
		$used = ServicePromisePolicy::from_json( $this->store->objects['policy:guided-site']['versions'][1]['body_json'] )->calendars()[0]->calendar_id();
		self::assertContains( 'calendar:' . $used, $calendars );
		self::assertTrue( $this->gateway()->load( 'site:v1' )->is_accepted() );
	}

	public function test_load_round_trips_the_guided_rule(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' );
		$loaded = $this->gateway()->load( 'site:v1' );
		self::assertTrue( $loaded->is_accepted() ); self::assertInstanceOf( PromiseRuleSnapshot::class, $loaded->value );
		$rule = $loaded->value->rule;
		self::assertSame( [ 'Test standard rule', [ 'mon', 'tue', 'wed', 'thu', 'fri' ], '14:00', PromiseRuleDraft::UNIT_WORKING_DAYS, 2, 4, '2026-11-01 00:00', 'Europe/London' ], [ $rule->name, $rule->working_days, $rule->cutoffs['fri'], $rule->day_unit, $rule->default_lead_time->min_days, $rule->default_lead_time->max_days, $rule->effective_from, $rule->timezone ] );
		self::assertSame( [ '2026-12-25', '2026-12-26', '' ], [ $rule->closures[0]->first_day, $rule->closures[0]->last_day, $rule->closures[0]->note ] );
		self::assertSame( [ 5, null, 1, 2 ], [ $rule->lead_time_variants[0]->delivery_area_id, $rule->lead_time_variants[0]->fulfilment_profile, $rule->lead_time_variants[0]->min_days, $rule->lead_time_variants[0]->max_days ] );
		self::assertSame( PromiseRulesResult::INVALID, $this->gateway()->load( 'site:v9' )->state );
		self::assertSame( PromiseRulesResult::INVALID, $this->gateway()->load( 'nonsense' )->state );
	}

	public function test_a_rule_that_counts_every_day_stores_and_publishes_both_calendars(): void {
		$draft = new PromiseRuleDraft( 'Next day', PromiseRuleScope::site(), [ 'mon', 'sat' ], [ 'mon' => '17:00', 'sat' => '17:00' ], [], PromiseRuleDraft::UNIT_DELIVERY_DAYS, new PromiseRuleLeadTime( null, null, 1, 1 ), [], '2026-11-01 00:00', null, 'Africa/Accra' );
		$saved = $this->gateway()->save_draft( $draft, '', 'First' );
		self::assertTrue( $saved->is_accepted() );
		$calendars = array_filter( $this->store->objects, static fn( string $id ): bool => str_starts_with( $id, 'calendar:' ), ARRAY_FILTER_USE_KEY );
		self::assertCount( 2, $calendars );
		foreach ( $calendars as $calendar ) { self::assertSame( 'published', $calendar['versions'][1]['state'] ); }
		self::assertEquals( $draft, $this->gateway()->load( 'site:v1' )->value->rule );
		self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $this->gateway()->publish( 'site:v1', $saved->value->revision, 'Live' )->value->state );
	}

	public function test_publish_seals_publishes_and_assigns_under_the_rule_key(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' );
		self::assertSame( PromiseRulesResult::CONFLICT, $this->gateway()->publish( 'site:v1', 'r10', 'Go live' )->state );
		$published = $this->gateway()->publish( 'site:v1', 'r2', 'Go live' );
		self::assertTrue( $published->is_accepted() ); self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $published->value->state );
		$assignment = $this->store->assignments[ PromiseAssignmentCommand::key_hash( PromiseRuleKeys::site_wide() ) ];
		self::assertSame( 'assigned', $assignment['mode'] ); self::assertSame( 'guided-site', $assignment['policy_reference']['policy_id'] ); self::assertSame( 1, $assignment['policy_reference']['version'] );
		// A second version replaces it: the first is retired by the cut-over, the assignment follows.
		$this->gateway()->save_draft( self::draft(), 'r4', 'Second' ); $this->gateway()->publish( 'site:v2', 'r5', 'Replace' );
		self::assertSame( 2, $this->store->assignments[ PromiseAssignmentCommand::key_hash( PromiseRuleKeys::site_wide() ) ]['policy_reference']['version'] );
		$states = array_map( static fn( PromiseRuleVersionSummary $s ): string => $s->key . '=' . $s->state, $this->gateway()->list_versions()->value );
		self::assertContains( 'site:v1=retired', $states ); self::assertContains( 'site:v2=published', $states );
	}

	public function test_future_start_dates_are_refused_with_a_plain_message_and_nothing_is_stored(): void {
		$future = $this->gateway()->save_draft( self::draft( null, '2026-12-01 00:00' ), '', 'December rule' );
		self::assertSame( PromiseRulesResult::INVALID, $future->state );
		self::assertSame( 'A rule version takes effect when you publish it. Future start dates are not available yet.', $future->field_errors[ PromiseRuleForm::id( 'from-date' ) ] );
		self::assertSame( [], $this->store->operations );
		// A start that has passed by the time of saving is accepted, and publishing applies it at once.
		$this->store->now = '2026-12-01 09:00:00.000000';
		self::assertTrue( $this->gateway()->save_draft( self::draft( null, '2026-12-01 00:00' ), '', 'December rule' )->is_accepted() );
		self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $this->gateway()->publish( 'site:v1', 'r2', 'Live' )->value->state );
		self::assertCount( 1, $this->store->assignments );
	}

	public function test_a_draft_over_a_since_retired_version_gets_a_plain_message(): void {
		$gateway = $this->gateway();
		$gateway->save_draft( self::draft(), '', 'First' ); $gateway->publish( 'site:v1', 'r2', 'Live' );
		$gateway->save_draft( self::draft(), 'r4', 'Second' );
		self::assertTrue( $gateway->retire( 'site:v1', 'r5', 'Withdrawn' )->is_accepted() );
		$operations = count( $this->store->operations );
		$refused = $gateway->publish( 'site:v2', 'r6', 'Replace' );
		self::assertSame( PromiseRulesResult::INVALID, $refused->state );
		self::assertStringStartsWith( 'Version 2 was drafted while version 1 was in use. Version 1 has since been retired', $refused->field_errors[ PromiseRuleForm::id( 'publish-reason' ) ] );
		self::assertSame( $operations, count( $this->store->operations ), 'Nothing is attempted.' );
		// The way out the message names: retire version 2, save again (no predecessor now), publish.
		self::assertTrue( $gateway->retire( 'site:v2', 'r6', 'Superseded' )->is_accepted() );
		self::assertSame( 'site:v3', $gateway->save_draft( self::draft(), 'r7', 'Third' )->value->key );
		self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $gateway->publish( 'site:v3', 'r8', 'Live again' )->value->state );
	}

	public function test_publishing_a_published_version_again_repairs_a_missed_assignment(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' ); $this->gateway()->publish( 'site:v1', 'r2', 'Live' );
		$this->store->assignments = [];
		self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $this->gateway()->publish( 'site:v1', 'r4', 'Repair' )->value->state );
		self::assertSame( 1, $this->store->assignments[ PromiseAssignmentCommand::key_hash( PromiseRuleKeys::site_wide() ) ]['policy_reference']['version'] );
	}

	public function test_delivery_option_rules_use_the_registry_key_and_need_setup(): void {
		$draft = self::draft( PromiseRuleScope::delivery_option( 12 ) );
		$this->gateway()->save_draft( $draft, '', 'Option rule' ); $this->gateway()->publish( 'delivery_option:12:v1', 'r2', 'Live' );
		$key = PromiseRuleKeys::for_delivery_option( \CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry::from_array( $this->store->status['registry'] ), 12 );
		self::assertSame( [ 'delivery-option-12', 'delivery-option-12-doorstep' ], [ $key['service_code'], $key['endpoint'] ] );
		self::assertSame( 'assigned', $this->store->assignments[ PromiseAssignmentCommand::key_hash( $key ) ]['mode'] );
		$missing = $this->gateway()->save_draft( self::draft( PromiseRuleScope::delivery_option( 40 ) ), '', 'Not set up' );
		self::assertSame( PromiseRulesResult::INVALID, $missing->state ); self::assertArrayHasKey( PromiseRuleForm::id( 'option' ), $missing->field_errors );
	}

	public function test_retire_needs_a_reason_and_the_current_revision(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' );
		self::assertSame( PromiseRulesResult::INVALID, $this->gateway()->retire( 'site:v1', 'r2', ' ' )->state );
		self::assertSame( PromiseRulesResult::CONFLICT, $this->gateway()->retire( 'site:v1', 'r1', 'Wrong' )->state );
		self::assertSame( PromiseRuleVersionSummary::RETIRED, $this->gateway()->retire( 'site:v1', 'r2', 'Not needed' )->value->state );
	}

	public function test_engine_refusals_map_to_screen_outcomes(): void {
		$this->gateway()->save_draft( self::draft(), '', 'First' );
		foreach ( [ 'not_authorized' => PromiseRulesResult::REFUSED, 'invalid_input' => PromiseRulesResult::INVALID, 'temporarily_unavailable' => PromiseRulesResult::UNCONFIRMED, 'stale_revision' => PromiseRulesResult::CONFLICT ] as $code => $state ) {
			$this->store->refuse_next = $code; self::assertSame( $state, $this->gateway()->publish( 'site:v1', 'r2', 'Try' )->state, $code );
		}
	}

	public function test_mixed_cutoffs_and_unusable_zones_are_field_errors(): void {
		$mixed = $this->gateway()->save_draft( self::draft( null, '2026-11-01 00:00', [ 'mon' => '14:00', 'tue' => '15:00' ] ), '', 'Mixed' );
		self::assertSame( PromiseRulesResult::INVALID, $mixed->state ); self::assertArrayHasKey( PromiseRuleForm::id( 'cutoff-mon' ), $mixed->field_errors ); self::assertArrayHasKey( PromiseRuleForm::id( 'cutoff-wed' ), $mixed->field_errors );
		$offset = $this->gateway()->save_draft( self::draft( null, '2026-11-01 00:00', [], '+05:30' ), '', 'Offset' );
		self::assertSame( PromiseRulesResult::INVALID, $offset->state ); self::assertStringContainsString( 'Settings', $offset->field_errors[ PromiseRuleForm::id( 'zone' ) ] );
		self::assertSame( [], $this->store->operations, 'Nothing is stored for an invalid rule.' );
		$staging = $this->gateway()->save_draft( self::draft( null, '2026-11-01 00:00', [], '+00:00' ), '', 'Staging zone' );
		self::assertTrue( $staging->is_accepted() );
		self::assertSame( 'UTC', ServicePromisePolicy::from_json( $this->store->objects['policy:guided-site']['versions'][1]['body_json'] )->promise_timezone() );
	}

	public function test_preview_tests_an_order_time_against_the_draft(): void {
		$query = static fn( string $at, int $option = 12, ?int $area = null ): PromiseRulePreviewQuery => new PromiseRulePreviewQuery( $at, $option, $area, null, 'Europe/London' );
		$after_cutoff = $this->gateway()->preview( self::draft(), $query( '2026-11-30 15:00' ) );
		self::assertTrue( $after_cutoff->is_accepted() ); $preview = $after_cutoff->value; self::assertInstanceOf( PromiseRulePreview::class, $preview );
		self::assertNull( $preview->before, 'No published rule can be read in this test.' );
		self::assertSame( [ '2026-12-03', '2026-12-07' ], [ $preview->after->from_date, $preview->after->to_date ] ); self::assertSame( [ 'after_cutoff' ], $preview->notes );
		self::assertSame( [ '2026-12-02', '2026-12-04' ], [ $this->gateway()->preview( self::draft(), $query( '2026-11-30 10:00' ) )->value->after->from_date, $this->gateway()->preview( self::draft(), $query( '2026-11-30 10:00' ) )->value->after->to_date ] );
		self::assertSame( [ '2026-12-01', '2026-12-02' ], [ $this->gateway()->preview( self::draft(), $query( '2026-11-30 10:00', 12, 5 ) )->value->after->from_date, $this->gateway()->preview( self::draft(), $query( '2026-11-30 10:00', 12, 5 ) )->value->after->to_date ], 'Area 5 variant.' );
		$christmas = $this->gateway()->preview( self::draft(), $query( '2026-12-23 10:00' ) )->value;
		self::assertSame( [ '2026-12-28', '2026-12-30' ], [ $christmas->after->from_date, $christmas->after->to_date ] ); self::assertContains( 'closure', $christmas->notes );
		self::assertContains( 'non_working_day', $this->gateway()->preview( self::draft(), $query( '2026-12-05 10:00' ) )->value->notes );
		self::assertContains( 'other_scope', $this->gateway()->preview( self::draft( PromiseRuleScope::delivery_option( 12 ) ), $query( '2026-11-30 10:00', 13 ) )->value->notes );
		self::assertContains( 'not_effective', $this->gateway()->preview( self::draft( null, '2026-12-10 00:00' ), $query( '2026-11-30 10:00' ) )->value->notes );
		// Blank cut-offs: the whole working day counts.
		self::assertSame( '2026-12-02', $this->gateway()->preview( self::draft( null, '2026-11-01 00:00', [] ), $query( '2026-11-30 23:30' ) )->value->after->from_date );
	}

	/** The provider over what the gateway stored: a fresh one per read, as each web request builds its own. */
	private function promise( ?int $option, ?int $area = null, bool $enabled = true, string $at = '2026-11-30 10:00:00' ): ?PromiseDisplay {
		$provider = new PromiseRulesDateProvider( $this->store->published_rules(), static fn(): bool => $enabled, static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/London' ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture() );
		return $provider->promise_for( new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, $option, $area, null, null, new \DateTimeImmutable( $at, new \DateTimeZone( 'UTC' ) ) ) );
	}

	public function test_customers_get_exactly_the_published_rule_and_nothing_before_it_is_published(): void {
		$this->store->status['binding']['site_key'] = PromiseRulesFixtures::SITE_KEY; $gateway = $this->gateway();
		$gateway->save_draft( self::draft(), '', 'Site-wide test rule' );
		self::assertNull( $this->promise( 12 ), 'A draft is never used: the M2 duration stays.' );
		self::assertSame( [], $this->store->assignments, 'Saving assigns nothing.' );

		$gateway->publish( 'site:v1', 'r2', 'Go live' );
		$preview = $gateway->preview( self::draft(), new PromiseRulePreviewQuery( '2026-11-30 10:00', 12, null, null, 'Europe/London' ) )->value;
		$live = $this->promise( 12 );
		self::assertSame( [ $preview->after->from_date, $preview->after->to_date ], [ $live?->from_date, $live?->to_date ], 'The customer sees the window staff previewed.' );
		self::assertSame( [ '2026-12-02', '2026-12-04' ], [ $live->from_date, $live->to_date ] );
		self::assertSame( 'promise:site:' . $this->store->objects['policy:guided-site']['versions'][1]['version_uuid'], $live->rule_reference );
		self::assertSame( [ '2026-12-01', '2026-12-02' ], [ $this->promise( 12, 5 )?->from_date, $this->promise( 12, 5 )?->to_date ], 'Area 5 variant.' );
		self::assertNull( $this->promise( 12, null, false ), 'Switch off: no rule is read and the M2 duration stays.' );

		// A Delivery Option rule wins for that option once published; other options keep the site-wide rule.
		$option = new PromiseRuleDraft( 'Test option rule', PromiseRuleScope::delivery_option( 12 ), [ 'mon', 'tue', 'wed', 'thu', 'fri' ], [], [], PromiseRuleDraft::UNIT_WORKING_DAYS, new PromiseRuleLeadTime( null, null, 1, 1 ), [], '2026-11-01 00:00', null, 'Europe/London' );
		$gateway->save_draft( $option, '', 'Option test rule' );
		self::assertSame( '2026-12-04', $this->promise( 12 )?->to_date, 'The option draft is not used yet.' );
		$gateway->publish( 'delivery_option:12:v1', 'r2', 'Option live' );
		self::assertSame( [ '2026-12-01', '2026-12-01' ], [ $this->promise( 12 )?->from_date, $this->promise( 12 )?->to_date ] );
		self::assertSame( '2026-12-04', $this->promise( 99 )?->to_date, 'An option without its own rule keeps the site-wide rule.' );

		// Retiring the option rule leaves its assignment on a retired version: the site-wide rule applies again.
		$gateway->retire( 'delivery_option:12:v1', 'r4', 'Test over' );
		self::assertSame( '2026-12-04', $this->promise( 12 )?->to_date );
	}

	public function test_no_access_discloses_nothing(): void {
		$this->access = false; $gateway = $this->gateway();
		foreach ( [ $gateway->list_versions(), $gateway->load( 'site:v1' ), $gateway->save_draft( self::draft(), '', 'x' ), $gateway->publish( 'site:v1', 'r2', 'x' ), $gateway->retire( 'site:v1', 'r2', 'x' ), $gateway->preview( self::draft(), new PromiseRulePreviewQuery( '2026-11-30 10:00', 12, null, null, 'UTC' ) ) ] as $result ) {
			self::assertSame( PromiseRulesResult::REFUSED, $result->state );
		}
		self::assertSame( [], $this->store->operations );
	}
}
