<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\SavedPlaces;

use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaceGuard;
use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;

/**
 * The script that shows saved places on the product page, and the whole address before "Place order".
 *
 * A product page gets it only for a customer who has places, so nobody else pays for it. At checkout
 * every customer sees the address once more, signed in or not.
 */
final class SavedPlacesAssets {

	public const HANDLE = 'cetech-de-saved-places';

	public function __construct( private SavedPlaces $places ) {
	}

	public function register(): void {
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ], 20, 0 );
	}

	public function enqueue(): void {
		$user_id = get_current_user_id();
		$where   = match ( true ) {
			is_product() => [] === $this->places->of( $user_id ) ? '' : 'product',
			self::is_checkout_form() => 'checkout',
			$user_id > 0 && is_wc_endpoint_url( 'edit-address' ) => 'account',
			default => '',
		};
		if ( '' === $where ) {
			return;
		}

		wp_enqueue_style( self::HANDLE, CETECH_DE_URL . 'assets/frontend/saved-places.css', [], CETECH_DE_VERSION );
		if ( 'account' === $where ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, CETECH_DE_URL . 'assets/frontend/saved-places.js', [], CETECH_DE_VERSION, true );
		wp_localize_script( self::HANDLE, 'cetechDeSavedPlaces', $this->config( $where, $user_id ) );
	}

	private static function is_checkout_form(): bool {
		return ( is_checkout() || has_block( 'woocommerce/checkout' ) ) && ! is_wc_endpoint_url( 'order-pay' ) && ! is_wc_endpoint_url( 'order-received' );
	}

	/** @return array<string, mixed> */
	private function config( string $where, int $user_id ): array {
		$basket = 'checkout' === $where ? SavedPlacesEndpoint::basket() : [ 'mode' => '', 'label' => '', 'place' => null ];

		return [
			'where'      => $where,
			'ajaxUrl'    => StorefrontLanguage::ajax_url(),
			'action'     => SavedPlacesEndpoint::ACTION,
			'nonce'      => $user_id > 0 ? wp_create_nonce( SavedPlacesEndpoint::ACTION ) : '',
			'signedIn'   => $user_id > 0 ? '1' : '',
			'accountUrl' => wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) ),
			'basket'     => [ 'mode' => $basket['mode'], 'label' => $basket['label'], 'area' => $basket['place']->area ?? '' ],
			'i18n'       => [
				'title'         => __( 'Your saved places', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: name of a saved place, such as Home */
				'use'           => __( 'Deliver to %s', 'cetech-woocommerce-delivery-engine' ),
				'chosen'        => __( 'Chosen', 'cetech-woocommerce-delivery-engine' ),
				/* translators: 1: name of a saved place, such as Home, 2: its address */
				'deliveringTo'  => __( 'Delivering to %1$s: %2$s', 'cetech-woocommerce-delivery-engine' ),
				'incomplete'    => __( 'Something is missing in this address. Complete it in your account before you use it.', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: place the basket goes to now, such as Osu, Accra */
				'elsewhere'     => __( 'Your basket now goes to %s. Another place can have another delivery price and day.', 'cetech-woocommerce-delivery-engine' ),
				/* translators: 1: name of a saved place, 2: its area and town, 3: place the basket goes to now */
				'question'      => __( '%1$s is in %2$s, but the delivery price on this page is for %3$s. What do you want?', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: name of a saved place, such as Work */
				'move'          => __( 'Send everything to %s and show me the new price', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: place the basket goes to now */
				'keep'          => __( 'Keep %s', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: name of a saved place, such as Work */
				'moved'         => __( 'Your basket now goes to %s. Please check the new delivery price before you order.', 'cetech-woocommerce-delivery-engine' ),
				'mixed'         => SavedPlaceGuard::text( '%1$s', '%2$s', '%3$s', '%4$s' ),
				'halfMoved'     => __( 'Your basket now goes to another place, but the address below could not be filled in. Please reload this page and check the address before you order.', 'cetech-woocommerce-delivery-engine' ),
				'working'       => __( 'One moment…', 'cetech-woocommerce-delivery-engine' ),
				'failed'        => __( 'That did not work. Nothing was changed. Please try again.', 'cetech-woocommerce-delivery-engine' ),
				'summary'       => __( 'We deliver this order to', 'cetech-woocommerce-delivery-engine' ),
				'notYours'      => __( 'Not right? Change the address above before you order.', 'cetech-woocommerce-delivery-engine' ),
				'saveOffer'     => __( 'Save this address in my account', 'cetech-woocommerce-delivery-engine' ),
				'saveName'      => __( 'Name of this place, such as Home or Work', 'cetech-woocommerce-delivery-engine' ),
				'save'          => __( 'Save', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: name of a saved place, such as Home */
				'saved'         => __( 'Saved as “%s”.', 'cetech-woocommerce-delivery-engine' ),
				'manage'        => __( 'Change or remove places', 'cetech-woocommerce-delivery-engine' ),
			],
		];
	}
}
