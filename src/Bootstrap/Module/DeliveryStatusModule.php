<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLookup;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSender;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Webhooks\WpHttpWebhookTransport;
use CetechDeliveryEngine\Presentation\Frontend\CustomerShipmentRenderer;
use CetechDeliveryEngine\Presentation\Frontend\DeliveryStatusPage;

/**
 * The page where customers follow a delivery, and the WhatsApp messages that link to it.
 *
 * Two switches, both off by default. WhatsApp also needs the page, because customers agree to the
 * messages there and stop them there. With the page's switch off, only its shortcode is known and
 * prints nothing.
 */
final class DeliveryStatusModule implements PluginModule {

	public const SWITCH = DeliveryStatusLinks::FLAG;

	public function id(): string {
		return 'delivery_status';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( DeliveryStatusLinks::class, static fn ( ServiceContainer $c ): DeliveryStatusLinks => new DeliveryStatusLinks( $c->get( FeatureFlags::class ) ) );
		$container->singleton( WhatsAppSettings::class, static fn ( ServiceContainer $c ): WhatsAppSettings => new WhatsAppSettings( $c->get( FeatureFlags::class ), new WebhookSecretBox() ) );
		$container->singleton(
			DeliveryStatusPage::class,
			static fn ( ServiceContainer $c ): DeliveryStatusPage => new DeliveryStatusPage(
				$c->get( DeliveryStatusLinks::class ),
				new DeliveryStatusLookup( $c->get( DeliveryStatusLinks::class ), $c->get( ShipmentRepositoryInterface::class ) ),
				$c->get( CustomerShipmentQuery::class ),
				$c->get( CustomerShipmentRenderer::class ),
				$c->get( WhatsAppSettings::class )
			)
		);
		$container->singleton(
			WhatsAppSender::class,
			static fn ( ServiceContainer $c ): WhatsAppSender => new WhatsAppSender(
				$c->get( WhatsAppSettings::class ),
				$c->get( DeliveryStatusLinks::class ),
				$c->get( ShipmentRepositoryInterface::class ),
				new WpHttpWebhookTransport()
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		add_shortcode( DeliveryStatusLinks::SHORTCODE, static fn (): string => $container->get( DeliveryStatusPage::class )->render() );

		$flags = $container->get( FeatureFlags::class );

		if ( ! $flags->is_enabled( self::SWITCH ) || ! $flags->is_enabled( 'enable_shipment_records' ) ) {
			return;
		}

		$container->get( DeliveryStatusPage::class )->register();

		if ( $flags->is_enabled( WhatsAppSettings::FLAG ) ) {
			$container->get( WhatsAppSender::class )->register();
		}
	}
}
