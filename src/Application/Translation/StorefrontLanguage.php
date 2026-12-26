<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Translation;

/**
 * Where a translation plugin joins in. Without one, every method gives back what it was given.
 *
 * - staff_text(): a text that staff typed, in the shopper's language.
 * - settings_id(): a translated product is a product of its own, with its own id. Its delivery
 *   settings are those of the product it was translated from.
 * - ajax_url(): carries the page's language to the plugin's own background requests.
 */
final class StorefrontLanguage {

	public const TEXT_FILTER = 'cetech_de_staff_text';
	public const SETTINGS_ID_FILTER = 'cetech_de_delivery_settings_id';
	public const CATEGORY_IDS_FILTER = 'cetech_de_delivery_settings_category_ids';
	public const AJAX_URL_FILTER = 'cetech_de_storefront_ajax_url';

	/** Fired after staff changed a text whose save does not announce itself in another way. */
	public const CHANGED_ACTION = 'cetech_de_staff_texts_changed';

	public const OFFER_LABEL = 'public_label';
	public const OFFER_DESCRIPTION = 'public_description';
	public const PICKUP_NAME = 'location_name';
	public const PICKUP_INSTRUCTIONS = 'pickup_instructions';
	public const PICKUP_READINESS = 'readiness_estimate';

	private function __construct() {
	}

	public static function offer_text( int $offer_id, string $field, string $text ): string {
		return self::staff_text( self::offer_name( $offer_id, $field ), $text );
	}

	public static function pickup_text( int $location_id, string $field, string $text ): string {
		return self::staff_text( self::pickup_name( $location_id, $field ), $text );
	}

	public static function estimate( ?string $text ): ?string {
		return null === $text ? null : self::staff_text( self::estimate_name( $text ), $text );
	}

	/** @param string $field One of OrderConfirmationSettings::TEXTS. */
	public static function whatsapp_text( string $field, string $text ): string {
		return self::staff_text( self::whatsapp_name( $field ), $text );
	}

	public static function whatsapp_name( string $field ): string {
		return 'whatsapp_order.' . $field;
	}

	public static function offer_name( int $offer_id, string $field ): string {
		return 'delivery_offer.' . $offer_id . '.' . $field;
	}

	public static function pickup_name( int $location_id, string $field ): string {
		return 'pickup_location.' . $location_id . '.' . $field;
	}

	public static function product_message_text( string $message_id, string $text ): string {
		return self::staff_text( self::product_message_name( $message_id ), $text );
	}

	public static function product_message_name( string $message_id ): string {
		return 'product_message.' . $message_id . '.text';
	}

	/** Thousands of products share a few of these texts, so the text itself is the identity. */
	public static function estimate_name( string $text ): string {
		return 'estimated_delivery.' . md5( trim( $text ) );
	}

	/** A text about returns. Orders keep older policies, so here too the text itself is the identity. */
	public static function return_text( string $text ): string {
		return self::staff_text( self::return_name( $text ), $text );
	}

	public static function return_name( string $text ): string {
		return 'returns.' . md5( trim( $text ) );
	}

	/** @param string $target_type 'product' or 'variation'. */
	public static function settings_id( string $target_type, int $id ): int {
		if ( $id < 1 || ! in_array( $target_type, [ 'product', 'variation' ], true ) || ! function_exists( 'apply_filters' ) ) {
			return $id;
		}
		$mapped = apply_filters( self::SETTINGS_ID_FILTER, $id, $target_type );

		return is_int( $mapped ) && $mapped > 0 ? $mapped : $id;
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return list<int>
	 */
	public static function settings_category_ids( array $ids ): array {
		$mapped = [] === $ids || ! function_exists( 'apply_filters' ) ? $ids : apply_filters( self::CATEGORY_IDS_FILTER, $ids );

		return is_array( $mapped ) ? array_values( array_filter( $mapped, 'is_int' ) ) : $ids;
	}

	public static function ajax_url(): string {
		if ( ! function_exists( 'admin_url' ) ) {
			return '';
		}
		$url = admin_url( 'admin-ajax.php' );

		return function_exists( 'apply_filters' ) ? (string) apply_filters( self::AJAX_URL_FILTER, $url ) : $url;
	}

	private static function staff_text( string $name, string $text ): string {
		if ( '' === $text || ! function_exists( 'apply_filters' ) ) {
			return $text;
		}
		$shown = apply_filters( self::TEXT_FILTER, $text, $name );

		return is_string( $shown ) && '' !== trim( $shown ) ? trim( $shown ) : $text;
	}
}
