<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Embeds;

use WC_Product;

/**
 * A WooCommerce product with a status and descriptions.
 */
final class EmbedTestProduct extends WC_Product {

	/**
	 * @param array<string, mixed> $data
	 */
	public function __construct( array $data, private string $status, private string $description = '', private string $short = '' ) {
		parent::__construct( $data );
	}

	public function get_status(): string {
		return $this->status;
	}

	public function get_description(): string {
		return $this->description;
	}

	public function get_short_description(): string {
		return $this->short;
	}
}
