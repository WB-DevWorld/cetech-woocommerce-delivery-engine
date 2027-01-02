<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\SavedPlaces;

use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;

/**
 * Answers WordPress's personal data requests (Tools > Export / Erase Personal Data) for saved places.
 * Registered with the switch off too: what was saved while it was on is still there.
 */
final class SavedPlacesPrivacy {

	public const ID = 'cetech-de-saved-places';

	public function __construct( private SavedPlaces $places ) {
	}

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'add_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'add_eraser' ] );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function add_exporter( array $exporters ): array {
		return $exporters + [
			self::ID => [
				'exporter_friendly_name' => __( 'Your delivery places', 'cetech-woocommerce-delivery-engine' ),
				'callback'               => [ $this, 'export' ],
			],
		];
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function add_eraser( array $erasers ): array {
		return $erasers + [
			self::ID => [
				'eraser_friendly_name' => __( 'Your delivery places', 'cetech-woocommerce-delivery-engine' ),
				'callback'             => [ $this, 'erase' ],
			],
		];
	}

	/** @return array{data: list<array<string, mixed>>, done: bool} */
	public function export( string $email_address, int $page = 1 ): array {
		unset( $page );
		$labels = [
			'name'       => __( 'Name', 'cetech-woocommerce-delivery-engine' ),
			'first_name' => __( 'First name of who receives it', 'cetech-woocommerce-delivery-engine' ),
			'last_name'  => __( 'Last name', 'cetech-woocommerce-delivery-engine' ),
			'phone'      => __( 'Phone number there', 'cetech-woocommerce-delivery-engine' ),
			'address_1'  => __( 'Street and house number, or a landmark', 'cetech-woocommerce-delivery-engine' ),
			'address_2'  => __( 'Flat or floor (optional)', 'cetech-woocommerce-delivery-engine' ),
			'area'       => __( 'Area / Neighbourhood', 'cetech-woocommerce-delivery-engine' ),
			'city'       => __( 'City / Town', 'cetech-woocommerce-delivery-engine' ),
			'state'      => __( 'Region', 'cetech-woocommerce-delivery-engine' ),
			'country'    => __( 'Country', 'cetech-woocommerce-delivery-engine' ),
			'postcode'   => __( 'Postcode', 'cetech-woocommerce-delivery-engine' ),
		];
		$data   = [];
		foreach ( $this->places->of( self::user_id( $email_address ) ) as $place ) {
			$row  = $place->to_array();
			$rows = [];
			foreach ( $labels as $field => $label ) {
				if ( '' !== (string) $row[ $field ] ) {
					$rows[] = [ 'name' => $label, 'value' => (string) $row[ $field ] ];
				}
			}
			$data[] = [
				'group_id'    => self::ID,
				'group_label' => __( 'Your delivery places', 'cetech-woocommerce-delivery-engine' ),
				'item_id'     => self::ID . '-' . $place->id,
				'data'        => $rows,
			];
		}

		return [ 'data' => $data, 'done' => true ];
	}

	/** @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool} */
	public function erase( string $email_address, int $page = 1 ): array {
		unset( $page );
		$user_id  = self::user_id( $email_address );
		$has_data = $user_id > 0 && metadata_exists( 'user', $user_id, SavedPlaces::USER_META_KEY );
		$removed  = $has_data && delete_user_meta( $user_id, SavedPlaces::USER_META_KEY );

		return [
			'items_removed'  => $removed,
			'items_retained' => $has_data && ! $removed,
			'messages'       => $has_data && ! $removed ? [ __( 'The saved delivery places could not be removed. Please try again.', 'cetech-woocommerce-delivery-engine' ) ] : [],
			'done'           => true,
		];
	}

	private static function user_id( string $email_address ): int {
		$user = '' !== $email_address ? get_user_by( 'email', $email_address ) : false;

		return is_object( $user ) ? (int) $user->ID : 0;
	}
}
