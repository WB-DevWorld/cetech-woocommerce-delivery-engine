<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\ScopedConfigurationSchema;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use CetechDeliveryEngine\Integrations\WPML\WpmlLanguage;
use CetechDeliveryEngine\Integrations\WPML\WpmlTextRegistration;

/**
 * Shows the texts that staff type in the shopper's language, through WPML.
 *
 * It has no switch: without WPML nothing changes, and with WPML a text without a translation is
 * shown as staff typed it.
 */
final class TranslationModule implements PluginModule {

	public function id(): string {
		return 'translation';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			WpmlTextRegistration::class,
			static fn ( ServiceContainer $c ): WpmlTextRegistration => new WpmlTextRegistration(
				$c->get( DeliveryOfferRepositoryInterface::class ),
				$c->get( PickupLocationRepositoryInterface::class ),
				self::estimates( ... ),
				static fn (): array => [ ...( new ReturnPolicyHistory() )->texts(), ...( new ReturnChoices() )->texts() ]
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		( new WpmlLanguage() )->register();
		$container->get( WpmlTextRegistration::class )->register();
	}

	/** @return list<string> */
	private static function estimates(): array {
		global $wpdb;
		$table = TableNames::for( ScopedConfigurationSchema::FIELDS_SUFFIX );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$texts = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT value_text FROM `{$table}` WHERE field_key = %s AND mode = 'override' AND value_text <> '' LIMIT 1000", ConfigurationFieldKey::ESTIMATED_DELIVERY ) );

		return array_values( array_filter( $texts, 'is_string' ) );
	}
}
