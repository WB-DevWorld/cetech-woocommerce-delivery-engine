<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Embeds;

/**
 * `[cetech_de_delivery_selector]`, `[cetech_de_delivery_info]` and `[cetech_de_shopping_destination]`
 * (DE-EMBED-001, DE-CTX-007).
 *
 * Registered even while the embeds switch is off, so a page that contains one never shows the raw
 * `[...]` text: with the switch off every shortcode renders an empty string.
 */
final class DeliveryEmbedShortcodes {

	public function __construct(
		private DeliveryComponentService $components
	) {
	}

	public function register(): void {
		if ( ! function_exists( 'add_shortcode' ) ) {
			return;
		}

		foreach ( EmbedNames::shortcodes() as $tag => $component ) {
			add_shortcode( $tag, [ $this, 'render_shortcode' ] );
		}
	}

	/**
	 * @param array<string, mixed>|string $atts
	 */
	public function render_shortcode( array|string $atts = [], ?string $content = null, string $tag = '' ): string {
		unset( $content );
		$component = EmbedNames::shortcodes()[ $tag ] ?? '';
		if ( '' === $component ) {
			return '';
		}

		return $this->components->render( $component, DeliveryEmbedContext::from_shortcode( $atts ) );
	}
}
