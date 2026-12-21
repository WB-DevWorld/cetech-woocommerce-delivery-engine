<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleSource;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\{BusinessCalendarVersion, ServicePromisePolicy};
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseAssignmentCommand, PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\PromiseRules\PromiseRuleStore;
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;

/**
 * A small in-memory stand-in for PromiseConfigurationService's lifecycle, with the rules of
 * PromiseLifecycleOperationProfile that the gateway can meet:
 *
 * - compare-and-swap on the object revision and the published version;
 * - **one open version per object**: no create while a draft, sealed or scheduled version exists
 *   (`stale_revision`);
 * - the state machine (create, seal, publish, schedule, activate, retire); a wrong state is
 *   `stale_revision`; publishing or activating before the declared start is `invalid_input`;
 * - **predecessor**: a version records the version published when it was created, and is published
 *   (or activated) only while that version is still the published one (`stale_revision`); publishing
 *   retires it;
 * - **activation**: only while the object is unchanged since scheduling, the published version is the
 *   same, the original author is allowed and the payload names that author (`stale_revision`);
 * - exact assignments with revision and generation compare-and-swap.
 *
 * Version and row ids are the domain version numbers. Bodies are validated by parsing them.
 */
final class InMemoryPromiseRuleStore implements PromiseRuleStore {
	/** @var array<string, array{revision: int, published: int, versions: array<int, array<string, mixed>>}> */
	public array $objects = [];
	/** @var array<string, array{revision: int, generation: int, mode: string, policy_reference: ?array}> */
	public array $assignments = [];
	/** @var list<string> */
	public array $operations = [];
	public array $status = [ 'enabled' => false, 'revision' => 1, 'ready' => false, 'active' => false, 'available' => true, 'binding' => [ 'format_version' => 1, 'site_id' => 1, 'site_key' => 'store' ], 'registry' => [ 'format' => 1, 'entries' => [] ] ];
	public ?string $refuse_next = null;
	/** Refuse (`invalid_input`) the first later operation whose log line starts with this, for example `promise.version.create policy:`. */
	public ?string $refuse_operation = null;
	public string $now = '2026-11-30 10:00:00.000000';
	/** The author (user 7) whose versions these are; false models a revoked original author. */
	public bool $original_author_allowed = true;

	public function adoption_status(): array { return $this->status; }
	public function binding( string $site_key ): PromiseSiteBinding { return PromiseSiteBinding::bind( 1, $site_key ); }

	public function inspect_version( PromiseSiteBinding $binding, string $kind, string $logical_id, int $version, array $scope ): array {
		$object = $this->objects[ $kind . ':' . $logical_id ] ?? null;
		if ( null === $object ) { return [ 'object_revision' => 0, 'published_version_id' => 0, 'next_version' => 1, 'version' => null ]; }
		return [ 'object_revision' => $object['revision'], 'published_version_id' => $object['published'], 'next_version' => count( $object['versions'] ) + 1, 'version' => $object['versions'][ $version ] ?? null ];
	}

	public function inspect_versions( PromiseSiteBinding $binding, string $kind, string $logical_id, array $scope ): array {
		$object = $this->objects[ $kind . ':' . $logical_id ] ?? null;
		if ( null === $object ) { return [ 'object_revision' => 0, 'published_version_id' => 0, 'versions' => [] ]; }
		return [ 'object_revision' => $object['revision'], 'published_version_id' => $object['published'], 'versions' => array_values( array_map( static fn( array $v ): array => $v + [ 'created_at' => $v['declared_from'], 'changed_at' => $v['changed_at'] ], $object['versions'] ) ) ];
	}

	public function inspect_assignment( PromiseSiteBinding $binding, array $key ): array {
		return $this->assignments[ PromiseAssignmentCommand::key_hash( $key ) ] ?? [ 'revision' => 0, 'generation' => 0, 'mode' => 'inherit', 'policy_reference' => null ];
	}

	public function version( PromiseSiteBinding $binding, string $operation, string $token, array $payload ): string {
		$this->operations[] = $operation . ' ' . $payload['kind'] . ':' . $payload['logical_id'] . ':v' . $payload['domain_version'];
		if ( null !== $this->refuse_next ) { $code = $this->refuse_next; $this->refuse_next = null; return $code; }
		if ( null !== $this->refuse_operation && str_starts_with( end( $this->operations ), $this->refuse_operation ) ) { $this->refuse_operation = null; return 'invalid_input'; }
		$id = $payload['kind'] . ':' . $payload['logical_id']; $object = $this->objects[ $id ] ?? null;
		$p = $payload['preconditions'];
		// As the real lifecycle: a create with object revision 0 inserts the object at revision 1.
		if ( null === $object && 'promise.version.create' === $operation && 0 === $p['object_revision'] ) { $object = [ 'revision' => 1, 'published' => 0, 'versions' => [] ]; }
		elseif ( null === $object || $p['object_revision'] !== $object['revision'] ) { return 'stale_revision'; }
		if ( $p['published_version_id'] !== $object['published'] ) { return 'stale_revision'; }
		$n = $payload['domain_version'];
		if ( 'promise.version.create' === $operation ) {
			if ( $n !== count( $object['versions'] ) + 1 || null !== self::open( $object ) ) { return 'stale_revision'; }
			$body = 'policy' === $payload['kind'] ? ServicePromisePolicy::from_json( $payload['body_json'] ) : BusinessCalendarVersion::from_json( $payload['body_json'] );
			if ( $body->digest() !== $payload['body_digest'] ) { return 'invalid_input'; }
			$object['versions'][ $n ] = [ 'version_id' => $n, 'predecessor_version_id' => $object['published'], 'domain_version' => $n, 'version_uuid' => $payload['version_uuid'], 'body_digest' => $payload['body_digest'], 'body_json' => $payload['body_json'], 'state' => 'draft', 'row_revision' => 1, 'declared_from' => $payload['declared_from'], 'declared_until' => $payload['declared_until'], 'author_user_id' => 7, 'reason' => $payload['reason'], 'scheduled_author_user_id' => null, 'schedule_expected_revision' => null, 'schedule_expected_published' => null, 'changed_at' => $this->now ];
		} else {
			$version = $object['versions'][ $n ] ?? null;
			if ( null === $version || $p['version_revision'] !== $version['row_revision'] || $payload['version_uuid'] !== $version['version_uuid'] ) { return 'stale_revision'; }
			$from = [ 'promise.version.seal' => 'draft', 'promise.version.publish' => 'sealed', 'promise.version.schedule' => 'sealed', 'promise.version.activate' => 'scheduled', 'promise.version.retire' => $version['state'] ][ $operation ];
			if ( $from !== $version['state'] || 'retired' === $version['state'] ) { return 'stale_revision'; }
			$future = $version['declared_from'] > $this->now;
			if ( in_array( $operation, [ 'promise.version.publish', 'promise.version.activate' ], true ) && $future ) { return 'invalid_input'; }
			if ( 'promise.version.schedule' === $operation && ! $future ) { return 'invalid_input'; }
			if ( 'promise.version.activate' === $operation && ( $version['schedule_expected_revision'] !== $object['revision'] || $version['schedule_expected_published'] !== $object['published'] || ! $this->original_author_allowed || $payload['scheduled_author_user_id'] !== $version['author_user_id'] ) ) { return 'stale_revision'; }
			if ( in_array( $operation, [ 'promise.version.publish', 'promise.version.activate' ], true ) && $version['predecessor_version_id'] !== $object['published'] ) { return 'stale_revision'; }
			$state = [ 'promise.version.seal' => 'sealed', 'promise.version.publish' => 'published', 'promise.version.schedule' => 'scheduled', 'promise.version.activate' => 'published', 'promise.version.retire' => 'retired' ][ $operation ];
			if ( 'published' === $state ) {
				if ( $object['published'] > 0 ) { $object['versions'][ $object['published'] ]['state'] = 'retired'; ++$object['versions'][ $object['published'] ]['row_revision']; }
				$object['published'] = $n;
			}
			if ( 'retired' === $state && $object['published'] === $n ) { $object['published'] = 0; }
			$version['state'] = $state; ++$version['row_revision']; $version['changed_at'] = $this->now;
			if ( 'scheduled' === $state ) { $version['scheduled_author_user_id'] = $version['author_user_id']; $version['schedule_expected_revision'] = $object['revision'] + 1; $version['schedule_expected_published'] = $object['published']; }
			$object['versions'][ $n ] = $version;
		}
		++$object['revision']; $this->objects[ $id ] = $object;
		return 'accepted';
	}

	/** The open (draft, sealed or scheduled) version number of an object, or null. */
	private static function open( array $object ): ?int {
		foreach ( $object['versions'] as $n => $version ) { if ( in_array( $version['state'], [ 'draft', 'sealed', 'scheduled' ], true ) ) { return $n; } }
		return null;
	}

	public function assignment( PromiseSiteBinding $binding, string $token, array $payload ): string {
		$this->operations[] = 'assign ' . $payload['key']['service_code'];
		$hash = PromiseAssignmentCommand::key_hash( $payload['key'] ); $current = $this->inspect_assignment( $binding, $payload['key'] );
		if ( $payload['expected_revision'] !== $current['revision'] || $payload['expected_generation'] !== $current['generation'] ) { return 'stale_revision'; }
		$this->assignments[ $hash ] = [ 'revision' => $current['revision'] + 1, 'generation' => $current['generation'] + 1, 'mode' => $payload['mode'], 'policy_reference' => $payload['policy_reference'] ];
		return 'accepted';
	}

	/**
	 * The provider's read side over this store, with StoredPromiseRuleSource's states: `absent` with no
	 * assignment, `assigned` only for an assigned version that is published and effective at the
	 * instant, otherwise `unavailable` (assigned but not, or no longer, published or effective).
	 */
	public function published_rules(): PromiseRuleSource {
		return new class( $this ) implements PromiseRuleSource {
			public function __construct( private InMemoryPromiseRuleStore $store ) {}
			public function configuration(): ?array {
				return [ 'binding' => $this->store->binding( $this->store->status['binding']['site_key'] ), 'registry' => PromiseNativeServiceRegistry::from_array( $this->store->status['registry'] ) ];
			}
			public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
				$out = [];
				foreach ( $keys as $key ) {
					$assignment = $this->store->assignments[ PromiseAssignmentCommand::key_hash( $key ) ] ?? null;
					if ( null === $assignment ) { $out[] = PromiseRulesFixtures::state( $key, 'absent', $at->sql() ); continue; }
					$reference = $assignment['policy_reference'];
					$version = $this->store->objects[ 'policy:' . $reference['policy_id'] ]['versions'][ $reference['version'] ] ?? null;
					$policy = null === $version ? null : ServicePromisePolicy::from_json( $version['body_json'] );
					if ( null === $policy || 'published' !== $version['state'] || $policy->effective_from()->compare( $at ) > 0 || ( null !== $policy->effective_until() && $policy->effective_until()->compare( $at ) <= 0 ) ) { $out[] = PromiseRulesFixtures::state( $key, 'unavailable', $at->sql() ); continue; }
					$calendars = [];
					foreach ( $policy->calendars() as $calendar ) { $calendars[] = BusinessCalendarVersion::from_json( $this->store->objects[ 'calendar:' . $calendar->calendar_id() ]['versions'][ $calendar->version() ]['body_json'] ); }
					$out[] = new PromiseEffectiveAssignment( 'assigned', PromiseRulesFixtures::assigned( $key, $policy, $calendars, $at->sql() )->assignment(), $policy, $calendars, $at, $version['version_uuid'] );
				}
				return $out;
			}
		};
	}

	/** Register Delivery Options in the stored registry with L2b's guided entries. */
	public function with_options( int ...$ids ): self {
		foreach ( $ids as $id ) { $this->status['registry']['entries'][] = \CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesSetupRegistry::guided_entry( $id ); }
		return $this;
	}
}
