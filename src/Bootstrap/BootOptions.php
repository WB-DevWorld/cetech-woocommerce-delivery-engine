<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap;

use CetechDeliveryEngine\Application\CompanyDays\CompanyDaysStore;
use CetechDeliveryEngine\Application\Geography\CountryIdentityReconciler;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Core\Versioning\MigrationStatus;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;

/**
 * Loads the options that every request needs in one database read.
 *
 * Each switch stays its own row: the quote fences, the uninstaller and WP-CLI read those rows by name.
 * They are not autoloaded, so without this every one of them costs a query of its own on every page.
 * Nothing is written, and an option that is not stored is remembered as missing for this request.
 */
final class BootOptions {

	/**
	 * @return list<string>
	 */
	public static function names(): array {
		$flags = new FeatureFlags();

		return [
			SchemaVersion::OPTION_NAME,
			MigrationStatus::OPTION_NAME,
			Capabilities::VERSION_OPTION,
			Schema6CoverageUpgradeService::OPTION_KEY,
			CountryIdentityReconciler::OPTION_KEY,
			ProductMessageStore::OPTION,
			HolidayStore::OPTION,
			CompanyDaysStore::OPTION,
			PaymentDateOptions::OPTION,
			StationDeliveryOptions::OPTION,
			...array_map( [ $flags, 'option_name' ], array_keys( $flags->defaults() ) ),
		];
	}

	public static function prime(): void {
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( self::names() );
		}
	}
}
