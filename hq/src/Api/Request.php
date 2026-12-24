<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Api;

final class Request {

	/** @var array<string, string> */
	public readonly array $headers;

	/**
	 * @param string                $path    From the HQ base address on, percent-encoded, such as `/quotes`.
	 * @param array<string, string> $query
	 * @param array<string, string> $headers
	 */
	public function __construct(
		public readonly string $method,
		public readonly string $path,
		public readonly array $query = [],
		array $headers = [],
		public readonly string $body = ''
	) {
		$this->headers = array_change_key_case( $headers, CASE_LOWER );
	}

	public function header( string $name ): string {
		return trim( $this->headers[ strtolower( $name ) ] ?? '' );
	}
}
