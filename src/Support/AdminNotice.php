<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

/**
 * Immutable admin notice definition.
 */
final class AdminNotice {

	/** @param string|\Closure(): string $message A function when the notice is made before init, because WordPress has no translations yet at that point. */
	public function __construct(
		private string $type,
		private string|\Closure $message,
		private string $id,
		private bool $dismissible = true
	) {
	}

	public function type(): string {
		return $this->type;
	}

	public function message(): string {
		return $this->message instanceof \Closure ? ( $this->message )() : $this->message;
	}

	public function id(): string {
		return $this->id;
	}

	public function is_dismissible(): bool {
		return $this->dismissible;
	}
}
