<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * "If an order is placed at <date and time> for <option, area, profile> ..." for the preview.
 *
 * An unknown area or profile stays null; the gateway answers as the checkout would when that
 * fact is unknown.
 */
final readonly class PromiseRulePreviewQuery {

	/**
	 * @param string $placed_at `Y-m-d H:i` in `$timezone`.
	 */
	public function __construct(
		public string $placed_at,
		public int $delivery_option_id,
		public ?int $delivery_area_id,
		public ?string $fulfilment_profile,
		public string $timezone
	) {
		if ( ! PromiseRuleDraft::is_local_datetime( $placed_at ) || $delivery_option_id < 1 || ( null !== $delivery_area_id && $delivery_area_id < 1 ) ) {
			throw new \InvalidArgumentException( 'Invalid promise rule preview query.' );
		}
		if ( null !== $fulfilment_profile && 1 !== preg_match( '/\A[a-z][a-z0-9_]{0,63}\z/D', $fulfilment_profile ) ) {
			throw new \InvalidArgumentException( 'Invalid fulfilment profile.' );
		}
	}

	public function placed_at_time(): \DateTimeImmutable {
		return PromiseRuleDraft::local( $this->placed_at, $this->timezone );
	}
}
