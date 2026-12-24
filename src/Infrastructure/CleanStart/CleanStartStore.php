<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CleanStart;

use CetechDeliveryEngine\Domain\CleanStart\CleanStartPolicy;
use CetechDeliveryEngine\Domain\Enum\BulkJobStatus;
use CetechDeliveryEngine\Domain\Enum\ConfigurationSource;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Infrastructure\Persistence\ScopedConfigurationSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * The SQL of a clean start. It only ever deletes rows of CleanStartPolicy's own names.
 *
 * WordPress silently opens a new connection when one drops, and a delete sent on it would be outside
 * the transaction. Every delete is therefore tied to the connection that started the transaction.
 */
final class CleanStartStore {

	private const PAGE = 200;

	private const VISITS = [ 'saved_carts' => true, 'sessions' => true ];

	/** Order states in which nothing more has to be delivered. */
	private const FINISHED_ORDERS = [ 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed', 'wc-checkout-draft', 'auto-draft', 'trash' ];

	private int $connection = 0;

	/** @var array<string, string>|null Table name => engine, for tables that exist. */
	private ?array $engines = null;

	/**
	 * What will be removed, as (table, condition) pairs. Tables of WooCommerce that this shop does not have are left out.
	 * `key` is there when the table is shared with others: the rows are then looked up first and taken one by one.
	 *
	 * @return array<string, array{table: string, where: string, backup: bool, key?: string}>
	 */
	public function datasets(): array {
		global $wpdb;

		$sets = [];
		foreach ( CleanStartPolicy::CLEARED_TABLES as $suffix ) {
			$sets[ $suffix ] = [ 'table' => TableNames::for( $suffix ), 'where' => '1 = 1', 'backup' => true ];
		}
		$sets['options'] = [ 'table' => $wpdb->options, 'key' => 'option_id', 'where' => $this->in( 'option_name', CleanStartPolicy::CLEARED_OPTIONS ), 'backup' => true ];
		foreach ( [ 'orders_meta' => [ 'wc_orders_meta', 'id' ], 'postmeta' => [ 'postmeta', 'meta_id' ], 'order_itemmeta' => [ 'woocommerce_order_itemmeta', 'meta_id' ] ] as $id => [ $table, $key ] ) {
			$sets[ $id ] = [ 'table' => $wpdb->prefix . $table, 'key' => $key, 'where' => $this->in( 'meta_key', CleanStartPolicy::CLEARED_ORDER_META ), 'backup' => true ];
		}
		$sets['usermeta'] = [ 'table' => $this->usermeta(), 'key' => 'umeta_id', 'where' => $this->in( 'meta_key', CleanStartPolicy::CLEARED_USER_META ), 'backup' => true ];

		// Short-lived data: not worth a copy, and a cart may hold other plugins' private data.
		$sets['temporary'] = [
			'table'  => $wpdb->options,
			'key'    => 'option_id',
			'where'  => $this->starts_with( 'option_name', [ 'cetech_de_api_req_', '_transient_cetech_de_admin_draft_', '_transient_timeout_cetech_de_admin_draft_', '_transient_cetech_de_scoped_draft_', '_transient_timeout_cetech_de_scoped_draft_' ] )
				. ' OR ' . $this->in( 'option_name', [ 'cetech_de_attention_catalog_snapshot', 'cetech_de_attention_catalog_refresh' ] ),
			'backup' => false,
		];
		$sets['saved_carts'] = [ 'table' => $this->usermeta(), 'key' => 'umeta_id', 'where' => $wpdb->prepare( 'meta_key = %s', '_woocommerce_persistent_cart_1' ) . ' AND ' . $this->holds_our_keys( 'meta_value' ), 'backup' => false ];
		$sets['sessions']    = [ 'table' => $wpdb->prefix . 'woocommerce_sessions', 'key' => 'session_id', 'where' => $this->holds_our_keys( 'session_value' ), 'backup' => false ];

		$existing = $this->engines();

		return array_filter( $sets, static fn ( array $set ): bool => isset( $existing[ $set['table'] ] ) );
	}

	/** @return array<string, int> */
	public function counts(): array {
		return array_map( fn ( array $set ): int => (int) $this->var( "SELECT COUNT(*) FROM `{$set['table']}` WHERE {$set['where']}" ), $this->datasets() );
	}

	/** @return array<string, int> For people: without the empty site-wide scope and its version, which an empty plugin has too. */
	public function counts_to_show(): array {
		$counts                         = $this->counts();
		$counts['configuration_scopes'] = max( 0, $counts['configuration_scopes'] - 1 );
		$counts['options']              = max( 0, $counts['options'] - 1 );

		return $counts;
	}

	/** @return list<string> Plugin tables that are not there. */
	public function missing_tables(): array {
		$existing = $this->engines();

		return array_values( array_filter(
			[ ...CleanStartPolicy::CLEARED_TABLES, ...CleanStartPolicy::KEPT_TABLES ],
			static fn ( string $suffix ): bool => ! isset( $existing[ TableNames::for( $suffix ) ] )
		) );
	}

	/** @return list<string> Tables whose changes could not be taken back when something fails halfway. */
	public function tables_without_rollback(): array {
		$tables = array_unique( array_column( $this->datasets(), 'table' ) );

		return array_values( array_filter( $tables, fn ( string $table ): bool => 'innodb' !== strtolower( $this->engines()[ $table ] ) ) );
	}

	/** Orders that still have to be delivered and hold delivery details of ours. */
	public function open_orders(): int {
		global $wpdb;

		$existing = $this->engines();
		$keys     = $this->in( 'm.meta_key', CleanStartPolicy::CLEARED_ORDER_META );
		$ids      = [ 'SELECT order_id FROM `' . TableNames::for( 'shipments' ) . '`' ];
		$ids[]    = "SELECT m.post_id FROM `{$wpdb->postmeta}` m WHERE {$keys}";
		if ( isset( $existing[ $wpdb->prefix . 'wc_orders_meta' ] ) ) {
			$ids[] = "SELECT m.order_id FROM `{$wpdb->prefix}wc_orders_meta` m WHERE {$keys}";
		}
		$union  = implode( ' UNION ', $ids );
		$orders = $this->uses_order_tables()
			? "`{$wpdb->prefix}wc_orders` o WHERE o.type = 'shop_order' AND NOT (" . $this->in( 'o.status', self::FINISHED_ORDERS ) . ') AND o.id'
			: "`{$wpdb->posts}` o WHERE o.post_type = 'shop_order' AND NOT (" . $this->in( 'o.post_status', self::FINISHED_ORDERS ) . ') AND o.ID';

		return (int) $this->var( "SELECT COUNT(*) FROM {$orders} IN ({$union})" );
	}

	/** Orders placed, paid or changed in any way since then. Half-filled checkouts do not count. */
	public function orders_changed_since( int $timestamp ): int {
		global $wpdb;

		$since  = $wpdb->prepare( '%s', gmdate( 'Y-m-d H:i:s', $timestamp ) );
		$drafts = [ 'wc-checkout-draft', 'auto-draft' ];

		return (int) $this->var(
			$this->uses_order_tables()
				? "SELECT COUNT(*) FROM `{$wpdb->prefix}wc_orders` WHERE date_updated_gmt >= {$since} AND NOT (" . $this->in( 'status', $drafts ) . ')'
				: "SELECT COUNT(*) FROM `{$wpdb->posts}` WHERE post_type = 'shop_order' AND post_modified_gmt >= {$since} AND NOT (" . $this->in( 'post_status', $drafts ) . ')'
		);
	}

	public function unfinished_packs(): int {
		return (int) $this->var( 'SELECT COUNT(*) FROM `' . TableNames::for( 'geography_packs' ) . '` WHERE ' . $this->in( 'status', [ GeographyPackStatus::Pending->value, GeographyPackStatus::Importing->value ] ) );
	}

	/** Bulk jobs a background worker may be in the middle of. */
	public function active_bulk_jobs(): int {
		$active = array_filter( BulkJobStatus::cases(), static fn ( BulkJobStatus $status ): bool => $status->is_active_worker_state() );

		return (int) $this->var( 'SELECT COUNT(*) FROM `' . TableNames::for( 'bulk_jobs' ) . '` WHERE ' . $this->in( 'status', array_column( $active, 'value' ) ) );
	}

	/** @return list<array<string, mixed>> One line per installed pack, for people. */
	public function packs(): array {
		return $this->rows( 'SELECT id, country_code, provider, dataset_name, dataset_version, checksum, status, installed_at, target_token FROM `' . TableNames::for( 'geography_packs' ) . '` ORDER BY id' );
	}

	/**
	 * A fingerprint of every kept row: row count and two checksums over all columns of each kept table,
	 * and a digest of the kept options. Equal before and after means nothing kept was changed.
	 *
	 * @return array<string, array{rows: int, sum: string}>
	 */
	public function kept_fingerprint(): array {
		global $wpdb;

		$out = [];
		foreach ( CleanStartPolicy::KEPT_TABLES as $suffix ) {
			$table   = TableNames::for( $suffix );
			$columns = array_column( $this->rows( "SHOW COLUMNS FROM `{$table}`" ), 'Field' );
			$crc     = 'CRC32(CONCAT_WS(CHAR(31), ' . implode( ', ', array_map( static fn ( string $column ): string => "IFNULL(`{$column}`, CHAR(30))", $columns ) ) . '))';
			$row     = $this->rows( "SELECT COUNT(*) AS n, IFNULL(SUM({$crc}), 0) AS s, BIT_XOR({$crc}) AS x FROM `{$table}`" )[0];

			$out[ $suffix ] = [ 'rows' => (int) $row['n'], 'sum' => $row['s'] . ':' . $row['x'] ];
		}
		$kept    = array_values( array_diff( array_map( static fn ( string $id ): string => substr( $id, 7 ), array_keys( array_filter( CleanStartPolicy::dispositions(), static fn ( bool $cleared, string $id ): bool => ! $cleared && str_starts_with( $id, 'option.' ), ARRAY_FILTER_USE_BOTH ) ) ), [ CleanStartPolicy::RECEIPTS_OPTION ] ) );
		$options = $this->rows( "SELECT option_name, option_value FROM `{$wpdb->options}` WHERE " . $this->in( 'option_name', $kept ) . ' ORDER BY option_name' );

		return $out + [ 'options' => [ 'rows' => count( $options ), 'sum' => hash( 'sha256', serialize( $options ) ) ] ];
	}

	/**
	 * Call it right before the transaction starts; it counts for that transaction only.
	 *
	 * Only our own rows are locked then, so carts, orders and payments of other people go on being saved.
	 * And new rows of others become visible, so a change made meanwhile is noticed and everything is put back.
	 */
	public function see_and_spare_others(): void {
		$this->write( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
	}

	/** Remember the connection that owns the transaction. Call it right after the transaction has started. */
	public function bind_connection(): void {
		$this->connection = (int) $this->var( 'SELECT CONNECTION_ID()' );
	}

	public function assert_same_connection(): void {
		if ( $this->connection < 1 || $this->connection !== (int) $this->var( 'SELECT CONNECTION_ID()' ) ) {
			throw new \RuntimeException( 'The database connection was lost.' );
		}
	}

	/**
	 * All rows that go into the backup, locked until the transaction ends.
	 *
	 * @return \Generator<string, \Generator<int, array<string, mixed>>>
	 */
	public function rows_to_back_up(): \Generator {
		foreach ( $this->datasets() as $id => $set ) {
			if ( $set['backup'] ) {
				yield $id => $this->locked_rows( $set );
			}
		}
	}

	/**
	 * Whose cached copies must go once the rows are gone.
	 *
	 * @return array{orders: list<int>, items: list<int>, users: list<int>, options: list<string>}
	 */
	public function touched(): array {
		$sets   = $this->datasets();
		$column = function ( string $select, string ...$ids ) use ( $sets ): array {
			$out = [];
			foreach ( $ids as $i => $id ) {
				if ( isset( $sets[ $id ] ) ) {
					$field = explode( '|', $select )[ $i ] ?? $select;
					$out[] = array_column( $this->rows( "SELECT DISTINCT {$field} AS v FROM `{$sets[ $id ]['table']}` WHERE {$sets[ $id ]['where']}" ), 'v' );
				}
			}

			return array_values( array_unique( array_merge( [], ...$out ) ) );
		};

		return [
			'orders'  => array_map( intval( ... ), $column( 'order_id|post_id', 'orders_meta', 'postmeta' ) ),
			'items'   => array_map( intval( ... ), $column( 'order_item_id', 'order_itemmeta' ) ),
			'users'   => array_map( intval( ... ), $column( 'user_id|user_id', 'usermeta', 'saved_carts' ) ),
			'options' => $column( 'option_name|option_name', 'options', 'temporary' ),
		];
	}

	/** Everything but the carts and visits. @return array<string, int> Rows removed from each dataset. */
	public function remove_data(): array {
		return $this->remove( array_diff_key( $this->datasets(), self::VISITS ) );
	}

	/** Call it last: a customer whose visit is being removed waits until the transaction ends. @return array<string, int> */
	public function remove_visits(): array {
		return $this->remove( array_intersect_key( $this->datasets(), self::VISITS ) );
	}

	/**
	 * @param array<string, array{table: string, where: string, key?: string}> $sets
	 * @return array<string, int>
	 */
	private function remove( array $sets ): array {
		$removed = [];
		foreach ( $sets as $id => $set ) {
			$removed[ $id ] = 0;
			foreach ( $this->parts( $set ) as $part ) {
				$removed[ $id ] += $this->write( "DELETE FROM `{$set['table']}` WHERE {$part} AND CONNECTION_ID() = {$this->connection}" );
			}
		}

		return $removed;
	}

	/** The empty site-wide scope at version 1, which the settings screens expect to find. */
	public function create_empty_site_scope(): void {
		global $wpdb;

		$this->write( $wpdb->prepare(
			'INSERT INTO `' . TableNames::for( 'configuration_scopes' ) . '` (scope_type, scope_id, slice_key, status, config_version, source, created_at, updated_at) VALUES (%s, 0, %s, %s, 1, %s, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
			ConfigurationScopeType::Global->value,
			'',
			RecordStatus::Active->value,
			ConfigurationSource::Native->value
		) );
		$this->write( $wpdb->prepare( "INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, '1', 'off')", ScopedConfigurationSchema::GLOBAL_VERSION_OPTION ) );
	}

	/** @return array<string, int> Datasets that are not empty, apart from the new site-wide scope and its version. */
	public function leftovers(): array {
		$counts                          = $this->counts();
		$counts['configuration_scopes'] -= 1;
		$counts['options']              -= 1;

		return array_filter( $counts );
	}

	/** @return list<array<string, mixed>> Oldest first. */
	public function receipts( bool $lock = false ): array {
		global $wpdb;

		$stored = $this->var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", CleanStartPolicy::RECEIPTS_OPTION ) . ( $lock ? ' FOR UPDATE' : '' ) );
		if ( null === $stored || '' === $stored ) {
			return [];
		}

		return json_decode( (string) $stored, true, 32, JSON_THROW_ON_ERROR );
	}

	/** Add a receipt, or replace the one of the same run. @param array<string, mixed> $receipt */
	public function save_receipt( array $receipt ): void {
		global $wpdb;

		$all  = $this->receipts( true );
		$at   = array_search( $receipt['run_id'], array_column( $all, 'run_id' ), true );
		$all[ false === $at ? count( $all ) : $at ] = $receipt;
		$json = json_encode( $all, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
		$this->write( $wpdb->prepare( "INSERT INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", CleanStartPolicy::RECEIPTS_OPTION, $json ) );
	}

	/** One run at a time. The database lets go of the lock by itself when the request ends. */
	public function lock(): bool {
		return '1' === (string) $this->var( "SELECT GET_LOCK('{$this->lock_name()}', 0)" );
	}

	public function unlock(): void {
		$this->var( "SELECT RELEASE_LOCK('{$this->lock_name()}')" );
	}

	/** A clean start is at work, in whatever request. */
	public function is_locked(): bool {
		return null !== $this->var( "SELECT IS_USED_LOCK('{$this->lock_name()}')" );
	}

	private function lock_name(): string {
		global $wpdb;

		return 'cetech_de_clean_start_' . substr( hash( 'sha256', $this->var( 'SELECT DATABASE()' ) . '|' . $wpdb->prefix ), 0, 32 );
	}

	/**
	 * @param array{table: string, where: string, key?: string} $set
	 * @return \Generator<int, array<string, mixed>>
	 */
	private function locked_rows( array $set ): \Generator {
		$key = array_column( $this->rows( "SHOW KEYS FROM `{$set['table']}` WHERE Key_name = 'PRIMARY'" ), 'Column_name' );
		if ( [] === $key ) {
			throw new \RuntimeException( 'A table without a primary key cannot be copied safely.' );
		}
		$order = '`' . implode( '`, `', $key ) . '`';
		foreach ( $this->parts( $set ) as $part ) {
			for ( $offset = 0; ; $offset += self::PAGE ) {
				$rows = $this->rows( "SELECT * FROM `{$set['table']}` WHERE {$part} ORDER BY {$order} LIMIT " . self::PAGE . " OFFSET {$offset} FOR UPDATE" );
				yield from $rows;
				if ( count( $rows ) < self::PAGE ) {
					break;
				}
			}
		}
	}

	/**
	 * Conditions that together name every row of a dataset.
	 *
	 * In a shared table each row is named by its number. Searching by text while locking also locks the
	 * neighbours of what is found, and a shopper whose row is such a neighbour would have to wait.
	 *
	 * @param array{table: string, where: string, key?: string} $set
	 * @return list<string>
	 */
	private function parts( array $set ): array {
		if ( ! isset( $set['key'] ) ) {
			return [ '(' . $set['where'] . ')' ];
		}
		$ids = array_map( intval( ... ), array_column( $this->rows( "SELECT `{$set['key']}` AS id FROM `{$set['table']}` WHERE {$set['where']} ORDER BY `{$set['key']}`" ), 'id' ) );

		return array_map( static fn ( array $some ): string => "`{$set['key']}` IN (" . implode( ', ', $some ) . ") AND ({$set['where']})", array_chunk( $ids, self::PAGE ) );
	}

	private function uses_order_tables(): bool {
		global $wpdb;

		return isset( $this->engines()[ $wpdb->prefix . 'wc_orders' ] )
			&& 'yes' === $this->var( $wpdb->prepare( "SELECT option_value FROM `{$wpdb->options}` WHERE option_name = %s", 'woocommerce_custom_orders_table_enabled' ) );
	}

	/** @return array<string, string> */
	private function engines(): array {
		global $wpdb;

		return $this->engines ??= array_column(
			$this->rows( $wpdb->prepare( 'SELECT TABLE_NAME AS name, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( $wpdb->prefix ) . '%' ) ),
			'engine',
			'name'
		) + [ $this->usermeta() => (string) $this->var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $this->usermeta() ) ) ];
	}

	private function usermeta(): string {
		global $wpdb;

		return $wpdb->usermeta ?? $wpdb->prefix . 'usermeta';
	}

	/** @param list<string> $values */
	private function in( string $column, array $values ): string {
		global $wpdb;

		return $wpdb->prepare( $column . ' IN (' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ')', ...$values );
	}

	/** @param list<string> $prefixes */
	private function starts_with( string $column, array $prefixes ): string {
		global $wpdb;

		return implode( ' OR ', array_map( static fn ( string $prefix ): string => $wpdb->prepare( "{$column} LIKE %s", $wpdb->esc_like( $prefix ) . '%' ), $prefixes ) );
	}

	private function holds_our_keys( string $column ): string {
		global $wpdb;

		// Quoted as PHP stores a key; the last one is our shipping method in WooCommerce's own session data.
		$needles = [ ...array_map( static fn ( string $key ): string => '"' . $key . '"', [ ...CleanStartPolicy::CLEARED_SESSION_KEYS, 'cetech_de' ] ), 'delivery_engine_selected_offer' ];

		return '(' . implode( ' OR ', array_map( static fn ( string $needle ): string => $wpdb->prepare( "{$column} LIKE %s", '%' . $wpdb->esc_like( $needle ) . '%' ), $needles ) ) . ')';
	}

	/** @return list<array<string, mixed>> */
	private function rows( string $sql ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB -- built above from fixed names; values are prepared.
		$rows = $wpdb->get_results( $sql, 'ARRAY_A' );
		$this->assert_no_error();

		return is_array( $rows ) ? $rows : [];
	}

	private function var( string $sql ): ?string {
		global $wpdb;

		// phpcs:ignore WordPress.DB -- as above.
		$value = $wpdb->get_var( $sql );
		$this->assert_no_error();

		return null === $value ? null : (string) $value;
	}

	private function write( string $sql ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB -- as above.
		$changed = $wpdb->query( $sql );
		if ( false === $changed ) {
			throw new \RuntimeException( 'The database refused a change. ' . $wpdb->last_error );
		}

		return (int) $changed;
	}

	private function assert_no_error(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'The database could not be read. ' . $wpdb->last_error );
		}
	}
}
