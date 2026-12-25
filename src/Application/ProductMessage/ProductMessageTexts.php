<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductMessage;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageWait;

/** The words of a message, in the language of the page. */
final class ProductMessageTexts {

	private function __construct() {
	}

	/** What staff typed, in the shopper's language, or the standard words, which the plugin translates itself. */
	public static function text( ProductMessage $message ): string {
		return '' === $message->text ? self::standard( $message->kind ) : StorefrontLanguage::product_message_text( $message->id, $message->text );
	}

	public static function standard( ProductMessageKind $kind ): string {
		return match ( $kind ) {
			ProductMessageKind::PreOrder    => __( 'Pre-order', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageKind::MadeToOrder => __( 'Made to order', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageKind::FromAbroad  => __( 'Comes from abroad', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageKind::Restocking  => __( 'Back in stock soon', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageKind::GoodNews    => __( 'Good news', 'cetech-woocommerce-delivery-engine' ),
			ProductMessageKind::Notice      => __( 'Notice', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	/** Empty without a waiting time. "Ready" is true for delivery and for store pickup. */
	public static function wait( ?ProductMessageWait $wait ): string {
		if ( null === $wait ) {
			return '';
		}
		if ( null !== $wait->available_from ) {
			$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $wait->available_from, wp_timezone() );

			/* translators: %s: date */
			return false === $day ? '' : sprintf( __( 'Available from %s', 'cetech-woocommerce-delivery-engine' ), (string) wp_date( (string) get_option( 'date_format', 'j F Y' ), $day->getTimestamp() ) );
		}
		if ( $wait->min === $wait->max ) {
			return ProductMessageWait::WEEKS === $wait->unit
				/* translators: %d: number of weeks */
				? sprintf( _n( 'Ready in %d week', 'Ready in %d weeks', $wait->max, 'cetech-woocommerce-delivery-engine' ), $wait->max )
				/* translators: %d: number of days */
				: sprintf( _n( 'Ready in %d day', 'Ready in %d days', $wait->max, 'cetech-woocommerce-delivery-engine' ), $wait->max );
		}

		return ProductMessageWait::WEEKS === $wait->unit
			/* translators: 1: lowest number of weeks, 2: highest number of weeks */
			? sprintf( __( 'Ready in %1$d to %2$d weeks', 'cetech-woocommerce-delivery-engine' ), $wait->min, $wait->max )
			/* translators: 1: lowest number of days, 2: highest number of days */
			: sprintf( __( 'Ready in %1$d to %2$d days', 'cetech-woocommerce-delivery-engine' ), $wait->min, $wait->max );
	}

	public static function line( string $text, string $wait_text ): string {
		return '' === $wait_text
			? $text
			/* translators: 1: message such as "Pre-order", 2: waiting time such as "Ready in 2 weeks" */
			: sprintf( __( '%1$s – %2$s', 'cetech-woocommerce-delivery-engine' ), $text, $wait_text );
	}

	/** @param list<string> $lines */
	public static function together( array $lines ): string {
		return implode( '; ', $lines );
	}

	/** Stands before the messages in the cart, at checkout and on orders. */
	public static function heading(): string {
		return __( 'Please note', 'cetech-woocommerce-delivery-engine' );
	}
}
