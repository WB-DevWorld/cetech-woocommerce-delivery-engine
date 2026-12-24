<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Store;

use CetechDeliveryHq\Api\Client;

interface ClientStore {

	/** @param string $key_hash SHA-256 of the client's key, in hexadecimal. The key itself is never kept. */
	public function find_by_key_hash( string $key_hash ): ?Client;
}
