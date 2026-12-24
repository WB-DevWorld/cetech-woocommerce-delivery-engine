<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * The outcome of one gateway operation. The screen reports success only for `accepted`.
 *
 * - accepted:    the server accepted the change or answered the read; `value` holds the answer.
 * - invalid:     the server refused the entries; `field_errors` maps form field names to reasons.
 * - conflict:    the rule changed after it was opened (compare-and-swap); `latest` is the newer version.
 * - refused:     permission or another server rule refused it; nothing changed.
 * - unavailable: the operation is not available yet on this site; nothing changed.
 * - unconfirmed: the server did not confirm the outcome; staff must check the version list.
 */
final readonly class PromiseRulesResult {

	public const ACCEPTED    = 'accepted';
	public const INVALID     = 'invalid';
	public const CONFLICT    = 'conflict';
	public const REFUSED     = 'refused';
	public const UNAVAILABLE = 'unavailable';
	public const UNCONFIRMED = 'unconfirmed';

	/**
	 * @param array<string, string> $field_errors
	 */
	private function __construct(
		public string $state,
		public mixed $value = null,
		public array $field_errors = [],
		public ?PromiseRuleVersionSummary $latest = null
	) {
	}

	public static function accepted( mixed $value = null ): self {
		return new self( self::ACCEPTED, $value );
	}

	/**
	 * @param array<string, string> $field_errors Form field name => staff-facing reason.
	 */
	public static function invalid( array $field_errors ): self {
		$clean = [];
		foreach ( $field_errors as $field => $message ) {
			if ( is_string( $field ) && is_string( $message ) && '' !== $message ) {
				$clean[ $field ] = $message;
			}
		}

		return new self( self::INVALID, null, $clean );
	}

	public static function conflict( ?PromiseRuleVersionSummary $latest = null ): self {
		return new self( self::CONFLICT, null, [], $latest );
	}

	public static function refused(): self {
		return new self( self::REFUSED );
	}

	public static function unavailable(): self {
		return new self( self::UNAVAILABLE );
	}

	public static function unconfirmed(): self {
		return new self( self::UNCONFIRMED );
	}

	public function is_accepted(): bool {
		return self::ACCEPTED === $this->state;
	}
}
