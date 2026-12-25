<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\DeliveryStatus\DeliveryStatusLinks;
use CetechDeliveryEngine\Application\WhatsApp\WhatsAppSettings;

/** The rows on the Settings screen for the delivery status page and the WhatsApp connection. */
final class DeliveryStatusSettings {

	private const CREATE = 'create';

	public function __construct( private readonly WhatsAppSettings $whatsapp = new WhatsAppSettings() ) {
	}

	public function render_rows(): void {
		$chosen = (int) get_option( DeliveryStatusLinks::PAGE_OPTION, 0 );
		$public = $chosen > 0 && 'publish' === get_post_status( $chosen );

		echo '<tr><th scope="row"><label for="cetech-de-status-page">' . esc_html__( 'Delivery status page', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		wp_dropdown_pages(
			[
				'id'                => 'cetech-de-status-page',
				'name'              => 'delivery_status_page',
				'selected'          => $public ? $chosen : 0,
				'show_option_none'  => esc_html__( 'Create a new page when I save', 'cetech-woocommerce-delivery-engine' ),
				'option_none_value' => self::CREATE,
			]
		);
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: shortcode */
				__( 'Used only while the switch above is on. A page you choose yourself must contain the “Delivery status” block or %s.', 'cetech-woocommerce-delivery-engine' ),
				'[' . DeliveryStatusLinks::SHORTCODE . ']'
			)
		);
		if ( $public ) {
			echo ' <a href="' . esc_url( (string) get_permalink( $chosen ) ) . '">' . esc_html__( 'View the page', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}
		echo '</p></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'WhatsApp connection', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		echo '<p><strong>' . esc_html(
			$this->whatsapp->is_connected()
				? __( 'Connected', 'cetech-woocommerce-delivery-engine' )
				: __( 'Not connected. No message is offered or sent.', 'cetech-woocommerce-delivery-engine' )
		) . '</strong></p>';
		$this->field( 'cetech-de-whatsapp-sender', 'whatsapp_sender_id', __( 'Phone number ID', 'cetech-woocommerce-delivery-engine' ), $this->whatsapp->sender_id(), __( 'From WhatsApp Manager. It is not the phone number. Empty it to remove the connection.', 'cetech-woocommerce-delivery-engine' ) );
		$this->field( 'cetech-de-whatsapp-key', 'whatsapp_access_key', __( 'Access token', 'cetech-woocommerce-delivery-engine' ), '', __( 'Stored encrypted and never shown again. Leave it empty to keep the saved one.', 'cetech-woocommerce-delivery-engine' ), 'password' );
		$this->field( 'cetech-de-whatsapp-language', 'whatsapp_language', __( 'Language code of the approved messages', 'cetech-woocommerce-delivery-engine' ), $this->whatsapp->language(), __( 'For example en or en_GB, as WhatsApp Manager shows it.', 'cetech-woocommerce-delivery-engine' ) );
		echo '</td></tr>';
	}

	/**
	 * Call it after the switches are saved.
	 *
	 * @param array<string, mixed> $post The submitted form, without slashes.
	 *
	 * @return list<string> Messages about what was not saved.
	 */
	public function save( array $post, bool $page_switch_on ): array {
		$errors = [];

		if ( isset( $post['delivery_status_page'] ) && is_string( $post['delivery_status_page'] ) ) {
			$error = $this->save_page( $post['delivery_status_page'], $page_switch_on );

			if ( '' !== $error ) {
				$errors[] = $error;
			}
		}

		if ( isset( $post['whatsapp_sender_id'], $post['whatsapp_access_key'], $post['whatsapp_language'] )
			&& is_string( $post['whatsapp_sender_id'] ) && is_string( $post['whatsapp_access_key'] ) && is_string( $post['whatsapp_language'] )
			&& ! $this->whatsapp->save( $post['whatsapp_sender_id'], $post['whatsapp_access_key'], $post['whatsapp_language'] )
		) {
			$errors[] = __( 'The WhatsApp connection was not saved. Check the phone number ID and language code, and enter the access token again when the ID or the site address has changed.', 'cetech-woocommerce-delivery-engine' );
		}

		return $errors;
	}

	private function save_page( string $choice, bool $switch_on ): string {
		if ( self::CREATE !== $choice ) {
			$page = get_post( absint( $choice ) );

			if ( ! $page instanceof \WP_Post || 'page' !== $page->post_type ) {
				return __( 'The delivery status page was not saved, because that page does not exist.', 'cetech-woocommerce-delivery-engine' );
			}

			update_option( DeliveryStatusLinks::PAGE_OPTION, $page->ID, false );

			return has_shortcode( $page->post_content, DeliveryStatusLinks::SHORTCODE ) || has_block( DeliveryStatusLinks::BLOCK, $page )
				? ''
				: sprintf(
					/* translators: %s: shortcode */
					__( 'The chosen delivery status page contains neither the “Delivery status” block nor %s, so customers see no delivery there. Add one of them to the page.', 'cetech-woocommerce-delivery-engine' ),
					'[' . DeliveryStatusLinks::SHORTCODE . ']'
				);
		}

		if ( ! $switch_on ) {
			return '';
		}

		$created = wp_insert_post(
			[
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'post_title'     => __( 'Follow your delivery', 'cetech-woocommerce-delivery-engine' ),
				'post_content'   => "<!-- wp:shortcode -->\n[" . DeliveryStatusLinks::SHORTCODE . "]\n<!-- /wp:shortcode -->",
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			]
		);

		if ( ! is_int( $created ) || $created <= 0 ) {
			return __( 'The delivery status page could not be created. Create a page yourself and choose it here.', 'cetech-woocommerce-delivery-engine' );
		}

		update_option( DeliveryStatusLinks::PAGE_OPTION, $created, false );

		return '';
	}

	private function field( string $id, string $name, string $label, string $value, string $help, string $type = 'text' ): void {
		printf(
			'<p><label for="%1$s">%2$s</label><br /><input type="%3$s" class="regular-text" id="%1$s" name="%4$s" value="%5$s" autocomplete="%6$s" aria-describedby="%1$s-help" /><br /><span class="description" id="%1$s-help">%7$s</span></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $type ),
			esc_attr( $name ),
			esc_attr( $value ),
			'password' === $type ? 'new-password' : 'off',
			esc_html( $help )
		);
	}
}
