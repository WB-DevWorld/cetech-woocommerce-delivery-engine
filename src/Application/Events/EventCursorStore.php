<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

/** The last row of each source log that is certainly behind us. */
interface EventCursorStore {

	/** Null when the source has never been read. */
	public function get( string $source ): ?int;

	public function set( string $source, int $id ): void;
}
