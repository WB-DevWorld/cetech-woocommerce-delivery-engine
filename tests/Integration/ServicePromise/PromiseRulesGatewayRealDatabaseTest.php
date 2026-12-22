<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\ServicePromise;

use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\PromiseDates\{PromiseDateRequest, PromiseDisplay};
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRulesDateProvider};
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteJson;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding;
use CetechDeliveryEngine\Integrations\PromiseRules\{ConfigurationServicePromiseRuleStore, EnginePromiseRulesGateway, StoredPromiseRuleSource};
use CetechDeliveryEngine\Integrations\ServicePromise\Configuration\NativePromiseConfigurationAuthority;
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{NativePromiseRulesGateway, PromiseRuleClosure, PromiseRuleDraft, PromiseRuleForm, PromiseRuleLeadTime, PromiseRuleScope, PromiseRulesResult, PromiseRulesSetupRegistry, PromiseRuleVersionSummary};
use CetechDeliveryEngine\Tests\Support\DataLifecycle\{DataLifecycleProofDatabase as DB, DataLifecycleProofFactory};
use CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;
use CetechDeliveryEngine\Tests\Support\ServicePromise\PromisePersistenceFixtures as F;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The guided rules gateway on the real lifecycle: the real PromiseConfigurationService, its native
 * authority and physical SQL on a fresh disposable prefix. Proves what the in-memory store models:
 * one open version per rule, the predecessor rule, publish then assign, and that the published
 * rule is what the promised-date provider reads.
 */
#[Group( 'service-promise-persistence-real-db' )]
final class PromiseRulesGatewayRealDatabaseTest extends TestCase {
	use RestoresWordPressFixtureGlobals;

	private \mysqli $database;
	private string $prefix;
	private DataLifecycleProofFactory $factory;
	private mixed $previous_blog = null;

	protected function setUp(): void {
		$this->remember_fixture_globals(); $this->previous_blog = $GLOBALS['blog_id'] ?? null; $GLOBALS['blog_id'] = 1;
		// A test staff member (user 7) with the promise configuration capabilities, in wp-admin.
		$GLOBALS['cetech_de_test_is_admin'] = true; $GLOBALS['cetech_de_test_user_id'] = 7;
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, 'manage_site_wide_defaults' => true, 'manage_product_delivery_rules' => true ];
		AdminPageAccess::bind( null );
		$this->database = DB::connect(); $this->prefix = DB::prefix(); F::install( $this->database, $this->prefix );
		$this->factory = new DataLifecycleProofFactory( $this->prefix );
	}

	protected function tearDown(): void {
		if ( isset( $this->factory ) ) { $this->factory->close_all(); }
		if ( isset( $this->database, $this->prefix ) ) { F::cleanup( $this->database, $this->prefix ); $this->database->close(); }
		AdminPageAccess::bind( null ); $this->restore_fixture_globals();
		if ( null === $this->previous_blog ) { unset( $GLOBALS['blog_id'] ); } else { $GLOBALS['blog_id'] = $this->previous_blog; }
	}

	private function service(): PromiseConfigurationService {
		return new PromiseConfigurationService( $this->factory, new NativePromiseConfigurationAuthority( static fn(): bool => true ), new PromiseQuotePlacementActivation( $this->factory, static fn(): bool => false ) );
	}

	private function gateway(): EnginePromiseRulesGateway {
		$service = $this->service();
		return new EnginePromiseRulesGateway( new ConfigurationServicePromiseRuleStore( $service ), new NativePromiseRulesGateway( $service, static fn(): bool => false ), $this->factory );
	}

	/** The promised date a shopper's product page gets, read through the public read path without quote adoption. */
	private function promise( PromiseSiteBinding $binding ): ?PromiseDisplay {
		$option = QuoteJson::encode( [ 'format' => 1, 'profile' => PromiseQuotePlacementActivation::PROFILE, 'enabled' => false, 'revision' => 1, 'binding' => $binding->private_facts(), 'registry' => [ 'format' => 1, 'entries' => [] ] ], PromiseQuotePlacementActivation::MAX_BYTES );
		$source = new StoredPromiseRuleSource( $this->factory, static fn(): string => $option, static fn(): int => 1 );
		$provider = new PromiseRulesDateProvider( $source, static fn(): bool => true, static fn(): \DateTimeZone => new \DateTimeZone( 'Europe/London' ), static fn(): array => ( new NativePromiseRuntimeCapture() )->capture() );
		return $provider->promise_for( new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, 12, null, null, null, new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ) );
	}

	/** @return array<string, mixed> */
	private function version_row( int $version ): array {
		$row = DB::row( $this->database, "SELECT id,version_uuid,state FROM `{$this->prefix}delivery_engine_promise_versions` WHERE kind='policy' AND logical_id='guided-site' AND domain_version={$version}" );
		self::assertIsArray( $row ); return $row;
	}

	/** Test figures only: Mon-Fri, 14:00 cut-off, 2-4 working days, started in the past. */
	private static function draft(): PromiseRuleDraft {
		return new PromiseRuleDraft( 'Test rule', PromiseRuleScope::site(), [ 'mon', 'tue', 'wed', 'thu', 'fri' ], [ 'mon' => '14:00', 'tue' => '14:00', 'wed' => '14:00', 'thu' => '14:00', 'fri' => '14:00' ], [ new PromiseRuleClosure( '2026-12-25', '2026-12-26', 'Test closure' ) ],
			PromiseRuleDraft::UNIT_WORKING_DAYS, new PromiseRuleLeadTime( null, null, 2, 4 ), [], '2026-01-01 00:00', null, 'Europe/London' );
	}

	public function test_save_refuse_a_second_open_version_publish_and_assign_on_the_real_lifecycle(): void {
		$gateway = $this->gateway();
		$saved = $gateway->save_draft( self::draft(), '', 'First test rule' );
		self::assertTrue( $saved->is_accepted(), $saved->state ); self::assertSame( [ 'site:v1', PromiseRuleVersionSummary::DRAFT ], [ $saved->value->key, $saved->value->state ] );
		// The lifecycle inserts a new rule at revision 1 and the first save makes it 2; take revisions from results.
		self::assertSame( 'r2', $saved->value->revision );

		$held = $gateway->save_draft( self::draft(), $saved->value->revision, 'Second test rule' );
		self::assertSame( PromiseRulesResult::INVALID, $held->state );
		self::assertSame( 'Version 1 is still a draft. Publish version 1, or retire it, before saving another version of this rule.', $held->field_errors[ PromiseRuleForm::id( 'name' ) ] );
		self::assertSame( 1, (int) DB::scalar( $this->database, "SELECT COUNT(*) FROM `{$this->prefix}delivery_engine_promise_versions` WHERE kind='policy'" ) );

		$published = $gateway->publish( 'site:v1', $saved->value->revision, 'Go live' );
		self::assertTrue( $published->is_accepted(), $published->state ); self::assertSame( PromiseRuleVersionSummary::PUBLISHED, $published->value->state );
		$binding = PromiseSiteBinding::bind( 1, PromiseRulesSetupRegistry::DEFAULT_SITE_KEY );
		$assignment = $this->service()->inspect_assignment( $binding, PromiseRuleKeys::site_wide() );
		self::assertSame( [ 'assigned', 'guided-site', 1 ], [ $assignment['mode'], $assignment['policy_reference']['policy_id'], $assignment['policy_reference']['version'] ] );

		// The provider reads it through the public read path (StoredPromiseRuleSource), without quote adoption.
		$promise = $this->promise( $binding );
		$uuid = (string) DB::scalar( $this->database, "SELECT version_uuid FROM `{$this->prefix}delivery_engine_promise_versions` WHERE kind='policy' AND logical_id='guided-site' AND domain_version=1" );
		self::assertSame( 'promise:site:' . $uuid, $promise?->rule_reference );
	}

	public function test_publishing_version_two_over_a_live_version_one_replaces_and_reassigns_it(): void {
		$gateway = $this->gateway(); $binding = PromiseSiteBinding::bind( 1, PromiseRulesSetupRegistry::DEFAULT_SITE_KEY );
		$first = $gateway->save_draft( self::draft(), '', 'First' ); self::assertTrue( $first->is_accepted(), $first->state );
		$live = $gateway->publish( 'site:v1', $first->value->revision, 'Live' ); self::assertTrue( $live->is_accepted(), $live->state );
		self::assertSame( 'promise:site:' . $this->version_row( 1 )['version_uuid'], $this->promise( $binding )?->rule_reference );

		$second = $gateway->save_draft( self::draft(), $live->value->revision, 'Second' ); self::assertSame( 'site:v2', $second->value?->key, $second->state );
		// A draft changes nothing for shoppers: version 1 is still published and still the one read.
		self::assertSame( [ 'published', 'draft' ], [ $this->version_row( 1 )['state'], $this->version_row( 2 )['state'] ] );
		self::assertSame( 'promise:site:' . $this->version_row( 1 )['version_uuid'], $this->promise( $binding )?->rule_reference );

		$replaced = $gateway->publish( 'site:v2', $second->value->revision, 'Replace' );
		self::assertTrue( $replaced->is_accepted(), $replaced->state ); self::assertSame( [ 'site:v2', PromiseRuleVersionSummary::PUBLISHED ], [ $replaced->value->key, $replaced->value->state ] );
		self::assertSame( [ 'retired', 'published' ], [ $this->version_row( 1 )['state'], $this->version_row( 2 )['state'] ] );
		self::assertSame( (string) $this->version_row( 2 )['id'], (string) DB::scalar( $this->database, "SELECT published_version_id FROM `{$this->prefix}delivery_engine_promise_objects` WHERE kind='policy' AND logical_id='guided-site'" ) );

		$assignment = $this->service()->inspect_assignment( $binding, PromiseRuleKeys::site_wide() );
		self::assertSame( [ 'assigned', 'guided-site', 2 ], [ $assignment['mode'], $assignment['policy_reference']['policy_id'], $assignment['policy_reference']['version'] ] );
		self::assertNotSame( $this->version_row( 1 )['version_uuid'], $this->version_row( 2 )['version_uuid'] );
		self::assertSame( 'promise:site:' . $this->version_row( 2 )['version_uuid'], $this->promise( $binding )?->rule_reference );
	}

	public function test_a_draft_over_a_since_retired_version_gets_the_plain_message_on_the_real_lifecycle(): void {
		$gateway = $this->gateway();
		$first = $gateway->save_draft( self::draft(), '', 'First' ); self::assertTrue( $first->is_accepted(), $first->state );
		$live = $gateway->publish( 'site:v1', $first->value->revision, 'Live' ); self::assertTrue( $live->is_accepted(), $live->state );
		$second = $gateway->save_draft( self::draft(), $live->value->revision, 'Second' ); self::assertSame( 'site:v2', $second->value?->key, $second->state );
		$retired = $gateway->retire( 'site:v1', $second->value->revision, 'Withdrawn' ); self::assertTrue( $retired->is_accepted(), $retired->state );
		$refused = $gateway->publish( 'site:v2', $retired->value->revision, 'Replace' );
		self::assertSame( PromiseRulesResult::INVALID, $refused->state );
		self::assertStringStartsWith( 'Version 2 was drafted while version 1 was in use.', $refused->field_errors[ PromiseRuleForm::id( 'publish-reason' ) ] ?? '' );
		self::assertSame( 'draft', (string) DB::scalar( $this->database, "SELECT state FROM `{$this->prefix}delivery_engine_promise_versions` WHERE kind='policy' AND logical_id='guided-site' AND domain_version=2" ) );
	}
}
