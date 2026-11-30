<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * A request the read models refuse. It carries a stable machine code only; the REST layer turns it
 * into a translated message at the presentation boundary (DE-API-010).
 */
final class ApiRequestError extends \InvalidArgumentException {

	public const INVALID_CHANGED_SINCE = 'cetech_de_rest_invalid_changed_since';

	public const INVALID_CURSOR = 'cetech_de_rest_invalid_cursor';

	public const INVALID_PAGING = 'cetech_de_rest_invalid_paging';

	public const CODES = [ self::INVALID_CHANGED_SINCE, self::INVALID_CURSOR, self::INVALID_PAGING ];

	public function __construct( public readonly string $error_code ) {
		if ( ! in_array( $error_code, self::CODES, true ) ) {
			throw new \LogicException( 'Unknown API request error code.' );
		}
		parent::__construct( $error_code );
	}
}
