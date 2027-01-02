<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\DateRulesClockCheck;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseBanner;
use CetechDeliveryEngine\Presentation\Admin\PromiseConfigurationPage;

/** Tells staff, on the dashboard and on every Delivery Engine page, that delivery dates are missing in the shop. */
final class DateRulesClockNotice {

	public function __construct( private readonly DateRulesClockCheck $check ) {}

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	public function render(): void {
		global $pagenow;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen detection.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ( 'index.php' !== $pagenow || '' !== $page ) && ! EmergencyPauseBanner::is_delivery_engine_page( $page ) ) {
			return;
		}
		if ( AdminPageAccess::current_user_is_restricted() || ( ! current_user_can( PromiseRulesScreen::CAPABILITY ) && ! current_user_can( 'manage_options' ) ) ) {
			return;
		}
		try {
			$outdated = $this->check->outdated( new \DateTimeImmutable() );
		} catch ( \Throwable ) {
			// Unreadable rules have their own message on the page that holds them.
			return;
		}
		if ( 0 === $outdated ) {
			return;
		}

		echo '<div class="notice notice-error cetech-de-date-rules-clock"><p><strong>' . esc_html__( 'Delivery dates are missing in your shop.', 'cetech-woocommerce-delivery-engine' ) . '</strong> '
			. esc_html(
				sprintf(
					/* translators: %d: number of published date rules. */
					_n( '%d published date rule was made with other time zone data than this website uses now, so it is not applied. Customers can still order.', '%d published date rules were made with other time zone data than this website uses now, so they are not applied. Customers can still order.', $outdated, 'cetech-woocommerce-delivery-engine' ),
					$outdated
				)
			) . '</p><p>'
			. esc_html__( 'To repair it, choose “Edit as a new draft” beside each published rule, choose Save draft without changing anything, and publish that draft.', 'cetech-woocommerce-delivery-engine' )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=' . PromiseConfigurationPage::SLUG ) ) . '">' . esc_html__( 'Open Delivery promises', 'cetech-woocommerce-delivery-engine' ) . '</a></p></div>';
	}
}
