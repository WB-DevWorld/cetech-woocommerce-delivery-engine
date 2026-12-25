<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutEmails;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;

/**
 * Emails to staff about refused checkouts.
 *
 * With `enable_refused_checkout_emails` off (the default), or without an address, nothing is planned
 * or sent. The background callback stays, so that a task planned earlier ends quietly.
 */
final class RefusedCheckoutEmailsModule implements PluginModule {

	public const SWITCH = 'enable_refused_checkout_emails';

	public function id(): string {
		return 'refused_checkout_emails';
	}

	public function register( ServiceContainer $container ): void {
		$container->singleton( RefusedCheckoutEmails::class, static fn (): RefusedCheckoutEmails => new RefusedCheckoutEmails() );
	}

	public function boot( ServiceContainer $container ): void {
		$is_on = static fn (): bool => $container->has( FeatureFlags::class ) && $container->get( FeatureFlags::class )->is_enabled( self::SWITCH );

		add_action(
			RefusedCheckoutEmails::HOOK,
			static function () use ( $container, $is_on ): void {
				if ( $is_on() ) {
					$container->get( RefusedCheckoutEmails::class )->send();
				}
			}
		);

		if ( $is_on() ) {
			add_action(
				CheckoutRefusalAlerts::RECORDED_ACTION,
				static function ( mixed $reason = '' ) use ( $container ): void {
					$container->get( RefusedCheckoutEmails::class )->plan( $reason );
				}
			);
		}
	}
}
