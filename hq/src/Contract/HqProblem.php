<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Contract;

/**
 * A refused request, in the contract's words. HqApi turns it into `application/problem+json`.
 */
final class HqProblem extends \RuntimeException {

	/** Stable code => HTTP status. Clients key on the code. */
	public const CODES = [
		'unauthorised'      => 401,
		'forbidden_channel' => 403,
		'forbidden_call'    => 403,
		'bad_signature'     => 401,
		'stale_timestamp'   => 401,
		'invalid_request'   => 422,
		'unknown_channel'   => 404,
		'unknown_product'   => 404,
		'quote_unknown'     => 404,
		'record_unknown'    => 404,
		'not_found'         => 404,
		'already_confirmed' => 409,
		'stale_masters'     => 409,
		'rate_limited'      => 429,
		'hq_paused'         => 503,
		'internal'          => 500,
	];

	/**
	 * @param string|null $field The field that was refused, when it is one field.
	 * @param string      $fault What was wrong with it: unknown_field, unknown_value or invalid_value.
	 */
	public function __construct( public readonly string $problem_code, string $detail = '', public readonly ?string $field = null, public readonly string $fault = 'invalid_value' ) {
		if ( ! isset( self::CODES[ $problem_code ] ) ) {
			throw new \LogicException( 'Unknown problem code: ' . $problem_code );
		}
		parent::__construct( $detail );
	}

	public static function invalid( string $detail, ?string $field = null, string $fault = 'invalid_value' ): self {
		return new self( 'invalid_request', $detail, $field, $fault );
	}

	public function status(): int {
		return self::CODES[ $this->problem_code ];
	}

	/**
	 * @return array{type: string, title: string, status: int, detail: string, code: string}
	 */
	public function to_array(): array {
		return [
			'type'   => 'about:blank',
			'title'  => str_replace( 'Hq ', 'HQ ', ucfirst( str_replace( '_', ' ', $this->problem_code ) ) ),
			'status' => $this->status(),
			'detail' => $this->getMessage(),
			'code'   => $this->problem_code,
		];
	}
}
