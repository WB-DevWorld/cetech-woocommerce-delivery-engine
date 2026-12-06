<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRulesDateProvider, PromiseRuleWindowCalculator, PromiseSiteTimezone};
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, ServicePromisePolicy};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;
use CetechDeliveryEngine\Integrations\ServicePromise\{NativePromiseRuntimeCapture, PromiseNativeServiceRegistry};
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleDraft, PromiseRuleForm, PromiseRulePreview, PromiseRulePreviewQuery, PromiseRuleScope, PromiseRuleSnapshot, PromiseRulesResult, PromiseRulesScreenGateway, PromiseRuleVersionSummary, PromiseRulesSetupRegistry};

/**
 * Lane L2a's engine implementation of lane L2b's PromiseRulesScreenGateway.
 *
 * - **Storage.** Rules are stored only through PromiseConfigurationService (PromiseRuleStore): immutable versions,
 *   seal, publish or schedule, retire, and assignment, each with its revision compare-and-swap. The
 *   permission checks and locking stay those of the existing lifecycle. Listing and loading use
 *   the service's reads.
 * - **Keys.** Rules are published under the PromiseRuleKeys keys: the reserved site-wide key, or
 *   the Delivery Option's registry entry (L2b's guided `delivery-option-<id>` names, or any older
 *   entry).
 * - **Site key.** The stored promise site key is used, or `store` when none is stored.
 * - **Setup** ("Apply these rules to"), access and the customer-dates switch are delegated to L2b's
 *   NativePromiseRulesGateway.
 * - **Tokens.** A version key is `<scope key>:v<version>`, for example `site:v3` or
 *   `delivery_option:12:v2`. A revision is `r<object revision>` of the scope's policy object.
 * - **Never throws** to the screen.
 */
final class EnginePromiseRulesGateway implements PromiseRulesScreenGateway {

	private \Closure $now;

	/** @param (callable(): \DateTimeImmutable)|null $now Only for tests. */
	public function __construct( private PromiseRuleStore $service, private PromiseRulesScreenGateway $setup, private OperationConnectionFactory $connections, ?callable $now = null ) {
		$this->now = \Closure::fromCallable( $now ?? static fn(): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) );
	}

	public function can_access(): bool { return $this->setup->can_access(); }
	public function supports( string $operation ): bool { return in_array( $operation, [ ...self::OPERATIONS, self::LEAD_TIME_VARIANTS ], true ); }
	public function customer_dates_on(): bool { return $this->setup->customer_dates_on(); }
	public function setup(): PromiseRulesResult { return $this->setup->setup(); }
	public function save_setup( array $chosen, array $offered, string $expected_revision ): PromiseRulesResult { return $this->setup->save_setup( $chosen, $offered, $expected_revision ); }

	public function list_versions(): PromiseRulesResult {
		return $this->guarded( function (): PromiseRulesResult {
			$binding = $this->binding(); $out = [];
			foreach ( $this->scopes() as $scope ) {
				$read = $this->service->inspect_versions( $binding, 'policy', GuidedPromiseRuleMapper::policy_logical_id( $scope ), [ 'kind' => 'global', 'target_id' => 0 ] );
				foreach ( $read['versions'] as $row ) { $out[] = $this->summary( $scope, $row, (int) $read['object_revision'] ); }
			}
			usort( $out, static fn( PromiseRuleVersionSummary $a, PromiseRuleVersionSummary $b ): int => ( $b->changed_at <=> $a->changed_at ) ?: strcmp( $b->key, $a->key ) );
			return PromiseRulesResult::accepted( $out );
		} );
	}

	public function load( string $version_key ): PromiseRulesResult {
		return $this->guarded( function () use ( $version_key ): PromiseRulesResult {
			[ $scope, $number ] = self::parse_key( $version_key ); $binding = $this->binding();
			$read = $this->policy_version( $binding, $scope, $number ); if ( null === $read['version'] ) { return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'name' ) => self::tr( 'This version no longer exists. Reload the version list.' ) ] ); }
			$policy = ServicePromisePolicy::from_json( $read['version']['body_json'] ); $calendar = $this->calendar_of( $binding, $policy, $scope );
			return PromiseRulesResult::accepted( new PromiseRuleSnapshot( $this->summary( $scope, $read['version'] + [ 'changed_at' => $read['version']['declared_from'] ], (int) $read['object_revision'] ), GuidedPromiseRuleMapper::from_engine( $policy, $calendar, $scope ) ) );
		} );
	}

	public function save_draft( PromiseRuleDraft $rule, string $expected_revision, string $change_note ): PromiseRulesResult {
		return $this->guarded( function () use ( $rule, $expected_revision, $change_note ): PromiseRulesResult {
			$binding = $this->binding(); $key = $this->key_for( $rule->scope );
			if ( null === $key ) { return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'option' ) => self::tr( 'Add this Delivery Option under "Apply these rules to" before giving it its own rule.' ) ] ); }
			$head = $this->policy_version( $binding, $rule->scope, 1 );
			if ( ( '' === $expected_revision ) !== ( 0 === (int) $head['object_revision'] ) || ( '' !== $expected_revision && self::revision( (int) $head['object_revision'] ) !== $expected_revision ) ) { return PromiseRulesResult::conflict( $this->latest( $binding, $rule->scope ) ); }
			$number = (int) $head['next_version'];
			try { $engine = GuidedPromiseRuleMapper::to_engine( $rule, $binding->site_key(), $key, $number, bin2hex( random_bytes( 4 ) ) ); } catch ( GuidedRuleInvalid $invalid ) { return PromiseRulesResult::invalid( $invalid->field_errors ); }
			$now = $this->instant(); $note = self::reason( $change_note, 'Guided promise rule draft' );
			// The version's own calendar object (unique to this save) is created and published at once: nothing
			// reads it until a published rule that names it is assigned. Then the draft rule. If the rule is
			// refused, the calendar stays an unused orphan and the next save makes its own.
			$calendar_id = $engine['calendar']->reference()->calendar_id();
			$state = $this->lifecycle( $binding, 'promise.version.create', $engine['calendar'], null, $now, null, $note );
			foreach ( [ 'promise.version.seal', 'promise.version.publish' ] as $operation ) {
				if ( 'accepted' === $state ) { $state = $this->transition( $binding, 'calendar', $calendar_id, $this->service->inspect_version( $binding, 'calendar', $calendar_id, 1, [ 'kind' => 'global', 'target_id' => 0 ] ), $operation, $note ); }
			}
			if ( 'accepted' === $state ) { $state = $this->lifecycle( $binding, 'promise.version.create', $engine['policy'], $head, $engine['policy']->effective_from()->sql(), $engine['policy']->effective_until()?->sql(), $note ); }
			if ( 'accepted' !== $state ) { return $this->failure( $state, $binding, $rule->scope ); }
			$read = $this->policy_version( $binding, $rule->scope, $number );
			return null === $read['version'] ? PromiseRulesResult::unconfirmed() : PromiseRulesResult::accepted( $this->summary( $rule->scope, $read['version'] + [ 'changed_at' => $now ], (int) $read['object_revision'] ) );
		} );
	}

	public function publish( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		return $this->guarded( function () use ( $version_key, $expected_revision, $reason ): PromiseRulesResult {
			[ $scope, $number ] = self::parse_key( $version_key ); $binding = $this->binding(); $key = $this->key_for( $scope );
			if ( null === $key ) { return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'option' ) => self::tr( 'Add this Delivery Option under "Apply these rules to" before publishing its rule.' ) ] ); }
			$read = $this->policy_version( $binding, $scope, $number ); if ( null === $read['version'] ) { return PromiseRulesResult::conflict( $this->latest( $binding, $scope ) ); }
			if ( self::revision( (int) $read['object_revision'] ) !== $expected_revision ) { return PromiseRulesResult::conflict( $this->latest( $binding, $scope ) ); }
			$policy = ServicePromisePolicy::from_json( $read['version']['body_json'] ); $note = self::reason( $reason, 'Guided promise rule published' );
			// Its own calendar first: sealed and published now (its declared start is its creation time).
			$calendar_id = $policy->calendars()[0]->calendar_id();
			foreach ( [ 'draft' => 'promise.version.seal', 'sealed' => 'promise.version.publish' ] as $from => $operation ) {
				$calendar = $this->service->inspect_version( $binding, 'calendar', $calendar_id, 1, [ 'kind' => 'global', 'target_id' => 0 ] );
				if ( $from === ( $calendar['version']['state'] ?? null ) ) { $state = $this->transition( $binding, 'calendar', $calendar_id, $calendar, $operation, $note ); if ( 'accepted' !== $state ) { return $this->failure( $state, $binding, $scope ); } }
			}
			// Then the rule: sealed, then published now, or scheduled for a future start, or activated once a scheduled start has passed.
			$start_passed = $policy->effective_from()->compare( RuleTime::parse( $this->instant() ) ) <= 0; $logical = GuidedPromiseRuleMapper::policy_logical_id( $scope );
			foreach ( [ 'draft' => 'promise.version.seal', 'sealed' => $start_passed ? 'promise.version.publish' : 'promise.version.schedule', 'scheduled' => $start_passed ? 'promise.version.activate' : null ] as $from => $operation ) {
				$current = $this->policy_version( $binding, $scope, $number );
				if ( null !== $operation && $from === ( $current['version']['state'] ?? null ) ) { $state = $this->transition( $binding, 'policy', $logical, $current, $operation, $note ); if ( 'accepted' !== $state ) { return $this->failure( $state, $binding, $scope ); } }
			}
			$after = $this->policy_version( $binding, $scope, $number );
			if ( ! in_array( $after['version']['state'] ?? null, [ 'published', 'scheduled' ], true ) ) { return PromiseRulesResult::unconfirmed(); }
			// A scheduled version is assigned when it is activated (publish again once its start has passed).
			$assignment = 'published' === $after['version']['state'] ? $this->service->inspect_assignment( $binding, $key ) : null;
			if ( null !== $assignment && ( 'assigned' !== $assignment['mode'] || $assignment['policy_reference'] !== $policy->reference()->private_facts() ) ) {
				$state = $this->service->assignment( $binding, RequestContext::create()->request_id, [ 'key' => $key, 'mode' => 'assigned', 'policy_reference' => $policy->reference()->private_facts(), 'expected_revision' => (int) $assignment['revision'], 'expected_generation' => (int) $assignment['generation'], 'reason' => $note ] );
				if ( 'accepted' !== $state ) { return $this->failure( $state, $binding, $scope ); }
			}
			return PromiseRulesResult::accepted( $this->summary( $scope, $after['version'] + [ 'changed_at' => $this->instant() ], (int) $after['object_revision'] ) );
		} );
	}

	public function retire( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		return $this->guarded( function () use ( $version_key, $expected_revision, $reason ): PromiseRulesResult {
			[ $scope, $number ] = self::parse_key( $version_key ); $binding = $this->binding();
			$read = $this->policy_version( $binding, $scope, $number );
			if ( null === $read['version'] || self::revision( (int) $read['object_revision'] ) !== $expected_revision ) { return PromiseRulesResult::conflict( $this->latest( $binding, $scope ) ); }
			if ( '' === trim( $reason ) ) { return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'retire-reason-' . $version_key ) => self::tr( 'Say why this version is retired.' ) ] ); }
			$state = $this->transition( $binding, 'policy', GuidedPromiseRuleMapper::policy_logical_id( $scope ), $read, 'promise.version.retire', self::reason( $reason, 'Guided promise rule retired' ) );
			if ( 'accepted' !== $state ) { return $this->failure( $state, $binding, $scope ); }
			$after = $this->policy_version( $binding, $scope, $number );
			return null === $after['version'] ? PromiseRulesResult::unconfirmed() : PromiseRulesResult::accepted( $this->summary( $scope, $after['version'] + [ 'changed_at' => $this->instant() ], (int) $after['object_revision'] ) );
		} );
	}

	public function preview( PromiseRuleDraft $rule, PromiseRulePreviewQuery $query ): PromiseRulesResult {
		return $this->guarded( function () use ( $rule, $query ): PromiseRulesResult {
			try { $zone = new \DateTimeZone( PromiseSiteTimezone::normalize( $query->timezone ) ); } catch ( \InvalidArgumentException $error ) { return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'zone' ) => $error->getMessage() ] ); }
			$placed = PromiseRuleDraft::local( $query->placed_at, $zone->getName() ); $binding = $this->binding(); $runtime = ( new NativePromiseRuntimeCapture() )->capture();
			$request = new PromiseDateRequest( 1, 0, PromiseDateRequest::CHOICE_DELIVERY, $query->delivery_option_id, $query->delivery_area_id, null, $query->fulfilment_profile, $placed );
			$before = ( new PromiseRulesDateProvider( new StoredPromiseRuleSource( $this->connections ), static fn(): bool => true, static fn(): \DateTimeZone => $zone, static fn(): array => $runtime ) )->promise_for( $request );
			$notes = self::notes( $rule, $placed->setTimezone( $zone ) );
			$other_scope = ( ! $rule->scope->is_site() && $rule->scope->delivery_option_id !== $query->delivery_option_id ) || ( $rule->scope->is_site() && null !== $before && str_starts_with( $before->rule_reference, PromiseRulesDateProvider::REFERENCE_PREFIX . PromiseRuleKeys::SCOPE_DELIVERY_OPTION ) );
			if ( $other_scope ) { return PromiseRulesResult::accepted( new PromiseRulePreview( $before, $before, [ ...$notes, 'other_scope' ] ) ); }
			$key = $this->key_for( $rule->scope ) ?? PromiseRuleKeys::site_wide();
			try { $engine = GuidedPromiseRuleMapper::to_engine( $rule, $binding->site_key(), $key, 1 ); } catch ( GuidedRuleInvalid $invalid ) { return PromiseRulesResult::invalid( $invalid->field_errors ); }
			$at = RuleTime::parse( $placed->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ) );
			if ( $engine['policy']->effective_from()->compare( $at ) > 0 || ( null !== $engine['policy']->effective_until() && $engine['policy']->effective_until()->compare( $at ) <= 0 ) ) { return PromiseRulesResult::accepted( new PromiseRulePreview( $before, $before, [ ...$notes, 'not_effective' ] ) ); }
			$days = ( new PromiseRuleWindowCalculator() )->window( $binding, $engine['policy']->for_destination( $query->delivery_area_id, $query->fulfilment_profile ), [ $engine['calendar'] ], $at, $runtime, $zone );
			$after = null === $days ? null : PromiseDisplay::window( $days['from'], $days['to'], $zone->getName(), 'promise:preview:draft' );
			if ( null !== $after ) { foreach ( $rule->closures as $closure ) { if ( $closure->first_day <= $after->to_date && $closure->last_day >= $placed->setTimezone( $zone )->format( 'Y-m-d' ) ) { $notes[] = 'closure'; break; } } }
			return PromiseRulesResult::accepted( new PromiseRulePreview( $before, $after, $notes ) );
		} );
	}

	/** Every operation: permission before and after, and nothing thrown to the screen. */
	private function guarded( \Closure $operation ): PromiseRulesResult {
		if ( ! $this->can_access() ) { return PromiseRulesResult::refused(); }
		try { $result = $operation(); } catch ( GuidedRuleInvalid $invalid ) { $result = PromiseRulesResult::invalid( $invalid->field_errors ); } catch ( \CetechDeliveryEngine\Domain\Operation\OperationRefusal ) { $result = PromiseRulesResult::refused(); } catch ( \Throwable ) { $result = PromiseRulesResult::unconfirmed(); }

		return $this->can_access() ? $result : PromiseRulesResult::refused();
	}

	private function binding(): PromiseSiteBinding {
		$status = $this->service->adoption_status();
		$site_key = is_string( $status['binding']['site_key'] ?? null ) ? $status['binding']['site_key'] : PromiseRulesSetupRegistry::DEFAULT_SITE_KEY;
		return $this->service->binding( $site_key );
	}

	private function registry(): PromiseNativeServiceRegistry {
		$status = $this->service->adoption_status();
		return PromiseNativeServiceRegistry::from_array( is_array( $status['registry'] ?? null ) ? $status['registry'] : [ 'format' => 1, 'entries' => [] ] );
	}

	/** @return list<PromiseRuleScope> */
	private function scopes(): array {
		$out = [ PromiseRuleScope::site() ];
		foreach ( $this->registry()->private_facts()['entries'] as $entry ) { if ( 'doorstep' === $entry['destination_kind'] ) { $out[] = PromiseRuleScope::delivery_option( $entry['native_service_id'] ); } }
		return $out;
	}

	private function key_for( PromiseRuleScope $scope ): ?array {
		return $scope->is_site() ? PromiseRuleKeys::site_wide() : PromiseRuleKeys::for_delivery_option( $this->registry(), $scope->delivery_option_id );
	}

	private function policy_version( PromiseSiteBinding $binding, PromiseRuleScope $scope, int $number ): array {
		return $this->service->inspect_version( $binding, 'policy', GuidedPromiseRuleMapper::policy_logical_id( $scope ), $number, [ 'kind' => 'global', 'target_id' => 0 ] );
	}

	private function calendar_of( PromiseSiteBinding $binding, ServicePromisePolicy $policy, PromiseRuleScope $scope ): BusinessCalendarVersion {
		$read = $this->service->inspect_version( $binding, 'calendar', $policy->calendars()[0]->calendar_id(), $policy->calendars()[0]->version(), [ 'kind' => 'global', 'target_id' => 0 ] );
		if ( null === $read['version'] ) { throw new \RuntimeException( 'The rule calendar is missing.' ); }
		return BusinessCalendarVersion::from_json( $read['version']['body_json'] );
	}

	private function latest( PromiseSiteBinding $binding, PromiseRuleScope $scope ): ?PromiseRuleVersionSummary {
		try {
			$read = $this->service->inspect_versions( $binding, 'policy', GuidedPromiseRuleMapper::policy_logical_id( $scope ), [ 'kind' => 'global', 'target_id' => 0 ] );
			$row = end( $read['versions'] ); return false === $row ? null : $this->summary( $scope, $row, (int) $read['object_revision'] );
		} catch ( \Throwable ) { return null; }
	}

	/** A create for `$head` (an inspect_version() read of the object) or for a new calendar object. */
	private function lifecycle( PromiseSiteBinding $binding, string $operation, BusinessCalendarVersion|ServicePromisePolicy $body, ?array $head, string $from, ?string $until, string $reason ): string {
		$policy = $body instanceof ServicePromisePolicy; $facts = $body->private_facts();
		$payload = [ 'kind' => $policy ? 'policy' : 'calendar', 'logical_id' => $facts[ $policy ? 'policy_id' : 'calendar_id' ], 'domain_version' => $facts['version'], 'version_uuid' => RequestContext::create()->request_id, 'body_digest' => $body->digest(), 'scope' => [ 'kind' => 'global', 'target_id' => 0 ],
			'body_json' => $body->to_private_json(), 'declared_from' => $from, 'declared_until' => $until, 'reason' => $reason, 'scheduled_author_user_id' => null,
			'preconditions' => [ 'object_revision' => (int) ( $head['object_revision'] ?? 0 ), 'version_revision' => 0, 'published_version_id' => (int) ( $head['published_version_id'] ?? 0 ) ] ];
		return $this->service->version( $binding, $operation, RequestContext::create()->request_id, $payload );
	}

	/** A lifecycle transition of one exact stored version, from an inspect_version() read. */
	private function transition( PromiseSiteBinding $binding, string $kind, string $logical, array $read, string $operation, string $reason ): string {
		$v = $read['version'];
		$payload = [ 'kind' => $kind, 'logical_id' => $logical, 'domain_version' => (int) $v['domain_version'], 'version_uuid' => $v['version_uuid'], 'body_digest' => $v['body_digest'], 'scope' => [ 'kind' => 'global', 'target_id' => 0 ],
			'body_json' => null, 'declared_from' => $v['declared_from'], 'declared_until' => $v['declared_until'], 'reason' => $reason, 'scheduled_author_user_id' => 'promise.version.activate' === $operation ? (int) $v['scheduled_author_user_id'] : null,
			'preconditions' => [ 'object_revision' => (int) $read['object_revision'], 'version_revision' => (int) $v['row_revision'], 'published_version_id' => (int) $read['published_version_id'] ] ];
		return $this->service->version( $binding, $operation, RequestContext::create()->request_id, $payload );
	}

	private function failure( string $state, PromiseSiteBinding $binding, PromiseRuleScope $scope ): PromiseRulesResult {
		return match ( $state ) {
			'stale_revision' => PromiseRulesResult::conflict( $this->latest( $binding, $scope ) ),
			'not_authorized' => PromiseRulesResult::refused(),
			'invalid_input' => PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'from-date' ) => self::tr( 'The rule cannot change at this time: check its start and end, and that checkout is not paused.' ) ] ),
			default => PromiseRulesResult::unconfirmed(),
		};
	}

	private function summary( PromiseRuleScope $scope, array $row, int $object_revision ): PromiseRuleVersionSummary {
		$policy = ServicePromisePolicy::from_json( $row['body_json'] ); $facts = $policy->private_facts(); $zone = $facts['promise_timezone'];
		$state = match ( $row['state'] ) { 'draft', 'sealed' => PromiseRuleVersionSummary::DRAFT, 'scheduled' => PromiseRuleVersionSummary::SCHEDULED, 'retired' => PromiseRuleVersionSummary::RETIRED,
			default => $policy->effective_from()->compare( RuleTime::parse( $this->instant() ) ) > 0 ? PromiseRuleVersionSummary::SCHEDULED : PromiseRuleVersionSummary::PUBLISHED };
		$changed = is_string( $row['changed_at'] ?? null ) ? new \DateTimeImmutable( $row['changed_at'], new \DateTimeZone( 'UTC' ) ) : null;
		return new PromiseRuleVersionSummary( $scope->key() . ':v' . (int) $row['domain_version'], (int) $row['domain_version'], $state, $facts['service']['customer_label'], $scope,
			GuidedPromiseRuleMapper::local( $facts['effective_from'], $zone ), null === $facts['effective_until'] ? null : GuidedPromiseRuleMapper::local( $facts['effective_until'], $zone ),
			(int) ( $row['author_user_id'] ?? 0 ), $changed, self::revision( $object_revision ), (string) ( $row['reason'] ?? '' ) );
	}

	/** @return array{0: PromiseRuleScope, 1: int} */
	private static function parse_key( string $key ): array {
		if ( 1 !== preg_match( '/\A(.+):v([1-9][0-9]{0,8})\z/D', $key, $match ) ) { throw new GuidedRuleInvalid( [ PromiseRuleForm::id( 'name' ) => self::tr( 'Unknown rule version. Reload the version list.' ) ] ); }
		try { return [ PromiseRuleScope::from_key( $match[1] ), (int) $match[2] ]; } catch ( \InvalidArgumentException ) { throw new GuidedRuleInvalid( [ PromiseRuleForm::id( 'name' ) => self::tr( 'Unknown rule version. Reload the version list.' ) ] ); }
	}

	/** @return list<string> */
	private static function notes( PromiseRuleDraft $rule, \DateTimeImmutable $placed_local ): array {
		$notes = []; $day = strtolower( $placed_local->format( 'D' ) );
		if ( ! in_array( $day, $rule->working_days, true ) ) { $notes[] = 'non_working_day'; }
		elseif ( isset( $rule->cutoffs[ $day ] ) && $placed_local->format( 'H:i' ) >= $rule->cutoffs[ $day ] ) { $notes[] = 'after_cutoff'; }
		return $notes;
	}

	private static function revision( int $object_revision ): string { return 'r' . $object_revision; }

	private function instant(): string { return ( ( $this->now )() )->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' ); }

	/** A printable lifecycle reason, at most 256 bytes. */
	private static function reason( string $text, string $fallback ): string {
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]+/u', ' ', $text ) );
		return '' === $text ? $fallback : mb_strcut( $text, 0, 256, 'UTF-8' );
	}

	private static function tr( string $text ): string { return function_exists( '__' ) ? __( $text, 'cetech-woocommerce-delivery-engine' ) : $text; }
}
