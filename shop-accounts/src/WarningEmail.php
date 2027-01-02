<?php

declare(strict_types=1);

namespace CetechShopAccounts;

/** The warning before an unused account is deleted. Staff find it under WooCommerce > Settings > Emails. */
final class WarningEmail extends \WC_Email {

	public const KEY = 'CETECH_Account_Warning';

	private string $day = '';

	public function __construct() {
		$this->id             = 'cetech_account_warning';
		$this->customer_email = true;
		$this->title          = __( 'Unused account will be deleted', 'cetech-shop-accounts' );
		$this->description    = __( 'Sent to a customer at least 30 days before their unused account is deleted. If this email is switched off, no unused account is deleted.', 'cetech-shop-accounts' );
		$this->placeholders   = [ '{delete_date}' => '' ];
		parent::__construct();
	}

	public function get_default_subject(): string {
		return __( 'Your {site_title} account will be deleted on {delete_date}', 'cetech-shop-accounts' );
	}

	public function get_default_heading(): string {
		return __( 'Do you still want your account?', 'cetech-shop-accounts' );
	}

	public function trigger( \WP_User $user, int $delete_on ): bool {
		$this->object                       = $user;
		$this->recipient                    = $user->user_email;
		$this->day                          = (string) wp_date( wc_date_format(), $delete_on );
		$this->placeholders['{delete_date}'] = $this->day;
		return $this->is_enabled() && $this->get_recipient()
			&& $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	/** @return string[] */
	private function lines(): array {
		return [
			/* translators: 1: shop name, 2: date. */
			sprintf( __( 'You have not used your account at %1$s for a long time. We will delete it on %2$s, with its saved addresses.', 'cetech-shop-accounts' ), $this->get_blogname(), $this->day ),
			__( 'Do you want to keep it? Sign in once before that day. You don’t need to buy anything.', 'cetech-shop-accounts' ),
			__( 'If you no longer need it, do nothing. The shop keeps its records of past orders. You can still order as a guest or make a new account.', 'cetech-shop-accounts' ),
		];
	}

	public function get_content_html(): string {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		foreach ( $this->lines() as $line ) {
			echo '<p>' . esc_html( $line ) . '</p>';
		}
		echo '<p><a href="' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '">' . esc_html__( 'Sign in to keep my account', 'cetech-shop-accounts' ) . '</a></p>';
		do_action( 'woocommerce_email_footer', $this );
		return (string) ob_get_clean();
	}

	public function get_content_plain(): string {
		return $this->get_heading() . "\n\n" . implode( "\n\n", $this->lines() ) . "\n\n" . wc_get_page_permalink( 'myaccount' ) . "\n";
	}
}
