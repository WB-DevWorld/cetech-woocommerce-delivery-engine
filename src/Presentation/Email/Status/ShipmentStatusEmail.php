<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\Status;

use CetechDeliveryEngine\Application\Shipment\ShipmentStatusEmailContent;
use CetechDeliveryEngine\Application\Shipment\StationDeliveryOptions;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use WC_Email;
use WC_Order;

/**
 * A WooCommerce customer email for one recorded shipment status.
 *
 * Each email is its own class because WooCommerce's settings and preview find an email by class name.
 * The store can switch off, reword or restyle it under WooCommerce → Settings → Emails.
 */
abstract class ShipmentStatusEmail extends WC_Email {

	/** Fired by WC_Emails after ShipmentStatusService::STATUS_RECORDED_ACTION. */
	public const NOTIFICATION = \CetechDeliveryEngine\Application\Shipment\ShipmentStatusService::STATUS_RECORDED_ACTION . '_notification';

	private ?Shipment $shipment = null;

	public function __construct( private readonly ShipmentStatusEmailContent $details ) {
		$this->id             = 'cetech_de_shipment_' . $this->status()->value;
		$this->customer_email = true;
		$this->title          = $this->admin_title();
		$this->description    = __( 'Sent to the customer when staff record this status. Corrections send nothing.', 'cetech-woocommerce-delivery-engine' );
		$this->placeholders   = [
			'{order_date}'     => '',
			'{order_number}'   => '',
			'{contact_number}' => $this->details->contact_number(),
		];

		add_action( self::NOTIFICATION, [ $this, 'trigger' ], 10, 2 );

		parent::__construct();
	}

	abstract protected function status(): ShipmentStatus;

	abstract protected function admin_title(): string;

	abstract protected function default_message(): string;

	/**
	 * Adds the main message to WooCommerce's own fields. Left empty, the default is sent, as for the subject.
	 */
	public function init_form_fields(): void {
		parent::init_form_fields();

		$message = [
			'message' => [
				'title'       => __( 'Main message', 'cetech-woocommerce-delivery-engine' ),
				'type'        => 'textarea',
				'css'         => 'width:400px; height: 120px;',
				'placeholder' => $this->default_message(),
				'description' => sprintf(
					/* translators: %s: list of placeholders */
					__( 'The text after the greeting. Leave it empty to use the standard message. The order details below it are added automatically. Available placeholders: %s', 'cetech-woocommerce-delivery-engine' ),
					'<code>' . esc_html( implode( ', ', array_keys( $this->placeholders ) ) ) . '</code>'
				),
				'default'     => '',
			],
		];
		$heading = array_search( 'heading', array_keys( $this->form_fields ), true );
		$at      = false === $heading ? count( $this->form_fields ) : $heading + 1;

		$this->form_fields = array_slice( $this->form_fields, 0, $at, true ) + $message + array_slice( $this->form_fields, $at, null, true );
	}

	/**
	 * WooCommerce may send later than the change, so the record must still have this status.
	 */
	public function trigger( mixed $shipment_id = 0, mixed $status = '' ): void {
		if ( $this->status()->value !== $status ) {
			return;
		}

		$this->shipment = $this->details->shipment_in_status( (int) $shipment_id, $this->status() );
		$order          = null !== $this->shipment ? wc_get_order( $this->shipment->order_id ) : null;

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->setup_locale();

		try {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();

			if ( $this->is_enabled() && $this->get_recipient() ) {
				$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			}
		} finally {
			$this->restore_locale();
		}
	}

	public function get_content_html(): string {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );

		echo '<p>' . esc_html( $this->greeting() ) . '</p>';
		echo wp_kses_post( wpautop( esc_html( $this->message() ) ) );

		$rows = $this->rows();

		if ( [] !== $rows ) {
			echo '<ul>';

			foreach ( $rows as $row ) {
				echo '<li><strong>' . esc_html( $row['key'] ) . ':</strong> ' . nl2br( esc_html( $row['value'] ) ) . '</li>';
			}

			echo '</ul>';
		}

		$link = $this->status_link();

		if ( '' !== $link ) {
			echo '<p><a href="' . esc_url( $link ) . '">' . esc_html( $this->link_label() ) . '</a></p>';
		}

		$additional = (string) $this->get_additional_content();

		if ( '' !== $additional ) {
			echo wp_kses_post( wpautop( wptexturize( $additional ) ) );
		}

		do_action( 'woocommerce_email_footer', $this );

		return (string) ob_get_clean();
	}

	public function get_content_plain(): string {
		$parts = [ $this->get_heading(), $this->greeting(), $this->message() ];
		$rows  = array_map( static fn ( array $row ): string => $row['key'] . ': ' . $row['value'], $this->rows() );

		if ( [] !== $rows ) {
			$parts[] = implode( "\n", $rows );
		}

		$link = $this->status_link();

		if ( '' !== $link ) {
			$parts[] = $this->link_label() . ': ' . esc_url_raw( $link );
		}

		$parts[] = (string) $this->get_additional_content();
		$parts[] = (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ), $this );

		return wp_strip_all_tags( implode( "\n\n", array_filter( $parts ) ) ) . "\n";
	}

	/**
	 * Empty in WooCommerce's preview, which has a sample order and no shipment.
	 *
	 * @return list<array{key: string, value: string}>
	 */
	private function rows(): array {
		return null !== $this->shipment && $this->object instanceof WC_Order
			? $this->details->rows( $this->object, $this->shipment )
			: [];
	}

	private function status_link(): string {
		return null !== $this->shipment && $this->object instanceof WC_Order ? $this->details->status_link( $this->object ) : '';
	}

	/** False in WooCommerce's settings and preview, where there is no shipment. */
	protected function goes_to_station(): bool {
		return null !== $this->shipment && StationDeliveryOptions::serves( $this->shipment );
	}

	private function link_label(): string {
		return __( 'Follow your delivery or pickup', 'cetech-woocommerce-delivery-engine' );
	}

	protected function has_contact_number(): bool {
		return '' !== $this->placeholders['{contact_number}'];
	}

	private function message(): string {
		$message = trim( wp_strip_all_tags( (string) $this->get_option( 'message' ) ) );

		return (string) $this->format_string( '' !== $message ? $message : $this->default_message() );
	}

	private function greeting(): string {
		$name = $this->object instanceof WC_Order ? trim( (string) $this->object->get_billing_first_name() ) : '';

		return '' === $name
			? __( 'Hi,', 'cetech-woocommerce-delivery-engine' )
			/* translators: %s: customer first name */
			: sprintf( __( 'Hi %s,', 'cetech-woocommerce-delivery-engine' ), $name );
	}
}
