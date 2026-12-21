<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleKeys;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\ServicePromise\ServicePromisePolicy;
use CetechDeliveryEngine\Integrations\PromiseRules\GuidedPromiseRuleMapper;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleDraft, PromiseRuleLeadTime, PromiseRuleScope};
use CetechDeliveryEngine\Tests\Support\PromiseRules\InMemoryPromiseRuleStore;
use PHPUnit\Framework\TestCase;

/**
 * The gateway tests' stand-in keeps the real lifecycle rules (PromiseLifecycleOperationProfile) that
 * the gateway can meet, so a gateway test cannot pass on behaviour a real site refuses.
 */
final class InMemoryPromiseRuleStoreTest extends TestCase {
	private InMemoryPromiseRuleStore $store;

	protected function setUp(): void { $this->store = new InMemoryPromiseRuleStore(); }

	/** A test policy body only (no figures of any real store). */
	private static function policy( int $version, string $from ): ServicePromisePolicy {
		$draft = new PromiseRuleDraft( 'Test rule', PromiseRuleScope::site(), [ 'mon', 'tue', 'wed', 'thu', 'fri' ], [], [], PromiseRuleDraft::UNIT_WORKING_DAYS, new PromiseRuleLeadTime( null, null, 1, 2 ), [], $from, null, 'UTC' );
		return GuidedPromiseRuleMapper::to_engine( $draft, 'store', PromiseRuleKeys::site_wide(), $version )['policy'];
	}

	private function create( ServicePromisePolicy $policy ): string {
		$head = $this->store->inspect_version( $this->store->binding( 'store' ), 'policy', 'guided-site', 1, [] );
		return $this->store->version( $this->store->binding( 'store' ), 'promise.version.create', RequestContext::create()->request_id, [ 'kind' => 'policy', 'logical_id' => 'guided-site', 'domain_version' => $policy->private_facts()['version'], 'version_uuid' => RequestContext::create()->request_id, 'body_digest' => $policy->digest(), 'scope' => [ 'kind' => 'global', 'target_id' => 0 ],
			'body_json' => $policy->to_private_json(), 'declared_from' => $policy->effective_from()->sql(), 'declared_until' => null, 'reason' => 'Test', 'scheduled_author_user_id' => null,
			'preconditions' => [ 'object_revision' => (int) $head['object_revision'], 'version_revision' => 0, 'published_version_id' => (int) $head['published_version_id'] ] ] );
	}

	private function move( int $version, string $operation, ?int $author = null ): string {
		$read = $this->store->inspect_version( $this->store->binding( 'store' ), 'policy', 'guided-site', $version, [] ); $v = $read['version'];
		return $this->store->version( $this->store->binding( 'store' ), $operation, RequestContext::create()->request_id, [ 'kind' => 'policy', 'logical_id' => 'guided-site', 'domain_version' => $version, 'version_uuid' => $v['version_uuid'], 'body_digest' => $v['body_digest'], 'scope' => [ 'kind' => 'global', 'target_id' => 0 ],
			'body_json' => null, 'declared_from' => $v['declared_from'], 'declared_until' => $v['declared_until'], 'reason' => 'Test', 'scheduled_author_user_id' => $author,
			'preconditions' => [ 'object_revision' => (int) $read['object_revision'], 'version_revision' => (int) $v['row_revision'], 'published_version_id' => (int) $read['published_version_id'] ] ] );
	}

	public function test_one_open_version_per_rule(): void {
		self::assertSame( 'accepted', $this->create( self::policy( 1, '2026-11-01 00:00' ) ) );
		self::assertSame( 'stale_revision', $this->create( self::policy( 2, '2026-11-01 00:00' ) ), 'A draft holds the slot.' );
		self::assertSame( 'accepted', $this->move( 1, 'promise.version.seal' ) );
		self::assertSame( 'stale_revision', $this->create( self::policy( 2, '2026-11-01 00:00' ) ), 'So does a sealed version.' );
		self::assertSame( 'accepted', $this->move( 1, 'promise.version.publish' ) );
		self::assertSame( 'accepted', $this->create( self::policy( 2, '2026-11-01 00:00' ) ), 'A published version does not.' );
	}

	public function test_a_draft_is_published_only_over_the_version_live_when_it_was_drafted(): void {
		$this->create( self::policy( 1, '2026-11-01 00:00' ) ); $this->move( 1, 'promise.version.seal' ); $this->move( 1, 'promise.version.publish' );
		$this->create( self::policy( 2, '2026-11-01 00:00' ) ); $this->move( 2, 'promise.version.seal' );
		self::assertSame( 'accepted', $this->move( 1, 'promise.version.retire' ) );
		self::assertSame( 'stale_revision', $this->move( 2, 'promise.version.publish' ) );
	}

	public function test_activation_needs_an_unchanged_rule_and_its_original_author(): void {
		$this->create( self::policy( 1, '2026-12-10 00:00' ) ); $this->move( 1, 'promise.version.seal' );
		self::assertSame( 'accepted', $this->move( 1, 'promise.version.schedule' ) );
		self::assertSame( 'stale_revision', $this->create( self::policy( 2, '2026-11-01 00:00' ) ), 'A scheduled version holds the slot.' );
		self::assertSame( 'invalid_input', $this->move( 1, 'promise.version.activate', 7 ), 'Not before its start.' );
		$this->store->now = '2026-12-10 09:00:00.000000';
		self::assertSame( 'stale_revision', $this->move( 1, 'promise.version.activate', 8 ), 'Another author.' );
		$this->store->original_author_allowed = false;
		self::assertSame( 'stale_revision', $this->move( 1, 'promise.version.activate', 7 ), 'The original author lost the grant.' );
		$this->store->original_author_allowed = true;
		self::assertSame( 'accepted', $this->move( 1, 'promise.version.activate', 7 ) );
	}

	public function test_activation_is_refused_once_the_rule_changed_after_scheduling(): void {
		$this->create( self::policy( 1, '2026-12-10 00:00' ) ); $this->move( 1, 'promise.version.seal' ); $this->move( 1, 'promise.version.schedule' );
		++$this->store->objects['policy:guided-site']['revision']; // any later change to the rule object
		$this->store->now = '2026-12-10 09:00:00.000000';
		self::assertSame( 'stale_revision', $this->move( 1, 'promise.version.activate', 7 ) );
	}
}
