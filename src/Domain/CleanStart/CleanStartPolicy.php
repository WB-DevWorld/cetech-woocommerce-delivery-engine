<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CleanStart;

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;

/**
 * What a clean start removes and what it keeps (issue #50).
 *
 * Every table, option and meta key in DataLifecycleManifest must be named here. A clean start refuses
 * to run while one is missing, so new data can never be deleted, or left behind, by accident. The
 * reason for each choice is in docs/operations/CLEAN_START.md; raise VERSION when a choice changes.
 */
final class CleanStartPolicy {

	public const VERSION = 14;

	/** The only mode so far: everything the plugin holds goes, installed locations stay. */
	public const MODE = 'keep_location_packs';

	public const CONFIRMATION = 'CLEAN START';

	/** Emptied tables. All rows go; the tables and their id counters stay, so an id is never used twice. */
	public const CLEARED_TABLES = [
		// Delivery setup made by staff.
		'delivery_offers', 'destination_zones', 'destination_rules', 'logistics_profiles', 'suppliers', 'origins',
		'pickup_locations', 'pickup_schedules', 'rate_cards', 'rate_card_rules', 'product_delivery_rules',
		'configuration_scopes', 'configuration_fields', 'configuration_collections',
		// Which places a Delivery Area covers. The places themselves are kept.
		'destination_coverage_groups', 'destination_coverage_members', 'destination_coverage_postcodes',
		// Delivery promise rules and promotions: they name the Delivery Options that go.
		'rule_family_guards', 'logical_rules', 'rule_versions', 'promise_objects', 'promise_versions', 'promise_assignments',
		'promotion_budget_accounts', 'promotion_budget_reservations',
		// Deliveries, collection days and saved prices.
		'shipments', 'shipment_items', 'shipment_events', 'shipment_promises', 'pickup_reservations',
		'riders', 'rider_deliveries', 'returns', 'return_items',
		'delivery_quotes', 'delivery_quote_bindings', 'delivery_quote_budget_windows',
		// Bulk work, history, and messages about any of the above.
		'bulk_jobs', 'bulk_job_items', 'bulk_recipes', 'audit_log', 'operation_records', 'operation_changes',
		'event_outbox', 'webhook_deliveries',
	];

	/** Installed locations, and the addresses and secrets of connected systems (a secret is never shown again). */
	public const KEPT_TABLES = [ ...self::LOCATION_TABLES, 'webhook_subscriptions' ];

	public const LOCATION_TABLES = [ 'geography_packs', 'geography_locations', 'geography_location_aliases', 'geography_provider_mappings' ];

	public const CLEARED_OPTIONS = [
		'cetech_de_global_configuration_version', // Written again as 1, with the empty site-wide scope.
		'cetech_de_v3_config_migration_report', 'cetech_de_coverage_migration_report',
		'cetech_de_sitewide_defaults', 'cetech_de_setup_wizard', 'cetech_de_cash_on_delivery_gateways', 'cetech_de_contact_number',
		'cetech_de_whatsapp_order_confirmation',
		'cetech_de_shipment_creation_failure_order_ids', 'cetech_de_cod_awaiting_shipment_order_ids', 'cetech_de_shipment_ops_issues', 'cetech_de_checkout_refusal_alerts',
		'cetech_de_refused_checkout_email_state', // About the alerts that go.
		'cetech_de_fee_after_order', // Lists Delivery Options by id.
		'cetech_de_service_promise_adoption', // Lists Delivery Options by id.
		'cetech_de_wpml_texts', // Made again from the new settings.
		'cetech_de_product_messages', // They tell customers about delivery settings that go.
		'cetech_de_payment_date_options', // Lists Delivery Options by id.
		'cetech_de_station_options', // Lists Delivery Options by id.
		'cetech_de_holidays', // Part of the delivery setup, like the promise rules that use it.
	];

	/** Feature switches are kept as well, see dispositions(). */
	public const KEPT_OPTIONS = [
		// Database version and finished one-time updates: without them an update would run again.
		'cetech_de_db_version', 'cetech_de_last_migration_status', 'cetech_de_schema6_coverage_upgrade',
		'cetech_de_country_identity_repair_revision', 'cetech_de_country_identity_repair_lock', 'cetech_de_country_identity_repair',
		'cetech_de_geography_revision', 'cetech_de_capabilities_version',
		// Cities at the checkout and their regions: knowledge about places, like the location packs.
		'cetech_de_checkout_region_map',
		// A paused checkout must not open by itself.
		'cetech_de_checkout_control_v1',
		// Ids go on counting, so a reader's place in the event log stays right.
		'cetech_de_event_cursors',
		'cetech_de_quote_placement_adoption', 'cetech_de_delete_data_on_uninstall', 'cetech_de_gc_state_geo_v1',
		'cetech_de_data_lifecycle_uninstall_status', self::RECEIPTS_OPTION,
		// The page stays in WordPress, and an access token is never shown again.
		'cetech_de_delivery_status_page_id', 'cetech_de_whatsapp_connection',
		// The company's days are not made in this shop, and the key is never shown again.
		'cetech_de_company_days_connection', 'cetech_de_company_days',
		// A decision about customers' data, not delivery setup.
		'cetech_de_delivery_details_retention_months',
		// Whom to tell when checkout refuses customers. Losing it would silence the emails without a word.
		'cetech_de_refused_checkout_email_receivers',
		// What the shop promised customers about returns, and since when.
		'cetech_de_returns_policy',
		// The words the shop chose for returns name no delivery setting.
		'cetech_de_return_choices',
		// A confirmed wish to delete everything runs out by itself; a clean start neither grants nor cancels it.
		'cetech_de_full_delete_request',
		// The number of the counted Needs Attention list, and its lock. The list itself goes, see CLEARED_OTHER.
		'cetech_de_attention_catalog_generation', 'cetech_de_attention_catalog_refresh_lock',
	];

	public const RECEIPTS_OPTION = 'cetech_de_clean_start_receipts';

	/** Removed from orders, and the choice of messages from products. The orders, their products, addresses, totals and shipping lines are WooCommerce's and stay. */
	public const CLEARED_ORDER_META = [
		'_cetech_de_delivery_quote_format', '_cetech_de_quote_native_draft', '_cetech_de_quote_reference', '_cetech_de_quote_line_key',
		'_cetech_de_quote_native_tax_source', '_cetech_de_quote_id', '_cetech_de_quote_component_handle', '_cetech_de_quote_generation',
		'_cetech_de_delivery_snapshot', '_cetech_de_delivery_snapshot_version', '_cetech_de_delivery_quote_snapshot',
		'_cetech_de_order_delivery_snapshot_version', '_cetech_de_cart_item_key', 'cetech_de_group_id',
		'_cetech_de_shipment_creation_state', '_cetech_de_shipment_creation_error_code', '_cetech_de_shipment_creation_attempted_at',
		'_cetech_de_cod_awaiting_shipment', '_cetech_de_promise_snapshot', '_cetech_de_pickup_collection', '_cetech_de_whatsapp_consent', '_cetech_de_whatsapp_note',
		'_cetech_de_delivery_details_erased',
		'_cetech_de_fee_arrangement', '_cetech_de_fee_status', '_cetech_de_fee_for_order', 'cetech_de_fee_after_order',
		'_cetech_de_product_message_choice', '_cetech_de_product_messages',
		'_cetech_de_country_fees', // On products. The system that owns them sends them again.
	];

	/** How a delivery amount of an order is made up, for the accounts. It names no delivery setting. */
	public const KEPT_ORDER_META = [ '_cetech_de_part_delivery', '_cetech_de_part_import_duty', '_cetech_de_part_customs_fee' ];

	public const CLEARED_USER_META = [
		'cetech_de_dismissed_notices', '_cetech_de_shipments_reviewed_event_id', 'cetech_de_bulk_list_per_page', 'cetech_de_shopping_destination',
	];

	/** A session or saved cart holding any of these is removed whole; other sessions and carts are not touched. */
	public const CLEARED_SESSION_KEYS = [
		'cetech_de_quote_payment_continuation', 'cetech_de_browsing_matching_location', 'cetech_de_pickup_days_shown', 'cetech_de_pickup_orders',
		'cetech_de_delivery_selection', 'cetech_de_delivery_selection_summary', 'cetech_de_delivery_selection_hash',
		'cetech_de_needs_reselection', 'cetech_de_customer_context', 'cetech_de_customer_location',
		'cetech_de_shopping_destination', 'cetech_de_delivery_prices_shown', 'cetech_de_delivery_prices_on_screen', 'cetech_de_delivery_prices_currency', 'cetech_de_follows_checkout_address',
	];

	/** Half-filled forms and remembered API answers would bring old data back. The rest expires within minutes, or is only used while the settings are unchanged. */
	public const CLEARED_OTHER = [ 'transient.admin_draft', 'transient.scoped_draft', 'option_rows.rest_api_request', 'queue.bulk_tick',
		'option.cetech_de_attention_catalog_snapshot', 'option.cetech_de_attention_catalog_refresh' ];

	public const KEPT_OTHER = [
		'transient.activation_notice', 'transient.admin_notice', 'transient.geography_rate_bucket', 'transient.embed_rate_bucket',
		'transient.delivery_status_client_bucket', 'transient.delivery_status_order_bucket',
		'transient.storefront_options_rate_bucket', 'transient.api_rate_bucket', 'transient.search_terms', 'transient.product_message_types', 'transient.date_rules', 'transient.legacy_geography_response', DataLifecycleManifest::CACHE_CLASS,
		'file.geography_generation_source', 'file.geography_incoming', 'file.geography_archive', 'file.external_source', 'file.clean_start_backup',
		'queue.geography_tick', 'queue.geography_download', 'queue.geography_liveness', 'queue.schema6_tick', 'queue.data_lifecycle_tick', 'queue.events_run', 'queue.whatsapp_send', 'queue.refused_checkout_email', 'queue.company_days_read',
		'permissions.role_capabilities',
	];

	private function __construct() {
	}

	/** @return array<string, bool> Manifest class id => true when a clean start removes it. */
	public static function dispositions(): array {
		$out = [];
		foreach ( [
			[ 'table.', self::CLEARED_TABLES, true ], [ 'table.', self::KEPT_TABLES, false ],
			[ 'option.', self::CLEARED_OPTIONS, true ], [ 'option.', self::KEPT_OPTIONS, false ],
			[ 'option.', DataLifecycleManifest::FEATURE_FLAG_OPTIONS, false ],
			[ 'woo_meta.', self::CLEARED_ORDER_META, true ], [ 'woo_meta.', self::KEPT_ORDER_META, false ], [ 'user.', self::CLEARED_USER_META, true ],
			[ 'session.', self::CLEARED_SESSION_KEYS, true ], [ '', self::CLEARED_OTHER, true ], [ '', self::KEPT_OTHER, false ],
		] as [ $prefix, $names, $cleared ] ) {
			foreach ( $names as $name ) {
				if ( isset( $out[ $prefix . $name ] ) ) {
					throw new \LogicException( 'A clean start rule is given twice.' );
				}
				$out[ $prefix . $name ] = $cleared;
			}
		}

		return $out;
	}

	/**
	 * Stored data nobody has decided about yet. Storage shared with WordPress and WooCommerce is never touched
	 * and needs no rule.
	 *
	 * @return list<string>
	 */
	public static function undecided(): array {
		$known = self::dispositions();
		$out   = [];
		foreach ( DataLifecycleManifest::definitions() as $entry ) {
			$id = (string) $entry['class_id'];
			if ( 'shared_external' !== $entry['owner'] && ! isset( $known[ $id ] ) ) {
				$out[] = $id;
			}
		}

		return $out;
	}
}
