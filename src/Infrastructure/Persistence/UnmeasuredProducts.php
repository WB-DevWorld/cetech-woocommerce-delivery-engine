<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

/**
 * Published products that a price by weight or size cannot see, because WooCommerce has no weight,
 * or no length, width or height, for them. Virtual, external and grouped products are never delivered.
 *
 * A product with variations counts when it has no value itself and at least one variation has none.
 */
final class UnmeasuredProducts {

	private const SHOWN = 10;

	/** @return array{count: int, names: list<string>}|null Null when it cannot be read. */
	public function without_weight(): ?array {
		return $this->without( [ '_weight' ] );
	}

	/** @return array{count: int, names: list<string>}|null Null when it cannot be read. */
	public function without_size(): ?array {
		return $this->without( [ '_length', '_width', '_height' ] );
	}

	/**
	 * @param list<string> $keys
	 *
	 * @return array{count: int, names: list<string>}|null
	 */
	private function without( array $keys ): ?array {
		global $wpdb;

		$known = "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key IN ( " . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . " ) AND meta_value + 0 > 0";
		$other = "SELECT tr.object_id FROM {$wpdb->term_relationships} tr JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy = 'product_type' AND t.slug IN ( 'external', 'grouped' )";
		$never = "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_virtual' AND meta_value = 'yes'";
		$where = "p.post_type = 'product' AND p.post_status = 'publish' AND p.ID NOT IN ( {$known} ) AND p.ID NOT IN ( {$other} ) AND p.ID NOT IN ( {$never} )
			AND ( NOT EXISTS ( SELECT 1 FROM {$wpdb->posts} v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish' )
				OR EXISTS ( SELECT 1 FROM {$wpdb->posts} v WHERE v.post_parent = p.ID AND v.post_type = 'product_variation' AND v.post_status = 'publish' AND v.ID NOT IN ( {$known} ) AND v.ID NOT IN ( {$never} ) ) )";
		$args  = [ ...$keys, ...$keys ];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Only table names of WordPress are put in.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} p WHERE {$where}", ...$args ) );
		$names = (int) $count > 0 ? $wpdb->get_col( $wpdb->prepare( "SELECT p.post_title FROM {$wpdb->posts} p WHERE {$where} ORDER BY p.ID LIMIT " . self::SHOWN, ...$args ) ) : [];
		// phpcs:enable

		return null === $count ? null : [ 'count' => (int) $count, 'names' => array_values( array_map( 'strval', is_array( $names ) ? $names : [] ) ) ];
	}
}
