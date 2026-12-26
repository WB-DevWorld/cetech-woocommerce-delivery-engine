<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Presentation\Admin\Holidays\HolidaysPage;

/**
 * The way back to the Setup Guide from the full pages it sends staff to.
 *
 * It reads the saved progress, so the link is still there after a save, a refresh or a new
 * sign-in, and it disappears by itself once the set-up is finished.
 */
final class SetupGuideReturn {

	/** The pages that belong to a step of the Setup Guide. */
	private const PAGES = [
		DeliverySettingsHomePage::SLUG,
		DeliveryOffersPage::SLUG,
		DestinationZonesPage::SLUG,
		LocationPacksPage::SLUG,
		RateCardsPage::SLUG,
		PickupLocationsPage::SLUG,
		HolidaysPage::SLUG,
	];

	public function __construct( private readonly SetupWizardProgress $progress ) {
	}

	public function register(): void {
		add_action( 'admin_notices', [ $this, 'render' ] );
	}

	public function render(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses whether a link is shown.
		$page = isset( $_GET['page'] ) && is_scalar( $_GET['page'] ) ? sanitize_key( (string) wp_unslash( $_GET['page'] ) ) : '';
		if ( ! in_array( $page, self::PAGES, true ) || ! current_user_can( 'manage_delivery_settings' ) ) {
			return;
		}

		$state = $this->progress->read();
		$open  = $state['review_mode'] || in_array(
			$state['status'],
			[ SetupWizardProgress::STATUS_IN_PROGRESS, SetupWizardProgress::STATUS_READY_TO_APPLY ],
			true
		);
		if ( ! $open ) {
			return;
		}

		echo '<div class="notice notice-info cetech-de-setup-return"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: number of the present step, 2: number of steps */
				__( 'You are setting up delivery: step %1$d of %2$d. Your place is kept.', 'cetech-woocommerce-delivery-engine' ),
				$state['step'],
				6
			)
		);
		echo ' <a class="button" href="' . esc_url( add_query_arg( 'page', SetupWizardPage::SLUG, admin_url( 'admin.php' ) ) ) . '">'
			. esc_html__( 'Back to the Setup Guide', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		echo '</p></div>';
	}
}
