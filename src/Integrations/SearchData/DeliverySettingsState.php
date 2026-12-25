<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\SearchData;

use CetechDeliveryEngine\Infrastructure\Persistence\CoverageSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * A short text that changes when staff save delivery settings that a product can use, read with
 * one query.
 *
 * Two tables grow with the catalogue, so only the rows that can apply to this product are counted
 * there. Every save of a product's own settings raises the version on its scope row, so its fields
 * need no look.
 *
 * The list of installed places is left out because it is large. A kept answer lives an hour, so a
 * new location pack counts after that.
 */
final class DeliverySettingsState {

	private const TABLES = [
		'delivery_offers',
		'destination_zones',
		'destination_rules',
		'logistics_profiles',
		'suppliers',
		'origins',
		'pickup_locations',
		'rate_cards',
		'rate_card_rules',
		CoverageSchema::GROUPS_SUFFIX,
		CoverageSchema::POSTCODES_SUFFIX,
	];

	private const PRODUCT_RULES = 'product_delivery_rules';

	private const SCOPES = 'configuration_scopes';

	/**
	 * Null when it cannot be read; nothing may be kept then.
	 *
	 * @param int $variation_id Zero for a product without variations.
	 */
	public function read( int $product_id, int $variation_id ): ?string {
		global $wpdb;

		$parts = [];

		foreach ( self::TABLES as $suffix ) {
			$table   = TableNames::for( $suffix );
			$parts[] = "SELECT CONCAT_WS('/', COUNT(*), MAX(id), MAX(updated_at)) AS state FROM `{$table}`";
		}

		$rules  = TableNames::for( self::PRODUCT_RULES );
		$scopes = TableNames::for( self::SCOPES );

		// Each condition starts with the first column of an index, so a large catalogue is not read through.
		$parts[] = "SELECT CONCAT_WS('/', COUNT(*), MAX(id), MAX(updated_at)) AS state FROM `{$rules}` WHERE target_type = 'category' OR ( target_type = 'product' AND target_id = %d ) OR ( target_type = 'variation' AND target_id = %d )";
		$parts[] = "SELECT CONCAT_WS('/', COUNT(*), MAX(id), MAX(updated_at), SUM(config_version)) AS state FROM `{$scopes}` WHERE scope_type = 'global' OR ( scope_type = 'product' AND scope_id = %d ) OR ( scope_type = 'variation' AND scope_id = %d )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Table names come from constants.
		$states = $wpdb->get_col( $wpdb->prepare( implode( ' UNION ALL ', $parts ), $product_id, $variation_id, $product_id, $variation_id ) );

		return is_array( $states ) && count( $parts ) === count( $states ) ? implode( '|', $states ) : null;
	}
}
