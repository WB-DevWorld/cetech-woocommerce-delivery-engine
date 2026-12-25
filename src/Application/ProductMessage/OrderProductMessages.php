<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use WC_Order;
use WC_Order_Item_Product;
use WC_Product;

/**
 * Keeps the messages an order was placed with on its lines: the words the customer read, and which
 * version of which message they came from. Later changes do not reach an order.
 *
 * This runs while an order is being placed. Whatever goes wrong here is logged, and the order goes on.
 */
final class OrderProductMessages {

	public const META = '_cetech_de_product_messages';

	public function __construct( private ProductMessages $messages ) {
	}

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order_line_item', [ $this, 'keep_on_line' ], 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'keep_on_order' ], 5, 1 );
	}

	/** The Checkout block makes its order lines when the page opens. This brings them up to date when the order is placed. */
	public function keep_on_order( mixed $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		foreach ( $order->get_items() as $item ) {
			try {
				if ( $this->update( $item ) ) {
					$item->save();
				}
			} catch ( \Throwable $error ) {
				$this->messages->report( $error );
			}
		}
	}

	public function keep_on_line( mixed $item ): void {
		try {
			$this->update( $item );
		} catch ( \Throwable $error ) {
			$this->messages->report( $error );
		}
	}

	/** True when the line changed and still has to be saved. */
	private function update( mixed $item ): bool {
		$product = $item instanceof WC_Order_Item_Product ? $item->get_product() : null;
		if ( ! $product instanceof WC_Product ) {
			return false;
		}
		$rows = [];
		foreach ( $this->messages->for_product( $product ) as $shown ) {
			$rows[] = [
				'id'        => $shown->message->id,
				'version'   => $shown->message->version,
				'kind'      => $shown->message->kind->value,
				'text'      => $shown->text,
				'wait'      => $shown->message->wait?->to_array(),
				'wait_text' => $shown->wait_text,
				'on_order'  => $shown->message->is_shown_on( ProductMessage::ON_ORDER ),
			];
		}
		$new = [] === $rows ? '' : (string) wp_json_encode( [ 'format' => 1, 'messages' => $rows ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( $new === (string) $item->get_meta( self::META, true ) ) {
			return false;
		}
		'' === $new ? $item->delete_meta_data( self::META ) : $item->update_meta_data( self::META, $new );

		return true;
	}

	/**
	 * @param bool $for_customer Only what the customer may see on orders. Staff see everything that was kept.
	 *
	 * @return list<string>
	 */
	public static function lines( mixed $item, bool $for_customer ): array {
		$saved = $item instanceof WC_Order_Item_Product ? json_decode( (string) $item->get_meta( self::META, true ), true ) : null;
		$lines = [];
		foreach ( is_array( $saved ) && 1 === ( $saved['format'] ?? null ) && is_array( $saved['messages'] ?? null ) ? $saved['messages'] : [] as $row ) {
			if ( is_array( $row ) && is_string( $row['text'] ?? null ) && '' !== $row['text'] && ( ! $for_customer || true === ( $row['on_order'] ?? false ) ) ) {
				$lines[] = ProductMessageTexts::line( $row['text'], is_string( $row['wait_text'] ?? null ) ? $row['wait_text'] : '' );
			}
		}

		return $lines;
	}
}
