<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

/**
 * The shared WC_Order stub plus the order currency.
 */
final class RestTestOrder extends \WC_Order {

	/** @var array{0: string, 1: string} Shipping and billing town. */
	private array $cities;

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct( array $data, private readonly string $currency = 'GHS' ) {
		$this->cities = [ (string) ( $data['shipping_city'] ?? '' ), (string) ( $data['billing_city'] ?? '' ) ];
		parent::__construct( $data );
	}

	public function get_shipping_city( string $context = 'view' ): string {
		return $this->cities[0];
	}

	public function get_billing_city( string $context = 'view' ): string {
		return $this->cities[1];
	}

	public function get_currency(): string {
		return $this->currency;
	}
}
