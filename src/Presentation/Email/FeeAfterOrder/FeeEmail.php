<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderService;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeArrangementStore;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeArrangement;
use WC_Email;
use WC_Order;

/** What both delivery fee emails share: the order, WooCommerce's own look, one list of facts and one link. */
abstract class FeeEmail extends WC_Email {

	protected ?FeeArrangement $arrangement = null;

	public function __construct() {
		$this->placeholders = [
			'{order_date}'   => '',
			'{order_number}' => '',
			'{delivery_fee}' => '',
		];

		parent::__construct();
	}

	abstract protected function message(): string;

	/** @return list<array{key: string, value: string}> */
	abstract protected function rows(): array;

	/** @return array{url: string, text: string} */
	abstract protected function link(): array;

	/** False when there is nothing (left) to write about. */
	protected function prepare( int $order_id ): bool {
		$order             = $order_id > 0 ? wc_get_order( $order_id ) : null;
		$this->arrangement = $order instanceof WC_Order ? FeeArrangementStore::read( $order ) : null;

		if ( ! $order instanceof WC_Order || null === $this->arrangement ) {
			return false;
		}

		$this->object                         = $order;
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();
		$this->placeholders['{delivery_fee}'] = $this->fee();

		return true;
	}

	protected function deliver(): void {
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
	}

	protected function fee(): string {
		if ( ! $this->object instanceof WC_Order || null === $this->arrangement?->amount ) {
			return '';
		}

		return $this->arrangement->is_free() ? __( 'Free', 'cetech-woocommerce-delivery-engine' ) : FeeAfterOrderService::price( $this->object, $this->arrangement->amount );
	}

	public function get_content_html(): string {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		echo wp_kses_post( wpautop( esc_html( $this->message() ) ) );

		// Empty in WooCommerce's preview, which has a sample order without an agreement.
		if ( null !== $this->arrangement && $this->object instanceof WC_Order ) {
			echo '<ul>';
			foreach ( $this->rows() as $row ) {
				echo '<li><strong>' . esc_html( $row['key'] ) . ':</strong> ' . nl2br( esc_html( $row['value'] ) ) . '</li>';
			}
			echo '</ul>';
			$link = $this->link();
			echo '<p><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['text'] ) . '</a></p>';
		}

		$additional = (string) $this->get_additional_content();

		if ( '' !== $additional ) {
			echo wp_kses_post( wpautop( wptexturize( $additional ) ) );
		}

		do_action( 'woocommerce_email_footer', $this );

		return (string) ob_get_clean();
	}

	public function get_content_plain(): string {
		$parts = [ $this->get_heading(), $this->message() ];

		if ( null !== $this->arrangement && $this->object instanceof WC_Order ) {
			$link    = $this->link();
			$parts[] = implode( "\n", array_map( static fn ( array $row ): string => $row['key'] . ': ' . $row['value'], $this->rows() ) );
			$parts[] = $link['text'] . ': ' . esc_url_raw( $link['url'] );
		}

		$parts[] = (string) $this->get_additional_content();
		$parts[] = (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ), $this );

		return wp_strip_all_tags( implode( "\n\n", array_filter( $parts ) ) ) . "\n";
	}
}
