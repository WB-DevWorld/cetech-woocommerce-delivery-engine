<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Rest;

/**
 * The shared WC_Order_Item_Shipping stub plus the line id, title and tax that the REST block reads.
 */
final class RestTestShippingItem extends \WC_Order_Item_Shipping {

	/**
	 * @param array<string, mixed> $meta
	 */
	public function __construct(
		private readonly int $line_id,
		private readonly string $title,
		string $total,
		private readonly string $tax = '0',
		string $method_id = 'delivery_engine_selected_offer',
		array $meta = []
	) {
		parent::__construct(
			[
				'total'     => $total,
				'method_id' => $method_id,
				'meta'      => $meta,
			]
		);
	}

	public function get_id(): int {
		return $this->line_id;
	}

	public function get_name(): string {
		return $this->title;
	}

	public function get_total_tax(): string {
		return $this->tax;
	}
}
