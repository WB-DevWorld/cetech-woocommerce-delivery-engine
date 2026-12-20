<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\Embeds;

/**
 * WC()->countries double: the store sells to Ghana and Nigeria; Ghana lists two regions.
 */
final class FakeWooCountries {

	/**
	 * @return array<string, string>
	 */
	public function get_allowed_countries(): array {
		return [
			'GH' => 'Ghana',
			'NG' => 'Nigeria',
		];
	}

	/**
	 * @return array<string, string>
	 */
	public function get_countries(): array {
		return $this->get_allowed_countries() + [ 'US' => 'United States (US)' ];
	}

	public function get_base_country(): string {
		return 'GH';
	}

	/**
	 * @return array<string, string>
	 */
	public function get_states( string $country = '' ): array {
		return 'GH' === $country ? [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti' ] : [];
	}
}
