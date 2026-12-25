<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Rider;

/** Someone who delivers for the shop. A rider has no WordPress account, only a link. */
final class Rider {

	public const NAME_MAX  = 100;
	public const PHONE_MAX = 40;

	/**
	 * @param int                     $link_version    Goes up with every new or stopped link, which ends the earlier one.
	 * @param \DateTimeImmutable|null $link_expires_at Null while the rider has no link.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $name,
		public readonly string $phone,
		public readonly bool $active,
		public readonly int $link_version,
		public readonly ?\DateTimeImmutable $link_expires_at
	) {
	}

	public function has_link( \DateTimeImmutable $now ): bool {
		return $this->active && null !== $this->link_expires_at && $this->link_expires_at > $now;
	}
}
