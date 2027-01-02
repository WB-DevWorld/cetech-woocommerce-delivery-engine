<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\SavedPlaces;

use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;
use CetechDeliveryEngine\Domain\SavedPlace\SavedPlace;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;

/**
 * My account > Addresses: below WooCommerce's own two addresses, the customer's delivery places, with
 * a form to add or change one. Works without JavaScript.
 */
final class SavedPlacesAccount {

	private const NONCE = 'cetech_de_saved_place';

	private const FIELD = 'cetech_de_place';

	/** @var array<string, string> */
	private array $errors = [];

	/** @var array<string, mixed>|null What was typed, when it has to be corrected. */
	private ?array $typed = null;

	public function __construct( private SavedPlaces $places ) {
	}

	public function register(): void {
		add_action( 'template_redirect', [ $this, 'on_post' ], 10, 0 );
		add_action( 'woocommerce_account_edit-address_endpoint', [ $this, 'render' ], 20, 1 );
	}

	public function on_post(): void {
		$raw = $_POST[ self::FIELD ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- checked below; cleaned in SavedPlace.
		if ( ! is_array( $raw ) || ! is_user_logged_in() || ! is_wc_endpoint_url( 'edit-address' ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( (string) ( $_POST['_cetech_de_place_nonce'] ?? '' ) ) ), self::NONCE ) ) {
			wc_add_notice( esc_html__( 'This page was open for a long time. Please try again.', 'cetech-woocommerce-delivery-engine' ), 'error' );
			return;
		}

		$raw = wp_unslash( $raw );
		$id  = is_string( $raw['id'] ?? null ) ? $raw['id'] : '';
		if ( isset( $raw['remove'] ) ) {
			if ( $this->places->remove( get_current_user_id(), $id ) ) {
				wc_add_notice( esc_html__( 'The place was removed. Your orders keep their address.', 'cetech-woocommerce-delivery-engine' ) );
			}
			$this->back();
		}

		$result = $this->places->save( get_current_user_id(), $raw, $id );
		if ( [] === $result['errors'] && $result['place'] instanceof SavedPlace ) {
			/* translators: %s: name of a saved place, such as Home */
			wc_add_notice( esc_html( sprintf( __( 'Saved as “%s”.', 'cetech-woocommerce-delivery-engine' ), $result['place']->name ) ) );
			$this->back();
		}
		$this->errors = $result['errors'];
		$this->typed  = $raw;
	}

	public function render( mixed $type = '' ): void {
		if ( '' !== (string) $type || ! is_user_logged_in() ) {
			return;
		}
		$places = $this->places->of( get_current_user_id() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which form is open.
		$change = is_string( $_GET['change_place'] ?? null ) ? sanitize_text_field( wp_unslash( $_GET['change_place'] ) ) : '';
		$id     = null !== $this->typed ? (string) ( $this->typed['id'] ?? '' ) : $change;
		$open   = '' === $id ? null : $this->places->find( get_current_user_id(), $id );

		echo '<section class="cetech-de-places" id="cetech-de-places"><h2>' . esc_html__( 'Your delivery places', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html__( 'Save the places you order to, such as Home and Work, and pick one when you shop or pay.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		if ( [] !== $places && null === $open ) {
			echo '<ul class="cetech-de-places__list">';
			foreach ( $places as $place ) {
				$this->render_place( $place );
			}
			echo '</ul>';
		}

		$is_open = null !== $open || null !== $this->typed || [] === $places;
		echo '<details class="cetech-de-places__form" id="cetech-de-place-form"' . ( $is_open ? ' open' : '' ) . '><summary>'
			/* translators: %s: name of a saved place, such as Home */
			. esc_html( null === $open ? __( 'Add a place', 'cetech-woocommerce-delivery-engine' ) : sprintf( __( 'Change “%s”', 'cetech-woocommerce-delivery-engine' ), $open->name ) ) . '</summary>';
		$this->render_form( $this->typed ?? $open?->to_array() ?? [ 'usual' => [] === $places ], $open );
		echo '</details></section>';
	}

	private function render_place( SavedPlace $place ): void {
		$errors = $this->places->errors( $place );
		echo '<li class="cetech-de-places__item"><strong>' . esc_html( $place->name ) . '</strong>';
		if ( $place->usual ) {
			echo ' <span class="cetech-de-places__usual">' . esc_html__( 'Usual place', 'cetech-woocommerce-delivery-engine' ) . '</span>';
		}
		echo '<address>' . implode( '<br />', array_map( 'esc_html', self::lines( $place ) ) ) . '</address>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped line by line.
		if ( [] !== $errors ) {
			echo '<p class="cetech-de-places__error">' . esc_html( implode( ' ', $errors ) ) . '</p>';
		}
		echo '<div class="cetech-de-places__actions"><a href="' . esc_url( add_query_arg( 'change_place', $place->id, self::url() ) . '#cetech-de-place-form' ) . '">'
			. esc_html__( 'Change', 'cetech-woocommerce-delivery-engine' ) . '<span class="screen-reader-text"> ' . esc_html( $place->name ) . '</span></a>';
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		wp_nonce_field( self::NONCE, '_cetech_de_place_nonce', false );
		echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[id]" value="' . esc_attr( $place->id ) . '" />'
			. '<button type="submit" class="cetech-de-places__remove" name="' . esc_attr( self::FIELD ) . '[remove]" value="1">' . esc_html__( 'Remove', 'cetech-woocommerce-delivery-engine' ) . '<span class="screen-reader-text"> ' . esc_html( $place->name ) . '</span></button></form></div></li>';
	}

	/** @return list<string> */
	private static function lines( SavedPlace $place ): array {
		$at      = $place->place();
		$regions = WooCommerceRegions::native( $at->country_identity );
		$name    = trim( $place->address->recipient->first_name . ' ' . $place->address->recipient->last_name );
		$region  = html_entity_decode( (string) ( $regions[ $at->state_identity ] ?? $at->state ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return array_values( array_filter( [ $name, $place->address->recipient->phone, $place->address->address_1, $place->address->address_2, implode( ', ', array_filter( [ $at->area, $at->city, $region ] ) ), $at->postcode ] ) );
	}

	/** @param array<string, mixed> $values */
	private function render_form( array $values, ?SavedPlace $open ): void {
		$countries = WC()->countries->get_shipping_countries();
		$country   = (string) ( $values['country'] ?? '' );
		$country   = isset( $countries[ $country ] ) ? $country : ( isset( $countries[ WC()->countries->get_base_country() ] ) ? WC()->countries->get_base_country() : (string) array_key_first( $countries ) );
		$regions   = WooCommerceRegions::native( $country );

		if ( [] !== $this->errors ) {
			echo '<div class="woocommerce-error" role="alert">' . esc_html__( 'Please check this place:', 'cetech-woocommerce-delivery-engine' ) . '<ul>';
			foreach ( $this->errors as $field => $message ) {
				echo '<li><a href="#cetech-de-place-' . esc_attr( $field ) . '">' . esc_html( $message ) . '</a></li>';
			}
			echo '</ul></div>';
		}
		echo '<form method="post" action="' . esc_url( self::url() . '#cetech-de-place-form' ) . '">';
		wp_nonce_field( self::NONCE, '_cetech_de_place_nonce', false );
		if ( null !== $open ) {
			echo '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[id]" value="' . esc_attr( $open->id ) . '" />';
		}
		$this->text( 'name', __( 'Name of this place, such as Home or Work', 'cetech-woocommerce-delivery-engine' ), $values, 'off', SavedPlace::MAX_NAME_LENGTH );
		$this->text( 'first_name', __( 'First name of who receives it', 'cetech-woocommerce-delivery-engine' ), $values, 'given-name' );
		$this->text( 'last_name', __( 'Last name', 'cetech-woocommerce-delivery-engine' ), $values, 'family-name' );
		$this->text( 'phone', __( 'Phone number there', 'cetech-woocommerce-delivery-engine' ), $values, 'tel', 40, 'tel' );
		if ( 1 === count( $countries ) ) {
			echo '<p class="form-row form-row-wide">' . esc_html__( 'Country', 'cetech-woocommerce-delivery-engine' ) . ': <strong>' . esc_html( html_entity_decode( (string) $countries[ $country ], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '</strong><input type="hidden" name="' . esc_attr( self::FIELD ) . '[country]" value="' . esc_attr( $country ) . '" /></p>';
		} else {
			$this->select( 'country', __( 'Country', 'cetech-woocommerce-delivery-engine' ), $countries, $country );
		}
		$label = \CetechDeliveryEngine\Application\Geography\GeographyAdminLabels::shopper_label( $country );
		if ( [] === $regions || 1 < count( $countries ) ) {
			// With several countries the list would be that of the first one, so the region is typed, with suggestions.
			$this->region_text( $label, $regions, (string) ( $values['state'] ?? '' ) );
		} else {
			$this->select( 'state', $label, $regions, strtoupper( (string) ( $values['state'] ?? '' ) ) );
		}
		$this->text( 'city', __( 'City / Town', 'cetech-woocommerce-delivery-engine' ), $values, 'address-level2' );
		$this->text( 'area', CustomerStorefrontCopy::area_label(), $values, 'off', 80, 'text', CustomerStorefrontCopy::area_hint() );
		$this->text( 'address_1', __( 'Street and house number, or a landmark', 'cetech-woocommerce-delivery-engine' ), $values, 'address-line1' );
		$this->text( 'address_2', __( 'Flat or floor (optional)', 'cetech-woocommerce-delivery-engine' ), $values, 'address-line2', SavedPlace::MAX_FIELD_LENGTH, 'text', '', false );
		if ( '' !== (string) ( $values['postcode'] ?? '' ) ) {
			$this->text( 'postcode', __( 'Postcode', 'cetech-woocommerce-delivery-engine' ), $values, 'postal-code', 20, 'text', '', false );
		}
		echo '<p class="form-row form-row-wide"><label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[usual]" value="1"' . checked( ! empty( $values['usual'] ), true, false ) . ' /> '
			. esc_html__( 'This is my usual place. Product pages start with it.', 'cetech-woocommerce-delivery-engine' ) . '</label></p>';
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save this place', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		if ( null !== $open ) {
			echo ' <a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Leave it as it was', 'cetech-woocommerce-delivery-engine' ) . '</a>';
		}
		echo '</p></form>';
	}

	/** @param array<string, mixed> $values */
	private function text( string $field, string $label, array $values, string $autocomplete, int $length = SavedPlace::MAX_FIELD_LENGTH, string $type = 'text', string $hint = '', bool $required = true ): void {
		$value = is_scalar( $values[ $field ] ?? '' ) ? (string) ( $values[ $field ] ?? '' ) : '';
		echo '<p class="form-row form-row-wide"><label for="cetech-de-place-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label>'
			. '<input class="input-text" type="' . esc_attr( $type ) . '" id="cetech-de-place-' . esc_attr( $field ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" value="' . esc_attr( $value ) . '" maxlength="' . esc_attr( (string) $length ) . '" autocomplete="' . esc_attr( $autocomplete ) . '"'
			. ( $required ? ' required' : '' ) . ( isset( $this->errors[ $field ] ) ? ' aria-invalid="true"' : '' ) . ( '' === $hint ? '' : ' aria-describedby="cetech-de-place-' . esc_attr( $field ) . '-hint"' ) . ' />'
			. ( '' === $hint ? '' : '<small id="cetech-de-place-' . esc_attr( $field ) . '-hint">' . esc_html( $hint ) . '</small>' ) . '</p>';
	}

	/** @param array<string, string> $choices */
	private function select( string $field, string $label, array $choices, string $value ): void {
		echo '<p class="form-row form-row-wide"><label for="cetech-de-place-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label><select id="cetech-de-place-' . esc_attr( $field ) . '" name="' . esc_attr( self::FIELD . '[' . $field . ']' ) . '" required' . ( isset( $this->errors[ $field ] ) ? ' aria-invalid="true"' : '' ) . '><option value="">' . esc_html__( 'Select…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $choices as $code => $name ) {
			echo '<option value="' . esc_attr( (string) $code ) . '"' . selected( $value, (string) $code, false ) . '>' . esc_html( html_entity_decode( (string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '</option>';
		}
		echo '</select></p>';
	}

	/** @param array<string, string> $regions */
	private function region_text( string $label, array $regions, string $value ): void {
		echo '<p class="form-row form-row-wide"><label for="cetech-de-place-state">' . esc_html( $label ) . '</label><input class="input-text" type="text" id="cetech-de-place-state" name="' . esc_attr( self::FIELD ) . '[state]" value="' . esc_attr( html_entity_decode( (string) ( $regions[ strtoupper( $value ) ] ?? $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '" maxlength="100" autocomplete="address-level1"' . ( isset( $this->errors['state'] ) ? ' aria-invalid="true"' : '' ) . ( [] === $regions ? '' : ' list="cetech-de-place-regions"' ) . ' />';
		if ( [] !== $regions ) {
			echo '<datalist id="cetech-de-place-regions">';
			foreach ( $regions as $name ) {
				echo '<option value="' . esc_attr( html_entity_decode( (string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '"></option>';
			}
			echo '</datalist>';
		}
		echo '</p>';
	}

	private static function url(): string {
		return wc_get_endpoint_url( 'edit-address', '', wc_get_page_permalink( 'myaccount' ) );
	}

	private function back(): never {
		wp_safe_redirect( self::url() . '#cetech-de-places' );
		exit;
	}
}
