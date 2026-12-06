<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;

/**
 * The pause banner on every Delivery Engine admin screen (Frank's decision 4, staff view).
 *
 * While checkout is paused it states, in words, the state, the reason, who paused it and since
 * when, and the end time. When the state cannot be read it says so, because checkout with
 * delivery or pickup choices is refused until it can. While checkout is open it says so only
 * on the Settings page that holds the pause screen.
 */
final class EmergencyPauseBanner {

	/** The capabilities that open a Delivery Engine screen (AdminMenu), plus administrators. */
	private const STAFF_CAPABILITIES = [
		Capabilities::VIEW,
		'manage_delivery_settings',
		Capabilities::SITE_WIDE,
		'manage_delivery_offers',
		'manage_delivery_zones',
		Capabilities::PICKUP,
		'manage_delivery_rate_cards',
		'manage_product_delivery_rules',
		'import_delivery_data',
		'manage_logistics_profiles',
		'manage_private_sources',
		'manage_shipments',
		'manage_options',
	];

	public function __construct(
		private readonly EmergencyPauseService $service,
		private readonly EmergencyPauseStaffView $view
	) {}

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	/** Delivery Engine page slugs start with `cetech-delivery-engine` or `cetech-de-`. */
	public static function is_delivery_engine_page( string $page ): bool {
		return AdminMenu::PARENT_SLUG === $page || str_starts_with( $page, AdminMenu::PARENT_SLUG . '-' ) || str_starts_with( $page, 'cetech-de-' );
	}

	public function render(): void {
		if ( ! is_admin() || ! self::is_delivery_engine_page( self::current_page() ) || ! self::staff() ) {
			return;
		}
		try {
			$snapshot = $this->service->current();
		} catch ( \Throwable ) {
			echo '<div class="notice notice-warning cetech-de-emergency-pause-banner"><p><strong>' . esc_html__( 'Delivery checkout state could not be read.', 'cetech-woocommerce-delivery-engine' ) . '</strong> '
				. esc_html__( 'Until it can be read, checkouts with delivery or pickup choices are refused.', 'cetech-woocommerce-delivery-engine' ) . '</p></div>';

			return;
		}
		$record = $snapshot->record;
		if ( ! $record->paused() ) {
			// On the pause screen itself the open state is stated too; elsewhere it adds nothing.
			if ( DeliverySettingsPage::SLUG === self::current_page() ) {
				echo '<div class="notice notice-info cetech-de-emergency-pause-banner"><p><strong>' . esc_html( $this->view->state_sentence( $record ) ) . '</strong></p></div>';
			}

			return;
		}
		echo '<div class="notice notice-error cetech-de-emergency-pause-banner">';
		echo '<p><strong>' . esc_html( $this->view->state_sentence( $record ) ) . '</strong> '
			. esc_html__( 'Customers cannot place new orders with delivery or pickup choices. Paid orders and shipments continue.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		/* translators: %s: the reason staff gave for the pause. */
		echo '<p>' . esc_html( sprintf( __( 'Reason: %s', 'cetech-woocommerce-delivery-engine' ), $this->view->reason( $record ) ) ) . '</p>';
		echo '<p>' . esc_html( $this->view->paused_since_sentence( $record ) ) . ' ' . esc_html( $this->view->end_time_sentence( $record ) ) . '</p>';
		if ( current_user_can( 'manage_delivery_settings' ) || current_user_can( 'manage_options' ) ) {
			$url = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=' . DeliverySettingsPage::SLUG ) . '#' . EmergencyPauseControlScreen::ANCHOR : '';
			if ( '' !== $url ) {
				echo '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Review the checkout pause', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
			}
		}
		echo '</div>';
	}

	private static function current_page(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? wp_unslash( $_GET['page'] ) : '';

		return is_string( $page ) ? sanitize_key( $page ) : '';
	}

	private static function staff(): bool {
		if ( AdminPageAccess::current_user_is_restricted() ) {
			return false;
		}
		foreach ( self::STAFF_CAPABILITIES as $capability ) {
			if ( current_user_can( $capability ) ) {
				return true;
			}
		}

		return false;
	}
}
