<?php
/**
 * Puts one shop's delivery options, areas, prices and dates into the plugin, from a settings file.
 *
 *   wp eval-file shop-delivery.php check <settings.json> --user=<admin>                reads only
 *   wp eval-file shop-delivery.php apply <settings.json> <record.json> --user=<admin>
 *   wp eval-file shop-delivery.php undo  <settings.json> <record.json> --user=<admin>
 *
 * How to fill in the settings file: README.md in this folder. Every shop has its own file.
 *
 * "apply" adds its own options, areas and charges and switches the old ones off: every area, the
 * options whose route is in "replace_routes" with their charges, and the pickup places in
 * "pickup.retire". Products that name one of those go back to the site-wide defaults for that field.
 * Nothing is deleted. What it changed is written to <record.json> first, and "undo" puts that back.
 * The date rules can only be changed as an administrator in the admin area, so the script says that
 * it is on the dashboard. The administrator's own permissions are checked as usual. Do not add
 * --context=admin: with it, WooCommerce can stop WP-CLI before the script starts.
 */

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Application\Coverage\CoverageConfigurationValidator;
use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Geography\WooCommerceGeographyBootstrap;
use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Plugin;
use CetechDeliveryEngine\Domain\Configuration\CollectionFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\CollectionConfigurationMode;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\GeographyLocationType;
use CetechDeliveryEngine\Domain\Enum\ScalarConfigurationMode;
use CetechDeliveryEngine\Domain\Holiday\Holiday;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleDraft;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleLeadTime;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleScope;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway;

/** The first version with a holiday list and with "Every day, delivered on a working day". */
const CETECH_SHOP_VERSION = '1.0.0-m3.0-dev.31';

final class Cetech_Shop_Delivery {


	private const RULES = [ 'free_from_amount', 'free_until_time', 'order_by_time', 'late_amount', 'minimum_amount', 'same_day_only', 'weight_steps', 'weight_unit', 'size_steps', 'size_unit', 'steps_when_free' ];

	private object $c;
	private array $record = [ 'format' => 1, 'switched_off' => [], 'profiles' => [], 'products' => [], 'promised_dates' => null, 'from_payment' => [], 'created' => [] ];
	private string $file  = '';
	/** @var array<string, mixed> The settings file, checked by settings(). */
	private array $s = [];

	public function __construct() {
		$this->c = Plugin::instance()->container();
	}

	public function run( array $args ): void {
		$step = $args[0] ?? 'check';
		if ( version_compare( CETECH_DE_VERSION, CETECH_SHOP_VERSION, '<' ) ) {
			WP_CLI::error( 'Made for ' . CETECH_SHOP_VERSION . ' or later, this shop has ' . CETECH_DE_VERSION . '. Nothing was changed.' );
		}
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			WP_CLI::error( 'Add --user=<an administrator>. Nothing was changed.' );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'dashboard' );
		if ( ! is_admin() || ! $this->c->get( PromiseRulesScreenGateway::class )->can_access() ) {
			WP_CLI::error( 'Use an administrator who may change the date rules. Nothing was changed.' );
		}
		$this->file = (string) ( $args[2] ?? '' );
		if ( ! isset( $args[1] ) || ! in_array( $step, [ 'check', 'apply', 'undo' ], true ) || ( 'check' !== $step && '' === $this->file ) ) {
			WP_CLI::error( 'Use: check <settings.json> | apply <settings.json> <record.json> | undo <settings.json> <record.json>' );
		}
		$this->s = $this->settings( (string) $args[1] );
		if ( 'check' === $step ) {
			$this->check();
			return;
		}
		'apply' === $step ? $this->apply() : $this->undo();
	}

	/** @return array<string, mixed> The settings file. A wrong or missing entry stops here, before anything changes. */
	private function settings( string $file ): array {
		$s     = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null;
		$wrong = [];
		$need  = static function ( bool $fine, string $what ) use ( &$wrong ): void {
			if ( ! $fine ) {
				$wrong[] = $what;
			}
		};
		if ( ! is_array( $s ) ) {
			WP_CLI::error( 'The settings file is missing or is not JSON. Nothing was changed.' );
		}
		$s     += [ 'kinds' => [ 'in_warehouse', 'in_store' ], 'replace_routes' => [ 'local_delivery' ], 'holidays' => [], 'no_date_text' => '', 'pickup' => [] ];
		$time   = '/^([01]\d|2[0-3]):[0-5]\d$/';
		$known  = [ 'shop', 'site', 'country', 'currency', 'timezone', 'kinds', 'replace_routes', 'delivery_days', 'no_date_text', 'options', 'areas', 'charges', 'holidays', 'pickup' ];
		$text   = static fn ( mixed $value ): bool => is_string( $value ) && '' !== trim( $value );
		$need( [] === array_diff( array_keys( $s ), $known ), 'unknown entries: ' . implode( ', ', array_diff( array_keys( $s ), $known ) ) );
		foreach ( [ 'shop', 'site', 'country', 'currency', 'timezone' ] as $key ) {
			$need( $text( $s[ $key ] ?? null ), $key );
		}
		$need( in_array( $s['timezone'] ?? '', timezone_identifiers_list(), true ), 'timezone must be a name such as Africa/Accra' );
		$need( [] !== ( $s['delivery_days'] ?? [] ) && [] === array_diff( (array) ( $s['delivery_days'] ?? [] ), [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun' ] ), 'delivery_days' );
		foreach ( [ 'options', 'areas', 'charges' ] as $key ) {
			$need( is_array( $s[ $key ] ?? null ) && [] !== $s[ $key ], $key );
			$s[ $key ] = (array) ( $s[ $key ] ?? [] );
		}
		foreach ( $s['options'] as $code => $option ) {
			$need( 1 === preg_match( '/^[a-z][a-z0-9_]{1,30}$/', (string) $code ) && $text( $option['name'] ?? null ), "option $code: code and name" );
			$need( ! isset( $option['order_by'] ) || ( 1 === preg_match( $time, $option['order_by'] ) && is_int( $option['days'] ?? null ) && $option['days'] >= 0 ), "option $code: order_by and days" );
			$need( ! isset( $option['days_to'] ) || ( isset( $option['order_by'] ) && is_int( $option['days_to'] ) && $option['days_to'] >= ( $option['days'] ?? 0 ) ), "option $code: days_to can't be less than days, and needs order_by" );
			$need( in_array( $code, array_column( $s['charges'], 'option' ), true ), "option $code has no charge" );
		}
		foreach ( $s['areas'] as $code => $area ) {
			$need( 1 === preg_match( '/^[a-z][a-z0-9_]{1,30}$/', (string) $code ) && $text( $area['name'] ?? null ), "area $code: code and name" );
			$need( isset( $area['regions'] ) xor isset( $area['except_regions'] ), "area $code: either regions or except_regions" );
			$need( ! isset( $area['country'] ) || ( is_string( $area['country'] ) && isset( WC()->countries->get_countries()[ $area['country'] ] ) ), "area $code: country as two letters, such as US" );
		}
		foreach ( $s['charges'] as $n => $charge ) {
			$need( isset( $s['options'][ $charge['option'] ?? '' ], $s['areas'][ $charge['area'] ?? '' ] ), "charge $n: option and area" );
			$need( is_string( $charge['amount'] ?? null ) && 1 === preg_match( '/^\d+(\.\d{1,2})?$/', $charge['amount'] ), "charge $n: amount as text, such as \"50\"" );
			$need( ! isset( $charge['currency'] ) || ( is_string( $charge['currency'] ) && isset( get_woocommerce_currencies()[ $charge['currency'] ] ) ), "charge $n: currency as three letters, such as USD" );
			// The plugin passes over a rule it does not know, so a typing mistake would change the price.
			try {
				PriceRules::from_array( (array) ( $charge['rules'] ?? [] ) );
				$unknown = array_diff( array_keys( (array) ( $charge['rules'] ?? [] ) ), self::RULES );
				$need( [] === $unknown, "charge $n: unknown rules " . implode( ', ', $unknown ) );
			} catch ( \InvalidArgumentException $wrong_rule ) {
				$need( false, "charge $n: " . $wrong_rule->getMessage() );
			}
		}
		if ( [] !== $wrong ) {
			WP_CLI::error( 'The settings file is not complete: ' . implode( '; ', $wrong ) . '. Nothing was changed.' );
		}

		return $s;
	}

	/** @return list<string> What stops "apply". */
	private function check(): array {
		$stops    = [];
		$base     = wc_get_base_location();
		$settings = $this->c->get( SiteWideDefaultsSettings::class )->read();
		WP_CLI::log( 'Settings for: ' . $this->s['shop'] . ' (' . $this->s['site'] . ')' );
		if ( untrailingslashit( home_url() ) !== untrailingslashit( $this->s['site'] ) ) {
			$stops[] = 'The settings file is for ' . $this->s['site'] . ', and this shop is ' . home_url() . '.';
		}
		WP_CLI::log( 'Shop time now: ' . wp_date( 'D j M Y H:i' ) . ' (' . wp_timezone_string() . ')' );
		WP_CLI::log( 'Currency: ' . get_option( 'woocommerce_currency' ) . '. Cart prices shown ' . get_option( 'woocommerce_tax_display_cart' ) . ' tax.' );
		WP_CLI::log( 'Kinds of product in use: ' . implode( ', ', $settings['active_profiles'] ) );
		if ( $this->s['currency'] !== get_option( 'woocommerce_currency' ) ) {
			$stops[] = 'The shop currency is not ' . $this->s['currency'] . '.';
		}
		foreach ( array_unique( array_filter( array_column( $this->s['charges'], 'currency' ) ) ) as $currency ) {
			if ( $currency !== $this->s['currency'] && ! in_array( $this->s['currency'], ShopCurrency::convertible_to( $currency ), true ) ) {
				$stops[] = 'There are charges in ' . $currency . ', but no currency switcher with a rate for it is active.';
			}
		}
		$routes = [];
		foreach ( array_intersect( $this->s['kinds'], $settings['active_profiles'] ) as $kind ) {
			$routes = [ ...$routes, ...( FulfilmentProfileRegistry::get( $kind )?->allowed_routes ?? [] ) ];
		}
		foreach ( $this->s['options'] as $code => $option ) {
			if ( ! in_array( $option['route'] ?? 'local_delivery', $routes, true ) ) {
				$stops[] = "Customers would never see the option $code: no kind of product in use allows its route.";
			}
		}
		$sells_to = array_keys( WC()->countries->get_shipping_countries() );
		foreach ( array_unique( array_map( $this->country( ... ), $this->s['areas'] ) ) as $country ) {
			if ( ! in_array( $country, $sells_to, true ) ) {
				$stops[] = 'WooCommerce does not ship to ' . $country . '. Add it under WooCommerce, Settings, General.';
			}
		}
		$now = new DateTimeImmutable( 'now' );
		if ( ( new DateTimeZone( $this->s['timezone'] ) )->getOffset( $now ) !== wp_timezone()->getOffset( $now ) ) {
			$stops[] = 'The shop clock is not on the time of ' . $this->s['timezone'] . '.';
		}
		if ( $this->s['country'] !== ( $base['country'] ?? '' ) ) {
			$stops[] = 'The shop address is not in the country ' . $this->s['country'] . '.';
		}
		if ( [] === $settings['active_profiles'] || ! $settings['setup_completed'] ) {
			$stops[] = 'The Setup Guide is not finished, so there are no site-wide defaults to change.';
		}
		if ( in_array( 'in_store', $settings['active_profiles'], true ) && null === $this->pickup_row() && '' === trim( (string) get_option( 'woocommerce_store_address' ) ) ) {
			$stops[] = 'There is no active pickup place, and WooCommerce has no shop address to make one from.';
		}
		if ( ! in_array( 'in_store', $settings['active_profiles'], true ) ) {
			WP_CLI::warning( 'No "in store" products in use, so nothing can be collected. Only that kind of product allows store pickup.' );
		}
		foreach ( [ 'options' => DeliveryOfferRepositoryInterface::class, 'areas' => DestinationZoneRepositoryInterface::class, 'charges' => RateCardRepositoryInterface::class ] as $name => $repository ) {
			foreach ( $this->c->get( $repository )->list( [ 'limit' => 500 ] ) as $row ) {
				WP_CLI::log( sprintf( '%s #%d %s (%s)', $name, $row['id'], $row['internal_code'], $row['status'] ) );
				if ( isset( $this->s['options'][ $row['internal_code'] ] ) || isset( $this->s['areas'][ $row['internal_code'] ] ) ) {
					$stops[ 'again' ] = 'These settings are already here. Run "undo" with the first record before you apply again.';
				}
			}
		}
		foreach ( $this->product_settings() as $id => $own ) {
			$parts = array_map( static fn ( object $i ): string => $i->field_key . '=' . wp_json_encode( $i->value ), $own->scalars );
			$parts = [ ...$parts, ...array_map( static fn ( object $i ): string => $i->field_key . '=' . wp_json_encode( $i->members ), $own->collections ) ];
			WP_CLI::log( sprintf( 'Product %d has its own settings: %s', $id, implode( ', ', $parts ) ) );
		}
		$flags = $this->c->get( FeatureFlags::class );
		foreach ( [ 'enable_product_delivery_selector', 'enable_cart_delivery_selection_capture', 'enable_checkout_delivery_selection_validation', 'enable_woocommerce_shipping_rate_calculation', 'enable_order_delivery_snapshot_persistence', 'enable_effective_configuration_runtime', 'enable_customer_order_delivery_summary', 'enable_promised_dates', 'enable_delivery_fee_after_order' ] as $flag ) {
			WP_CLI::log( sprintf( 'Switch %s: %s', $flag, $flags->is_enabled( $flag ) ? 'on' : 'off' ) );
		}
		foreach ( $stops as $stop ) {
			WP_CLI::warning( $stop );
		}
		WP_CLI::log( [] === $stops ? 'Ready to apply.' : 'Not ready to apply.' );

		return array_values( $stops );
	}

	private function apply(): void {
		if ( [] !== $this->check() ) {
			WP_CLI::error( 'Nothing was changed.' );
		}
		if ( file_exists( $this->file ) ) {
			WP_CLI::error( 'The record file exists already. Choose another name. Nothing was changed.' );
		}
		$offers  = $this->c->get( DeliveryOfferRepositoryInterface::class );
		$zones   = $this->c->get( DestinationZoneRepositoryInterface::class );
		$rates   = $this->c->get( RateCardRepositoryInterface::class );
		$service = $this->c->get( SiteWideDefaultsService::class );
		$active  = array_values( array_intersect( $this->s['kinds'], $this->c->get( SiteWideDefaultsSettings::class )->active_profile_keys() ) );

		$local = [];
		foreach ( $offers->list( [ 'limit' => 500 ] ) as $row ) {
			if ( in_array( $row['route'], $this->s['replace_routes'], true ) ) {
				$local[] = (int) $row['id'];
			}
		}
		$off = [
			'options' => static fn ( array $row ): bool => in_array( (int) $row['id'], $local, true ),
			'areas'   => static fn (): bool => true,
			'charges' => static fn ( array $row ): bool => in_array( (int) $row['delivery_offer_id'], $local, true ),
			'pickup'  => fn ( array $row ): bool => $this->is_retired( $row ),
		];
		foreach ( $this->repositories() as $name => $repository ) {
			foreach ( $repository->list( [ 'limit' => 500 ] ) as $row ) {
				if ( 'active' === $row['status'] && $off[ $name ]( $row ) ) {
					$this->record['switched_off'][ $name ][] = (int) $row['id'];
				}
			}
		}
		foreach ( $active as $profile ) {
			$this->record['profiles'][ $profile ] = $this->plain( $service->ensure_profile_scope( $profile ) );
		}
		$products = [];
		foreach ( $this->product_settings() as $id => $own ) {
			$changed = $this->without_old_records( $own );
			if ( $changed !== $own ) {
				$products[ $id ]                 = $changed;
				$this->record['products'][ $id ] = $this->plain( $own ) + [ 'level' => $own->scope->scope_type->value, 'slice' => $own->scope->slice_key ];
			}
		}
		$this->record['promised_dates'] = $this->c->get( FeatureFlags::class )->is_enabled( 'enable_promised_dates' );
		$this->record['from_payment']   = $this->c->get( PaymentDateOptions::class )->ids();
		$this->save_record();

		$places  = $this->places();
		$options = [];
		foreach ( $this->s['options'] as $code => $option ) {
			$label            = $option['name'];
			$options[ $code ] = $this->created( 'options', $offers->save( [ 'id' => 0, 'internal_code' => $code, 'internal_name' => $label, 'public_label' => $label, 'public_description' => (string) ( $option['text'] ?? '' ), 'route' => (string) ( $option['route'] ?? 'local_delivery' ), 'service_level' => '', 'carrier_visibility' => 'assigned_by_store', 'display_priority' => (int) ( $option['order'] ?? 10 ), 'status' => 'active' ] ) );
		}
		$areas = [];
		foreach ( $this->s['areas'] as $code => $area ) {
			$label   = $area['name'];
			$country = $this->country( $area );
			$groups  = isset( $area['regions'] )
				? array_map( static fn ( int $id ): array => [ 'country' => $country, 'root_location_id' => $id, 'coverage_mode' => 'entire_area' ], $places[ $code ] )
				: [ [ 'country' => $country, 'root_location_id' => $places[ 'country ' . $country ], 'coverage_mode' => [] === $places[ $code ] ? 'entire_area' : 'entire_except' ] + ( [] === $places[ $code ] ? [] : [ 'exclusions' => $places[ $code ] ] ) ];
			$valid   = $this->c->get( CoverageConfigurationValidator::class )->validate( $groups, $country );
			if ( ! $valid['ok'] ) {
				$this->stop( implode( ' ', $valid['errors'] ) );
			}
			$areas[ $code ] = $this->created( 'areas', $zones->save( [ 'id' => 0, 'internal_code' => $code, 'internal_name' => $label, 'public_label' => $label, 'is_fallback' => false, 'remote_area_flag' => false, 'priority' => (int) ( $area['order'] ?? 10 ), 'status' => 'active' ] ) );
			$this->c->get( CoverageGroupRepositoryInterface::class )->replace_for_zone( $areas[ $code ], $valid['groups'] );
		}
		foreach ( $this->s['charges'] as $charge ) {
			// One charge for each option and area, so the two codes together are the charge's own code.
			$code = 1 === count( array_keys( array_column( $this->s['charges'], 'option' ), $charge['option'], true ) ) ? $charge['option'] : $charge['option'] . '_' . $charge['area'];
			$this->created( 'charges', $rates->save( [ 'id' => 0, 'internal_code' => $code, 'delivery_offer_id' => $options[ $charge['option'] ], 'destination_zone_id' => $areas[ $charge['area'] ], 'charge_type' => 'fixed_per_shipment', 'base_amount' => $charge['amount'], 'base_currency' => $charge['currency'] ?? $this->s['currency'], 'priority' => 100, 'effective_from' => '', 'effective_to' => '', 'status' => 'active', 'price_rules' => $charge['rules'] ?? [] ] ) );
		}

		$pickup = in_array( 'in_store', $active, true ) ? $this->pickup_place() : 0;
		$this->dates( $options );
		foreach ( $active as $profile ) {
			$fields = [
				'delivery_offer_ids' => [ 'mode' => 'replace', 'members' => array_values( $options ) ],
				'fulfilment_choice'  => [ 'mode' => 'override', 'value' => 'delivery' ],
			];
			// Shown where no date applies: an option without dates, and any page without a chosen place.
			if ( '' !== $this->s['no_date_text'] ) {
				$fields['estimated_delivery'] = [ 'mode' => 'override', 'value' => $this->s['no_date_text'] ];
			}
			if ( 'in_store' === $profile ) {
				$fields['pickup_location_id'] = [ 'mode' => 'override', 'value' => $pickup ];
			}
			$service->save_profile_defaults( $profile, $fields );
		}
		foreach ( $products as $id => $changed ) {
			$this->c->get( ScopedConfigurationRepositoryInterface::class )->saveScopedConfiguration( $changed );
			WP_CLI::log( 'Product ' . $id . ' follows the site-wide defaults again where it named an old option or a retired pickup place.' );
		}
		foreach ( $this->repositories() as $name => $repository ) {
			$this->set_status( $repository, $this->record['switched_off'][ $name ] ?? [], 'inactive' );
		}
		$this->holidays();
		$this->c->get( PaymentDateOptions::class )->save( [ ...$this->record['from_payment'], ...array_map( static fn ( string $code ): int => $options[ $code ], array_keys( array_filter( $this->s['options'], static fn ( array $option ): bool => true === ( $option['from_payment'] ?? false ) ) ) ) ] );
		$this->c->get( FeatureFlags::class )->set( 'enable_promised_dates', true );
		$this->after();
		WP_CLI::success( 'Applied. Keep ' . $this->file . ': "undo" needs it.' );
	}

	private function undo(): void {
		$record = json_decode( (string) file_get_contents( $this->file ), true );
		if ( ! is_array( $record ) || 1 !== ( $record['format'] ?? null ) ) {
			WP_CLI::error( 'This is not a record of "apply". Nothing was changed.' );
		}
		$this->c->get( FeatureFlags::class )->set( 'enable_promised_dates', (bool) $record['promised_dates'] );
		$this->c->get( PaymentDateOptions::class )->save( $record['from_payment'] ?? [] );
		foreach ( $this->repositories() as $name => $repository ) {
			$this->set_status( $repository, $record['switched_off'][ $name ] ?? [], 'active' );
		}
		$scopes = $this->c->get( ScopedConfigurationRepositoryInterface::class );
		foreach ( $record['profiles'] as $profile => $before ) {
			$scopes->saveScopedConfiguration( $this->from_plain( $this->c->get( SiteWideDefaultsService::class )->ensure_profile_scope( $profile ), $before ) );
		}
		foreach ( $record['products'] as $id => $before ) {
			$own = $scopes->findByScopeAndSlice( ConfigurationScopeType::from( $before['level'] ), (int) $id, $before['slice'] );
			null === $own ? WP_CLI::warning( 'Product ' . $id . ' has no settings any more.' ) : $scopes->saveScopedConfiguration( $this->from_plain( $own, $before ) );
		}
		// The new records stay, switched off, under a code that lets "apply" run again.
		foreach ( $this->repositories() as $name => $repository ) {
			$this->set_status( $repository, $record['created'][ $name ] ?? [], 'inactive', '_old_' . time() );
		}
		$this->dates_back( $record );
		$this->after();
		WP_CLI::success( 'Undone. The earlier options, areas, charges and defaults are active again; the new ones are switched off.' );
	}

	/** @return array<string, object> */
	private function repositories(): array {
		return [
			'charges' => $this->c->get( RateCardRepositoryInterface::class ),
			'areas'   => $this->c->get( DestinationZoneRepositoryInterface::class ),
			'options' => $this->c->get( DeliveryOfferRepositoryInterface::class ),
			'pickup'  => $this->c->get( PickupLocationRepositoryInterface::class ),
		];
	}

	/** @return array<int, ScopedConfiguration> Products and variations with settings of their own. */
	private function product_settings(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'delivery_engine_configuration_scopes';
		$own   = [];
		foreach ( (array) $wpdb->get_results( "SELECT scope_type, scope_id, slice_key FROM {$table} WHERE scope_type IN ( 'product', 'variation' ) ORDER BY scope_id", ARRAY_A ) as $row ) { // phpcs:ignore
			$found = $this->c->get( ScopedConfigurationRepositoryInterface::class )->findByScopeAndSlice( ConfigurationScopeType::from( $row['scope_type'] ), (int) $row['scope_id'], $row['slice_key'] );
			if ( null !== $found ) {
				$own[ (int) $row['scope_id'] ] = $found;
			}
		}

		return $own;
	}

	private function without_old_records( ScopedConfiguration $own ): ScopedConfiguration {
		$scalars     = $own->scalars;
		$collections = $own->collections;
		if ( in_array( (int) ( $scalars['pickup_location_id']->value ?? 0 ), $this->record['switched_off']['pickup'] ?? [], true ) ) {
			unset( $scalars['pickup_location_id'] );
		}
		if ( [] !== array_intersect( array_map( 'intval', $collections['delivery_offer_ids']->members ?? [] ), $this->record['switched_off']['options'] ?? [] ) ) {
			unset( $collections['delivery_offer_ids'] );
		}

		return $scalars === $own->scalars && $collections === $own->collections ? $own : new ScopedConfiguration( $own->scope, $scalars, $collections );
	}

	private function plain( ScopedConfiguration $own ): array {
		return [
			'scalars'     => array_map( static fn ( object $i ): array => [ $i->mode->value, $i->value ], $own->scalars ),
			'collections' => array_map( static fn ( object $i ): array => [ $i->mode->value, $i->members ], $own->collections ),
		];
	}

	private function from_plain( ScopedConfiguration $now, array $before ): ScopedConfiguration {
		$scalars     = [];
		$collections = [];
		foreach ( $before['scalars'] as $field => [ $mode, $value ] ) {
			$scalars[ $field ] = ScalarFieldInstruction::create( $field, ScalarConfigurationMode::from( $mode ), $value );
		}
		foreach ( $before['collections'] as $field => [ $mode, $members ] ) {
			$collections[ $field ] = CollectionFieldInstruction::create( $field, CollectionConfigurationMode::from( $mode ), $members );
		}

		return new ScopedConfiguration( $now->scope, $scalars, $collections );
	}

	private function country( array $area ): string {
		return $area['country'] ?? $this->s['country'];
	}

	/** @return array<string, int|list<int>> The countries, and for each area the regions its settings name. */
	private function places(): array {
		$places = $this->c->get( CanonicalLocationRepositoryInterface::class );
		$short = static fn ( string $name ): string => (string) preg_replace( '/ region$/', '', strtolower( trim( $name ) ) );
		$ids   = [];
		$found = [];
		foreach ( array_unique( array_map( $this->country( ... ), $this->s['areas'] ) ) as $code ) {
			// Without a town list the regions come from WooCommerce. Doing this twice changes nothing.
			$this->c->get( WooCommerceGeographyBootstrap::class )->bootstrap_country( $code );
			$country = $places->find_country( $code );
			if ( null === $country ) {
				$this->stop( 'The country ' . $code . ' was not found in the shop\'s place list.' );
			}
			$found[ 'country ' . $code ] = $country->id;
			foreach ( $places->list_children( $country->id, GeographyLocationType::Administrative, 200 ) as $region ) {
				$ids[ $code ][ $short( $region->canonical_name ) ] = $region->id;
			}
		}
		foreach ( $this->s['areas'] as $code => $area ) {
			$found[ $code ] = [];
			foreach ( $area['regions'] ?? $area['except_regions'] as $name ) {
				$found[ $code ][] = $ids[ $this->country( $area ) ][ $short( $name ) ] ?? $this->stop( 'The region ' . $name . ' was not found in the shop\'s place list.' );
			}
		}

		return $found;
	}

	private function is_retired( array $row ): bool {
		return in_array( $row['internal_code'], $this->s['pickup']['retire'] ?? [], true );
	}

	private function pickup_row(): ?array {
		foreach ( $this->c->get( PickupLocationRepositoryInterface::class )->list( [ 'limit' => 100 ] ) as $row ) {
			if ( 'active' === $row['status'] && ! $this->is_retired( $row ) ) {
				return $row;
			}
		}

		return null;
	}

	private function pickup_place(): int {
		$row = $this->pickup_row();
		if ( null !== $row ) {
			WP_CLI::log( 'Pickup stays at the active pickup place "' . $row['location_name'] . '".' );
			return (int) $row['id'];
		}
		$made = $this->c->get( \CetechDeliveryEngine\Application\Configuration\ContextualEntityService::class )->create_pickup_location(
			[
				'name'       => (string) ( $this->s['pickup']['name'] ?? $this->s['shop'] ),
				'address'    => trim( get_option( 'woocommerce_store_address' ) . ' ' . get_option( 'woocommerce_store_address_2' ) ),
				'city'       => (string) get_option( 'woocommerce_store_city' ),
				'ready_time' => (string) ( $this->s['pickup']['ready_text'] ?? '' ),
			]
		);
		if ( [] !== $made['errors'] ) {
			$this->stop( implode( ' ', $made['errors'] ) );
		}

		return $this->created( 'pickup', $made['id'] );
	}

	private function dates( array $options ): void {
		$gateway = $this->c->get( PromiseRulesScreenGateway::class );
		$setup   = $this->accepted( $gateway->setup(), 'reading the date rules' );
		$dates   = array_filter( $this->s['options'], static fn ( array $option ): bool => isset( $option['order_by'] ) );
		$dated   = array_map( static fn ( string $code ): int => $options[ $code ], array_keys( $dates ) );
		$offered = array_values( array_unique( [ ...$setup->delivery_option_ids, ...$options ] ) );
		// Options that are switched off, by this run or before it, leave the list of the date rules, or every step of
		// every shopper reads their rules too. "undo" puts the list back. Their rules themselves stay as they are.
		$this->record['dated_before'] = $setup->delivery_option_ids;
		$this->save_record();
		$active = [];
		foreach ( $this->c->get( DeliveryOfferRepositoryInterface::class )->list( [ 'limit' => 500 ] ) as $row ) {
			if ( 'active' === (string) $row['status'] ) {
				$active[] = (int) $row['id'];
			}
		}
		$stay = array_intersect( $setup->delivery_option_ids, $active );
		$this->accepted( $gateway->save_setup( array_values( array_unique( [ ...$stay, ...$dated ] ) ), $offered, $setup->revision ), 'choosing the options that show dates' );
		foreach ( $dates as $code => $option ) {
			$week  = $this->s['delivery_days'];
			$rule  = new PromiseRuleDraft(
				$option['name'], PromiseRuleScope::delivery_option( $options[ $code ] ), $week, array_fill_keys( $week, $option['order_by'] ), [],
				// The plugin shows no date for a range that counts every day.
				( $option['days_to'] ?? $option['days'] ) > $option['days'] ? PromiseRuleDraft::UNIT_WORKING_DAYS : PromiseRuleDraft::UNIT_DELIVERY_DAYS,
				new PromiseRuleLeadTime( null, null, $option['days'], $option['days_to'] ?? $option['days'] ), [], wp_date( 'Y-m-d 00:00' ), null, wp_timezone_string()
			);
			$draft = $this->accepted( $gateway->save_draft( $rule, '', $this->s['shop'] ), 'saving the dates of ' . $code );
			$this->accepted( $gateway->publish( $draft->key, $draft->revision, $this->s['shop'] ), 'publishing the dates of ' . $code );
		}
	}

	/** The new options leave the list of the date rules and the old ones come back. A failure here changes no price, so it is only reported. */
	private function dates_back( array $record ): void {
		$gateway = $this->c->get( PromiseRulesScreenGateway::class );
		$setup   = $gateway->setup();
		if ( ! $setup->is_accepted() ) {
			WP_CLI::warning( 'The list of the date rules could not be read. Prices are back. Look at the list under Delivery promises.' );
			return;
		}
		$listed = $setup->value->delivery_option_ids;
		$before = $record['dated_before'] ?? [];
		$want   = array_values( array_unique( [ ...array_diff( $listed, array_map( 'intval', $record['created']['options'] ?? [] ) ), ...$before ] ) );
		if ( [] === $want ) {
			return; // The plugin wants at least one option in the list.
		}
		if ( ! $gateway->save_setup( $want, array_values( array_unique( [ ...$listed, ...$before ] ) ), $setup->value->revision )->is_accepted() ) {
			WP_CLI::warning( 'The list of the date rules could not be put back. Prices are back. Look at the list under Delivery promises.' );
		}
	}

	private function holidays(): void {
		$store = $this->c->get( HolidayStore::class );
		foreach ( $this->s['holidays'] as [ 'date' => $date, 'name' => $name ] ) {
			$list = $store->all();
			if ( isset( $list[ $date ] ) || $date < wp_date( 'Y-m-d' ) ) {
				continue;
			}
			if ( ! $store->replace( [ ...array_values( $list ), new Holiday( $date, $name, false ) ], $store->revision() ) ) {
				$this->stop( 'The holiday could not be saved.' );
			}
			WP_CLI::log( 'Holiday list: ' . $name . ' (' . $date . '), no deliveries. "undo" leaves it there.' );
		}
	}

	private function accepted( object $result, string $step ): mixed {
		if ( ! $result->is_accepted() ) {
			$this->stop( 'Stopped while ' . $step . ': ' . $result->state . ' ' . implode( ' ', $result->field_errors ) );
		}

		return $result->value;
	}

	private function created( string $name, int $id ): int {
		if ( $id < 1 ) {
			$this->stop( 'One of the ' . $name . ' could not be saved.' );
		}
		$this->record['created'][ $name ][] = $id;
		$this->save_record();

		return $id;
	}

	private function set_status( object $repository, array $ids, string $status, string $suffix = '' ): void {
		foreach ( $ids as $id ) {
			$row = $repository->findById( (int) $id );
			if ( null === $row ) {
				WP_CLI::warning( 'Record ' . $id . ' is gone.' );
				continue;
			}
			$row['status'] = $status;
			if ( '' !== $suffix ) {
				$row['internal_code'] = substr( $row['internal_code'], 0, 40 ) . $suffix;
			}
			if ( $repository->save( $row ) < 1 ) {
				WP_CLI::warning( 'Record ' . $id . ' could not be set to ' . $status . '.' );
			}
		}
	}

	private function save_record(): void {
		if ( false === file_put_contents( $this->file, json_encode( $this->record, JSON_PRETTY_PRINT ) . "\n" ) ) {
			WP_CLI::error( 'The record file could not be written, so this stopped.' );
		}
	}

	private function stop( string $why ): never {
		WP_CLI::error( $why . ' Run "undo" with the same settings file and ' . $this->file . ' to put the shop back.' );
	}

	/** Saved delivery prices in open carts are thrown away, so shoppers see the new ones. */
	private function after(): void {
		WC_Cache_Helper::get_transient_version( 'shipping', true );
		wp_cache_flush();
	}
}

( new Cetech_Shop_Delivery() )->run( $args );
