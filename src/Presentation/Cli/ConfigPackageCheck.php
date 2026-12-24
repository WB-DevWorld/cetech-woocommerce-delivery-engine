<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

use CetechDeliveryEngine\Application\Bulk\Portability\ConfigImportConflictMode;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationPackage;
use CetechDeliveryEngine\Application\Bulk\Portability\ImportPackageGuard;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * Says what importing a configuration package would do, without importing it.
 *
 * The importer's dry run looks at one row at a time, so it reports a missing reference for a row
 * that points at another new row of the same package. The real import adds that other row first,
 * so such a row is reported here as a change, with the reason `added_by_this_package`.
 */
final class ConfigPackageCheck {

	/** Section => the code fields that must name a row of another section. */
	private const REFERENCES = [
		'delivery_area_rules' => [ 'zone_code' => 'delivery_areas' ],
		'rate_cards'          => [ 'delivery_offer_code' => 'delivery_options', 'destination_zone_code' => 'delivery_areas' ],
		'pickup_schedules'    => [ 'pickup_location_code' => 'pickup_locations' ],
	];

	private const REPOSITORIES = [
		'delivery_options' => DeliveryOfferRepositoryInterface::class,
		'delivery_areas'   => DestinationZoneRepositoryInterface::class,
		'pickup_locations' => PickupLocationRepositoryInterface::class,
	];

	/**
	 * @param list<array{section: string, code: string, outcome: string, reason: ?string, detail: ?string}> $rows
	 */
	private function __construct( public readonly array $rows, public readonly int $changed, public readonly int $skipped, public readonly int $failed ) {
	}

	/** @throws CliFailure */
	public static function load( string $file ): ConfigurationPackage {
		// Plain local files only: a wrapper such as http:// or phar:// is refused.
		if ( str_contains( $file, '://' ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			throw new CliFailure( 'The package file cannot be read.' );
		}
		try {
			$json = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			ImportPackageGuard::assert_json_size( $json );

			return ConfigurationPackage::from_json( $json );
		} catch ( \InvalidArgumentException $invalid ) {
			throw new CliFailure( $invalid->getMessage() );
		}
	}

	public static function run( ServiceContainer $services, ConfigurationPackage $package, ConfigImportConflictMode $mode, bool $allow_private ): self {
		$importer = $services->get( ConfigurationImporter::class );
		$rows     = [];
		$added    = [];
		$counts   = [ 'changed' => 0, 'skipped' => 0, 'failed' => 0 ];
		foreach ( $importer->flatten( $package, $mode ) as $item ) {
			$result  = $importer->apply_item( $item['section'], $item['row'], $mode, true, $allow_private, $item['fault'] );
			$outcome = (string) $result['outcome'];
			$reason  = $result['error_code'] ?? null;
			$detail  = $result['error_summary'] ?? null;
			if ( 'failed' === $outcome && 'missing_reference' === $reason && self::supplied( $services, $item['section'], $item['row'], $added ) ) {
				$outcome = 'changed';
				$reason  = 'added_by_this_package';
				$detail  = null;
			}
			if ( 'changed' === $outcome ) {
				$added[ $item['section'] ][ $item['code'] ] = true;
			}
			$counts[ $outcome ] = ( $counts[ $outcome ] ?? 0 ) + 1;
			$rows[]             = [ 'section' => $item['section'], 'code' => $item['code'], 'outcome' => $outcome, 'reason' => $reason, 'detail' => $detail ];
		}

		return new self( $rows, $counts['changed'], $counts['skipped'], $counts['failed'] );
	}

	/**
	 * Whether every code the row points at exists already or is added earlier by this package.
	 *
	 * @param array<string, mixed>               $row
	 * @param array<string, array<string, true>> $added
	 */
	private static function supplied( ServiceContainer $services, string $section, array $row, array $added ): bool {
		foreach ( self::REFERENCES[ $section ] ?? [] as $field => $target ) {
			$code = (string) ( $row[ $field ] ?? '' );
			if ( '' === $code || ( ! isset( $added[ $target ][ $code ] ) && ! is_array( $services->get( self::REPOSITORIES[ $target ] )->findByCode( $code ) ) ) ) {
				return false;
			}
		}

		return isset( self::REFERENCES[ $section ] );
	}
}
