<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Embeds;

/**
 * WooCommerce session double that records every key written.
 */
final class FakeWooSession {

	/** @var array<string, mixed> */
	public array $data = [];

	/** @var list<string> */
	public array $writes = [];

	public bool $has_session = true;

	public int $cookies_set = 0;

	public function get( string $key, mixed $default = null ): mixed {
		return $this->data[ $key ] ?? $default;
	}

	public function set( string $key, mixed $value ): void {
		$this->writes[] = $key;
		$this->data[ $key ] = $value;
	}

	public function has_session(): bool {
		return $this->has_session;
	}

	public function set_customer_session_cookie( bool $set ): void {
		++$this->cookies_set;
		$this->has_session = $set;
	}
}
