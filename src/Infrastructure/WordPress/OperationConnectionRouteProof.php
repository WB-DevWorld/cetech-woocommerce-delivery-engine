<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\WordPress;

/**
 * Proves that a `$wpdb` replaced by a db.php drop-in reaches the same server and database as the
 * operation connection.
 *
 * The operation connection takes an advisory lock under a random name and `$wpdb` is asked who
 * holds it. Advisory locks belong to one server instance, so only that server can answer with the
 * operation connection's id. A replica, another server or a cached result cannot. Nothing is
 * written and no table lock is taken.
 */
final class OperationConnectionRouteProof {

	public static function same_database( OperationConnectionTransport $transport, object $wpdb ): bool {
		$options = $wpdb->options ?? null;
		if ( ! is_string( $options ) || 1 !== preg_match( '/\A[a-zA-Z0-9_]{1,64}\z/D', $options ) || ! method_exists( $wpdb, 'get_row' ) ) {
			return false;
		}
		$name = 'cetech_de_route_' . bin2hex( random_bytes( 16 ) );
		$held = $transport->execute( "SELECT GET_LOCK('{$name}',0) AS held, DATABASE() AS database_name" );
		$owner = $held->rows[0] ?? null;
		if ( ! $held->acknowledged || ! is_array( $owner ) || '1' !== (string) ( $owner['held'] ?? '' ) || ! is_string( $owner['database_name'] ?? null ) ) {
			return false;
		}
		$suppressed = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
		try {
			// Routing drop-ins choose a server by table name, so the question names the options table.
			$seen = $wpdb->get_row( "SELECT IS_USED_LOCK('{$name}') AS holder, DATABASE() AS database_name FROM `{$options}` LIMIT 1", 'ARRAY_A' );
		} finally {
			if ( null !== $suppressed ) {
				$wpdb->suppress_errors( $suppressed );
			}
			$released = $transport->execute( "SELECT RELEASE_LOCK('{$name}') AS released" );
		}
		return $released->acknowledged && is_array( $seen )
			&& $transport->connection_id() > 0
			&& (string) $transport->connection_id() === (string) ( $seen['holder'] ?? '' )
			&& $owner['database_name'] === ( $seen['database_name'] ?? null );
	}
}
