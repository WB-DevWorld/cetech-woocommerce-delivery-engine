<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * Dynamic, server-rendered blocks `cetech-de/delivery-selector`, `cetech-de/delivery-info` and
 * `cetech-de/shopping-destination` (DE-EMBED-001). Each block folder under assets/blocks holds a
 * block.json with `render` (PHP); the editor script is plain JavaScript on the `wp.*` globals with
 * no build step. Post content stores only the component, the product id and a layout hint.
 */
final class DeliveryEmbedBlocks {

	private static ?self $active = null;

	public function __construct(
		private DeliveryComponentService $components,
		private string $blocks_dir
	) {
	}

	public function register(): void {
		if ( function_exists( 'did_action' ) && did_action( 'init' ) > 0 ) {
			$this->register_block_types();

			return;
		}

		add_action( 'init', [ $this, 'register_block_types' ] );
	}

	public function register_block_types(): void {
		$this->activate();
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$this->register_editor_script();
		foreach ( EmbedNames::blocks() as $name => $component ) {
			register_block_type( $this->block_dir( $name ) );
		}
	}

	/** Makes this instance the one the block render files call. */
	public function activate(): void {
		self::$active = $this;
	}

	public function block_dir( string $block_name ): string {
		return rtrim( $this->blocks_dir, '/\\' ) . '/' . EmbedNames::block_folder( $block_name );
	}

	/**
	 * Called from assets/blocks/<folder>/render.php.
	 *
	 * @param array<string, mixed> $attributes
	 * @param array<string, mixed> $context
	 */
	public static function render( string $folder, array $attributes, array $context = [], string $wrapper_attributes = '' ): string {
		if ( null === self::$active ) {
			return '';
		}

		return self::$active->render_block_markup( $folder, $attributes, $context, $wrapper_attributes );
	}

	/**
	 * @param array<string, mixed> $attributes
	 * @param array<string, mixed> $context
	 */
	public function render_block_markup( string $folder, array $attributes, array $context = [], string $wrapper_attributes = '' ): string {
		$component = EmbedNames::blocks()[ EmbedNames::BLOCK_NAMESPACE . '/' . $folder ] ?? '';
		if ( '' === $component ) {
			return '';
		}

		$html = $this->components->render_visible( $component, DeliveryEmbedContext::from_block( $attributes, $context ) );
		if ( '' === $html ) {
			return '';
		}

		// get_block_wrapper_attributes() output is already escaped by WordPress.
		$wrapper_attributes = trim( $wrapper_attributes );

		return '<div' . ( '' !== $wrapper_attributes ? ' ' . $wrapper_attributes : '' ) . '>' . $html . '</div>';
	}

	private function register_editor_script(): void {
		if ( ! function_exists( 'wp_register_script' ) ) {
			return;
		}

		$version = defined( 'CETECH_DE_VERSION' ) ? (string) CETECH_DE_VERSION : '0';
		$base    = defined( 'CETECH_DE_URL' ) ? (string) CETECH_DE_URL : '';
		wp_register_script(
			EmbedNames::EDITOR_SCRIPT_HANDLE,
			$base . 'assets/embeds/delivery-embeds-editor.js',
			[ 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n' ],
			$version,
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( EmbedNames::EDITOR_SCRIPT_HANDLE, 'cetech-woocommerce-delivery-engine', defined( 'CETECH_DE_PATH' ) ? CETECH_DE_PATH . 'languages' : '' );
		}
	}
}
