<?php

declare(strict_types=1);

use CetechDeliveryEngine\Core\Versioning\VerifiableMigrationInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\ConfigurationTables;
use CetechDeliveryEngine\Infrastructure\Persistence\RiderSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/**
 * Schema 15: riders, and the deliveries and cash each of them has.
 *
 * Creates two new empty tables only. It changes no existing table, row or option.
 */
return new class implements VerifiableMigrationInterface {

	public function get_id(): string {
		return RiderSchema::MIGRATION_ID;
	}

	public function get_version(): string {
		return RiderSchema::VERSION;
	}

	public function up(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		foreach ( RiderSchema::create_table_statements( $wpdb->get_charset_collate(), $wpdb->prefix . TableNames::PREFIX ) as $sql ) {
			dbDelta( $sql );
		}
	}

	public function verify(): void {
		global $wpdb;

		foreach ( RiderSchema::SUFFIXES as $suffix ) {
			if ( ! ConfigurationTables::exists( $suffix ) ) {
				throw new RuntimeException( sprintf( 'Schema v15 verification failed: missing table suffix %s', $suffix ) );
			}
			$table = TableNames::for( $suffix );
			foreach ( [ 'FULL COLUMNS' => [ 'Field', RiderSchema::COLUMNS[ $suffix ] ], 'INDEX' => [ 'Key_name', RiderSchema::INDEXES[ $suffix ] ] ] as $kind => [ $field, $expected ] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$rows    = $wpdb->get_results( "SHOW {$kind} FROM `{$table}`", ARRAY_A );
				$missing = array_diff( $expected, array_column( is_array( $rows ) ? $rows : [], $field ) );
				if ( [] !== $missing ) {
					throw new RuntimeException( sprintf( 'Schema v15 verification failed: %s is missing %s.', $suffix, implode( ', ', $missing ) ) );
				}
			}
		}
	}
};
