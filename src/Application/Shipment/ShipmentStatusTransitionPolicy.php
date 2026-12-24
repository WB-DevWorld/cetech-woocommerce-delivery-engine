<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Shipment;

use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;

/**
 * Authoritative normal shipment status transition matrix.
 *
 * Corrective changes are a separate path and are not listed here.
 */
final class ShipmentStatusTransitionPolicy {

	/**
	 * Each step is one that staff record after it happened. "Ready for collection" always follows
	 * preparation, never payment.
	 *
	 * @param string $fulfilment_choice The record's own choice. A pickup and a delivery take different steps.
	 *
	 * @return list<ShipmentStatus>
	 */
	public static function normal_targets( ShipmentStatus $from, string $fulfilment_choice = '' ): array {
		$targets = match ( $from ) {
			ShipmentStatus::AwaitingFulfilment => [
				ShipmentStatus::Processing,
				ShipmentStatus::Cancelled,
			],
			ShipmentStatus::Processing => [
				ShipmentStatus::Dispatched,
				ShipmentStatus::ReadyForCollection,
				ShipmentStatus::Delayed,
				ShipmentStatus::Cancelled,
			],
			ShipmentStatus::Dispatched => [
				ShipmentStatus::InTransit,
				ShipmentStatus::OutForDelivery,
				ShipmentStatus::Delayed,
			],
			ShipmentStatus::InTransit => [
				ShipmentStatus::OutForDelivery,
				ShipmentStatus::Delivered,
				ShipmentStatus::Delayed,
			],
			ShipmentStatus::OutForDelivery => [
				ShipmentStatus::Delivered,
				ShipmentStatus::FailedAttempt,
				ShipmentStatus::Delayed,
			],
			ShipmentStatus::FailedAttempt => [
				ShipmentStatus::OutForDelivery,
				ShipmentStatus::ReturnedToStore,
				ShipmentStatus::Delayed,
			],
			ShipmentStatus::ReturnedToStore => [
				ShipmentStatus::Processing,
				ShipmentStatus::Cancelled,
			],
			ShipmentStatus::ReadyForCollection => [
				ShipmentStatus::Collected,
				ShipmentStatus::Delayed,
				ShipmentStatus::Cancelled,
			],
			ShipmentStatus::Delayed => [
				ShipmentStatus::Processing,
				ShipmentStatus::Dispatched,
				ShipmentStatus::InTransit,
				ShipmentStatus::OutForDelivery,
				ShipmentStatus::ReturnedToStore,
				ShipmentStatus::ReadyForCollection,
				ShipmentStatus::Delivered,
				ShipmentStatus::Cancelled,
			],
			ShipmentStatus::Delivered, ShipmentStatus::Collected, ShipmentStatus::Cancelled => [],
		};

		return array_values(
			array_filter( $targets, static fn ( ShipmentStatus $target ): bool => $target->applies_to( $fulfilment_choice ) )
		);
	}

	public static function allows_normal( ShipmentStatus $from, ShipmentStatus $to, string $fulfilment_choice = '' ): bool {
		foreach ( self::normal_targets( $from, $fulfilment_choice ) as $allowed ) {
			if ( $allowed === $to ) {
				return true;
			}
		}

		return false;
	}

	public static function is_terminal( ShipmentStatus $status ): bool {
		return in_array( $status, [ ShipmentStatus::Delivered, ShipmentStatus::Collected, ShipmentStatus::Cancelled ], true );
	}

	public static function allows_automatic_cancel( ShipmentStatus $from ): bool {
		return ShipmentStatus::AwaitingFulfilment === $from
			|| ShipmentStatus::Processing === $from;
	}

	/**
	 * Statuses that keep a record in Needs Attention until staff move it on.
	 *
	 * @return list<ShipmentStatus>
	 */
	public static function attention_statuses(): array {
		return [ ShipmentStatus::Delayed, ShipmentStatus::FailedAttempt, ShipmentStatus::ReturnedToStore ];
	}

	/**
	 * Goods that were set aside for a customer, or left the store at any point, need a person to
	 * decide what happens to them. They are never cancelled automatically.
	 */
	public static function has_physically_progressed( ShipmentStatus $status ): bool {
		return in_array(
			$status,
			[
				ShipmentStatus::Dispatched,
				ShipmentStatus::InTransit,
				ShipmentStatus::Delayed,
				ShipmentStatus::Delivered,
				ShipmentStatus::OutForDelivery,
				ShipmentStatus::FailedAttempt,
				ShipmentStatus::ReturnedToStore,
				ShipmentStatus::ReadyForCollection,
				ShipmentStatus::Collected,
			],
			true
		);
	}

	public static function requires_reason( ShipmentStatus $from, ShipmentStatus $to, bool $correction ): bool {
		if ( $correction ) {
			return true;
		}

		if ( in_array( $to, [ ShipmentStatus::Delayed, ShipmentStatus::Cancelled, ShipmentStatus::FailedAttempt, ShipmentStatus::ReturnedToStore ], true ) ) {
			return true;
		}

		return ShipmentStatus::Delayed === $from;
	}
}
