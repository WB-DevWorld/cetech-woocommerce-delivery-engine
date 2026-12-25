<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Bootstrap\FullDelete;

/** Settings → "Delete all Delivery Engine data". Nothing is deleted here: it is confirmed here and happens at uninstall. */
final class FullDeleteSettings {

	public const ACTION_REQUEST = 'cetech_de_request_full_delete';

	public const ACTION_CANCEL = 'cetech_de_cancel_full_delete';

	public function __construct( private AdminActionHandler $actions ) {
	}

	/** More than the settings right: a shop manager can hold that one. */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) && FullDelete::supported() && ! AdminPageAccess::current_user_is_restricted();
	}

	public function handle_actions(): void {
		if ( $this->actions->verify_post( self::ACTION_REQUEST, self::ACTION_REQUEST, 'manage_options', DeliverySettingsPage::SLUG ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in verify_post().
			$typed = isset( $_POST['confirmation'] ) && is_string( $_POST['confirmation'] ) ? trim( wp_unslash( $_POST['confirmation'] ) ) : '';
			if ( FullDelete::PHRASE !== $typed ) {
				$this->actions->notices()->flash_error(
					/* translators: %s: words to type, always in English */
					sprintf( __( 'Nothing was changed. Type %s exactly to confirm.', 'cetech-woocommerce-delivery-engine' ), FullDelete::PHRASE )
				);
			} elseif ( self::allowed() && FullDelete::request( get_current_user_id() ) ) {
				$this->actions->notices()->flash_success( __( 'Confirmed. If you delete the plugin within 24 hours, all Delivery Engine data is deleted with it.', 'cetech-woocommerce-delivery-engine' ) );
			} else {
				$this->actions->notices()->flash_error( __( 'Your confirmation could not be saved. Nothing will be deleted.', 'cetech-woocommerce-delivery-engine' ) );
			}
			$this->actions->redirect( DeliverySettingsPage::SLUG );
		}
		if ( $this->actions->verify_post( self::ACTION_CANCEL, self::ACTION_CANCEL, 'manage_options', DeliverySettingsPage::SLUG ) ) {
			if ( FullDelete::cancel() ) {
				$this->actions->notices()->flash_success( __( 'Cancelled. Your Delivery Engine data is kept if the plugin is deleted.', 'cetech-woocommerce-delivery-engine' ) );
			} else {
				$this->actions->notices()->flash_error( __( 'It could not be cancelled. Do not delete the plugin, and try again.', 'cetech-woocommerce-delivery-engine' ) );
			}
			$this->actions->redirect( DeliverySettingsPage::SLUG );
		}
	}

	/** At the top of Settings for everyone who can open it, so a confirmed request is never a surprise. */
	public function render_pending_warning(): void {
		$expires = FullDelete::expires_at();
		if ( null === $expires ) {
			return;
		}
		AdminPageLayout::render_warning(
			__( 'Deleting the plugin now also deletes all Delivery Engine data', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: date and time */
			sprintf( __( 'An administrator confirmed this. It ends by itself on %s. An administrator can cancel it at the bottom of this page.', 'cetech-woocommerce-delivery-engine' ), $this->time( $expires ) )
		);
	}

	public function render(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$expires = FullDelete::expires_at();
		AdminPageLayout::open_advanced( __( 'Delete all Delivery Engine data', 'cetech-woocommerce-delivery-engine' ), 'cetech-de-full-delete' );
		if ( null !== $expires ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Confirmed until %s. If the plugin is deleted before then, all Delivery Engine data is deleted with it.', 'cetech-woocommerce-delivery-engine' ), $this->time( $expires ) ) ) . '</p>';
			echo '<p>' . esc_html( self::update_warning() ) . '</p>';
			$this->open_form( self::ACTION_CANCEL );
			echo '<p><button type="submit" class="button">' . esc_html__( 'Cancel, keep my data', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
			AdminPageLayout::close_advanced();

			return;
		}
		echo '<p>' . esc_html__( 'Normally your data is kept when you delete the plugin, so you can install it again later. Use this only if you want everything gone.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		AdminPageLayout::render_warning(
			__( 'This cannot be undone', 'cetech-woocommerce-delivery-engine' ),
			__( 'Make a backup of your database and files first. The plugin cannot bring this data back.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '<p><strong>' . esc_html__( 'Deleted:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html__( 'delivery options, areas, charges, pickup places and all other settings; shipments and their history; riders and their cash records; installed locations, backup files made by Clean Start, and the Delivery Engine permissions of each role.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Kept:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html__( 'WooCommerce orders, with the delivery details saved on them; products; your WooCommerce shipping zones; and the delivery status page, if you made one.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p>' . esc_html__( 'Nothing is deleted when you press the button. It happens only if you deactivate and delete the plugin on the Plugins page within 24 hours. After that you must confirm again.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p>' . esc_html( self::update_warning() ) . '</p>';
		$this->open_form( self::ACTION_REQUEST );
		/* translators: %s: words to type, always in English */
		echo '<p><label for="cetech-de-full-delete-confirmation">' . esc_html( sprintf( __( 'Type %s to confirm', 'cetech-woocommerce-delivery-engine' ), FullDelete::PHRASE ) ) . '</label><br />';
		echo '<input type="text" id="cetech-de-full-delete-confirmation" name="confirmation" class="regular-text" autocomplete="off" required /></p>';
		echo '<p><button type="submit" class="button button-link-delete">' . esc_html__( 'Delete all data when the plugin is deleted', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		AdminPageLayout::close_advanced();
	}

	private static function update_warning(): string {
		return __( 'To update the plugin, upload the new version and choose to replace the current one. Do not delete the old version first: while this is confirmed, that deletes all the data.', 'cetech-woocommerce-delivery-engine' );
	}

	private function open_form( string $action ): void {
		echo '<form method="post" action="">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" />';
	}

	private function time( int $timestamp ): string {
		return (string) wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), $timestamp );
	}
}
