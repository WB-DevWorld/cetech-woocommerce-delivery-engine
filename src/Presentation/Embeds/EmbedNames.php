<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * Every machine name the embeds use, in one place (DE-EMBED-001, DE-EMBED-002, DE-CTX-007).
 *
 * No brand name is chosen yet, so the names keep the existing `cetech_de` / `cetech-de` prefix.
 * A later rename adds aliases here (another shortcode tag or block folder pointing at the same
 * component) instead of searching the code base.
 */
final class EmbedNames {

	public const COMPONENT_SELECTOR = 'delivery_selector';

	public const COMPONENT_INFO = 'delivery_info';

	public const COMPONENT_DESTINATION = 'shopping_destination';

	public const SHORTCODE_SELECTOR = 'cetech_de_delivery_selector';

	public const SHORTCODE_INFO = 'cetech_de_delivery_info';

	public const SHORTCODE_DESTINATION = 'cetech_de_shopping_destination';

	public const BLOCK_NAMESPACE = 'cetech-de';

	public const BLOCK_SELECTOR = 'cetech-de/delivery-selector';

	public const BLOCK_INFO = 'cetech-de/delivery-info';

	public const BLOCK_DESTINATION = 'cetech-de/shopping-destination';

	/** Block folders live under assets/ because the release package ships assets/ (not a top-level blocks/). */
	public const BLOCKS_RELATIVE_DIR = 'assets/blocks';

	public const SCRIPT_HANDLE = 'cetech-de-delivery-embeds';

	public const STYLE_HANDLE = 'cetech-de-delivery-embeds';

	public const EDITOR_SCRIPT_HANDLE = 'cetech-de-delivery-embeds-editor';

	public const SCRIPT_CONFIG_OBJECT = 'cetechDeEmbeds';

	/** AJAX: options for several product contexts and one destination, in one request (DE-EMBED-002). */
	public const OPTIONS_ACTION = 'cetech_de_embed_delivery_options';

	/** AJAX: save the advisory site-wide shopping destination (DE-CTX-007). */
	public const DESTINATION_ACTION = 'cetech_de_shopping_destination_save';

	/**
	 * AJAX: read the shopper's destination and browsing location, so page HTML (which a page cache
	 * may store) never carries them (Gate A 2.12). admin-ajax responses are never page-cached.
	 */
	public const CONTEXT_ACTION = 'cetech_de_shopping_context';

	/**
	 * WooCommerce session key for a guest's shopping destination. A central data-lifecycle
	 * registration (DataLifecycleManifest::WOO_SESSION_KEYS) belongs to the lead.
	 */
	public const DESTINATION_SESSION_KEY = 'cetech_de_shopping_destination';

	/**
	 * User meta key for a signed-in shopper's shopping destination. A central data-lifecycle
	 * registration (DataLifecycleManifest::USER_KEYS) belongs to the lead.
	 */
	public const DESTINATION_USER_META_KEY = 'cetech_de_shopping_destination';

	/** Field names of the destination picker; distinct from the add-to-cart matching fields on purpose. */
	public const DESTINATION_FIELD_PREFIX = 'cetech_de_destination_';

	/** Most product contexts one options request may carry. */
	public const MAX_BATCH_ITEMS = 10;

	/**
	 * Per-IP throttle of the options endpoint: transient `<prefix><md5(ip)>`, one minute. A central
	 * data-lifecycle registration (like `cetech_de_geo_rl_`) belongs to the lead.
	 */
	public const OPTIONS_RATE_PREFIX = 'cetech_de_embed_rl_';

	/** Product contexts one IP may ask for per minute (each item of a batch counts). */
	public const OPTIONS_RATE_LIMIT = 60;

	/**
	 * Rendering inside these filters is the visible page. Only there may an embed take the
	 * product's single interactive selector.
	 */
	public const VISIBLE_FILTERS = [ 'the_content', 'woocommerce_short_description', 'widget_text_content', 'widget_text', 'widget_block_content' ];

	/** WooCommerce builds the product JSON-LD at this priority of `woocommerce_single_product_summary`. */
	public const STRUCTURED_DATA_PRIORITY = 60;

	public const LAYOUT_DEFAULT = 'default';

	/** Layout hints for later form factors (Wave B adds to this list). */
	public const LAYOUTS = [ self::LAYOUT_DEFAULT, 'compact' ];

	private function __construct() {
	}

	/**
	 * Shortcode tag => component.
	 *
	 * @return array<string, string>
	 */
	public static function shortcodes(): array {
		return [
			self::SHORTCODE_SELECTOR    => self::COMPONENT_SELECTOR,
			self::SHORTCODE_INFO        => self::COMPONENT_INFO,
			self::SHORTCODE_DESTINATION => self::COMPONENT_DESTINATION,
		];
	}

	/**
	 * Block name => component.
	 *
	 * @return array<string, string>
	 */
	public static function blocks(): array {
		return [
			self::BLOCK_SELECTOR    => self::COMPONENT_SELECTOR,
			self::BLOCK_INFO        => self::COMPONENT_INFO,
			self::BLOCK_DESTINATION => self::COMPONENT_DESTINATION,
		];
	}

	/** Folder of a block under BLOCKS_RELATIVE_DIR, for example `delivery-selector`. */
	public static function block_folder( string $block_name ): string {
		$parts = explode( '/', $block_name, 2 );

		return $parts[1] ?? '';
	}

	public static function is_component( string $component ): bool {
		return in_array( $component, [ self::COMPONENT_SELECTOR, self::COMPONENT_INFO, self::COMPONENT_DESTINATION ], true );
	}

	public static function layout( mixed $value ): string {
		$layout = is_string( $value ) ? sanitize_key( $value ) : '';

		return in_array( $layout, self::LAYOUTS, true ) ? $layout : self::LAYOUT_DEFAULT;
	}
}
