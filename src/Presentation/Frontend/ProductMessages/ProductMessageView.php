<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Frontend\ProductMessages;

use CetechDeliveryEngine\Application\ProductMessage\OrderProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageTexts;
use CetechDeliveryEngine\Application\ProductMessage\ShownProductMessage;

/** HTML of product messages. The same for every visitor, so a page cache may keep it. */
final class ProductMessageView {

	private function __construct() {
	}

	/**
	 * @param list<ShownProductMessage>             $messages
	 * @param array<int, list<ShownProductMessage>> $by_variation Only variations that differ from the product.
	 */
	public static function render( array $messages, array $by_variation = [], int $product_id = 0, bool $compact = false ): string {
		if ( [] === $messages && [] === $by_variation ) {
			return '';
		}
		$items = array_map( self::items( ... ), $by_variation );

		return '<div class="cetech-de-product-messages' . ( $compact ? ' cetech-de-product-messages--compact' : '' ) . '"'
			. ( [] === $items ? '' : ' aria-live="polite" data-cetech-de-product="' . esc_attr( (string) $product_id ) . '" data-cetech-de-variations="' . esc_attr( (string) wp_json_encode( (object) $items ) ) . '"' )
			. '><ul' . ( [] === $messages ? ' hidden' : '' ) . '>' . self::items( $messages ) . '</ul></div>';
	}

	/** @param list<ShownProductMessage> $messages */
	private static function items( array $messages ): string {
		$html = '';
		foreach ( $messages as $shown ) {
			$html .= '<li class="cetech-de-product-message cetech-de-product-message--' . esc_attr( str_replace( '_', '-', $shown->message->kind->value ) ) . '"'
				. ( null === $shown->ends_at ? '' : ' data-cetech-de-ends="' . esc_attr( (string) $shown->ends_at ) . '"' )
				. '><span class="cetech-de-product-message__text">' . esc_html( $shown->text ) . '</span>'
				. ( '' === $shown->wait_text ? '' : ' <span class="cetech-de-product-message__wait">' . esc_html( $shown->wait_text ) . '</span>' ) . '</li>';
		}

		return $html;
	}

	/** On an order line, from what the order kept. */
	public static function print_order_lines( mixed $item, bool $for_customer, bool $plain_text = false ): void {
		$text = ProductMessageTexts::together( OrderProductMessages::lines( $item, $for_customer ) );
		if ( '' === $text ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html( ProductMessageTexts::heading() . ': ' . $text );
		} else {
			echo '<div class="cetech-de-order-product-message"><strong>' . esc_html( ProductMessageTexts::heading() ) . ':</strong> ' . esc_html( $text ) . '</div>';
		}
	}
}
