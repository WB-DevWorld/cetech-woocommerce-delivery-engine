<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Api;

/** One system that may call HQ, with the channels it may speak for. */
final class Client {

	public const SHOP = 'shop';

	public const BRIDGE = 'bridge';

	/**
	 * @param list<string> $channels
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $role,
		public readonly array $channels,
		#[\SensitiveParameter] public readonly string $signing_secret
	) {
		if ( ! in_array( $role, [ self::SHOP, self::BRIDGE ], true ) ) {
			throw new \InvalidArgumentException( 'A client is a shop or a bridge.' );
		}
		if ( strlen( $signing_secret ) < 32 ) {
			throw new \InvalidArgumentException( 'A signing secret has at least 32 characters.' );
		}
	}

	public function may_use( string $channel ): bool {
		return in_array( $channel, $this->channels, true );
	}

	/** @return array<string, mixed> Never the secret. */
	public function __debugInfo(): array {
		return [ 'id' => $this->id, 'role' => $this->role, 'channels' => $this->channels ];
	}
}
