<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;

/**
 * What the customer would see for one test order: before (the rules published now) and after
 * (with the rule being edited). Null means no rule applies, so the customer sees the Delivery
 * Option's own estimate (the M2 duration).
 */
final readonly class PromiseRulePreview {

	/** Why the engine reached its answer, in the order it applied them. */
	public const NOTES = [
		'after_cutoff',          // The order was placed after that day's cut-off.
		'non_working_day',       // The order was placed on a day that is not a working day.
		'closure',               // A holiday or closure moved the window.
		'not_effective',         // The rule does not apply at the order time.
		'other_scope',           // The rule applies to a different Delivery Option.
		'no_matching_lead_time', // No lead time covers the order's area and profile.
	];

	/** @var list<string> */
	public array $notes;

	/**
	 * @param list<string> $notes Codes from NOTES; unknown codes are dropped.
	 */
	public function __construct(
		public ?PromiseDisplay $before,
		public ?PromiseDisplay $after,
		array $notes = []
	) {
		$this->notes = array_values( array_intersect( array_values( array_unique( $notes ) ), self::NOTES ) );
	}

	public function changes_customer_text(): bool {
		return $this->before?->to_array() !== $this->after?->to_array();
	}
}
