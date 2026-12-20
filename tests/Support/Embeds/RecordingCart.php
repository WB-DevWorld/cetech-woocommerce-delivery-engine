<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Embeds;

/**
 * A cart that fails the test if anything touches it.
 */
final class RecordingCart {

	/** @var array<string, array<string, mixed>> */
	public array $cart_contents = [];

	/** @var list<string> */
	public array $calls = [];

	public function __call( string $name, array $arguments ): mixed {
		$this->calls[] = $name;

		return null;
	}

	public function __set( string $name, mixed $value ): void {
		$this->calls[] = 'set:' . $name;
	}
}
