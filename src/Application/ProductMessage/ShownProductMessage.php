<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;

/** A message in the words the shopper reads. */
final readonly class ShownProductMessage {

	/** @param int|null $ends_at Unix time from which it is no longer true or no longer shown. */
	public function __construct(
		public ProductMessage $message,
		public string $text,
		public string $wait_text,
		public ?int $ends_at
	) {
	}

	public function line(): string {
		return ProductMessageTexts::line( $this->text, $this->wait_text );
	}
}
