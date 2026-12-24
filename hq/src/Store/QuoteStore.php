<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Store;

interface QuoteStore {

	/**
	 * @param array{channel: string, quote: array<string, mixed>, request: array<string, mixed>} $entry
	 */
	public function save( string $quote_id, array $entry ): void;

	/**
	 * @return array{channel: string, quote: array<string, mixed>, request: array<string, mixed>}|null
	 */
	public function find( string $quote_id ): ?array;
}
