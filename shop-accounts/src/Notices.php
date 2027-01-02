<?php

declare(strict_types=1);

namespace CetechShopAccounts;

/** The words customers read. All of them come from sentences(), so one change changes them everywhere. */
final class Notices {

	private const NEW_ACCOUNT = '_cetech_account_new';

	public static function hooks(): void {
		add_action( 'woocommerce_account_content', [ self::class, 'pinned' ], 5 );
		add_action( 'woocommerce_register_form', [ self::class, 'before_joining' ], 25 );
		add_action( 'woocommerce_after_customer_login_form', [ self::class, 'beside_sign_in' ] );
		add_action( 'user_register', static function ( int $user_id ): void { update_user_meta( $user_id, self::NEW_ACCOUNT, 1 ); } );
		add_action( 'template_redirect', [ self::class, 'first_visit' ] );
		add_filter( 'woocommerce_email_additional_content_customer_new_account', [ self::class, 'welcome_email' ] );
		add_shortcode( 'cetech_account_rule', static fn(): string => esc_html( self::text() ) );
		add_action( 'admin_init', [ self::class, 'privacy_guide' ] );
	}

	/**
	 * What really happens, in plain words. Empty when the shop keeps accounts for good.
	 *
	 * @return string[]
	 */
	public static function sentences(): array {
		$period = Accounts::period();
		if ( null === $period ) {
			return [];
		}
		$sentences = [
			sprintf(
				/* translators: %s: a period, such as "24 months". */
				__( 'We delete your account in this shop, with its saved addresses, if you don’t sign in for %s.', 'cetech-shop-accounts' ),
				self::period_words( $period['number'], $period['unit'] )
			),
			sprintf(
				/* translators: %d: number of days. */
				__( 'We email you at least %d days before.', 'cetech-shop-accounts' ),
				Rule::WARN_DAYS
			),
			__( 'We don’t delete it while an order or return is still open. The shop keeps its records of past orders.', 'cetech-shop-accounts' ),
		];
		if ( class_exists( \AccessLobby\WordPress\Plugin::class ) ) {
			$sentences[] = __( 'Your AccessLobby account stays.', 'cetech-shop-accounts' );
		}
		return $sentences;
	}

	public static function text(): string {
		return implode( ' ', self::sentences() );
	}

	public static function period_words( int $number, string $unit ): string {
		$words = match ( $unit ) {
			/* translators: %d: number of days. */
			'days'   => _n( '%d day', '%d days', $number, 'cetech-shop-accounts' ),
			/* translators: %d: number of weeks. */
			'weeks'  => _n( '%d week', '%d weeks', $number, 'cetech-shop-accounts' ),
			/* translators: %d: number of years. */
			'years'  => _n( '%d year', '%d years', $number, 'cetech-shop-accounts' ),
			/* translators: %d: number of months. */
			default  => _n( '%d month', '%d months', $number, 'cetech-shop-accounts' ),
		};
		return sprintf( $words, $number );
	}

	/** On every page of the account, above its content. It can't be closed. */
	public static function pinned(): void {
		if ( Accounts::follows_rule( wp_get_current_user() ) ) {
			self::box();
		}
	}

	public static function before_joining(): void {
		self::box();
	}

	/** A shop can switch its register form off and let a sign-in service make the accounts. New customers then pass only here. */
	public static function beside_sign_in(): void {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) ) {
			self::box();
		}
	}

	private static function box(): void {
		$text = self::text();
		if ( '' !== $text ) {
			echo '<div class="cetech-account-rule" role="note" style="border:1px solid;border-left-width:4px;border-radius:4px;padding:12px 16px;margin:0 0 24px"><strong>'
				. esc_html__( 'How long we keep your account', 'cetech-shop-accounts' ) . '</strong><br>' . esc_html( $text ) . '</div>';
		}
	}

	/** An account made by a sign-in service gets no welcome email from WooCommerce, so it is told on the screen. */
	public static function first_visit(): void {
		$user = wp_get_current_user();
		if ( ! $user->exists() || ! ( is_woocommerce() || is_cart() || is_account_page() ) || ! get_user_meta( $user->ID, self::NEW_ACCOUNT, true ) ) {
			return;
		}
		$text = Accounts::follows_rule( $user ) ? self::text() : '';
		// The account page shows the pinned notice already.
		if ( '' !== $text && ! is_account_page() ) {
			wc_add_notice( esc_html( __( 'Your account is ready.', 'cetech-shop-accounts' ) . ' ' . $text ), 'notice' );
		}
		delete_user_meta( $user->ID, self::NEW_ACCOUNT );
	}

	public static function welcome_email( mixed $content ): string {
		return trim( (string) $content . "\n\n" . self::text() );
	}

	/** A suggestion for the shop's privacy page, under Settings > Privacy > Policy Guide. */
	public static function privacy_guide(): void {
		$text = self::text();
		if ( '' !== $text && function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'CETECH Shop Accounts', '<p>' . esc_html( $text ) . '</p><p class="privacy-policy-tutorial">' . esc_html__( 'Put [cetech_account_rule] on your privacy page instead, and the text follows the setting.', 'cetech-shop-accounts' ) . '</p>' );
		}
	}
}
