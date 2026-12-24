<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;

/** The "Refused checkouts" part of Needs Attention. */
final class CheckoutRefusalSection {

	public const ACTION_MARK_CHECKED = 'cetech_de_mark_refused_checkouts_checked';

	/** Seeing the alert is for everyone who can open the page; clearing it is for who can fix the settings. */
	public const CAPABILITY = 'manage_product_delivery_rules';

	public function __construct(
		private readonly CheckoutRefusalAlerts $alerts,
		private readonly AdminActionHandler $action_handler
	) {
	}

	public function handle_action(): void {
		if ( ! $this->action_handler->verify_post( self::ACTION_MARK_CHECKED, self::ACTION_MARK_CHECKED, self::CAPABILITY, NeedsAttentionPage::SLUG ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$checked = $this->alerts->mark_checked(
			sanitize_key( wp_unslash( (string) ( $_POST['reason'] ?? '' ) ) ),
			absint( wp_unslash( (string) ( $_POST['seen_count'] ?? '' ) ) ),
			absint( wp_unslash( (string) ( $_POST['seen_first_at'] ?? '' ) ) )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( $checked ) {
			$this->action_handler->notices()->flash_success( __( 'Marked as checked. If it happens again, it will be listed here again.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->action_handler->notices()->flash_error( __( 'The list was being updated, so nothing was changed. Please try again.', 'cetech-woocommerce-delivery-engine' ) );
		}

		$this->action_handler->redirect( NeedsAttentionPage::SLUG );
	}

	/** @return bool Whether anything was listed. */
	public function render(): bool {
		$alerts = $this->alerts->all();

		if ( [] === $alerts ) {
			return false;
		}

		echo '<h2>' . esc_html__( 'Refused checkouts', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'The plugin stopped customers from ordering. Place a test order to see whether it still happens. To find the details, search for the reference in the WooCommerce log.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows = [];

		foreach ( $alerts as $reason => $alert ) {
			[ $title, $advice ] = self::wording( $reason );
			$rows[]             = [
				'<strong>' . esc_html( $title ) . '</strong><br /><span class="description">' . esc_html( $advice ) . '</span>',
				self::times( $alert ),
				$this->actions( $reason, $alert ),
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Problem', 'cetech-woocommerce-delivery-engine' ),
				__( 'How often', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);

		return true;
	}

	/** @return array{0: string, 1: string} What happened, and what to do about it. */
	private static function wording( string $reason ): array {
		return match ( $reason ) {
			'checkout_suspended' => [
				__( 'Customers tried to order while checkout was paused', 'cetech-woocommerce-delivery-engine' ),
				__( 'Somebody paused checkout. If the pause is no longer needed, end it.', 'cetech-woocommerce-delivery-engine' ),
			],
			'checkout_revalidation_required' => [
				__( 'A delivery choice did not pass the last check', 'cetech-woocommerce-delivery-engine' ),
				__( 'Once or twice can happen when settings change while a customer is ordering. If the number keeps growing, check the delivery options and charges you changed last.', 'cetech-woocommerce-delivery-engine' ),
			],
			CheckoutRefusalAlerts::PICKUP_DAY_FAILED => [
				__( 'A collection day could not be reserved', 'cetech-woocommerce-delivery-engine' ),
				__( 'This is a technical fault, not a full day. Pass it on to technical support.', 'cetech-woocommerce-delivery-engine' ),
			],
			default => [
				__( 'The plugin could not finish its last check', 'cetech-woocommerce-delivery-engine' ),
				__( 'This is a technical fault and can stop every delivery order. Pass it on to technical support now.', 'cetech-woocommerce-delivery-engine' ),
			],
		};
	}

	/** @param array{count: int, first_at: int, last_at: int, reference: string} $alert */
	private static function times( array $alert ): string {
		$html = esc_html(
			sprintf(
				/* translators: %d: number of refused attempts */
				_n( '%d time', '%d times', $alert['count'], 'cetech-woocommerce-delivery-engine' ),
				$alert['count']
			)
		);

		if ( $alert['count'] > 1 ) {
			/* translators: %s: date and time */
			$html .= '<br /><span class="description">' . esc_html( sprintf( __( 'First: %s', 'cetech-woocommerce-delivery-engine' ), self::moment( $alert['first_at'] ) ) ) . '</span>';
		}

		/* translators: %s: date and time */
		$html .= '<br /><span class="description">' . esc_html( sprintf( __( 'Last: %s', 'cetech-woocommerce-delivery-engine' ), self::moment( $alert['last_at'] ) ) ) . '</span>';

		if ( '' !== $alert['reference'] ) {
			/* translators: %s: reference shown to the customer and written in the log */
			$html .= '<br /><span class="description">' . esc_html( sprintf( __( 'Last reference: %s', 'cetech-woocommerce-delivery-engine' ), $alert['reference'] ) ) . '</span>';
		}

		return $html;
	}

	/** @param array{count: int, first_at: int, last_at: int, reference: string} $alert */
	private function actions( string $reason, array $alert ): string {
		$html = '';

		if ( current_user_can( self::CAPABILITY ) ) {
			$html .= '<form method="post" action="">' . AdminFormHelper::nonce_field_html( self::ACTION_MARK_CHECKED );
			$html .= '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_MARK_CHECKED ) . '" />';
			$html .= '<input type="hidden" name="reason" value="' . esc_attr( $reason ) . '" />';
			$html .= '<input type="hidden" name="seen_count" value="' . esc_attr( (string) $alert['count'] ) . '" />';
			$html .= '<input type="hidden" name="seen_first_at" value="' . esc_attr( (string) $alert['first_at'] ) . '" />';
			$html .= '<button type="submit" class="button">' . esc_html__( 'Mark as checked', 'cetech-woocommerce-delivery-engine' ) . '</button></form>';
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			$url   = add_query_arg( [ 'page' => 'wc-status', 'tab' => 'logs' ], admin_url( 'admin.php' ) );
			$html .= '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the log', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}

		return $html;
	}

	/** In the shop's own time zone and date format. */
	private static function moment( int $timestamp ): string {
		$format = trim( get_option( 'date_format', 'j F Y' ) . ' ' . get_option( 'time_format', 'H:i' ) );

		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $timestamp ) : gmdate( $format, $timestamp );
	}
}
