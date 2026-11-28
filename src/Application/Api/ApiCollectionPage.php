<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * One page of a read-only collection: the public items, the paging totals the REST layer turns
 * into `X-WP-Total` and `X-WP-TotalPages`, and an optional keyset cursor for the next page.
 */
final class ApiCollectionPage {

	/**
	 * @param list<array<string, mixed>> $items
	 */
	public function __construct(
		public readonly array $items,
		public readonly int $total,
		public readonly int $page,
		public readonly int $per_page,
		public readonly ?string $next_cursor = null
	) {
		if ( $total < 0 || $page < 1 || $per_page < 1 ) {
			throw new \InvalidArgumentException( 'Paging values must be positive.' );
		}
	}

	public function total_pages(): int {
		return (int) ceil( $this->total / $this->per_page );
	}
}
