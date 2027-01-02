<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductFees;

/** Names the field that is wrong, such as `US.import_duty`. */
final class InvalidCountryFees extends \InvalidArgumentException {

	public function __construct( public readonly string $field ) {
		parent::__construct( 'Invalid fees per country: ' . $field );
	}
}
