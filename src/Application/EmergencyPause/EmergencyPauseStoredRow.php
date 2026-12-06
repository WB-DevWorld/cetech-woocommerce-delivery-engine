<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

/** The option row exactly as the database returned it. */
final readonly class EmergencyPauseStoredRow {

	public function __construct(
		public int $option_id,
		public string $value
	) {
		if ( $option_id < 1 ) {
			throw new EmergencyPauseStorageException();
		}
	}
}
