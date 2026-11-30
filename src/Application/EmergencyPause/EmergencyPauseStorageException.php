<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

/** The database did not answer; never carries SQL, values or driver text. */
final class EmergencyPauseStorageException extends \RuntimeException {

	public function __construct() {
		parent::__construct( 'Emergency pause storage is unavailable.' );
	}
}
