<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Bulk\Portability;

use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Domain\Configuration\CollectionFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Configuration\ScalarFieldInstruction;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfiguration;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\LogisticsProfile\LogisticsProfileRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupSchedule;
use CetechDeliveryEngine\Domain\Pickup\PickupScheduleStore;
use CetechDeliveryEngine\Domain\ProductRule\ProductDeliveryRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\OriginRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\SupplierRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;

/**
 * Records what one configuration import row changed, and puts it back.
 *
 * Every restore first checks that the record is still as the import left it, and reads the
 * record again afterwards. "rolled_back" is returned only when that read shows the earlier state.
 */
final class ConfigurationImportUndo {

	/** Key of the undo record inside a bulk job item's before_snapshot. */
	public const SNAPSHOT_KEY = 'import_undo';

	private const KIND_ROW       = 'row';
	private const KIND_RULE      = 'rule';
	private const KIND_RULE_LIST = 'rule_list';
	private const KIND_SITE_WIDE = 'site_wide';
	private const KIND_PROFILE   = 'profile';
	private const KIND_SCHEDULE  = 'pickup_schedule';

	public function __construct(
		private readonly DeliveryOfferRepositoryInterface $offers,
		private readonly DestinationZoneRepositoryInterface $zones,
		private readonly DestinationRuleRepositoryInterface $rules,
		private readonly RateCardRepositoryInterface $rates,
		private readonly LogisticsProfileRepositoryInterface $logistics,
		private readonly PickupLocationRepositoryInterface $pickups,
		private readonly SupplierRepositoryInterface $suppliers,
		private readonly OriginRepositoryInterface $origins,
		private readonly ?ScopedConfigurationRepositoryInterface $scopes = null,
		private readonly ?SiteWideDefaultsSettings $settings = null,
		private readonly ?ProductDeliveryRuleRepositoryInterface $product_rules = null,
		private readonly ?CoverageGroupRepositoryInterface $coverage = null,
		private readonly ?PickupScheduleStore $schedules = null
	) {
	}

	/**
	 * @param array<string, mixed>|null $before The row before the import, or null when the import added it.
	 * @return array<string, mixed>
	 */
	public function row_record( int $id, string $code, ?array $before ): array {
		return [
			'kind'   => self::KIND_ROW,
			'id'     => $id,
			'code'   => $code,
			'before' => $before,
		];
	}

	/**
	 * @param list<array<string, mixed>> $before Rules with the same type and value before the import.
	 * @return array<string, mixed>
	 */
	public function rule_record( int $zone_id, string $rule_type, string $rule_value, array $before ): array {
		return [
			'kind'       => self::KIND_RULE,
			'zone_id'    => $zone_id,
			'rule_type'  => $rule_type,
			'rule_value' => $rule_value,
			'before'     => array_map( [ self::class, 'rule' ], $before ),
		];
	}

	/**
	 * @param list<array<string, mixed>> $before The area's whole rule list before the import.
	 * @return array<string, mixed>
	 */
	public function rule_list_record( int $zone_id, array $before ): array {
		return [
			'kind'    => self::KIND_RULE_LIST,
			'zone_id' => $zone_id,
			'before'  => array_map( [ self::class, 'rule' ], $before ),
		];
	}

	/**
	 * @param array<string, mixed> $before
	 * @return array<string, mixed>
	 */
	public function site_wide_record( array $before ): array {
		return [
			'kind'   => self::KIND_SITE_WIDE,
			'before' => $before,
		];
	}

	/** @return array<string, mixed> */
	public function pickup_schedule_record( int $location_id, ?PickupSchedule $before ): array {
		return [
			'kind'        => self::KIND_SCHEDULE,
			'location_id' => $location_id,
			'before'      => null === $before ? null : PortablePickupSchedule::row( $before ),
		];
	}

	/** @return array<string, mixed> */
	public function profile_record( string $profile_key, ?ScopedConfiguration $before ): array {
		$stored = null;
		if ( $before instanceof ScopedConfiguration ) {
			$stored = [
				'fingerprint' => $before->fingerprint(),
				'scalars'     => array_map( static fn ( ScalarFieldInstruction $field ): array => $field->toStorageArray(), $before->scalars ),
				'collections' => array_map( static fn ( CollectionFieldInstruction $field ): array => $field->toStorageArray(), $before->collections ),
			];
		}

		return [
			'kind'        => self::KIND_PROFILE,
			'profile_key' => $profile_key,
			'before'      => $stored,
		];
	}

	/**
	 * Fingerprint of the record as stored now. Empty when it does not exist or cannot be read.
	 *
	 * @param array<string, mixed> $record
	 */
	public function current_fingerprint( string $section, array $record ): string {
		switch ( (string) ( $record['kind'] ?? '' ) ) {
			case self::KIND_ROW:
				$row = $this->find( $section, (int) ( $record['id'] ?? 0 ) );

				return null === $row ? '' : self::row_fingerprint( $row );
			case self::KIND_RULE:
				return self::rules_fingerprint( $this->matching_rules( $record ) );
			case self::KIND_RULE_LIST:
				return self::rules_fingerprint( $this->rules->listByZoneId( (int) ( $record['zone_id'] ?? 0 ) ) );
			case self::KIND_SITE_WIDE:
				return $this->settings instanceof SiteWideDefaultsSettings ? self::hash( $this->settings->read() ) : '';
			case self::KIND_PROFILE:
				return $this->profile( (string) ( $record['profile_key'] ?? '' ) )?->fingerprint() ?? '';
			case self::KIND_SCHEDULE:
				$schedule = $this->schedules?->schedules()[ (int) ( $record['location_id'] ?? 0 ) ] ?? null;

				return null === $schedule ? '' : self::hash( PortablePickupSchedule::row( $schedule ) );
			default:
				return '';
		}
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}
	 */
	public function restore( string $section, array $record, string $after_fingerprint ): array {
		$kind = (string) ( $record['kind'] ?? '' );
		if ( '' === $after_fingerprint || ! array_key_exists( 'before', $record ) || ! in_array( $kind, [ self::KIND_ROW, self::KIND_RULE, self::KIND_RULE_LIST, self::KIND_SITE_WIDE, self::KIND_PROFILE, self::KIND_SCHEDULE ], true ) ) {
			return self::failed( 'undo_data_missing', 'This import did not record what was there before, so nothing was undone for this row.' );
		}

		$current = $this->current_fingerprint( $section, $record );
		if ( $this->is_restored( $record, $current ) ) {
			return $this->was_replaced( $section, $record ) ? self::edited() : self::restored();
		}
		if ( $current !== $after_fingerprint ) {
			return self::edited();
		}

		$refused = match ( $kind ) {
			self::KIND_ROW => $this->restore_row( $section, $record ),
			self::KIND_RULE, self::KIND_RULE_LIST => $this->restore_rules( $record ),
			self::KIND_SITE_WIDE => $this->restore_site_wide( $record ),
			self::KIND_PROFILE => $this->restore_profile( $record ),
			self::KIND_SCHEDULE => $this->restore_pickup_schedule( $record ),
		};
		if ( null !== $refused ) {
			return $refused;
		}
		if ( ! $this->is_restored( $record, $this->current_fingerprint( $section, $record ) ) ) {
			// The caller holds the transaction. Throwing undoes a write that did not give the earlier state back.
			throw new \RuntimeException( 'The earlier settings could not be put back.' );
		}

		return self::restored();
	}

	/** @param array<string, mixed> $record */
	private function is_restored( array $record, string $current_fingerprint ): bool {
		$before = $record['before'];

		return $current_fingerprint === match ( $record['kind'] ) {
			self::KIND_ROW => is_array( $before ) ? self::row_fingerprint( $before ) : '',
			self::KIND_PROFILE => is_array( $before ) ? (string) ( $before['fingerprint'] ?? '' ) : '',
			self::KIND_SITE_WIDE => self::hash( (array) $before ),
			self::KIND_SCHEDULE => is_array( $before ) ? self::hash( $before ) : '',
			default => self::rules_fingerprint( (array) $before ),
		};
	}

	/**
	 * The imported row is gone, but another record now has its code.
	 *
	 * @param array<string, mixed> $record
	 */
	private function was_replaced( string $section, array $record ): bool {
		$code = (string) ( $record['code'] ?? '' );

		return self::KIND_ROW === $record['kind'] && null === $record['before'] && '' !== $code
			&& null !== $this->store( $section )?->findByCode( $code );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}|null
	 */
	private function restore_row( string $section, array $record ): ?array {
		$store = $this->store( $section );
		$id    = (int) $record['id'];
		if ( null === $store ) {
			return self::failed( 'unsupported_section', 'This kind of row cannot be undone.' );
		}
		if ( is_array( $record['before'] ) ) {
			return (int) $store->save( $record['before'] ) > 0 ? null : self::failed( 'restore_failed', 'The earlier settings could not be saved.' );
		}
		if ( 'rate_cards' === $section && $this->rates->countOrderSnapshotReferences( $id ) > 0 ) {
			return $this->rates->softDelete( $id )
				? self::skipped( 'used_by_order', 'An order already uses this Delivery Charge, so it was switched off and not removed.' )
				: self::failed( 'restore_failed', 'An order already uses this Delivery Charge, and it could not be switched off.' );
		}
		if ( $this->is_in_use( $section, $id ) ) {
			return self::skipped( 'still_in_use', 'Other settings still use this record, so it was kept.' );
		}

		return $store->hardDelete( $id ) ? null : self::failed( 'delete_failed', 'The imported record could not be removed.' );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}|null
	 */
	private function restore_rules( array $record ): ?array {
		$zone_id = (int) $record['zone_id'];
		$next    = (array) $record['before'];
		if ( self::KIND_RULE === $record['kind'] ) {
			$before = $next;
			$next   = [];
			foreach ( $this->rules->listByZoneId( $zone_id ) as $rule ) {
				if ( ! self::is_same_rule( $rule, $record ) ) {
					$next[] = $rule;
					continue;
				}
				// The earlier rules take the place of the first imported one.
				array_push( $next, ...$before );
				$before = [];
			}
		}

		return $this->rules->replaceForZone( $zone_id, $next ) ? null : self::failed( 'restore_failed', 'The earlier Delivery Area rules could not be saved.' );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}|null
	 */
	private function restore_site_wide( array $record ): ?array {
		if ( ! $this->settings instanceof SiteWideDefaultsSettings ) {
			return self::failed( 'site_wide_unavailable', 'Site-wide defaults are not available on this install.' );
		}
		$imported = $this->settings->read();
		$this->settings->save( (array) $record['before'] );
		if ( $this->is_restored( $record, self::hash( $this->settings->read() ) ) ) {
			return null;
		}
		// Options are cached outside the transaction, so put the imported value back by hand.
		$this->settings->save( $imported );

		return self::failed( 'restore_failed', 'The earlier site-wide defaults could not be saved.' );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}|null
	 */
	private function restore_profile( array $record ): ?array {
		$key     = (string) $record['profile_key'];
		$current = $this->profile( $key );
		if ( ! $this->scopes instanceof ScopedConfigurationRepositoryInterface || ! $current instanceof ScopedConfiguration ) {
			return self::failed( 'profile_defaults_unavailable', 'Profile defaults cannot be undone here.' );
		}
		$before = $record['before'];
		if ( ! is_array( $before ) ) {
			return $this->scopes->deleteScope( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, $key )
				? null
				: self::failed( 'delete_failed', 'The imported profile defaults could not be removed.' );
		}
		$scalars     = [];
		$collections = [];
		foreach ( (array) ( $before['scalars'] ?? [] ) as $field => $stored ) {
			$scalars[ $field ] = ScalarFieldInstruction::fromStorage( (string) $field, (string) $stored['mode'], $stored['value'] ?? null, (string) ( $stored['value_type'] ?? 'string' ) );
		}
		foreach ( (array) ( $before['collections'] ?? [] ) as $field => $stored ) {
			$collections[ $field ] = CollectionFieldInstruction::fromStorage( (string) $field, (string) $stored['mode'], $stored['members'] ?? [] );
		}
		$this->scopes->saveScopedConfiguration( new ScopedConfiguration( $current->scope, $scalars, $collections ) );

		return null;
	}

	/**
	 * @param array<string, mixed> $record
	 * @return array{outcome: string, error_code: ?string, error_summary: ?string}|null
	 */
	private function restore_pickup_schedule( array $record ): ?array {
		if ( null === $this->schedules ) {
			return self::failed( 'pickup_schedules_unavailable', 'Pickup hours and capacity cannot be undone here.' );
		}
		$location_id = (int) $record['location_id'];
		if ( is_array( $record['before'] ) ) {
			$this->schedules->save( PortablePickupSchedule::schedule( $location_id, $record['before'] ) );
		} else {
			$this->schedules->delete_schedule( $location_id );
		}

		return null;
	}

	/** A location with its own hours, or with orders still to be collected there, is kept. */
	private function pickup_location_is_planned( int $id ): bool {
		if ( null === $this->schedules ) {
			return false;
		}
		$now = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );

		return isset( $this->schedules->schedules()[ $id ] ) || [] !== $this->schedules->booked( $id, $now->modify( '-1 day' )->format( 'Y-m-d' ), $now );
	}

	private function is_in_use( string $section, int $id ): bool {
		return match ( $section ) {
			'delivery_options'   => $this->rates->countByDeliveryOfferId( $id ) > 0
				|| $this->profile_defaults_use( ConfigurationFieldKey::DELIVERY_OFFER_IDS, $id ),
			'delivery_areas'     => $this->rates->countByDestinationZoneId( $id ) > 0
				|| [] !== $this->rules->listByZoneId( $id )
				|| [] !== ( $this->coverage?->list_by_zone( $id ) ?? [] ),
			'logistics_profiles' => $this->rates->countByLogisticsProfileId( $id ) > 0
				|| ( $this->product_rules?->countByLogisticsProfileId( $id ) ?? 0 ) > 0
				|| $this->profile_defaults_use( ConfigurationFieldKey::LOGISTICS_PROFILE_ID, $id ),
			'suppliers'          => $this->origins->countBySupplierId( $id ) > 0
				|| ( $this->product_rules?->countBySupplierId( $id ) ?? 0 ) > 0
				|| $this->rate_cards_use( 'supplier_id', $id )
				|| $this->profile_defaults_use( ConfigurationFieldKey::SUPPLIER_ID, $id ),
			'origins'            => ( $this->product_rules?->countByOriginId( $id ) ?? 0 ) > 0
				|| $this->rate_cards_use( 'origin_id', $id )
				|| $this->profile_defaults_use( ConfigurationFieldKey::ORIGIN_ID, $id ),
			'pickup_locations'   => $this->profile_defaults_use( ConfigurationFieldKey::PICKUP_LOCATION_ID, $id )
				|| $this->pickup_location_is_planned( $id ),
			default              => false,
		};
	}

	private function rate_cards_use( string $column, int $id ): bool {
		foreach ( EntityKeysetPager::iterate( $this->rates ) as $card ) {
			if ( $id === (int) ( $card[ $column ] ?? 0 ) ) {
				return true;
			}
		}

		return false;
	}

	private function profile_defaults_use( string $field, int $id ): bool {
		foreach ( $this->scopes?->findByScope( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID ) ?? [] as $defaults ) {
			if ( isset( $defaults->scalars[ $field ] ) && $id === (int) $defaults->scalars[ $field ]->value ) {
				return true;
			}
			if ( isset( $defaults->collections[ $field ] ) && in_array( $id, array_map( 'intval', $defaults->collections[ $field ]->members ), true ) ) {
				return true;
			}
		}

		return false;
	}

	private function store( string $section ): ?object {
		return match ( $section ) {
			'delivery_options'   => $this->offers,
			'delivery_areas'     => $this->zones,
			'logistics_profiles' => $this->logistics,
			'pickup_locations'   => $this->pickups,
			'suppliers'          => $this->suppliers,
			'origins'            => $this->origins,
			'rate_cards'         => $this->rates,
			default              => null,
		};
	}

	/** @return array<string, mixed>|null */
	private function find( string $section, int $id ): ?array {
		return $id > 0 ? $this->store( $section )?->findById( $id ) : null;
	}

	private function profile( string $key ): ?ScopedConfiguration {
		return $this->scopes?->findByScopeAndSlice( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, $key );
	}

	/**
	 * @param array<string, mixed> $record
	 * @return list<array<string, mixed>>
	 */
	private function matching_rules( array $record ): array {
		return array_values(
			array_filter(
				$this->rules->listByZoneId( (int) ( $record['zone_id'] ?? 0 ) ),
				static fn ( array $rule ): bool => self::is_same_rule( $rule, $record )
			)
		);
	}

	/**
	 * @param array<string, mixed> $rule
	 * @param array<string, mixed> $other
	 */
	private static function is_same_rule( array $rule, array $other ): bool {
		return (string) ( $rule['rule_type'] ?? '' ) === (string) ( $other['rule_type'] ?? '' )
			&& (string) ( $rule['rule_value'] ?? '' ) === (string) ( $other['rule_value'] ?? '' );
	}

	/**
	 * The stored columns of a Delivery Area rule that an import can set.
	 *
	 * @param array<string, mixed> $rule
	 * @return array{rule_type: string, rule_value: string, match_mode: string, priority: int}
	 */
	public static function rule( array $rule ): array {
		return [
			'rule_type'  => (string) ( $rule['rule_type'] ?? '' ),
			'rule_value' => (string) ( $rule['rule_value'] ?? '' ),
			'match_mode' => (string) ( $rule['match_mode'] ?? 'exact' ),
			'priority'   => (int) ( $rule['priority'] ?? 100 ),
		];
	}

	/** @param array<int, array<string, mixed>> $rules */
	private static function rules_fingerprint( array $rules ): string {
		$lines = array_map( static fn ( array $rule ): string => self::hash( self::rule( $rule ) ), array_values( $rules ) );
		sort( $lines );

		return self::hash( $lines );
	}

	/** @param array<string, mixed> $row */
	private static function row_fingerprint( array $row ): string {
		unset( $row['created_at'], $row['updated_at'] );
		// Imports made before price rules existed recorded no such key.
		if ( [] === ( $row[ PriceRules::KEY ] ?? null ) ) {
			unset( $row[ PriceRules::KEY ] );
		}
		ksort( $row );

		return self::hash( array_map( static fn ( mixed $value ): mixed => is_scalar( $value ) ? (string) $value : $value, $row ) );
	}

	/** @param array<int|string, mixed> $value */
	private static function hash( array $value ): string {
		return hash( 'sha256', json_encode( $value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	/** @return array{outcome: string, error_code: ?string, error_summary: ?string} */
	private static function restored(): array {
		return [
			'outcome'       => 'rolled_back',
			'error_code'    => null,
			'error_summary' => null,
		];
	}

	/** @return array{outcome: string, error_code: ?string, error_summary: ?string} */
	private static function edited(): array {
		return self::skipped( 'edited_after_job', 'This item was edited after the import, so it was left as it is.' );
	}

	/** @return array{outcome: string, error_code: ?string, error_summary: ?string} */
	private static function skipped( string $code, string $summary ): array {
		return [
			'outcome'       => 'rollback_skipped',
			'error_code'    => $code,
			'error_summary' => $summary,
		];
	}

	/** @return array{outcome: string, error_code: ?string, error_summary: ?string} */
	private static function failed( string $code, string $summary ): array {
		return [
			'outcome'       => 'rollback_failed',
			'error_code'    => $code,
			'error_summary' => $summary,
		];
	}
}
