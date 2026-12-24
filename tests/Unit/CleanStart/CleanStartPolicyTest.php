<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CleanStart;

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartPolicy;
use PHPUnit\Framework\TestCase;

/** Whoever adds a table, option or meta key must decide here whether a clean start removes it (docs/operations/CLEAN_START.md). */
final class CleanStartPolicyTest extends TestCase {

	public function test_everything_the_plugin_stores_has_a_decision_and_no_decision_is_stale(): void {
		self::assertSame( [], CleanStartPolicy::undecided(), 'Add the new data to CleanStartPolicy and give the reason in docs/operations/CLEAN_START.md.' );
		$known = array_column( DataLifecycleManifest::definitions(), 'class_id' );
		self::assertSame( [], array_values( array_diff( array_keys( CleanStartPolicy::dispositions() ), $known ) ) );
	}

	public function test_locations_switches_versions_and_the_checkout_pause_stay(): void {
		$cleared = CleanStartPolicy::dispositions();
		foreach ( DataLifecycleManifest::FEATURE_FLAG_OPTIONS as $option ) {
			self::assertFalse( $cleared[ 'option.' . $option ], $option );
		}
		foreach ( [
			'table.geography_packs', 'table.geography_locations', 'table.geography_location_aliases', 'table.geography_provider_mappings', 'table.webhook_subscriptions',
			'option.cetech_de_db_version', 'option.cetech_de_geography_revision', 'option.cetech_de_checkout_control_v1', 'option.cetech_de_clean_start_receipts',
			'permissions.role_capabilities', 'file.geography_generation_source', 'queue.geography_tick',
		] as $id ) {
			self::assertFalse( $cleared[ $id ], $id );
		}
	}
}
