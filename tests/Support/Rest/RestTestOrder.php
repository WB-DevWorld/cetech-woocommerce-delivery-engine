<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

/**
 * The shared WC_Order stub plus the order currency.
 */
final class RestTestOrder extends \WC_Order {

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct( array $data, private readonly string $currency = 'GHS' ) {
		parent::__construct( $data );
	}

	public function get_currency(): string {
		return $this->currency;
	}
}
