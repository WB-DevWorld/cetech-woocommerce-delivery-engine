<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Contract;

/** The same data always gives the same text, whatever order its keys came in. */
final class CanonicalJson {

	/**
	 * @param array<mixed> $data
	 */
	public static function encode( array $data ): string {
		return json_encode( self::sorted( $data ), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return array<mixed>
	 */
	private static function sorted( array $data ): array {
		if ( ! array_is_list( $data ) ) {
			ksort( $data, SORT_STRING );
		}

		return array_map( static fn ( mixed $value ): mixed => is_array( $value ) ? self::sorted( $value ) : $value, $data );
	}
}
