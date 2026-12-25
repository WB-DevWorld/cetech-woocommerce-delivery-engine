<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DataLifecycle;

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Domain\DataLifecycle\DataLifecycleClass;
use CetechDeliveryEngine\Domain\DataLifecycle\DataLifecyclePolicy;
use CetechDeliveryEngine\Domain\DataLifecycle\DataLifecycleRegistry;
use CetechDeliveryEngine\Infrastructure\Persistence\ConfigurationTables;
use CetechDeliveryEngine\Infrastructure\Persistence\DeliveryQuoteSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\OperationStoreSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\RuleLifecycleSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\PromiseStorageSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\PublicRateLimiter;
use CetechDeliveryEngine\Presentation\Rest\RateLimit\WordPressRateLimitStore;
use PHPUnit\Framework\TestCase;

final class DataLifecycleRegistryTest extends TestCase {

	/** E08-01: exact historical/current partitions and unconditional budget preservation. */
	public function test_complete_inventory_preserves_historical_partitions_and_registers_two_budget_stores(): void {
		$original = array_merge( ConfigurationTables::all_suffixes(), OperationStoreSchema::SUFFIXES, RuleLifecycleSchema::SUFFIXES );
		$retained = array_merge( $original, DeliveryQuoteSchema::SUFFIXES );
		$expected = array_merge( $retained, PromiseStorageSchema::SUFFIXES );
		$registry = DataLifecycleRegistry::standard();
		$tables = array_values( array_filter( $registry->classes(), static fn( DataLifecycleClass $class ): bool => 'plugin_table' === $class->storage_adapter ) );
		self::assertCount( 32, $original );
		self::assertSame( $this->sorted( $original ), $this->sorted( DataLifecycleManifest::ORIGINAL_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( DeliveryQuoteSchema::SUFFIXES, DataLifecycleManifest::QUOTE_TABLE_SUFFIXES );
		self::assertCount( 35, $retained );
		self::assertSame( $this->sorted( $retained ), $this->sorted( DataLifecycleManifest::RETAINED_QUOTE_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( PromiseStorageSchema::SUFFIXES, DataLifecycleManifest::PROMISE_TABLE_SUFFIXES );
		self::assertCount( 38, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_PROMISE_DOMAIN_TABLE_SUFFIXES ) );
		$expected[] = \CetechDeliveryEngine\Infrastructure\Persistence\ShipmentPromiseSchema::SUFFIX;
		self::assertCount( 39, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_SHIPMENT_PROMISE_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( \CetechDeliveryEngine\Infrastructure\Persistence\FixedPromotionBudgetSchema::SUFFIXES, DataLifecycleManifest::PROMOTION_BUDGET_TABLE_SUFFIXES );
		$expected = [ ...$expected, ...DataLifecycleManifest::PROMOTION_BUDGET_TABLE_SUFFIXES ];
		self::assertCount( 41, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_PROMOTION_BUDGET_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( \CetechDeliveryEngine\Infrastructure\Persistence\EventOutboxSchema::SUFFIXES, DataLifecycleManifest::EVENT_TABLE_SUFFIXES );
		$expected = [ ...$expected, ...DataLifecycleManifest::EVENT_TABLE_SUFFIXES ];
		self::assertCount( 44, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_EVENT_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( \CetechDeliveryEngine\Infrastructure\Persistence\PickupScheduleSchema::SUFFIXES, DataLifecycleManifest::PICKUP_SCHEDULE_TABLE_SUFFIXES );
		$expected = [ ...$expected, ...DataLifecycleManifest::PICKUP_SCHEDULE_TABLE_SUFFIXES ];
		self::assertCount( 46, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_PICKUP_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( \CetechDeliveryEngine\Infrastructure\Persistence\RiderSchema::SUFFIXES, DataLifecycleManifest::RIDER_TABLE_SUFFIXES );
		$expected = [ ...$expected, ...DataLifecycleManifest::RIDER_TABLE_SUFFIXES ];
		self::assertCount( 48, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( DataLifecycleManifest::RETAINED_RIDER_DOMAIN_TABLE_SUFFIXES ) );
		self::assertSame( \CetechDeliveryEngine\Infrastructure\Persistence\ReturnSchema::SUFFIXES, DataLifecycleManifest::RETURN_TABLE_SUFFIXES );
		$expected = [ ...$expected, ...DataLifecycleManifest::RETURN_TABLE_SUFFIXES ];
		self::assertCount( 50, $expected );
		self::assertSame( $this->sorted( $expected ), $this->sorted( array_column( $tables, 'storage_key' ) ) );
		foreach ( $tables as $class ) {
			self::assertSame( [ DataLifecyclePolicy::Preserve, DataLifecyclePolicy::Preserve, DataLifecyclePolicy::Preserve, null ],
				[ $class->normal_policy, $class->default_uninstall_policy, $class->explicit_uninstall_policy, $class->expires_after_seconds ] );
		}
		self::assertContains( 'preserve_cor007_token_completions_and_all_material_audit', $registry->get( 'table.audit_log' )->protections );
		self::assertContains( 'preserve_acceptance_event_pair_both_directions_and_publication_receipt', $registry->get( 'table.operation_records' )->protections );
		self::assertContains( 'preserve_guard_pointers_supersession_all_states_and_schedule_evidence', $registry->get( 'table.rule_versions' )->protections );
		foreach ( DeliveryQuoteSchema::SUFFIXES as $suffix ) {
			$class = $registry->get( 'table.' . $suffix );
			self::assertSame( 'schema9', $class->accepted_format );
			self::assertFalse( $class->cleanup_eligible() );
			self::assertContains( 'no_quote_cleanup_or_admission_grant', $class->protections );
		}
		foreach ( PromiseStorageSchema::SUFFIXES as $suffix ) {
			$class = $registry->get( 'table.' . $suffix );
			self::assertSame( 'schema10', $class->accepted_format );
			self::assertFalse( $class->cleanup_eligible() );
			self::assertContains( 'no_promise_cleanup_calculation_or_writer_grant', $class->protections );
		}
		foreach ( DataLifecycleManifest::PROMOTION_BUDGET_TABLE_SUFFIXES as $suffix ) {
			$class = $registry->get( 'table.' . $suffix );
			self::assertSame( 'promotion_budget', $class->owner );
			self::assertSame( 'schema12', $class->accepted_format );
			self::assertFalse( $class->cleanup_eligible() );
			self::assertContains( 'preserve_known_and_unknown_budget_formats_and_all_money_and_claim_history', $class->protections );
			self::assertContains( 'no_promotion_budget_cleanup_release_redemption_or_rewrite_grant', $class->protections );
		}
		self::assertContains( 'preserve_immutable_header_body_namespaces_and_tombstones', $registry->get( 'table.delivery_quotes' )->protections );
		self::assertContains( 'preserve_order_group_native_snapshot_and_seal_references', $registry->get( 'table.delivery_quote_bindings' )->protections );
		self::assertContains( 'preserve_admission_intent_leases_and_unknown_outcomes_without_takeover', $registry->get( 'table.delivery_quote_budget_windows' )->protections );
	}

	public function test_exact_capabilities_and_authored_control_options_follow_existing_owners(): void {
		$flags = new FeatureFlags();
		$live_flags = array_map( $flags->option_name( ... ), array_keys( $flags->defaults() ) );
		self::assertSame( [], array_intersect( $live_flags, DataLifecycleManifest::RETIRED_FEATURE_FLAG_OPTIONS ) );
		$expected_flags = [ ...$live_flags, ...DataLifecycleManifest::RETIRED_FEATURE_FLAG_OPTIONS ];
		self::assertSame( Capabilities::ALL, DataLifecycleManifest::CAPABILITIES );
		self::assertCount( 18, DataLifecycleManifest::CAPABILITIES );
		self::assertSame( $this->sorted( $expected_flags ), $this->sorted( DataLifecycleManifest::FEATURE_FLAG_OPTIONS ) );
		self::assertCount( 83, DataLifecycleManifest::OPTIONS );
		self::assertCount( 77, DataLifecycleManifest::PRESERVED_OPTIONS );
		self::assertContains( 'cetech_de_quote_placement_adoption', DataLifecycleManifest::PRESERVED_OPTIONS );
		self::assertContains( 'cetech_de_service_promise_adoption', DataLifecycleManifest::PRESERVED_OPTIONS );
		$registry = DataLifecycleRegistry::standard();
		foreach ( DataLifecycleManifest::PRESERVED_OPTIONS as $key ) {
			$class = $registry->get( 'option.' . $key );
			self::assertSame( [ DataLifecyclePolicy::Preserve, DataLifecyclePolicy::Preserve, DataLifecyclePolicy::Preserve ],
				[ $class->normal_policy, $class->default_uninstall_policy, $class->explicit_uninstall_policy ] );
		}
		self::assertSame( DataLifecyclePolicy::CapabilityMarkerRemoval, $registry->get( 'option.' . Capabilities::VERSION_OPTION )->explicit_uninstall_policy );
		self::assertSame( DataLifecyclePolicy::UninstallIntentCompletion, $registry->get( 'option.' . DataLifecycleManifest::UNINSTALL_INTENT )->explicit_uninstall_policy );
		foreach ( [ 'cetech_de_global_configuration_version', 'cetech_de_last_migration_status', 'cetech_de_shipment_ops_issues',
			'cetech_de_geography_revision', DataLifecycleManifest::COORDINATOR_OPTION, DataLifecycleManifest::UNINSTALL_STATUS ] as $key ) {
			self::assertContains( $key, DataLifecycleManifest::PRESERVED_OPTIONS );
		}
	}

	public function test_only_new_managed_cache_has_ordinary_cleanup_disposition(): void {
		$registry = DataLifecycleRegistry::standard();
		$eligible = array_values( array_filter( $registry->classes(), static fn( DataLifecycleClass $class ): bool => $class->cleanup_eligible() ) );
		self::assertCount( 1, $eligible );
		$cache = $eligible[0];
		self::assertSame( DataLifecycleManifest::CACHE_CLASS, $cache->class_id );
		self::assertSame( [ 'current_site', 'native_options_envelope_v1', DataLifecyclePolicy::ManagedCacheExpiry,
			DataLifecyclePolicy::ManagedCacheRemoval, 120 ], [ $cache->site_scope, $cache->storage_adapter, $cache->normal_policy,
			$cache->explicit_uninstall_policy, $cache->expires_after_seconds ] );
		self::assertSame( DataLifecycleManifest::CACHE_PREFIX, $cache->storage_key );
		self::assertSame( [ DataLifecycleManifest::CACHE_CLASS ], $registry->diagnostics()['normal_cleanup_classes'] );
	}

	public function test_old_transient_clocks_and_other_owned_stores_are_not_worker_grants(): void {
		$registry = DataLifecycleRegistry::standard();
		$expected_ttl = [ 'activation_notice' => 60, 'admin_notice' => 60, 'admin_draft' => 60, 'scoped_draft' => 900,
			'geography_rate_bucket' => 60, 'embed_rate_bucket' => 60, 'delivery_status_client_bucket' => 60, 'delivery_status_order_bucket' => 60, 'api_rate_bucket' => 60, 'legacy_geography_response' => 120 ];
		foreach ( $expected_ttl as $id => $ttl ) {
			$class = $registry->get( 'transient.' . $id );
			self::assertSame( [ DataLifecyclePolicy::OwnerExpiryOnly, $ttl, false ], [ $class->normal_policy, $class->expires_after_seconds, $class->cleanup_eligible() ] );
		}
		foreach ( $registry->classes() as $class ) {
			if ( str_starts_with( $class->class_id, 'file.' ) || str_starts_with( $class->class_id, 'shared.' ) || str_starts_with( $class->class_id, 'queue.' ) ) {
				self::assertSame( [ false, false, DataLifecyclePolicy::Preserve ],
					[ $class->cleanup_eligible(), $class->normal_policy->sql_row_removal_eligible(), $class->explicit_uninstall_policy ] );
			}
		}
		self::assertSame( DataLifecyclePolicy::ActivationNoticeRemoval, $registry->get( 'transient.activation_notice' )->explicit_uninstall_policy );
		self::assertSame( DataLifecyclePolicy::RolePermissionRemoval, $registry->get( 'permissions.role_capabilities' )->explicit_uninstall_policy );
		self::assertSame( DataLifecycleManifest::CLEANUP_GROUP, $registry->get( 'queue.data_lifecycle_tick' )->owned_group );
		self::assertSame( 'cetech-delivery-engine-geography-{pack_id}', $registry->get( 'queue.geography_tick' )->owned_group );
		self::assertSame( 'cetech-delivery-engine-geography-{pack_id}', $registry->get( 'queue.geography_download' )->owned_group );
	}

	public function test_embed_and_api_stores_are_registered_under_the_keys_the_code_writes(): void {
		$registry = DataLifecycleRegistry::standard();
		foreach ( [
			'user.' . EmbedNames::DESTINATION_USER_META_KEY => EmbedNames::DESTINATION_USER_META_KEY,
			'session.' . EmbedNames::DESTINATION_SESSION_KEY => EmbedNames::DESTINATION_SESSION_KEY,
			'transient.embed_rate_bucket' => EmbedNames::OPTIONS_RATE_PREFIX,
			'transient.api_rate_bucket' => PublicRateLimiter::KEY_PREFIX,
			'shared.api_rate_object_cache' => WordPressRateLimitStore::CACHE_GROUP,
		] as $id => $key ) {
			$class = $registry->get( $id );
			self::assertSame( [ $key, false, DataLifecyclePolicy::Preserve ], [ $class->storage_key, $class->cleanup_eligible(), $class->explicit_uninstall_policy ], $id );
		}
	}

	#[DataProvider( 'missing_store_provider' )]
	public function test_missing_any_storage_family_refuses_registration( string $missing ): void {
		$classes = array_values( array_filter( DataLifecycleRegistry::standard()->classes(), static fn( DataLifecycleClass $class ): bool => $missing !== $class->class_id ) );
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'Incomplete or invalid data lifecycle registry.' );
		new DataLifecycleRegistry( $classes );
	}

	public static function missing_store_provider(): array {
		return [
			'new operation history' => [ 'table.operation_records' ], 'new rule history' => [ 'table.rule_versions' ],
			'quote immutable body and tombstone' => [ 'table.delivery_quotes' ], 'quote order and seal binding' => [ 'table.delivery_quote_bindings' ],
			'quote budget and lease' => [ 'table.delivery_quote_budget_windows' ],
			'authored option' => [ 'option.cetech_de_sitewide_defaults' ], 'Woo snapshot' => [ 'woo_meta._cetech_de_delivery_snapshot' ],
			'user reference cursor' => [ 'user._cetech_de_shipments_reviewed_event_id' ], 'session' => [ 'session.cetech_de_customer_context' ],
			'legacy draft' => [ 'transient.scoped_draft' ], 'source file' => [ 'file.geography_generation_source' ],
			'owned queue' => [ 'queue.bulk_tick' ], 'foreign cache' => [ 'shared.legacy_geography_object_cache' ],
			'finite permissions' => [ 'permissions.role_capabilities' ], 'adopted cache' => [ DataLifecycleManifest::CACHE_CLASS ],
		];
	}

	public function test_duplicate_id_is_refused_even_when_all_stores_are_present(): void {
		$classes = DataLifecycleRegistry::standard()->classes();
		$classes[] = $classes[0];
		$this->expectException( \InvalidArgumentException::class );
		new DataLifecycleRegistry( $classes );
	}

	#[DataProvider( 'invalid_declaration_provider' )]
	public function test_unknown_or_altered_declarations_refuse_without_echoing_input( string $field, mixed $value ): void {
		$definition = DataLifecycleManifest::definitions()[0];
		$definition[$field] = $value;
		try {
			DataLifecycleClass::from_definition( $definition );
			self::fail( 'Altered declaration was accepted.' );
		} catch ( \InvalidArgumentException $error ) {
			self::assertSame( 'Invalid data lifecycle declaration.', $error->getMessage() );
			self::assertSame( 0, $error->getCode() );
		}
	}

	public static function invalid_declaration_provider(): array {
		return [
			'unknown class' => [ 'class_id', 'private query token' ], 'unknown owner' => [ 'owner', 'external_owner' ],
			'unknown adapter' => [ 'storage_adapter', 'raw_sql' ], 'forged table' => [ 'storage_key', 'other_site_options' ],
			'foreign site' => [ 'site_scope', 'network' ], 'unknown format' => [ 'format', 2 ], 'coerced format' => [ 'format', '1' ],
			'unknown codec' => [ 'accepted_format', 'arbitrary_json' ], 'SQL selector' => [ 'selector', 'DELETE FROM options' ],
			'path selector' => [ 'selector', '../../private-source.txt' ], 'arbitrary policy' => [ 'normal_policy', 'purge' ],
			'age purge' => [ 'normal_policy', 'managed_cache_expiry' ], 'default drop' => [ 'default_uninstall_policy', 'managed_cache_removal' ],
			'explicit domain drop' => [ 'explicit_uninstall_policy', 'managed_cache_removal' ], 'invented TTL' => [ 'expires_after_seconds', 1 ],
			'unknown references' => [ 'protections', [] ], 'arbitrary callback' => [ 'selector', static fn(): bool => true ],
			'private payload' => [ 'payload', [ 'renamed' => [ 'address' => 'private-value' ] ] ],
		];
	}

	public function test_missing_metadata_and_malformed_class_list_are_rejected(): void {
		$definition = DataLifecycleManifest::definitions()[0];
		unset( $definition['proof_cases'] );
		try { DataLifecycleClass::from_definition( $definition ); self::fail( 'Missing metadata accepted.' ); }
		catch ( \InvalidArgumentException $error ) { self::assertSame( 'Invalid data lifecycle declaration.', $error->getMessage() ); }
		foreach ( [ [ 'caller' => DataLifecycleRegistry::standard()->classes()[0] ], [ new \stdClass() ], array_fill( 0, 257, null ) ] as $classes ) {
			try { new DataLifecycleRegistry( $classes ); self::fail( 'Malformed registry accepted.' ); }
			catch ( \InvalidArgumentException $error ) { self::assertSame( 'Incomplete or invalid data lifecycle registry.', $error->getMessage() ); }
		}
	}

	public function test_caller_references_cannot_change_accepted_policy_or_source_metadata(): void {
		$definition = DataLifecycleManifest::definitions()[0];
		$expected = $definition;
		$id =& $definition['class_id'];
		$protection =& $definition['protections'][0];
		$source =& $definition['source_paths'][0];
		$class = DataLifecycleClass::from_definition( $definition );
		$id = 'caller_changed_id';
		$protection = 'delete_unreferenced';
		$source = '/private/symlink/source';
		self::assertSame( $expected, $class->definition() );
		$returned = $class->definition();
		$returned['protections'][0] = 'also_changed';
		self::assertSame( $expected, $class->definition() );
	}

	/** Two database checks in CI hold these numbers too, and only fail there after a long run. */
	public function test_the_ci_database_checks_count_the_same_switches(): void {
		$script = (string) file_get_contents( dirname( __DIR__, 3 ) . '/scripts/qualification/opening-data-lifecycle.php' );

		self::assertSame( 1, preg_match( '/(\d+) === count\( DataLifecycleManifest::FEATURE_FLAG_OPTIONS \)/', $script, $match ) );
		self::assertCount( (int) $match[1], DataLifecycleManifest::FEATURE_FLAG_OPTIONS );

		$test = (string) file_get_contents( dirname( __DIR__, 2 ) . '/Integration/EmergencyControl/EmergencyControlRealDatabaseTest.php' );
		self::assertSame( 1, preg_match( '/assertCount\( (\d+), \$names \)/', $test, $match ) );
		self::assertCount( (int) $match[1], ( new \CetechDeliveryEngine\Bootstrap\FeatureFlags() )->defaults() );
	}

	public function test_digest_is_stable_across_input_order_and_detached_class_lists(): void {
		$standard = DataLifecycleRegistry::standard();
		$reverse = new DataLifecycleRegistry( array_reverse( $standard->classes() ) );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{64}$/D', $standard->policy_digest() );
		self::assertSame( $standard->policy_digest(), $reverse->policy_digest() );
		$list = $standard->classes();
		array_pop( $list );
		self::assertSame( $standard->policy_digest(), DataLifecycleRegistry::standard()->policy_digest() );
		self::assertCount( 220, $standard->classes() );
	}

	public function test_diagnostics_do_not_emit_selectors_paths_storage_names_or_caller_content(): void {
		$registry = DataLifecycleRegistry::standard();
		$class = $registry->get( 'file.geography_generation_source' );
		self::assertSame( [ 'format', 'class', 'owner', 'normal_policy', 'default_uninstall_policy', 'explicit_uninstall_policy', 'cleanup_eligible' ], array_keys( $class->diagnostics() ) );
		$encoded = json_encode( [ $registry->diagnostics(), $class->diagnostics() ], JSON_THROW_ON_ERROR );
		self::assertStringNotContainsString( 'src/', $encoded );
		self::assertStringNotContainsString( $class->selector, $encoded );
		self::assertStringNotContainsString( $class->storage_key, $encoded );
		foreach ( [ $registry, $class ] as $private ) {
			try { json_encode( [ 'renamed' => [ 'nested' => $private ] ], JSON_THROW_ON_ERROR ); self::fail( 'Generic private serialization accepted.' ); }
			catch ( \LogicException $error ) { self::assertStringContainsString( 'explicit projection', $error->getMessage() ); }
		}
		try { $registry->get( 'SQL exception: private-token' ); self::fail( 'Unknown class accepted.' ); }
		catch ( \InvalidArgumentException $error ) { self::assertSame( 'Data lifecycle class is unavailable.', $error->getMessage() ); }
	}

	public function test_compiled_source_and_proof_mapping_has_no_unresolved_files(): void {
		$root = dirname( __DIR__, 3 );
		foreach ( DataLifecycleRegistry::standard()->classes() as $class ) {
			self::assertNotEmpty( $class->source_paths );
			self::assertNotEmpty( $class->proof_cases );
			foreach ( $class->source_paths as $path ) {
				self::assertFileExists( $root . '/' . $path, $class->class_id );
			}
			foreach ( $class->proof_cases as $case ) {
				if ( in_array( $class->storage_key, DataLifecycleManifest::QUOTE_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertContains( $case, [ 'W2Q-09', 'W2Q-39' ] );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::PROMISE_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertContains( $case, [ 'W2P-18', 'W2P-32' ] );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::SHIPMENT_PROMISE_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertContains( $case, [ 'W2P-28', 'W2P-32' ] );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::PROMOTION_BUDGET_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertContains( $case, [ 'E08-01', 'E08-02', 'E08-03' ] );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::PICKUP_SCHEDULE_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertSame( 'L6-01', $case );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::RIDER_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertSame( 'RIDER-01', $case );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::RETURN_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertSame( 'RETURN-01', $case );
				} elseif ( in_array( $class->storage_key, DataLifecycleManifest::EVENT_TABLE_SUFFIXES, true ) && 'plugin_table' === $class->storage_adapter ) {
					self::assertSame( 'L8-01', $case );
				} else {
					self::assertMatchesRegularExpression( '/^C06-(?:0[1-9]|[12][0-9]|30)$/D', $case );
				}
			}
		}
	}

	/** E08-03: the cold manifest preserves budget declarations without loading their runtime. */
	public function test_manifest_loads_without_composer_wordpress_woo_or_domain_dependencies(): void {
		$path = dirname( __DIR__, 3 ) . '/src/Bootstrap/DataLifecycleManifest.php';
		$code = 'require ' . var_export( $path, true ) . '; $m = \\CetechDeliveryEngine\\Bootstrap\\DataLifecycleManifest::class; '
			. 'echo json_encode([count($m::DOMAIN_TABLE_SUFFIXES),count($m::OPTIONS),count($m::CAPABILITIES),count($m::definitions()),'
			. 'function_exists("get_option"),class_exists("WC_Order",false),class_exists("CetechDeliveryEngine\\\\Domain\\\\DataLifecycle\\\\DataLifecycleRegistry",false),'
			. '$m::supports_uninstall_intent(1),$m::supports_uninstall_intent("1"),$m::supports_uninstall_intent(true),count($m::RETAINED_SHIPMENT_PROMISE_DOMAIN_TABLE_SUFFIXES),count($m::PROMOTION_BUDGET_TABLE_SUFFIXES),class_exists("CetechDeliveryEngine\\\\Infrastructure\\\\Persistence\\\\FixedPromotionBudgetSchema",false)],JSON_THROW_ON_ERROR);';
		$process = proc_open( [ PHP_BINARY, '-n', '-r', $code ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
		self::assertIsResource( $process );
		fclose( $pipes[0] );
		$output = stream_get_contents( $pipes[1] );
		$error = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] ); fclose( $pipes[2] );
		self::assertSame( 0, proc_close( $process ), $error );
		self::assertSame( [ 50, 83, 18, 220, false, false, false, true, true, false, 39, 2, false ], json_decode( $output, true, 16, JSON_THROW_ON_ERROR ) );
	}

	private function sorted( array $values ): array {
		sort( $values, SORT_STRING );
		return $values;
	}
}
