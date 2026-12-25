<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalTexts;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutEmails;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutReceivers;

/** The rows on the Settings screen for the email about refused checkouts, and its test button. */
final class RefusedCheckoutEmailSettings {

	public const ACTION_TEST = 'cetech_de_test_refused_checkout_email';

	private const CAPABILITY = 'manage_delivery_settings';

	private const FIELD = 'refused_checkout_receivers';

	/** The button sits in the settings form but belongs to this one, so that Enter in a field still saves. */
	private const TEST_FORM = 'cetech-de-refused-checkout-test';

	public function __construct(
		private readonly RefusedCheckoutReceivers $receivers = new RefusedCheckoutReceivers(),
		private readonly RefusedCheckoutEmails $emails = new RefusedCheckoutEmails()
	) {
	}

	public function handle_actions( AdminActionHandler $handler ): void {
		if ( ! $handler->verify_post( self::ACTION_TEST, self::ACTION_TEST, self::CAPABILITY, DeliverySettingsPage::SLUG ) ) {
			return;
		}

		$result = $this->emails->send_test();

		if ( 0 === $result['of'] ) {
			$handler->notices()->flash_error( __( 'Enter an email address and save it first. Then send the test.', 'cetech-woocommerce-delivery-engine' ) );
		} elseif ( $result['sent'] < $result['of'] ) {
			/* translators: 1: number of addresses that worked, 2: number of all addresses */
			$handler->notices()->flash_error( sprintf( __( 'WordPress could send the test email to only %1$d of %2$d addresses. Check the addresses, and ask technical support how this shop sends email.', 'cetech-woocommerce-delivery-engine' ), $result['sent'], $result['of'] ) );
		} else {
			$handler->notices()->flash_success( __( 'The test email was handed over for sending. Check that it arrives, and look in the spam folder too.', 'cetech-woocommerce-delivery-engine' ) );
		}

		$handler->redirect( DeliverySettingsPage::SLUG );
	}

	public function render_rows( bool $switch_on ): void {
		$receivers = $this->receivers->all();

		echo '<tr><th scope="row"><label for="cetech-de-refused-checkout-receivers">' . esc_html__( 'Send to', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		printf(
			'<input type="text" class="regular-text" id="cetech-de-refused-checkout-receivers" name="%1$s" value="%2$s" autocomplete="off" aria-describedby="cetech-de-refused-checkout-receivers-help" />',
			esc_attr( self::FIELD ),
			esc_attr( implode( ', ', $receivers ) )
		);
		echo '<p class="description" id="cetech-de-refused-checkout-receivers-help">' . esc_html(
			sprintf(
				/* translators: %d: highest number of addresses */
				__( 'Email addresses of staff, separated by commas, %d at most. Customers never see them.', 'cetech-woocommerce-delivery-engine' ),
				RefusedCheckoutReceivers::MAX
			)
		) . '</p>';

		if ( $switch_on && [] === $receivers ) {
			echo '<p><strong>' . esc_html__( 'There is no address yet, so nobody gets an email.', 'cetech-woocommerce-delivery-engine' ) . '</strong></p>';
		}

		if ( [] !== $receivers ) {
			echo '<p><button type="submit" class="button" form="' . esc_attr( self::TEST_FORM ) . '">' . esc_html__( 'Send a test email', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
			echo '<p class="description">' . esc_html__( 'Goes to the saved addresses. Save your changes first.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		$this->render_last();
		echo '</td></tr>';
	}

	/** Outside the settings form, because one form can't hold another. */
	public function render_test_form(): void {
		echo '<form id="' . esc_attr( self::TEST_FORM ) . '" method="post" action="">';
		AdminFormHelper::nonce_field( self::ACTION_TEST );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_TEST ) . '" /></form>';
	}

	/**
	 * @param array<string, mixed> $post The submitted form, without slashes.
	 *
	 * @return string What was not saved, or an empty text.
	 */
	public function save( array $post ): string {
		$raw = $post[ self::FIELD ] ?? null;

		if ( ! is_string( $raw ) || $this->receivers->save( $raw ) ) {
			return '';
		}

		return sprintf(
			/* translators: %d: highest number of addresses */
			__( 'The addresses for emails about refused checkouts were not saved. Enter full email addresses, separated by commas, %d at most.', 'cetech-woocommerce-delivery-engine' ),
			RefusedCheckoutReceivers::MAX
		);
	}

	/** Shops that block email, such as test shops, can read here what would have been sent. */
	private function render_last(): void {
		$last = $this->emails->last();

		if ( null === $last ) {
			return;
		}

		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: date and time, 2: number of addresses that worked, 3: number of all addresses */
				__( 'Last email: %1$s, handed over for %2$d of %3$d addresses. Whether it arrived is not known here.', 'cetech-woocommerce-delivery-engine' ),
				CheckoutRefusalTexts::moment( $last['at'] ),
				$last['sent'],
				$last['of']
			)
		) . '</p>';
		echo '<details><summary>' . esc_html__( 'Read the last email', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		echo '<p><strong>' . esc_html( $last['subject'] ) . '</strong></p><p>' . nl2br( esc_html( $last['body'] ) ) . '</p></details>';
	}
}
