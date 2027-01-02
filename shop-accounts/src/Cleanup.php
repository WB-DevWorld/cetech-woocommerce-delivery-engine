<?php

declare(strict_types=1);

namespace CetechShopAccounts;

/** The daily round. It takes the place of WooCommerce's own deletion, which neither warns nor looks at orders. */
final class Cleanup {

	public const WARNING = '_cetech_account_warning';

	private const ROLES_FILTER = 'woocommerce_delete_inactive_account_roles';

	/** Emails, and deletions, in one round. The rest follows the next day. */
	private const LIMIT = 200;

	public static function hooks(): void {
		add_filter( self::ROLES_FILTER, [ self::class, 'nobody' ], PHP_INT_MAX );
		// The daily event of WooCommerce's own clean-up.
		add_action( 'woocommerce_cleanup_personal_data', static function (): void { self::run(); } );
	}

	/**
	 * Answers WooCommerce's own clean-up with a role that nobody has. An empty list would mean everybody.
	 *
	 * @return string[]
	 */
	public static function nobody(): array {
		return [ 'cetech_shop_accounts_decides' ];
	}

	/** @return string[] The roles that WooCommerce would clean up, with other plugins' changes. */
	public static function roles(): array {
		remove_filter( self::ROLES_FILTER, [ self::class, 'nobody' ], PHP_INT_MAX );
		$roles = (array) apply_filters( self::ROLES_FILTER, [ 'Customer', 'Subscriber' ] );
		add_filter( self::ROLES_FILTER, [ self::class, 'nobody' ], PHP_INT_MAX );
		return array_values( array_filter( $roles, 'is_string' ) );
	}

	/** @return array{warned: int, deleted: int, open: int, waiting: int, not_sent: int} */
	public static function run( bool $only_count = false ): array {
		$counts = [ 'warned' => 0, 'deleted' => 0, 'open' => 0, 'waiting' => 0, 'not_sent' => 0 ];
		$period = Accounts::period();
		$roles  = self::roles();
		if ( null === $period || [] === $roles ) {
			return $counts;
		}
		$now   = time();
		$users = get_users(
			[
				'fields'       => 'ID',
				'role__in'     => $roles,
				'orderby'      => 'ID',
				'meta_key'     => 'wc_last_active', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'   => (string) ( strtotime( "-{$period['number']} {$period['unit']}", $now ) + ( Rule::WARN_DAYS + 3 ) * DAY_IN_SECONDS ), // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_compare' => '<',
				'meta_type'    => 'NUMERIC',
			]
		);
		foreach ( array_map( 'intval', $users ) as $user_id ) {
			// Read again: the customer may have come back while this round was running.
			clean_user_cache( $user_id );
			wp_cache_delete( $user_id, 'user_meta' );
			$user = get_userdata( $user_id );
			if ( ! $user || ! Accounts::follows_rule( $user ) ) {
				continue;
			}
			$last    = (int) get_user_meta( $user_id, 'wc_last_active', true );
			$warning = get_user_meta( $user_id, self::WARNING, true );
			$due     = Rule::due( $last, $period['number'], $period['unit'] );
			$action  = Rule::action( $last, $due, is_array( $warning ) ? $warning : [], $now );
			if ( 'keep' === $action ) {
				continue;
			}
			if ( 'wait' === $action ) {
				++$counts['waiting'];
				continue;
			}
			if ( Accounts::has_open_business( $user_id ) ) {
				// The date in an earlier email is over. When all is finished, a new warning starts.
				if ( ! $only_count ) {
					delete_user_meta( $user_id, self::WARNING );
				}
				++$counts['open'];
				continue;
			}
			if ( 'warn' === $action ) {
				if ( $counts['warned'] + $counts['not_sent'] < self::LIMIT ) {
					++$counts[ $only_count || self::warn( $user, $last, Rule::deletion_day( $due, $now ) ) ? 'warned' : 'not_sent' ];
				}
				continue;
			}
			if ( $counts['deleted'] < self::LIMIT ) {
				if ( ! $only_count ) {
					self::delete( $user_id );
				}
				++$counts['deleted'];
			}
		}
		if ( ! $only_count && array_sum( $counts ) > 0 ) {
			wc_get_logger()->info( 'Unused accounts: ' . wp_json_encode( $counts ), [ 'source' => 'cetech-shop-accounts' ] );
		}
		return $counts;
	}

	/** Without an email that went out there is no warning, and so no deletion. */
	private static function warn( \WP_User $user, int $last_used, int $delete_on ): bool {
		$email = WC()->mailer()->get_emails()[ WarningEmail::KEY ] ?? null;
		if ( ! $email instanceof WarningEmail || ! $email->trigger( $user, $delete_on ) ) {
			return false;
		}
		update_user_meta( $user->ID, self::WARNING, [ 'last_used' => $last_used, 'delete_on' => $delete_on ] );
		return true;
	}

	private static function delete( int $user_id ): void {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		// 0, as WooCommerce does: what the person wrote, such as reviews, stays without an author.
		wp_delete_user( $user_id, 0 );
	}
}
