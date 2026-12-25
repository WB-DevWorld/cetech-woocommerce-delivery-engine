<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Checkout;

/** The words of the email about refused checkouts: plain text, without anything about a customer. */
final class RefusedCheckoutEmailText {

	/** NeedsAttentionPage::SLUG. */
	private const NEEDS_ATTENTION = 'cetech-delivery-engine-needs-attention';

	private function __construct() {
	}

	/**
	 * @param non-empty-array<string, array{count: int, first_at: int, last_at: int, reference: string}> $alerts The most urgent first.
	 *
	 * @return array{0: string, 1: string} Subject and text.
	 */
	public static function about( array $alerts ): array {
		$shop   = self::shop();
		$titles = [];
		/* translators: %s: shop name */
		$parts = [ sprintf( __( 'Customers could not place an order at %s.', 'cetech-woocommerce-delivery-engine' ), $shop ) ];

		foreach ( $alerts as $reason => $alert ) {
			[ $title, $advice ] = CheckoutRefusalTexts::wording( $reason );

			$titles[] = $title;
			$lines    = [ $title, $advice, '' ];
			$lines[]  = sprintf(
				/* translators: %d: number of refused attempts */
				_n( '%d time', '%d times', $alert['count'], 'cetech-woocommerce-delivery-engine' ),
				$alert['count']
			);

			if ( $alert['count'] > 1 ) {
				/* translators: %s: date and time */
				$lines[] = sprintf( __( 'First: %s', 'cetech-woocommerce-delivery-engine' ), CheckoutRefusalTexts::moment( $alert['first_at'] ) );
			}

			/* translators: %s: date and time */
			$lines[] = sprintf( __( 'Last: %s', 'cetech-woocommerce-delivery-engine' ), CheckoutRefusalTexts::moment( $alert['last_at'] ) );

			if ( '' !== $alert['reference'] ) {
				/* translators: %s: reference shown to the customer and written in the log */
				$lines[] = sprintf( __( 'Last reference: %s', 'cetech-woocommerce-delivery-engine' ), $alert['reference'] );
			}

			$parts[] = implode( "\n", $lines );
		}

		$parts[] = __( 'Place a test order to see whether it still happens. Then open Needs Attention and mark it as checked:', 'cetech-woocommerce-delivery-engine' )
			. "\n" . admin_url( 'admin.php?page=' . self::NEEDS_ATTENTION );
		$parts[] = self::footer();

		return [
			/* translators: 1: shop name, 2: what is wrong, such as "A collection day could not be reserved" */
			sprintf( __( '[%1$s] Checkout problem: %2$s', 'cetech-woocommerce-delivery-engine' ), $shop, $titles[0] ),
			implode( "\n\n", $parts ) . "\n",
		];
	}

	/** @return array{0: string, 1: string} Subject and text. */
	public static function test(): array {
		$shop = self::shop();

		return [
			/* translators: %s: shop name */
			sprintf( __( '[%s] Test: emails about refused checkouts', 'cetech-woocommerce-delivery-engine' ), $shop ),
			implode(
				"\n\n",
				[
					/* translators: %s: shop name */
					sprintf( __( 'This is a test from %s. Nothing is wrong with the checkout.', 'cetech-woocommerce-delivery-engine' ), $shop ),
					__( 'You will get an email like this one when customers can’t place an order. It says what happened, how often, and what to do.', 'cetech-woocommerce-delivery-engine' ),
					self::footer(),
				]
			) . "\n",
		];
	}

	private static function footer(): string {
		return __( 'You get at most one email an hour about the same problem, and one a day while checkout is paused. To stop these emails, ask an administrator to remove your address under Delivery Engine → Settings.', 'cetech-woocommerce-delivery-engine' );
	}

	/** On one line, because it goes into the subject. */
	private static function shop(): string {
		return trim( (string) preg_replace( '/\s+/', ' ', html_entity_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
	}
}
