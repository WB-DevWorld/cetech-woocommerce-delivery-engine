<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * Where a guided promise rule applies: the whole site, or one Delivery Option.
 *
 * A Delivery Option rule is more specific than the site-wide rule for orders that use that option.
 * How the engine stores either scope is the gateway's concern (lane L2a), not the screen's.
 */
final readonly class PromiseRuleScope {

	public const SITE            = 'site';
	public const DELIVERY_OPTION = 'delivery_option';

	private function __construct(
		public string $kind,
		public int $delivery_option_id
	) {
	}

	public static function site(): self {
		return new self( self::SITE, 0 );
	}

	public static function delivery_option( int $delivery_option_id ): self {
		if ( $delivery_option_id < 1 ) {
			throw new \InvalidArgumentException( 'A Delivery Option scope needs a positive id.' );
		}

		return new self( self::DELIVERY_OPTION, $delivery_option_id );
	}

	public function is_site(): bool {
		return self::SITE === $this->kind;
	}

	/** Stable printable key, for example `site` or `delivery_option:12`. */
	public function key(): string {
		return $this->is_site() ? self::SITE : self::DELIVERY_OPTION . ':' . $this->delivery_option_id;
	}

	public static function from_key( string $key ): self {
		if ( self::SITE === $key ) {
			return self::site();
		}
		if ( 1 === preg_match( '/\Adelivery_option:([1-9][0-9]{0,18})\z/D', $key, $match ) ) {
			return self::delivery_option( (int) $match[1] );
		}

		throw new \InvalidArgumentException( 'Unknown promise rule scope.' );
	}

	public function equals( self $other ): bool {
		return $this->kind === $other->kind && $this->delivery_option_id === $other->delivery_option_id;
	}
}
