<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest;

/**
 * One correlation id per REST request (DE-API-006).
 *
 * A caller's `X-Request-ID` is kept when it is a safe token (8 to 128 characters of letters, digits
 * and `._:-`, starting with a letter or digit); anything else is replaced by a fresh UUID v4. The
 * id is echoed in the `X-Request-ID` response header and in `data.request_id` of every error.
 */
final class RequestIds {

	public const HEADER = 'X-Request-ID';

	private const SAFE = '/\A[A-Za-z0-9][A-Za-z0-9._:\-]{7,127}\z/';

	/** @var \WeakMap<object, string> */
	private \WeakMap $ids;

	/** @var \Closure(): string */
	private \Closure $generator;

	/**
	 * @param (callable(): string)|null $generator Test seam; production generates a UUID v4.
	 */
	public function __construct( ?callable $generator = null ) {
		$this->ids       = new \WeakMap();
		$this->generator = null === $generator ? self::uuid4( ... ) : \Closure::fromCallable( $generator );
	}

	public function for_request( object $request ): string {
		if ( isset( $this->ids[ $request ] ) ) {
			return $this->ids[ $request ];
		}
		$incoming = method_exists( $request, 'get_header' ) ? $request->get_header( 'x_request_id' ) : null;
		$id       = is_string( $incoming ) && self::is_safe( $incoming ) ? $incoming : ( $this->generator )();
		$this->ids[ $request ] = $id;

		return $id;
	}

	public static function is_safe( string $value ): bool {
		return 1 === preg_match( self::SAFE, $value );
	}

	public static function uuid4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );

		return vsprintf( '%s%s-%s-%s-%s-%s%s%s', str_split( bin2hex( $bytes ), 4 ) );
	}
}
