<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WordPress;

/**
 * One plain read that says whether a quote adoption row can be active at all.
 *
 * The authoritative answer opens its own database connection and checks the storage first, which is
 * too much for every page of a shop that never adopted quotes. This read is only trusted for "no":
 * the row is missing, or it says `enabled: false`. Anything else, an error included, is left to the
 * authoritative reader. The option API is bypassed on purpose: a persistent object cache can be stale.
 */
final class QuoteAdoptionHint {

	/** @var array<string, array<string, string>|null> Option values by options table; null when the read failed. */
	private array $values = [];

	/**
	 * @param list<string> $options
	 */
	public function __construct( private readonly array $options ) {
	}

	public function may_be_active( string $option ): bool {
		$values = $this->values();
		if ( null === $values || ! in_array( $option, $this->options, true ) ) {
			return true;
		}
		if ( ! isset( $values[ $option ] ) ) {
			return false;
		}
		$state = json_decode( $values[ $option ], true );

		return ! is_array( $state ) || false !== ( $state['enabled'] ?? null );
	}

	/**
	 * @return array<string, string>|null
	 */
	private function values(): ?array {
		$db = $GLOBALS['wpdb'] ?? null;
		if ( ! is_object( $db ) || ! isset( $db->options ) || [] === $this->options ) {
			return null;
		}
		$table = (string) $db->options;
		if ( array_key_exists( $table, $this->values ) ) {
			return $this->values[ $table ];
		}

		$names = implode( ',', array_fill( 0, count( $this->options ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $db->get_results( $db->prepare( "SELECT option_name, option_value FROM `{$table}` WHERE option_name IN ({$names})", ...$this->options ), 'ARRAY_A' );
		if ( ! is_array( $rows ) || '' !== (string) ( $db->last_error ?? '' ) ) {
			return $this->values[ $table ] = null;
		}

		$values = [];
		foreach ( $rows as $row ) {
			$values[ (string) $row['option_name'] ] = (string) $row['option_value'];
		}

		return $this->values[ $table ] = $values;
	}
}
