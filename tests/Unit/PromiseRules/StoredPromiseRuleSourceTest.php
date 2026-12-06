<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\Operation\OperationStorageException;
use CetechDeliveryEngine\Application\PromiseRules\PromiseRuleKeys;
use CetechDeliveryEngine\Domain\Contracts\OperationIdentity;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteJson;
use CetechDeliveryEngine\Domain\Operation\{OperationConnectionFactory, OperationRefusal, OperationSession};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseAssignmentCommand, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\PromiseRules\{PromiseRulesReadAuthorizer, StoredPromiseRuleSource};
use CetechDeliveryEngine\Integrations\ServicePromise\PromiseNativeServiceRegistry;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\TestCase;

/** The stored rule source reads promise configuration without quote adoption (lane L2a). */
final class StoredPromiseRuleSourceTest extends TestCase {
	private static function option( bool $enabled = false, int $site = 1, ?PromiseNativeServiceRegistry $registry = null ): string {
		return QuoteJson::encode( [ 'format' => 1, 'profile' => PromiseQuotePlacementActivation::PROFILE, 'enabled' => $enabled, 'revision' => 4, 'binding' => PromiseSiteBinding::bind( $site, R::SITE_KEY )->private_facts(), 'registry' => ( $registry ?? R::registry() )->private_facts() ], PromiseQuotePlacementActivation::MAX_BYTES );
	}

	private static function never_opened(): OperationConnectionFactory {
		return new class implements OperationConnectionFactory { public int $opens = 0; public function open(): OperationSession { ++$this->opens; throw new \RuntimeException( 'Storage is unreachable in this test.' ); } };
	}

	public function test_configuration_ignores_quote_adoption_and_the_adoption_switch(): void {
		foreach ( [ false, true ] as $enabled ) {
			$factory = self::never_opened();
			$config = ( new StoredPromiseRuleSource( $factory, static fn(): string => self::option( $enabled ), static fn(): int => 1 ) )->configuration();
			self::assertSame( R::binding()->digest(), $config['binding']->digest() ); self::assertSame( R::registry()->to_private_json(), $config['registry']->to_private_json() );
			self::assertSame( 0, $factory->opens, 'Configuration is read from the option, not through the quote fence.' );
		}
	}

	public function test_missing_foreign_or_malformed_configuration_is_none(): void {
		foreach ( [ null, false, '', '{"format":1}', self::option( false, 2 ), substr( self::option(), 0, -1 ), 42 ] as $bytes ) {
			self::assertNull( ( new StoredPromiseRuleSource( self::never_opened(), static fn(): mixed => $bytes, static fn(): int => 1 ) )->configuration() );
		}
		self::assertNull( PromiseQuotePlacementActivation::stored_rules_configuration( QuoteJson::encode( PromiseQuotePlacementActivation::decode( null ) ), 1 ) );
		self::assertNull( ( new StoredPromiseRuleSource( self::never_opened() ) )->configuration(), 'No stored option in the test bootstrap.' );
	}

	public function test_stored_rules_configuration_is_a_pure_decoupled_read(): void {
		$stored = PromiseQuotePlacementActivation::stored_rules_configuration( self::option(), 1 );
		self::assertSame( 4, $stored['revision'] ); self::assertSame( 1, $stored['binding']->site_id() );
		self::assertNull( PromiseQuotePlacementActivation::stored_rules_configuration( self::option(), 3 ) );
	}

	public function test_capture_reads_through_the_owned_read_service_and_surfaces_storage_failure(): void {
		$factory = self::never_opened(); $source = new StoredPromiseRuleSource( $factory, static fn(): string => self::option(), static fn(): int => 1 );
		try { $source->capture_all( R::binding(), PromiseRuleKeys::all( R::registry() ), RuleTime::parse( R::MONDAY_MORNING ) ); self::fail( 'An unreadable store escaped as a rule.' ); }
		catch ( OperationStorageException ) { self::assertSame( 1, $factory->opens ); }
		$this->expectException( \InvalidArgumentException::class ); $source->capture_all( R::binding(), [ [ 'scope_kind' => 'global' ] ], RuleTime::parse( R::MONDAY_MORNING ) );
	}

	public function test_read_grant_covers_one_exact_global_key_and_nothing_else(): void {
		$binding = R::binding(); $key = PromiseRuleKeys::site_wide(); $grant = new PromiseRulesReadAuthorizer( $binding, [ $key ], StoredPromiseRuleSource::PRINCIPAL );
		$identity = static fn( array $changes = [] ): OperationIdentity => new OperationIdentity( $changes['site'] ?? 1, $changes['authority'] ?? PromiseRulesReadAuthorizer::AUTHORITY, $changes['principal'] ?? StoredPromiseRuleSource::PRINCIPAL, $changes['operation'] ?? 'promise.assignment.read', 1, $changes['target'] ?? PromiseAssignmentCommand::target_key( $binding, $key ), 'promise-rules-date' );
		$global = [ 'kind' => 'global', 'target_id' => 0 ];
		self::assertTrue( $grant->authorize( $identity(), $binding, $global, 0 ) );
		self::assertFalse( $grant->authorize( $identity(), $binding, $global, 7 ), 'author' );
		self::assertFalse( $grant->authorize( $identity(), $binding, [ 'kind' => 'product', 'target_id' => 41 ], 0 ), 'product scope' );
		self::assertFalse( $grant->authorize( $identity(), PromiseSiteBinding::bind( 1, 'other-site' ), $global, 0 ), 'binding' );
		self::assertFalse( $grant->authorize( $identity( [ 'site' => 2 ] ), $binding, $global, 0 ), 'site' );
		self::assertFalse( $grant->authorize( $identity( [ 'authority' => 'service_promise.pdp.public.v1' ] ), $binding, $global, 0 ), 'authority' );
		self::assertFalse( $grant->authorize( $identity( [ 'principal' => 'user:1' ] ), $binding, $global, 0 ), 'principal' );
		self::assertFalse( $grant->authorize( $identity( [ 'operation' => 'promise.assignment.set' ] ), $binding, $global, 0 ), 'write' );
		self::assertFalse( $grant->authorize( $identity( [ 'target' => PromiseAssignmentCommand::target_key( $binding, R::offer_key() ) ] ), $binding, $global, 0 ), 'other key' );
		self::assertFalse( $grant->authorize_author( $binding, 7, $global ) );
	}

	public function test_a_refused_grant_opens_no_storage(): void {
		$factory = self::never_opened(); $binding = R::binding(); $key = PromiseRuleKeys::site_wide();
		$reader = new \CetechDeliveryEngine\Application\ServicePromise\Persistence\PromiseVersionReadService( $binding, $factory, new PromiseRulesReadAuthorizer( $binding, [ R::offer_key() ], StoredPromiseRuleSource::PRINCIPAL ) );
		$this->expectException( OperationRefusal::class );
		try { $reader->capture_assignment( new OperationIdentity( 1, PromiseRulesReadAuthorizer::AUTHORITY, StoredPromiseRuleSource::PRINCIPAL, 'promise.assignment.read', 1, PromiseAssignmentCommand::target_key( $binding, $key ), 'promise-rules-date' ), $key, RuleTime::parse( R::MONDAY_MORNING ) ); }
		finally { self::assertSame( 0, $factory->opens ); }
	}

	public function test_rule_keys_follow_the_registry_and_reserve_one_site_wide_key(): void {
		$registry = R::registry();
		self::assertSame( [ 'scope_kind' => 'global', 'scope_id' => 0, 'service_kind' => 'merchant', 'service_code' => 'test-courier', 'endpoint' => 'customer-door', 'endpoint_kind' => 'doorstep' ], PromiseRuleKeys::for_delivery_option( $registry, R::OFFER ) );
		self::assertNull( PromiseRuleKeys::for_delivery_option( $registry, R::PICKUP_OFFER ) ); self::assertNull( PromiseRuleKeys::for_delivery_option( $registry, R::UNMAPPED_OFFER ) );
		self::assertSame( [ 'offer-12', 'site' ], array_column( PromiseRuleKeys::candidates( $registry, R::OFFER ), 'scope' ) );
		self::assertSame( [ 'site' ], array_column( PromiseRuleKeys::candidates( $registry, null ), 'scope' ) );
		self::assertSame( [ 'site' ], array_column( PromiseRuleKeys::candidates( new PromiseNativeServiceRegistry(), R::OFFER ), 'scope' ) );
		self::assertSame( [ 'scope_kind' => 'global', 'scope_id' => 0, 'service_kind' => 'merchant', 'service_code' => 'site_wide', 'endpoint' => 'site-wide-doorstep', 'endpoint_kind' => 'doorstep' ], PromiseRuleKeys::site_wide() );
		$aliased = new PromiseNativeServiceRegistry( [ [ 'native_service_id' => 5, 'service_kind' => 'merchant', 'service_code' => 'site_wide', 'origin_endpoint' => 'test-origin', 'origin_kind' => 'origin', 'destination_endpoint' => 'site-wide-doorstep', 'destination_kind' => 'doorstep' ] ] );
		self::assertSame( [ 'site' ], array_column( PromiseRuleKeys::candidates( $aliased, 5 ), 'scope' ), 'An option mapped onto the reserved key is read once, as site-wide.' );
	}

	public function test_every_key_is_read_in_one_storage_session(): void {
		$factory = self::never_opened(); $source = new StoredPromiseRuleSource( $factory, static fn(): string => self::option(), static fn(): int => 1 );
		try { $source->capture_all( R::binding(), PromiseRuleKeys::all( R::registry() ), RuleTime::parse( R::MONDAY_MORNING ) ); } catch ( OperationStorageException ) { self::addToAssertionCount( 1 ); }
		self::assertSame( 1, $factory->opens, 'Two keys, one connection.' );
		self::assertSame( [ R::offer_key(), PromiseRuleKeys::site_wide() ], PromiseRuleKeys::all( R::registry() ) );
	}

	public function test_a_set_grant_covers_its_keys_only(): void {
		$binding = R::binding(); $grant = new PromiseRulesReadAuthorizer( $binding, [ R::offer_key(), PromiseRuleKeys::site_wide(), [ 'scope_kind' => 'product', 'scope_id' => 41 ] + R::offer_key() ], StoredPromiseRuleSource::PRINCIPAL );
		$global = [ 'kind' => 'global', 'target_id' => 0 ];
		foreach ( [ R::offer_key(), PromiseRuleKeys::site_wide() ] as $key ) {
			self::assertTrue( $grant->authorize( new OperationIdentity( 1, PromiseRulesReadAuthorizer::AUTHORITY, StoredPromiseRuleSource::PRINCIPAL, 'promise.assignment.read', 1, PromiseAssignmentCommand::target_key( $binding, $key ), 'promise-rules-date' ), $binding, $global, 0 ) );
		}
		$product = [ 'scope_kind' => 'product', 'scope_id' => 41 ] + R::offer_key();
		self::assertFalse( $grant->authorize( new OperationIdentity( 1, PromiseRulesReadAuthorizer::AUTHORITY, StoredPromiseRuleSource::PRINCIPAL, 'promise.assignment.read', 1, PromiseAssignmentCommand::target_key( $binding, $product ), 'promise-rules-date' ), $binding, [ 'kind' => 'product', 'target_id' => 41 ], 0 ) );
	}
}
