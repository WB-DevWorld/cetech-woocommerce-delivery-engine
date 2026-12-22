<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * Answers WordPress's personal data requests (Tools > Export / Erase Personal Data) for the
 * shopping destination a signed-in shopper saved.
 *
 * It is the only customer data this plugin itself writes to a user account. Delivery details on orders
 * and shipments are order history and are left alone. A guest's destination is in the
 * WooCommerce session, which has no email address to look it up by and expires by itself.
 */
final class ShoppingDestinationPrivacy {

	public const ID = 'cetech-de-shopping-destination';

	/** The stored fields a person can recognise, in the order they are exported. */
	private const FIELDS = [ 'country', 'state', 'city', 'postcode' ];

	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'add_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'add_eraser' ] );
	}

	/**
	 * @param array<string, array<string, mixed>> $exporters
	 * @return array<string, array<string, mixed>>
	 */
	public function add_exporter( array $exporters ): array {
		$exporters[ self::ID ] = [
			'exporter_friendly_name' => __( 'Saved delivery destination', 'cetech-woocommerce-delivery-engine' ),
			'callback'               => [ $this, 'export' ],
		];

		return $exporters;
	}

	/**
	 * @param array<string, array<string, mixed>> $erasers
	 * @return array<string, array<string, mixed>>
	 */
	public function add_eraser( array $erasers ): array {
		$erasers[ self::ID ] = [
			'eraser_friendly_name' => __( 'Saved delivery destination', 'cetech-woocommerce-delivery-engine' ),
			'callback'             => [ $this, 'erase' ],
		];

		return $erasers;
	}

	/**
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email_address, int $page = 1 ): array {
		unset( $page );
		$user_id = $this->user_id( $email_address );
		$stored  = $user_id > 0 ? get_user_meta( $user_id, EmbedNames::DESTINATION_USER_META_KEY, true ) : null;
		$labels  = [
			'country'  => __( 'Country', 'cetech-woocommerce-delivery-engine' ),
			'state'    => __( 'Region', 'cetech-woocommerce-delivery-engine' ),
			'city'     => __( 'Town or area', 'cetech-woocommerce-delivery-engine' ),
			'postcode' => __( 'Postcode', 'cetech-woocommerce-delivery-engine' ),
		];

		$data = [];
		foreach ( self::FIELDS as $field ) {
			$value = is_array( $stored ) ? ( $stored[ $field ] ?? '' ) : '';
			if ( is_string( $value ) && '' !== $value ) {
				$data[] = [
					'name'  => $labels[ $field ],
					'value' => $value,
				];
			}
		}

		if ( [] === $data ) {
			return [
				'data' => [],
				'done' => true,
			];
		}

		return [
			'data' => [
				[
					'group_id'    => self::ID,
					'group_label' => __( 'Saved delivery destination', 'cetech-woocommerce-delivery-engine' ),
					'item_id'     => self::ID . '-' . $user_id,
					'data'        => $data,
				],
			],
			'done' => true,
		];
	}

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email_address, int $page = 1 ): array {
		unset( $page );
		$user_id  = $this->user_id( $email_address );
		$has_data = $user_id > 0 && metadata_exists( 'user', $user_id, EmbedNames::DESTINATION_USER_META_KEY );
		$removed  = $has_data && delete_user_meta( $user_id, EmbedNames::DESTINATION_USER_META_KEY );
		$retained = $has_data && ! $removed;

		return [
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $retained ? [ __( 'The saved delivery destination could not be removed. Please try again.', 'cetech-woocommerce-delivery-engine' ) ] : [],
			'done'           => true,
		];
	}

	private function user_id( string $email_address ): int {
		$user = '' !== $email_address ? get_user_by( 'email', $email_address ) : false;

		return is_object( $user ) ? (int) $user->ID : 0;
	}
}
