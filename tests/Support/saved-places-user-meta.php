<?php

declare(strict_types=1);

/** WordPress's user meta as the saved places use it. The general stub gives back only the first row of a list. */

namespace CetechDeliveryEngine\Application\SavedPlaces {
	function get_user_meta( int $user_id, string $key, bool $single ): mixed {
		return $GLOBALS['cetech_de_test_saved_places'][ $user_id ][ $key ] ?? ( $single ? '' : [] );
	}

	function update_user_meta( int $user_id, string $key, mixed $value ): bool {
		// WordPress strips one level of slashes.
		$GLOBALS['cetech_de_test_saved_places'][ $user_id ][ $key ] = map_slashes( $value, 'stripslashes' );

		return true;
	}

	function delete_user_meta( int $user_id, string $key ): bool {
		unset( $GLOBALS['cetech_de_test_saved_places'][ $user_id ][ $key ] );

		return true;
	}

	function wp_slash( mixed $value ): mixed {
		return map_slashes( $value, 'addslashes' );
	}

	function wp_generate_uuid4(): string {
		return 'id-' . ( $GLOBALS['cetech_de_test_saved_place_number'] = ( $GLOBALS['cetech_de_test_saved_place_number'] ?? 0 ) + 1 );
	}

	function map_slashes( mixed $value, string $how ): mixed {
		return is_array( $value ) ? array_map( static fn ( mixed $part ): mixed => map_slashes( $part, $how ), $value ) : ( is_string( $value ) ? $how( $value ) : $value );
	}
}

namespace CetechDeliveryEngine\Presentation\SavedPlaces {
	function metadata_exists( string $type, int $user_id, string $key ): bool {
		return 'user' === $type && isset( $GLOBALS['cetech_de_test_saved_places'][ $user_id ][ $key ] );
	}

	function delete_user_meta( int $user_id, string $key ): bool {
		return \CetechDeliveryEngine\Application\SavedPlaces\delete_user_meta( $user_id, $key );
	}

	function get_user_by( string $field, string $value ): object|false {
		return 'email' === $field && 'ama@example.com' === $value ? (object) [ 'ID' => 5 ] : false;
	}
}
