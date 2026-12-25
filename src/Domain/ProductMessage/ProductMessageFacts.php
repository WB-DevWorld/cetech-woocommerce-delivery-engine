<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductMessage;

/** What the shop knows about a product. Each answer is looked up only when a message asks for it, and once. */
final class ProductMessageFacts {

	/** @var list<int>|null */
	private ?array $categories = null;
	private ?string $stock = null;
	/** @var list<string>|null */
	private ?array $types = null;

	/**
	 * @param \Closure(): list<int>    $read_categories With every parent category.
	 * @param \Closure(): string       $read_stock      One of ProductMessage::STOCK.
	 * @param \Closure(): list<string> $read_types      The availability types the delivery settings give this product.
	 */
	public function __construct( private \Closure $read_categories, private \Closure $read_stock, private \Closure $read_types ) {
	}

	/** @return list<int> */
	public function categories(): array {
		return $this->categories ??= ( $this->read_categories )();
	}

	public function stock(): string {
		return $this->stock ??= ( $this->read_stock )();
	}

	/** @return list<string> */
	public function types(): array {
		return $this->types ??= ( $this->read_types )();
	}
}
