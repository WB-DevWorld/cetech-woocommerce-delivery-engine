<?php

declare(strict_types=1);

namespace CetechManualMomo;

/** "Send MoMo yourself" at checkout, and its settings. No money moves through this plugin. */
final class Gateway extends \WC_Payment_Gateway {

	public const ID       = 'cetech_momo';
	public const SETTINGS = 'woocommerce_cetech_momo_settings';

	/** Changing these sends the shop's money somewhere else, so only administrators may. */
	private const WALLET = [ 'account_name', 'account_number', 'network' ];

	private const DEFAULTS = [
		'enabled'        => 'no',
		'title'          => 'Send MoMo yourself',
		'description'    => 'Place the order first. The next page shows our MoMo number and the amount to send, and asks for the transaction ID.',
		'account_name'   => '',
		'account_number' => '',
		'network'        => 'MTN Mobile Money',
		'hold_minutes'   => '15',
		'max_pieces'     => '10',
		'picture'        => 'no',
		'opens'          => '08:30',
		'closes'         => '17:00',
		'days'           => [ '1', '2', '3', '4', '5', '6' ],
		'alert_emails'   => null,
	];

	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Manual MoMo', 'cetech-manual-momo' );
		$this->method_description = __( 'The customer sends the money from their own phone and gives the transaction ID. The order stays On hold until chosen staff find the money in the wallet and confirm it under MoMo payments.', 'cetech-manual-momo' );
		$this->has_fields         = false;
		$this->supports           = [ 'products' ];
		$this->init_form_fields();
		$this->init_settings();
		$this->enabled     = self::option( 'enabled' );
		$this->title       = self::option( 'title' );
		$this->description = self::option( 'description' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, function (): void {
			$this->process_admin_options();
		} );
	}

	/** One setting, or its default. */
	public static function option( string $key ): mixed {
		$settings = (array) get_option( self::SETTINGS, [] );
		$value    = $settings[ $key ] ?? self::DEFAULTS[ $key ];

		return 'alert_emails' === $key && null === $value ? (string) get_option( 'admin_email' ) : $value;
	}

	public function init_form_fields(): void {
		$wallet_note       = StaffPage::is_administrator() ? '' : ' ' . __( 'Only an administrator can change this.', 'cetech-manual-momo' );
		$this->form_fields = [
			'enabled'        => [
				'title'   => __( 'Switch on', 'cetech-manual-momo' ),
				'type'    => 'checkbox',
				'label'   => __( 'Offer manual MoMo at checkout', 'cetech-manual-momo' ),
				'default' => 'no',
			],
			'title'          => [
				'title'       => __( 'Name at checkout', 'cetech-manual-momo' ),
				'type'        => 'text',
				'description' => __( 'If the shop also takes MoMo through a payment company, give the two clearly different names.', 'cetech-manual-momo' ),
				'default'     => self::DEFAULTS['title'],
			],
			'description'    => [
				'title'   => __( 'Text at checkout', 'cetech-manual-momo' ),
				'type'    => 'textarea',
				'default' => self::DEFAULTS['description'],
			],
			'account_name'   => [
				'title'       => __( 'Name on the MoMo account', 'cetech-manual-momo' ),
				'type'        => 'text',
				'description' => __( 'Exactly as the customer\'s phone shows it. The method is offered only when the name and the number are filled in.', 'cetech-manual-momo' ) . $wallet_note,
				'default'     => '',
			],
			'account_number' => [
				'title'       => __( 'MoMo number', 'cetech-manual-momo' ),
				'type'        => 'text',
				'description' => trim( $wallet_note ),
				'default'     => '',
			],
			'network'        => [
				'title'       => __( 'Network', 'cetech-manual-momo' ),
				'type'        => 'text',
				'description' => trim( $wallet_note ),
				'default'     => self::DEFAULTS['network'],
			],
			'hold_minutes'   => [
				'title'             => __( 'Minutes to pay', 'cetech-manual-momo' ),
				'type'              => 'number',
				'description'       => __( 'The goods are kept this long. The customer can add 15 minutes once. An order without payment details is then cancelled and its goods go back on sale. 0 means no limit: such orders wait until staff cancel them.', 'cetech-manual-momo' ),
				'default'           => self::DEFAULTS['hold_minutes'],
				'custom_attributes' => [ 'min' => '0', 'step' => '1' ],
			],
			'max_pieces'     => [
				'title'             => __( 'Most pieces of one product', 'cetech-manual-momo' ),
				'type'              => 'number',
				'description'       => __( 'A MoMo order keeps goods before any money is seen, so it is kept small. Bigger orders are asked to pay another way. 0 means no limit.', 'cetech-manual-momo' ),
				'default'           => self::DEFAULTS['max_pieces'],
				'custom_attributes' => [ 'min' => '0', 'step' => '1' ],
			],
			'picture'        => [
				'title'       => __( 'Picture of the payment', 'cetech-manual-momo' ),
				'type'        => 'checkbox',
				'label'       => __( 'Customers must add a picture', 'cetech-manual-momo' ),
				'description' => __( 'Without the tick they may leave it out. The transaction ID is always needed.', 'cetech-manual-momo' ),
				'default'     => self::DEFAULTS['picture'],
			],
			'opens'          => [
				'title'       => __( 'Staff check payments from', 'cetech-manual-momo' ),
				'type'        => 'time',
				'description' => __( 'In the time zone of this site. Customers are told when their payment will have been checked: within one hour, or one hour after staff next start.', 'cetech-manual-momo' ),
				'default'     => self::DEFAULTS['opens'],
			],
			'closes'         => [
				'title'   => __( 'until', 'cetech-manual-momo' ),
				'type'    => 'time',
				'default' => self::DEFAULTS['closes'],
			],
			'days'           => [
				'title'   => __( 'on these days', 'cetech-manual-momo' ),
				'type'    => 'multiselect',
				'class'   => 'wc-enhanced-select',
				'options' => self::weekdays(),
				'default' => self::DEFAULTS['days'],
			],
			'alert_emails'   => [
				'title'       => __( 'Tell these addresses', 'cetech-manual-momo' ),
				'type'        => 'text',
				'description' => __( 'They get an email when a payment waits to be checked. Separate several with commas. The email holds the order number and the amount, nothing about the customer.', 'cetech-manual-momo' ),
				'default'     => (string) get_option( 'admin_email' ),
			],
		];
	}

	/** @param string|null $value */
	public function validate_account_number_field( string $key, $value ): string {
		$number = Rules::momo_number( (string) $value );
		if ( null === $number && '' !== trim( (string) $value ) ) {
			throw new \Exception( esc_html__( 'The MoMo number must be a Ghana mobile number with 10 digits. It was not changed.', 'cetech-manual-momo' ) );
		}

		return (string) $number;
	}

	/** @param string|null $value */
	public function validate_opens_field( string $key, $value ): string {
		return Rules::time( (string) $value ) ?? self::option( $key );
	}

	/** @param string|null $value */
	public function validate_closes_field( string $key, $value ): string {
		return Rules::time( (string) $value ) ?? self::option( $key );
	}

	/** @param mixed $data */
	public function generate_time_html( string $key, $data ): string {
		return $this->generate_text_html( $key, [ 'type' => 'time' ] + $data );
	}

	/**
	 * Runs on every save of the settings, from the settings page and from the REST API.
	 *
	 * @param mixed $new
	 * @param mixed $old
	 * @return mixed
	 */
	public static function keep_wallet_for_administrators( $new, $old ) {
		if ( ! is_array( $new ) || 0 === get_current_user_id() || StaffPage::is_administrator() ) {
			return $new;
		}
		foreach ( self::WALLET as $key ) {
			$new[ $key ] = is_array( $old ) && isset( $old[ $key ] ) ? $old[ $key ] : self::DEFAULTS[ $key ];
		}

		return $new;
	}

	/** Cedi only: a MoMo wallet can't take the amount in another currency. And only for customers in Ghana. */
	public function is_available(): bool {
		return parent::is_available() && self::is_ready() && 'GHS' === get_woocommerce_currency() && Rules::from_ghana( self::billing_country() );
	}

	/** The currency doesn't show where the customer is: a shop can take cedis for every order. */
	private static function billing_country(): string {
		$order = is_checkout_pay_page() ? wc_get_order( absint( get_query_var( 'order-pay' ) ) ) : null;
		if ( $order instanceof \WC_Order ) {
			return $order->get_billing_country();
		}

		return WC()->customer instanceof \WC_Customer ? WC()->customer->get_billing_country() : '';
	}

	public static function is_ready(): bool {
		return 'yes' === self::option( 'enabled' ) && '' !== self::option( 'account_name' ) && null !== Rules::momo_number( (string) self::option( 'account_number' ) );
	}

	/**
	 * @param int $order_id
	 * @return array{result: string, redirect: string}
	 */
	public function process_payment( $order_id ): array {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			throw new \Exception( esc_html__( 'We could not find this order. Please try again.', 'cetech-manual-momo' ) );
		}
		Flow::place( $order );
		if ( WC()->cart && $order->has_cart_hash( WC()->cart->get_cart_hash() ) ) {
			KeptCart::keep( $order );
			WC()->cart->empty_cart();
		}

		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		];
	}

	/** @return array<int, string> Sunday is 0. */
	private static function weekdays(): array {
		global $wp_locale;
		$days = [];
		for ( $day = 0; $day < 7; $day++ ) {
			$days[ $day ] = $wp_locale->get_weekday( $day );
		}

		return $days;
	}
}
