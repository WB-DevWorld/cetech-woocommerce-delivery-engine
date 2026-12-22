<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Application\Shipment\ShipmentStatusEmailContent;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Requirements;

/**
 * Adds the shipment status emails to WooCommerce while the switch and shipment records are on.
 */
final class ShipmentStatusEmails {

	public const FLAG = 'enable_shipment_status_emails';

	/** @var list<class-string<ShipmentStatusEmail>> */
	public const EMAILS = [
		DispatchedEmail::class,
		OutForDeliveryEmail::class,
		DeliveredEmail::class,
		FailedAttemptEmail::class,
		DelayedEmail::class,
		ReadyForCollectionEmail::class,
	];

	public function __construct(
		private readonly FeatureFlags $flags,
		private readonly Requirements $requirements,
		private readonly ShipmentStatusEmailContent $details
	) {
	}

	public function register(): void {
		if ( ! $this->flags->is_enabled( self::FLAG )
			|| ! $this->flags->is_enabled( 'enable_shipment_records' )
			|| ! $this->requirements->is_woocommerce_active()
		) {
			return;
		}

		add_filter( 'woocommerce_email_actions', [ $this, 'add_action_name' ] );
		add_filter( 'woocommerce_email_classes', [ $this, 'add_emails' ] );
	}

	/**
	 * WooCommerce loads its mailer, and defers sending when the store asks for that, for these actions.
	 */
	public function add_action_name( mixed $actions ): array {
		return [ ...array_values( (array) $actions ), ShipmentStatusService::STATUS_RECORDED_ACTION ];
	}

	public function add_emails( mixed $emails ): array {
		$emails = (array) $emails;

		foreach ( self::EMAILS as $class ) {
			$emails[ 'CETECH_DE_' . substr( $class, (int) strrpos( $class, '\\' ) + 1 ) ] = new $class( $this->details );
		}

		return $emails;
	}
}
