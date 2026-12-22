<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Events;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Domain\Events\DomainEvent;
use CetechDeliveryEngine\Domain\Events\DomainEventType;

/**
 * Turns one audit log row into a public event: that delivery settings of an area changed, or that
 * delivery checkout was paused or resumed.
 *
 * It says which area changed, not what: values, ids, staff and reasons stay in the audit log.
 * Suppliers, origins and logistics profiles are private, so their rows have no event.
 */
final class AuditEventMapper {

	public const SOURCE = 'audit_log';

	/** @var array<string, string> Audit entity type => public settings area. */
	private const AREAS = [
		'delivery_offer'        => 'delivery_options',
		'destination_zone'      => 'delivery_areas',
		'pickup_location'       => 'pickup_locations',
		'product_delivery_rule' => 'product_settings',
		'configuration_scope'   => 'product_settings',
		'rate_card'             => 'delivery_charges',
	];

	private const PAUSE_TYPES = [
		'pause'       => DomainEventType::CheckoutPaused,
		'update'      => DomainEventType::CheckoutPauseUpdated,
		'resume'      => DomainEventType::CheckoutResumed,
		'auto_resume' => DomainEventType::CheckoutResumed,
	];

	/**
	 * @param array<string, mixed> $row An `audit_log` row.
	 */
	public function map( array $row ): ?DomainEvent {
		$id     = (int) $row['id'];
		$entity = (string) ( $row['entity_type'] ?? '' );
		$action = (string) ( $row['action'] ?? '' );
		$key    = EventCollector::source_key( self::SOURCE, $id );
		$at     = (string) $row['created_at'];

		if ( EmergencyPauseAuditTrail::ENTITY_TYPE === $entity ) {
			$action = str_starts_with( $action, EmergencyPauseAuditTrail::ACTION_PREFIX ) ? substr( $action, strlen( EmergencyPauseAuditTrail::ACTION_PREFIX ) ) : '';
			$type   = self::PAUSE_TYPES[ $action ] ?? null;
			if ( null === $type ) {
				return null;
			}

			return new DomainEvent( $type, $key, 'checkout', $id, $at, DomainEventType::CheckoutResumed === $type ? [ 'automatic' => 'auto_resume' === $action ] : [ 'ends_at' => self::ends_at( $row ) ] );
		}

		$area = self::AREAS[ $entity ] ?? null;

		return null === $area ? null : new DomainEvent( DomainEventType::ConfigurationChanged, $key, 'configuration:' . $area, $id, $at, [ 'area' => $area ] );
	}

	private static function ends_at( array $row ): ?string {
		$after = json_decode( (string) ( $row['new_value'] ?? '' ), true );
		$ends  = is_array( $after ) ? ( $after['ends_at'] ?? null ) : null;

		return is_int( $ends ) ? gmdate( 'Y-m-d\TH:i:s\Z', $ends ) : null;
	}
}
