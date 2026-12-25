<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Persistence;

use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\PriceRuleSource;

/**
 * Price rules of all rate cards, one row a card in rate_card_rules, read once a request.
 *
 * The table exists since the first migration and had no reader before.
 */
final class RateCardPriceRuleStore implements PriceRuleSource {

	/** @var array<int, array<string, string>|false>|null */
	private ?array $rules = null;

	private bool $unreadable = false;

	public function all(): array {
		if ( null !== $this->rules ) {
			return $this->rules;
		}

		global $wpdb;

		$table = TableNames::for( 'rate_card_rules' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT rate_card_id, rule_value FROM `{$table}` WHERE rule_key = %s ORDER BY id ASC", PriceRules::KEY ), ARRAY_A );

		$this->unreadable = ! is_array( $rows );
		$this->rules      = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['rate_card_id'] ) || ! array_key_exists( 'rule_value', $row ) ) {
				continue;
			}

			try {
				$this->rules[ (int) $row['rate_card_id'] ] = PriceRules::from_row( [ PriceRules::KEY => (string) $row['rule_value'] ] )->to_array();
			} catch ( \InvalidArgumentException ) {
				$this->rules[ (int) $row['rate_card_id'] ] = false;
			}
		}

		return $this->rules;
	}

	/**
	 * False for a card whose rules cannot be read, so it is never sold at a price that ignores them.
	 *
	 * @return array<string, string>|false
	 */
	public function for_card( int $rate_card_id ): array|false {
		$rules = $this->all();

		return $this->unreadable ? false : ( $rules[ $rate_card_id ] ?? [] );
	}

	public function replace( int $rate_card_id, PriceRules $rules ): bool {
		global $wpdb;

		$table = TableNames::for( 'rate_card_rules' );
		$this->clear();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( false === $wpdb->delete( $table, [ 'rate_card_id' => $rate_card_id, 'rule_key' => PriceRules::KEY ], [ '%d', '%s' ] ) ) {
			return false;
		}

		if ( $rules->is_empty() ) {
			return true;
		}

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return false !== $wpdb->insert(
			$table,
			[
				'rate_card_id' => $rate_card_id,
				'rule_key'     => PriceRules::KEY,
				'rule_value'   => (string) wp_json_encode( $rules->to_array() ),
				'created_at'   => $now,
				'updated_at'   => $now,
			],
			[ '%d', '%s', '%s', '%s', '%s' ]
		);
	}

	public function clear(): void {
		$this->rules      = null;
		$this->unreadable = false;
	}
}
