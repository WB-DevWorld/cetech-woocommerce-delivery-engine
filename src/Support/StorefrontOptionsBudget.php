<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

/**
 * One request budget per client address for the product page's two delivery option endpoints. Each
 * answer reads delivery rules and prices, so one address must not be able to ask without end.
 */
final class StorefrontOptionsBudget {

	/** Transient prefix (registered in DataLifecycleManifest). */
	public const PREFIX = 'cetech_de_opt_rl_';

	/** Answers per address and minute. Mobile networks put many shoppers behind one address. */
	public const PER_MINUTE = 300;

	/** Ends the request with 429 when the address is over its budget. */
	public static function enforce(): void {
		/**
		 * Raise it on a shop whose proxy hides the shoppers' addresses: all of them then share one budget.
		 *
		 * @param int $per_minute Answers per address and minute.
		 */
		$per_minute = max( 1, (int) apply_filters( 'cetech_de_storefront_options_per_minute', self::PER_MINUTE ) );
		$client     = is_string( $_SERVER['REMOTE_ADDR'] ?? null ) ? $_SERVER['REMOTE_ADDR'] : '0';
		if ( ! ( new ClientRequestBudget( self::PREFIX, $per_minute ) )->allow( $client ) ) {
			wp_send_json_error( [ 'message' => __( 'Please wait and try again.', 'cetech-woocommerce-delivery-engine' ) ], 429 );
		}
	}
}
