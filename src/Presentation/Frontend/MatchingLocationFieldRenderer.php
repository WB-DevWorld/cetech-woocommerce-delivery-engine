<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use CetechDeliveryEngine\Domain\CustomerContext\WooCommerceRegions;

/**
 * Matching-location fields (country/state/city/postcode) for Classic PDP and cart.
 *
 * Never collects a street address. Uses WooCommerce country/state data when available.
 */
final class MatchingLocationFieldRenderer {

	/** @var (\Closure(string): list<string>)|null */
	private static ?\Closure $former_regions = null;

	/**
	 * @return array<string, string>
	 */
	public static function default_names(): array {
		return [
			'country'  => CartDeliverySelectionCapture::POST_MATCHING_COUNTRY,
			'state'    => CartDeliverySelectionCapture::POST_MATCHING_STATE,
			'city'     => CartDeliverySelectionCapture::POST_MATCHING_CITY,
			'postcode' => CartDeliverySelectionCapture::POST_MATCHING_POSTCODE,
			'location_key' => CartDeliverySelectionCapture::POST_MATCHING_LOCATION_KEY,
			'area'     => CartDeliverySelectionCapture::POST_MATCHING_AREA,
			'area_key' => CartDeliverySelectionCapture::POST_MATCHING_AREA_KEY,
		];
	}

	/**
	 * @param list<string>|null $offered_countries Codes to list, or null for every country.
	 * @param string            $default_country   Country a shopper without a location starts with. The
	 *                                             script loads its regions once Delivery is chosen.
	 */
	public static function render( ?MatchingLocation $location, string $id_prefix = 'cetech-de-matching', bool $use_woocommerce_fields = true, bool $show_intro = false, bool $default_to_base_country = true, bool $force_locality_visible = false, string $form_owner = '', ?array $offered_countries = null, string $default_country = '' ): string {
		$names   = self::default_names();
		$country = $location instanceof MatchingLocation ? $location->country : '';
		$state   = $location instanceof MatchingLocation ? $location->state : '';
		$city    = $location instanceof MatchingLocation ? $location->city : '';
		$postcode = $location instanceof MatchingLocation ? $location->postcode : '';
		$location_key = $location instanceof MatchingLocation ? $location->canonical_location_key : '';

		if (
			$default_to_base_country
			&& '' === $country
			&& function_exists( 'WC' )
			&& is_object( WC() )
			&& isset( WC()->countries )
			&& is_object( WC()->countries )
			&& method_exists( WC()->countries, 'get_base_country' )
		) {
			$country = (string) WC()->countries->get_base_country();
		}

		$started_here = '' === $country && '' !== $default_country;
		if ( $started_here ) {
			$country = $default_country;
		}

		$has_country = '' !== $country;
		$has_region  = '' !== $state;
		$html        = '<fieldset class="cetech-de-matching-location" data-cetech-de-matching-location="1"' . ( $started_here ? ' data-cetech-de-default-place="1"' : '' ) . '>';
		$html       .= '<legend class="screen-reader-text">' . esc_html__( 'Delivery location', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		if ( $show_intro ) {
			$html .= '<p class="cetech-de-matching-location__intro">'
				. esc_html( CustomerStorefrontCopy::where_do_you_want_this_item() )
				. '</p>';
		}
		$html .= '<input type="hidden" name="' . esc_attr( $names['location_key'] ) . '" value="' . esc_attr( $location_key ) . '" data-cetech-de-location-key="1" autocomplete="off" />';

		$area   = self::area_input( $id_prefix . '-area', $names, $location, '' === $city );
		$region_hidden   = $has_country ? '' : ' hidden';
		$locality_hidden = ( $has_region || $force_locality_visible ) ? '' : ' hidden';
		$postcode_hidden = ( '' !== $postcode ) ? '' : ' hidden';

		if ( $use_woocommerce_fields && function_exists( 'woocommerce_form_field' ) ) {
			ob_start();
			echo '<div class="cetech-de-matching-location__field" data-cetech-de-field="country">';
			woocommerce_form_field(
				$names['country'],
				[
					'type'        => 'country',
					'label'       => __( 'Country', 'cetech-woocommerce-delivery-engine' ),
					'required'    => false,
					'class'       => [ 'form-row-wide', 'cetech-de-matching-location__control' ],
					'priority'    => 10,
					'autocomplete'=> 'country',
					'custom_attributes' => [
						'data-cetech-de-destination-control' => 'country',
					],
				],
				$country
			);
			echo '</div>';
			echo '<div class="cetech-de-matching-location__field" data-cetech-de-field="region" data-cetech-de-reveal="region"' . $region_hidden . '>';
			woocommerce_form_field(
				$names['state'],
				[
					'type'          => 'state',
					'label'       => \CetechDeliveryEngine\Application\Geography\GeographyAdminLabels::shopper_label( $country ),
					'required'      => false,
					'class'         => [ 'form-row-wide', 'cetech-de-matching-location__control' ],
					'country_field' => $names['country'],
					'country'       => $country,
					'priority'      => 20,
					'autocomplete'  => 'address-level1',
					'custom_attributes' => [
						'data-cetech-de-destination-control' => 'region',
					],
				],
				$state
			);
			echo '</div>';
			echo '<div class="cetech-de-matching-location__field" data-cetech-de-field="locality" data-cetech-de-reveal="locality"' . $locality_hidden . '>';
			woocommerce_form_field(
				$names['city'],
				[
					'type'         => 'text',
					'label'        => __( 'City / Town', 'cetech-woocommerce-delivery-engine' ),
					'required'     => false,
					'class'        => [ 'form-row-wide', 'cetech-de-matching-location__control' ],
					'priority'     => 30,
					'autocomplete' => 'address-level2',
					'custom_attributes' => [
						'data-cetech-de-locality-input' => '1',
						'data-cetech-de-destination-control' => 'locality',
						'role'                          => 'combobox',
						'aria-autocomplete'             => 'list',
						'aria-expanded'                 => 'false',
						'aria-controls'                 => $id_prefix . '-city-list',
					],
				],
				$city
			);
			echo '</div>';
			echo $area; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built.
			echo '<div class="cetech-de-matching-location__field" data-cetech-de-field="postcode" data-cetech-de-reveal="postcode"' . $postcode_hidden . '>';
			woocommerce_form_field(
				$names['postcode'],
				[
					'type'         => 'text',
					'label'        => __( 'Postcode', 'cetech-woocommerce-delivery-engine' ),
					'required'     => false,
					'class'        => [ 'form-row-wide', 'cetech-de-matching-location__control' ],
					'priority'     => 40,
					'autocomplete' => 'postal-code',
					'custom_attributes' => [
						'data-cetech-de-destination-control' => 'postcode',
					],
				],
				$postcode
			);
			echo '</div>';
			$html .= (string) ob_get_clean();
			$html .= '<ul id="' . esc_attr( $id_prefix . '-city-list' ) . '" class="cetech-de-locality-results" role="listbox" hidden></ul>';
			$html .= '</fieldset>';

			return self::associate_form_owner( $html, $form_owner );
		}

		$html .= self::country_field( $id_prefix . '-country', $names['country'], $country, $offered_countries );
		$html .= self::select_or_input( $id_prefix . '-state', $names['state'], \CetechDeliveryEngine\Application\Geography\GeographyAdminLabels::shopper_label( $country ), $state, self::states( $country, $state ), 'region', ! $has_country || $started_here );
		$html .= self::locality_input( $id_prefix . '-city', $names['city'], $city, ! $has_region && ! $force_locality_visible );
		$html .= $area;
		$html .= self::text_input( $id_prefix . '-postcode', $names['postcode'], __( 'Postcode', 'cetech-woocommerce-delivery-engine' ), $postcode, 'postcode', '' === $postcode );
		$html .= '</fieldset>';

		return self::associate_form_owner( $html, $form_owner );
	}

	/**
	 * A list of the offered countries. When only one is offered there is nothing to choose, so its name
	 * is shown as text, as WooCommerce's own checkout does.
	 *
	 * @param list<string>|null $offered
	 */
	private static function country_field( string $id, string $name, string $country, ?array $offered ): string {
		$countries = self::countries();
		$label     = __( 'Country', 'cetech-woocommerce-delivery-engine' );
		if ( null !== $offered ) {
			$listed    = array_intersect_key( $countries, array_flip( $offered ) );
			$countries = [] === $listed ? $countries : $listed;
		}
		if ( null === $offered || 1 !== count( $countries ) || ! isset( $countries[ $country ] ) ) {
			return self::select_or_input( $id, $name, $label, $country, $countries, 'country', false );
		}

		return '<p class="cetech-de-matching-location__field cetech-de-matching-location__field--fixed" data-cetech-de-field="country">'
			. '<span class="cetech-de-matching-location__fixed-label">' . esc_html( $label ) . '</span> '
			. '<strong>' . esc_html( html_entity_decode( (string) $countries[ $country ], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) . '</strong>'
			. '<input type="hidden" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $country ) . '" data-cetech-de-destination-control="country" />'
			. '</p>';
	}

	/**
	 * @param array<string, string> $choices
	 */
	private static function select_or_input( string $id, string $name, string $label, string $value, array $choices, string $field = '', bool $hidden = false ): string {
		if ( [] === $choices ) {
			return self::text_input( $id, $name, $label, $value, $field, $hidden );
		}

		$hidden_attr = $hidden ? ' hidden' : '';
		$field_attr  = '' !== $field ? ' data-cetech-de-field="' . esc_attr( $field ) . '"' : '';
		$reveal_attr = in_array( $field, [ 'region', 'locality', 'postcode' ], true ) ? ' data-cetech-de-reveal="' . esc_attr( $field ) . '"' : '';
		$html        = '<p class="cetech-de-matching-location__field"' . $field_attr . $reveal_attr . $hidden_attr . '>';
		$html       .= '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		$html       .= '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-cetech-de-destination-control="' . esc_attr( $field ) . '">';
		$html       .= '<option value="">' . esc_html__( 'Select…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $choices as $code => $choice_label ) {
			$selected = strtoupper( (string) $code ) === strtoupper( $value ) ? ' selected="selected"' : '';
			$html    .= '<option value="' . esc_attr( (string) $code ) . '"' . $selected . '>' . esc_html( $choice_label ) . '</option>';
		}
		$html .= '</select></p>';

		return $html;
	}

	private static function locality_input( string $id, string $name, string $value, bool $hidden ): string {
		$hidden_attr = $hidden ? ' hidden' : '';
		$list_id     = $id . '-list';

		// Not a paragraph: a list inside one ends it early and leaves an empty paragraph, a gap, behind.
		return '<div class="cetech-de-matching-location__field" data-cetech-de-field="locality" data-cetech-de-reveal="locality"' . $hidden_attr . '>'
			. '<label for="' . esc_attr( $id ) . '">' . esc_html__( 'City / Town', 'cetech-woocommerce-delivery-engine' ) . '</label>'
			. '<input type="search" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" data-cetech-de-locality-input="1" data-cetech-de-destination-control="locality" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' . esc_attr( $list_id ) . '" autocomplete="off" />'
			. '<ul id="' . esc_attr( $list_id ) . '" class="cetech-de-locality-results" role="listbox" hidden></ul>'
			. '</div>';
	}

	/**
	 * The neighbourhood inside the town. The product page's script lists places near the town and
	 * shows the field as soon as a town is given; what the customer types is always accepted.
	 *
	 * @param array<string, string> $names
	 */
	private static function area_input( string $id, array $names, ?MatchingLocation $location, bool $hidden ): string {
		return '<div class="cetech-de-matching-location__field" data-cetech-de-field="area" data-cetech-de-reveal="area"' . ( $hidden ? ' hidden' : '' ) . '>'
			. '<label for="' . esc_attr( $id ) . '">' . esc_html( CustomerStorefrontCopy::area_label() ) . '</label>'
			. '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $names['area'] ) . '" value="' . esc_attr( $location?->area ?? '' ) . '" maxlength="' . MatchingLocation::MAX_AREA_LENGTH . '" data-cetech-de-destination-control="area" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="' . esc_attr( $id . '-list' ) . '" aria-describedby="' . esc_attr( $id . '-hint' ) . '" autocomplete="off" />'
			. '<input type="hidden" name="' . esc_attr( $names['area_key'] ) . '" value="' . esc_attr( $location?->area_key ?? '' ) . '" data-cetech-de-area-key="1" autocomplete="off" />'
			. '<span id="' . esc_attr( $id . '-hint' ) . '" class="cetech-de-matching-location__hint">' . esc_html( CustomerStorefrontCopy::area_hint() ) . '</span>'
			. '<ul id="' . esc_attr( $id . '-list' ) . '" class="cetech-de-area-results" role="listbox" hidden></ul>'
			. '</div>';
	}

	private static function text_input( string $id, string $name, string $label, string $value, string $field = '', bool $hidden = false ): string {
		$hidden_attr = $hidden ? ' hidden' : '';
		$field_attr  = '' !== $field ? ' data-cetech-de-field="' . esc_attr( $field ) . '"' : '';
		$reveal_attr = in_array( $field, [ 'region', 'locality', 'postcode' ], true ) ? ' data-cetech-de-reveal="' . esc_attr( $field ) . '"' : '';

		return '<p class="cetech-de-matching-location__field"' . $field_attr . $reveal_attr . $hidden_attr . '>'
			. '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input type="text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"'
			. ( '' !== $field ? ' data-cetech-de-destination-control="' . esc_attr( $field ) . '"' : '' )
			. ' />'
			. '</p>';
	}

	private static function associate_form_owner( string $html, string $form_owner ): string {
		if ( '' === $form_owner ) {
			return $html;
		}

		$attr    = ' form="' . esc_attr( $form_owner ) . '"';
		$updated = preg_replace( '/<(input|select|textarea|button)(\s)/i', '<$1' . $attr . '$2', $html );

		return is_string( $updated ) ? $updated : $html;
	}

	/**
	 * @return array<string, string>
	 */
	private static function countries(): array {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! isset( WC()->countries ) || ! is_object( WC()->countries ) ) {
			return [];
		}

		$countries = WC()->countries->get_countries();

		return is_array( $countries ) ? $countries : [];
	}

	/** @param \Closure(string): list<string> $codes The regions of a country that no town belongs to any more. */
	public static function leave_out_regions( \Closure $codes ): void {
		self::$former_regions = $codes;
	}

	/**
	 * The page's script asks for the places served and leaves such a region out by itself. On products
	 * with sizes and in the cart the list comes from here. A region already chosen stays in the list.
	 *
	 * @return array<string, string>
	 */
	private static function states( string $country, string $chosen = '' ): array {
		$states = WooCommerceRegions::native( $country );
		foreach ( null === self::$former_regions || [] === $states ? [] : ( self::$former_regions )( $country ) as $code ) {
			if ( $code !== $chosen ) {
				unset( $states[ $code ] );
			}
		}

		return $states;
	}
}
