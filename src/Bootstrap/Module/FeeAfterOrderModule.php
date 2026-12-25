<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderSettings;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeOrderFactory;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotGate;
use CetechDeliveryEngine\Application\Pickup\PickupLocationAddressFormatter;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Integrations\FeeAfterOrder\FeeAfterOrderHooks;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder\DeliveryFeesPage;
use CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder\BlocksFeeWording;
use CetechDeliveryEngine\Presentation\Frontend\FeeAfterOrder\FeeAnswerPanel;
use CetechDeliveryEngine\Support\Logger;

/**
 * Order first, delivery fee afterwards; see docs/operations/DELIVERY_FEE_AFTER_ORDER.md.
 *
 * With `enable_delivery_fee_after_order` off (the default) no order can be placed without a delivery
 * price. Orders that were placed while it was on can still be offered a fee, answered and paid.
 */
final class FeeAfterOrderModule implements PluginModule {

	public const SWITCH = 'enable_delivery_fee_after_order';

	public function id(): string {
		return 'fee_after_order';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton(
			FeeAfterOrderService::class,
			static fn ( ServiceContainer $c ): FeeAfterOrderService => new FeeAfterOrderService(
				new FeeOrderFactory(),
				new CashOnDeliveryGateways(),
				$c->get( AuditLogRepositoryInterface::class ),
				$c->get( Logger::class ),
				static fn ( \WC_Order $order ) => self::release( $c, $order ),
				static fn (): array => self::pickup_places( $c )
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		FeeAfterOrder::install( null );
		$service = static fn (): FeeAfterOrderService => $container->get( FeeAfterOrderService::class );
		( new FeeAfterOrderHooks( $service, $container->has( Logger::class ) ? $container->get( Logger::class ) : new Logger() ) )->register();
		( new FeeAnswerPanel( $service ) )->register();

		if ( is_admin() ) {
			( new DeliveryFeesPage( $service, static fn (): DeliveryOfferRepositoryInterface => $container->get( DeliveryOfferRepositoryInterface::class ), static fn (): AdminActionHandler => $container->get( AdminActionHandler::class ), static fn (): bool => self::switched_on( $container ) ) )->register();
		}

		if ( ! self::switched_on( $container ) ) {
			return;
		}

		FeeAfterOrder::install(
			static function ( int $offer_id, array $destination ): bool {
				return FeeAfterOrderSettings::load()->covers( $offer_id, $destination, (string) WC()->countries->get_base_country() );
			},
			static fn (): array => FeeAfterOrderSettings::load()->active_countries( (string) WC()->countries->get_base_country() )
		);
		( new BlocksFeeWording() )->register();
	}

	/** The order keeps the choice in its saved delivery details, so without those there is nothing to agree about. */
	private static function switched_on( ServiceContainer $container ): bool {
		$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : null;

		return null !== $flags && $flags->is_enabled( self::SWITCH ) && $flags->is_enabled( OrderDeliverySnapshotGate::SNAPSHOT_FLAG );
	}

	/** A paid order gets its shipment now. For one that is paid at the door, staff are asked to make it, as always. */
	private static function release( ServiceContainer $container, \WC_Order $order ): void {
		$evaluator = $container->get( CodAwaitingShipmentEvaluator::class );

		if ( $evaluator->has_payment_evidence( $order ) ) {
			$container->get( ShipmentService::class )->create_for_paid_order( $order, ShipmentEventSource::Retry );
		} else {
			$evaluator->sync( $order );
		}
	}

	/** @return list<array{id: int, name: string, address: string}> */
	private static function pickup_places( ServiceContainer $container ): array {
		$places = [];

		foreach ( $container->get( PickupLocationRepositoryInterface::class )->list( [ 'status' => RecordStatus::Active->value, 'limit' => 50 ] ) as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) > 0 && RecordStatus::Active->value === (string) ( $row['status'] ?? '' ) ) {
				$places[] = [
					'id'      => (int) $row['id'],
					'name'    => trim( (string) ( $row['location_name'] ?? '' ) ),
					'address' => PickupLocationAddressFormatter::format( (string) ( $row['public_address'] ?? '' ) ),
				];
			}
		}

		return $places;
	}
}
