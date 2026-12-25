<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

/**
 * Central administrator-facing wording for normal staff (not developers).
 *
 * Persistence keys, enums, and class names stay unchanged. This class maps them
 * to operational language for menus, modes, sources, and empty states.
 */
final class AdminLanguage {

	public static function menu_parent(): string {
		return __( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_dashboard(): string {
		return __( 'Overview', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_settings(): string {
		return __( 'Settings', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_delivery_settings(): string {
		return __( 'Site-wide Defaults', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_overview(): string {
		return __( 'Overview', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_setup_guide(): string {
		return __( 'Setup Guide', 'cetech-woocommerce-delivery-engine' );
	}

	public static function wizard_title(): string {
		return __( 'Set up Delivery', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_delivery_options(): string {
		return __( 'Delivery Options', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_delivery_areas(): string {
		return __( 'Delivery Areas', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_delivery_charges(): string {
		return __( 'Delivery Charges', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_pickup_locations(): string {
		return __( 'Pickup Locations', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_product_exceptions(): string {
		return __( 'Product Exceptions', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_needs_attention(): string {
		return __( 'Needs Attention', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_shipments(): string {
		return __( 'Shipments', 'cetech-woocommerce-delivery-engine' );
	}

	public static function run_setup_guide_again(): string {
		return __( 'Run Setup Guide Again', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_preview(): string {
		return __( 'Delivery Settings Preview', 'cetech-woocommerce-delivery-engine' );
	}

	public static function menu_legacy_rules(): string {
		return __( 'Legacy Delivery Rules', 'cetech-woocommerce-delivery-engine' );
	}

	public static function page_delivery_settings(): string {
		return __( 'Delivery Settings', 'cetech-woocommerce-delivery-engine' );
	}

	public static function page_preview(): string {
		return __( 'Delivery Settings Preview', 'cetech-woocommerce-delivery-engine' );
	}

	public static function page_legacy_rules(): string {
		return __( 'Legacy Delivery Rules', 'cetech-woocommerce-delivery-engine' );
	}

	public static function tab_default_settings(): string {
		return __( 'Site-wide Defaults', 'cetech-woocommerce-delivery-engine' );
	}

	public static function tab_product_settings(): string {
		return __( 'Product-Specific Settings', 'cetech-woocommerce-delivery-engine' );
	}

	public static function tab_variation_settings(): string {
		return __( 'Variation-Specific Settings', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_setup_label(): string {
		return __( 'Delivery setup', 'cetech-woocommerce-delivery-engine' );
	}

	public static function currently_using( string $source_label ): string {
		/* translators: %s: where the setting comes from */
		return sprintf( __( 'Currently using: %s', 'cetech-woocommerce-delivery-engine' ), $source_label );
	}

	public static function empty_product_settings(): string {
		return __( 'This product has no special delivery settings. It uses Site-wide Defaults until you customize it.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function customize_this_product(): string {
		return __( 'Customize This Product', 'cetech-woocommerce-delivery-engine' );
	}

	public static function customize_this_variation(): string {
		return __( 'Customize This Variation', 'cetech-woocommerce-delivery-engine' );
	}

	public static function use_site_wide_default( string $profile_label ): string {
		/* translators: %s: fulfilment type */
		return sprintf( __( 'Use %s Site-wide Default', 'cetech-woocommerce-delivery-engine' ), $profile_label );
	}

	public static function use_product_setting(): string {
		return __( 'Use Product Setting', 'cetech-woocommerce-delivery-engine' );
	}

	public static function set_a_different_value(): string {
		return __( 'Set a different value here', 'cetech-woocommerce-delivery-engine' );
	}

	public static function diagnostics_capability(): string {
		return 'view_delivery_diagnostics';
	}

	public static function empty_variation_settings(): string {
		return __( 'This variation has no special delivery settings. It currently uses its product settings.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function empty_default_settings(): string {
		return __( 'No site-wide delivery defaults have been saved yet. Set them once and every product uses them automatically.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function technical_details_summary(): string {
		return __( 'Technical details', 'cetech-woocommerce-delivery-engine' );
	}

	public static function developer_information_summary(): string {
		return __( 'Developer information', 'cetech-woocommerce-delivery-engine' );
	}

	public static function technical_diagnostic_tools(): string {
		return __( 'Technical diagnostic tools', 'cetech-woocommerce-delivery-engine' );
	}

	public static function technical_diagnostic_tools_intro(): string {
		return __( 'These tools are intended for technical support and troubleshooting. You do not need them for normal delivery setup or daily operations.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function check_applicable_legacy_rule(): string {
		return __( 'Check which legacy delivery rule applies', 'cetech-woocommerce-delivery-engine' );
	}

	public static function check_applicable_rule_button(): string {
		return __( 'Check applicable rule', 'cetech-woocommerce-delivery-engine' );
	}

	public static function check_delivery_choice(): string {
		return __( 'Check a delivery choice', 'cetech-woocommerce-delivery-engine' );
	}

	public static function delivery_choice_identifier(): string {
		return __( 'Delivery choice identifier', 'cetech-woocommerce-delivery-engine' );
	}

	/**
	 * @return list<string>
	 */
	public static function forbidden_primary_terms(): array {
		return [
			'EffectiveConfigurationResolver',
			'slice_key',
			'scope_id',
			'config_version',
			'configuration_fingerprint',
			'UNRESOLVED_GLOBAL_VALUE',
			'LEGACY_CATEGORY_COMPATIBILITY',
			'REPLACE []',
			'enable_product_delivery_selector',
			'enable_',
			'display_key',
			'availability:choice:suffix',
			'Staff testing tools',
			'feature flag',
			'New Delivery Settings System',
		];
	}
}
