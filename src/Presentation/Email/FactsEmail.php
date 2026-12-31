<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Email;

use WC_Email;

/** An email in WooCommerce's own look with a message, one list of facts and one link. */
abstract class FactsEmail extends WC_Email {

	abstract protected function message(): string;

	/** @return list<array{key: string, value: string}> */
	abstract protected function rows(): array;

	/** @return array{url: string, text: string} An empty url leaves the link out. */
	abstract protected function link(): array;

	/** False in WooCommerce's preview, which has a sample order and nothing of ours. */
	abstract protected function has_facts(): bool;

	protected function deliver(): void {
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
	}

	/** For an email to staff. */
	protected function add_recipient_field(): void {
		$this->form_fields = array_slice( $this->form_fields, 0, 1, true ) + [
			'recipient' => [
				'title'       => __( 'Recipient(s)', 'cetech-woocommerce-delivery-engine' ),
				'type'        => 'text',
				'description' => __( 'Email addresses with commas between them. Left empty, it goes to the address of the site administrator.', 'cetech-woocommerce-delivery-engine' ),
				'placeholder' => (string) get_option( 'admin_email' ),
				'default'     => '',
			],
		] + $this->form_fields;
	}

	public function get_content_html(): string {
		ob_start();
		do_action( 'woocommerce_email_header', $this->get_heading(), $this );
		echo wp_kses_post( wpautop( esc_html( $this->message() ) ) );

		if ( $this->has_facts() ) {
			echo '<ul>';
			foreach ( $this->rows() as $row ) {
				echo '<li><strong>' . esc_html( $row['key'] ) . ':</strong> ' . nl2br( esc_html( $row['value'] ) ) . '</li>';
			}
			echo '</ul>';
			$link = $this->link();
			echo '' === $link['url'] ? '' : '<p><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['text'] ) . '</a></p>';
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

		if ( $this->has_facts() ) {
			$link    = $this->link();
			$parts[] = implode( "\n", array_map( static fn ( array $row ): string => $row['key'] . ': ' . $row['value'], $this->rows() ) );
			$parts[] = '' === $link['url'] ? '' : $link['text'] . ': ' . esc_url_raw( $link['url'] );
		}

		$parts[] = (string) $this->get_additional_content();
		$parts[] = (string) apply_filters( 'woocommerce_email_footer_text', get_option( 'woocommerce_email_footer_text' ), $this );

		return wp_strip_all_tags( implode( "\n\n", array_filter( $parts ) ) ) . "\n";
	}
}
