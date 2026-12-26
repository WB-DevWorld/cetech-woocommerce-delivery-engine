<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Rest\Controllers;

use CetechDeliveryEngine\Application\Api\DeliverySetup\DeliverySetupReadModel;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Admin\ReturnToCaller;
use CetechDeliveryEngine\Presentation\Rest\RestAuthorization;

/**
 * What the two delivery setup reads share: the place that is asked about, and the way back that a
 * calling system wants on the link to the page where staff put the setup right.
 */
abstract class DeliverySetupReadController extends RestReadController {

	private const PLACE = [
		'country'  => 'Two-letter country code. Give a place to hear what is offered there.',
		'state'    => 'Region or state code, as WooCommerce has it.',
		'city'     => 'Town or city.',
		'postcode' => 'Postcode.',
	];

	public function __construct( RestAuthorization $authorization, protected readonly DeliverySetupReadModel $setup ) {
		parent::__construct( $authorization );
	}

	/** @return array<string, array<string, mixed>> */
	protected static function shared_args(): array {
		$args = [];
		foreach ( self::PLACE as $name => $description ) {
			$args[ $name ] = [ 'description' => $description, 'type' => 'string', 'maxLength' => 100 ];
		}

		return $args + [
			'return_url'   => [
				'description' => 'The https address in your system that staff go back to. `fix.url` then opens with a button to it. The link works for seven days.',
				'type'        => 'string',
				'pattern'     => '^https://',
				'maxLength'   => 500,
			],
			'return_label' => [
				'description' => 'The name of that page, for the button: "Back to …". Without it, the button names the host.',
				'type'        => 'string',
				'maxLength'   => ReturnToCaller::MAX_LABEL,
			],
		];
	}

	protected static function place( mixed $request ): ?MatchingLocation {
		$place = [];
		foreach ( array_keys( self::PLACE ) as $name ) {
			$place[ $name ] = self::string_param( $request, $name ) ?? '';
		}
		$location = MatchingLocation::fromInput( $place );

		return $location->isPresent() ? $location : null;
	}

	/**
	 * @param array<string, mixed> $answer
	 *
	 * @return array<string, mixed>
	 */
	protected static function with_way_back( array $answer, mixed $request ): array {
		$back = self::string_param( $request, 'return_url' ) ?? '';
		if ( '' !== $back && is_array( $answer['fix'] ?? null ) ) {
			$answer['fix']['url'] = ReturnToCaller::add( $answer['fix']['url'], $back, self::string_param( $request, 'return_label' ) ?? '' );
		}

		return $answer;
	}
}
