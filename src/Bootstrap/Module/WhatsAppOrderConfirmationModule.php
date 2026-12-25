<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationMessage;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Frontend\WhatsAppOrderConfirmation;

/**
 * An order confirmation that customers send to the shop from their own WhatsApp; see
 * docs/operations/WHATSAPP_ORDER_CONFIRMATION.md.
 *
 * Off by default, and nothing is shown before the shop's WhatsApp number is saved. It has nothing to do
 * with the automatic messages in DeliveryStatusModule: the plugin sends nothing here.
 */
final class WhatsAppOrderConfirmationModule implements PluginModule {

	public const SWITCH = OrderConfirmationSettings::FLAG;

	public function id(): string {
		return 'whatsapp_order_confirmation';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( OrderConfirmationSettings::class, static fn ( ServiceContainer $c ): OrderConfirmationSettings => new OrderConfirmationSettings( $c->get( FeatureFlags::class ) ) );
		$container->singleton(
			WhatsAppOrderConfirmation::class,
			static fn ( ServiceContainer $c ): WhatsAppOrderConfirmation => new WhatsAppOrderConfirmation(
				$c->get( OrderConfirmationSettings::class ),
				static fn (): OrderConfirmationMessage => new OrderConfirmationMessage( $c->has( CustomerOrderDeliverySummaryBuilder::class ) ? $c->get( CustomerOrderDeliverySummaryBuilder::class ) : null )
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		if ( $container->get( OrderConfirmationSettings::class )->is_ready() ) {
			$container->get( WhatsAppOrderConfirmation::class )->register();
		}
	}
}
