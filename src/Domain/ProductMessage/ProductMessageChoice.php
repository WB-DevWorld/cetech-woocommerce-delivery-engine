<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductMessage;

/** What staff chose on a product or variation. A variation without a choice of its own follows its product. */
final readonly class ProductMessageChoice {

	/** The messages that fit by their conditions. This is also what "nothing chosen" means. */
	public const AUTOMATIC = 'automatic';
	/** Those, and the chosen ones. */
	public const ADD = 'add';
	/** The chosen ones only. */
	public const ONLY = 'only';
	public const NONE = 'none';

	public const MODES = [ self::AUTOMATIC, self::ADD, self::ONLY, self::NONE ];

	/** @param list<string> $ids */
	private function __construct( public string $mode, public array $ids ) {
	}

	/** Null for "nothing chosen here", which is saved as nothing. */
	public static function of( mixed $mode, mixed $ids ): ?self {
		if ( ! is_string( $mode ) || ! in_array( $mode, self::MODES, true ) ) {
			return null;
		}
		$with_ids = in_array( $mode, [ self::ADD, self::ONLY ], true );
		$ids      = $with_ids && is_array( $ids ) ? array_values( array_unique( array_filter( $ids, static fn ( mixed $id ): bool => is_string( $id ) && 1 === preg_match( '/\A[a-z0-9]{8}\z/D', $id ) ) ) ) : [];

		return new self( $mode, $ids );
	}

	public static function from_saved( mixed $saved ): ?self {
		return is_array( $saved ) ? self::of( $saved['mode'] ?? null, $saved['ids'] ?? [] ) : null;
	}

	/** @return array{mode: string, ids: list<string>} */
	public function to_array(): array {
		return [ 'mode' => $this->mode, 'ids' => $this->ids ];
	}

	public function shows( ProductMessage $message, ProductMessageFacts $facts ): bool {
		return match ( $this->mode ) {
			self::NONE  => false,
			self::ONLY  => in_array( $message->id, $this->ids, true ),
			self::ADD   => in_array( $message->id, $this->ids, true ) || $message->fits( $facts ),
			default     => $message->fits( $facts ),
		};
	}
}
