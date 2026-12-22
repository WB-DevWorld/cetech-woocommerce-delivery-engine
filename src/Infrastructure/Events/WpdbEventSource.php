<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Events;

use CetechDeliveryEngine\Application\Events\EventSource;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;

/** An existing plugin table with an `id` and a UTC `created_at`, read in id order (SELECT only). */
final class WpdbEventSource implements EventSource {

	use WpdbReads;

	/** @var \Closure(array<string, mixed>): ?DomainEvent */
	private \Closure $map;

	/**
	 * @param callable(array<string, mixed>): ?DomainEvent $map
	 */
	public function __construct( private readonly string $name, private readonly string $table_suffix, callable $map ) {
		$this->map = \Closure::fromCallable( $map );
	}

	public function name(): string {
		return $this->name;
	}

	public function latest_id(): int {
		$table = TableNames::for( $this->table_suffix );

		return (int) ( $this->rows( "SELECT COALESCE(MAX(`id`), 0) AS `latest` FROM `{$table}`" )[0]['latest'] ?? 0 );
	}

	public function rows_after( int $after_id, int $limit ): array {
		$table = TableNames::for( $this->table_suffix );

		return $this->rows( "SELECT * FROM `{$table}` WHERE `id` > %d ORDER BY `id` ASC LIMIT %d", $after_id, $limit );
	}

	public function event( array $row ): ?DomainEvent {
		return ( $this->map )( $row );
	}
}
