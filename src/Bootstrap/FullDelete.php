<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap;

/**
 * Deletes everything the Delivery Engine saved, when WordPress deletes the plugin.
 *
 * Off unless an administrator confirmed it in Settings during the last 24 hours. It is separate from the
 * checkbox that removes only temporary data and permissions, so a shop that ticked that one loses nothing.
 * WooCommerce orders are never touched, nor the delivery details saved on them.
 *
 * WordPress runs this without the plugin loaded: only this file and DataLifecycleManifest are available.
 */
final class FullDelete {

	public const OPTION = DataLifecycleManifest::FULL_DELETE_REQUEST;

	/** Typed by the administrator. The same in every language. */
	public const PHRASE = 'DELETE ALL DATA';

	public const VALID_SECONDS = 86400;

	private const FORMAT = 1;

	/** Runs in WP-Cron, so it is not in the manifest's list of Action Scheduler jobs. */
	private const ATTENTION_HOOK = 'cetech_de_refresh_attention_snapshot';

	/** The same, for the start and end of product messages. */
	private const MESSAGES_HOOK = 'cetech_de_product_messages_turn';

	/** Which messages staff chose on a product. It is product data, not part of an order. */
	private const PRODUCT_META = '_cetech_de_product_message_choice';

	/** On a network, one site must not decide over the data of the others. */
	public static function supported(): bool {
		return ! ( function_exists( 'is_multisite' ) && is_multisite() );
	}

	public static function request( int $user_id ): bool {
		if ( ! self::supported() || $user_id < 1 ) {
			return false;
		}
		update_option( self::OPTION, [ 'format' => self::FORMAT, 'requested_at' => time(), 'user_id' => $user_id ], false );

		return null !== self::expires_at();
	}

	public static function cancel(): bool {
		delete_option( self::OPTION );

		return null === self::expires_at();
	}

	/** When the confirmed request runs out, or null when there is none that counts. */
	public static function expires_at(): ?int {
		$request = get_option( self::OPTION, null );
		if ( ! self::supported() || ! is_array( $request ) || self::FORMAT !== ( $request['format'] ?? null )
			|| ! is_int( $request['requested_at'] ?? null ) || ! is_int( $request['user_id'] ?? null ) || $request['user_id'] < 1 ) {
			return null;
		}
		$age = time() - $request['requested_at'];

		return $age >= 0 && $age < self::VALID_SECONDS ? $request['requested_at'] + self::VALID_SECONDS : null;
	}

	/**
	 * @return bool True when a confirmed request was found and carried out in full.
	 */
	public static function run(): bool {
		if ( null === self::expires_at() ) {
			return false;
		}
		self::stop_background_work();
		// First, and all together: if the database refuses, the settings must not go either.
		if ( ! self::drop_tables() ) {
			self::report( 'the database tables could not be deleted, so nothing was deleted' );

			return false;
		}
		$failed = [];
		foreach ( [
			'files'               => self::delete_files( ... ),
			'settings of users'   => self::delete_user_settings( ... ),
			'settings of products' => self::delete_product_settings( ... ),
			'permissions of roles' => self::remove_permissions( ... ),
			'settings'            => self::delete_options( ... ),
		] as $what => $step ) {
			try {
				if ( ! $step() ) {
					$failed[] = $what;
				}
			} catch ( \Throwable ) {
				$failed[] = $what;
			}
		}
		if ( [] !== $failed ) {
			self::report( 'could not delete all ' . implode( ', ', $failed ) );
		}

		return [] === $failed;
	}

	private static function stop_background_work(): void {
		$hooks = [ self::ATTENTION_HOOK, self::MESSAGES_HOOK ];
		foreach ( DataLifecycleManifest::definitions() as $entry ) {
			if ( null !== $entry['owned_hook'] ) {
				$hooks[] = $entry['owned_hook'];
			}
		}
		foreach ( array_unique( $hooks ) as $hook ) {
			try {
				if ( function_exists( 'wp_unschedule_hook' ) ) {
					wp_unschedule_hook( $hook );
				}
				if ( function_exists( 'as_unschedule_all_actions' ) ) {
					as_unschedule_all_actions( $hook );
				}
			} catch ( \Throwable ) {
				// A job that is left does nothing once the plugin is gone.
				continue;
			}
		}
	}

	private static function drop_tables(): bool {
		global $wpdb;

		$tables = array_map(
			static fn ( string $suffix ): string => '`' . $wpdb->prefix . 'delivery_engine_' . $suffix . '`',
			DataLifecycleManifest::DOMAIN_TABLE_SUFFIXES
		);

		// phpcs:ignore WordPress.DB.PreparedSQL -- fixed names and WordPress's own prefix.
		return false !== $wpdb->query( 'DROP TABLE IF EXISTS ' . implode( ', ', $tables ) );
	}

	/** Downloaded location files and the copies a clean start made. */
	private static function delete_files(): bool {
		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : [];
		$base    = is_array( $uploads ) && empty( $uploads['error'] ) ? (string) ( $uploads['basedir'] ?? '' ) : '';

		return '' !== $base && self::delete_path( $base . '/cetech-delivery-engine' );
	}

	private static function delete_path( string $path ): bool {
		// A link is taken away; what it points to is not ours.
		if ( is_link( $path ) || is_file( $path ) ) {
			return @unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		if ( ! is_dir( $path ) ) {
			return true;
		}
		$done = true;
		foreach ( scandir( $path ) ?: [] as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				$done = self::delete_path( $path . '/' . $name ) && $done;
			}
		}

		return $done && @rmdir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
	}

	private static function delete_user_settings(): bool {
		global $wpdb;

		$table = $wpdb->usermeta ?? $wpdb->prefix . 'usermeta';
		$keys  = self::quoted( DataLifecycleManifest::USER_KEYS );
		// phpcs:disable WordPress.DB.PreparedSQL -- fixed names only.
		$users = $wpdb->get_col( "SELECT DISTINCT user_id FROM `{$table}` WHERE meta_key IN ({$keys})" );
		$done  = false !== $wpdb->query( "DELETE FROM `{$table}` WHERE meta_key IN ({$keys})" );
		// phpcs:enable
		foreach ( $users as $user ) {
			wp_cache_delete( (int) $user, 'user_meta' );
		}

		return $done;
	}

	private static function delete_product_settings(): bool {
		delete_post_meta_by_key( self::PRODUCT_META );

		return true;
	}

	private static function remove_permissions(): bool {
		foreach ( array_keys( wp_roles()->roles ) as $slug ) {
			$role = get_role( (string) $slug );
			foreach ( DataLifecycleManifest::CAPABILITIES as $capability ) {
				if ( null !== $role && $role->has_cap( $capability ) ) {
					$role->remove_cap( $capability );
				}
			}
		}

		return true;
	}

	/** By prefix, so that rows of API requests and temporary rows go as well. The request itself is one of them. */
	private static function delete_options(): bool {
		global $wpdb;

		$where = [];
		foreach ( [ 'cetech_de_', '_transient_cetech_de_', '_transient_timeout_cetech_de_' ] as $prefix ) {
			$where[] = 'LEFT(option_name, ' . strlen( $prefix ) . ") = '{$prefix}'";
		}
		$where = implode( ' OR ', $where );
		// phpcs:disable WordPress.DB.PreparedSQL -- fixed names only.
		$names = $wpdb->get_col( "SELECT option_name FROM `{$wpdb->options}` WHERE {$where}" );
		$done  = false !== $wpdb->query( "DELETE FROM `{$wpdb->options}` WHERE {$where}" );
		// phpcs:enable
		foreach ( [ ...$names, 'alloptions', 'notoptions' ] as $name ) {
			wp_cache_delete( (string) $name, 'options' );
		}

		return $done;
	}

	/** @param list<string> $names Fixed names of our own. */
	private static function quoted( array $names ): string {
		return "'" . implode( "', '", $names ) . "'";
	}

	private static function report( string $problem ): void {
		error_log( 'CETECH Delivery Engine, delete all data: ' . $problem . '.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
