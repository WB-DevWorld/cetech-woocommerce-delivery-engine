<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Store;

/** Places and product facts that ERPNext and the PIM own. HQ keeps the last whole set of each kind. */
interface MasterStore {

	/**
	 * @return array{source: string, generated_at: string, items: array<string, array<string, mixed>>}|null Items by key.
	 */
	public function whole_set( string $kind ): ?array;

	/**
	 * Replace one whole set in a single step: a reader sees the old set or the new one, never a mix.
	 *
	 * @param array{source: string, generated_at: string, items: array<string, array<string, mixed>>} $set
	 */
	public function replace( string $kind, array $set ): void;

	/**
	 * @return array<string, mixed>|null
	 */
	public function item( string $kind, string $key ): ?array;
}
