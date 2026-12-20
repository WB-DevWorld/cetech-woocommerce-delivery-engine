<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * Which Delivery Options promise rules apply to: the promise site binding and Delivery Option
 * registry that the promised-date provider reads (`stored_rules_configuration()`, lane L2a).
 * Until it is saved, no rule can be read.
 */
final readonly class PromiseRulesSetup {

	/**
	 * @param list<int> $delivery_option_ids  Delivery Options with a registry entry, ascending.
	 * @param string    $revision             Opaque compare-and-swap token for the stored configuration.
	 * @param bool      $configured           Whether a site binding is stored.
	 * @param bool      $checkout_adoption_on Whether checkout promise adoption (quote path) is requested on.
	 */
	public function __construct(
		public array $delivery_option_ids,
		public string $revision,
		public bool $configured,
		public bool $checkout_adoption_on
	) {
		foreach ( $delivery_option_ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new \InvalidArgumentException( 'Delivery Option ids must be positive.' );
			}
		}
		if ( ! PromiseRuleVersionSummary::is_token( $revision ) ) {
			throw new \InvalidArgumentException( 'Invalid setup revision.' );
		}
	}

	public function covers( int $delivery_option_id ): bool {
		return in_array( $delivery_option_id, $this->delivery_option_ids, true );
	}
}
