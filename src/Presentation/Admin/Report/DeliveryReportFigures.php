<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Report;

use CetechDeliveryEngine\Application\Currency\ShopCurrency;
use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Domain\Report\DeliveryMoney;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;

/** Puts the report in words, once for the page and the spreadsheet, so they can't say different things. */
final class DeliveryReportFigures {

	public static function no_data(): string {
		return __( 'No data yet', 'cetech-woocommerce-delivery-engine' );
	}

	/** @return list<ReportFigure> */
	public function orders( DeliveryReport $report ): array {
		$figures = [
			self::number(
				__( 'Orders', 'cetech-woocommerce-delivery-engine' ),
				$report->has_orders() ? $report->orders() : null,
				__( 'Orders placed in this period. Orders that wait for payment, whose payment failed or that were cancelled are not in this number. A refunded order is. A separate order for a delivery fee is not counted as a second order.', 'cetech-woocommerce-delivery-engine' ),
				true
			),
		];

		if ( ! $report->has_orders() ) {
			return $figures;
		}

		if ( $report->orders() > 0 ) {
			$figures[] = self::number( __( 'With a delivery', 'cetech-woocommerce-delivery-engine' ), $report->with_delivery, __( 'At least one product is delivered.', 'cetech-woocommerce-delivery-engine' ) );
			$figures[] = self::number( __( 'With a pickup', 'cetech-woocommerce-delivery-engine' ), $report->with_pickup, __( 'At least one product is collected by the customer. An order with both a delivery and a pickup is in both lines.', 'cetech-woocommerce-delivery-engine' ) );
			if ( $report->with_neither > 0 ) {
				$figures[] = self::number( __( 'Without delivery details', 'cetech-woocommerce-delivery-engine' ), $report->with_neither, __( 'No delivery or pickup choice from Delivery Engine is stored. That is normal for orders placed before it was installed, and for services and downloads. Nobody can say whether these were late or failed. What the customer paid for shipping is in the delivery income.', 'cetech-woocommerce-delivery-engine' ) );
			}
		}

		$figures[] = self::number( __( 'Left out: waiting for payment', 'cetech-woocommerce-delivery-engine' ), $report->waiting_for_payment, __( 'WooCommerce status Pending payment. Cash on delivery orders are not here, because they are already being worked on.', 'cetech-woocommerce-delivery-engine' ) );
		$figures[] = self::number( __( 'Left out: payment failed', 'cetech-woocommerce-delivery-engine' ), $report->payment_failed, __( 'WooCommerce status Failed.', 'cetech-woocommerce-delivery-engine' ) );
		$figures[] = self::number( __( 'Left out: cancelled', 'cetech-woocommerce-delivery-engine' ), $report->cancelled_orders, __( 'WooCommerce status Cancelled.', 'cetech-woocommerce-delivery-engine' ) );

		return $figures;
	}

	/** @return list<ReportFigure> */
	public function late( DeliveryReport $report ): array {
		$judged  = $report->judged();
		$figures = [
			self::share(
				__( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ),
				$report->late(),
				$judged,
				__( 'Delivered after the last day promised to the customer when they ordered, or not delivered yet although that day is over. A new date that staff gave later does not change this. Counted out of all deliveries that can be called on time or late by now.', 'cetech-woocommerce-delivery-engine' )
			),
		];

		if ( $judged > 0 ) {
			$figures[] = self::number( __( 'Late, and delivered', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::Late ), __( 'Delivered after the promised day.', 'cetech-woocommerce-delivery-engine' ) );
			$figures[] = self::number( __( 'Late, and not delivered yet', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::Overdue ), __( 'The promised day is over. If the goods did arrive, set the shipment to Delivered.', 'cetech-woocommerce-delivery-engine' ) );
			$figures[] = self::number( __( 'On time', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::OnTime ), __( 'Delivered on or before the last promised day.', 'cetech-woocommerce-delivery-engine' ) );
		}

		$not_known = [
			[ __( 'Not due yet', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::NotDue ), __( 'Not delivered, and the promised day is today or later.', 'cetech-woocommerce-delivery-engine' ) ],
			[ __( 'Not known: no promised day', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::NoDay ), __( 'The order holds no date that the customer was promised, so nobody can say whether it was late.', 'cetech-woocommerce-delivery-engine' ) ],
			[ __( 'Not known: no delivery day', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::DayUnknown ), __( 'Delivered, but the day was not recorded.', 'cetech-woocommerce-delivery-engine' ) ],
			[ __( 'Not known: orders without a shipment', 'cetech-woocommerce-delivery-engine' ), $report->without_shipment, __( 'Orders with a delivery for which no shipment was made. They are missing from the late and the failed deliveries.', 'cetech-woocommerce-delivery-engine' ) ],
			[ __( 'Left out: cancelled deliveries', 'cetech-woocommerce-delivery-engine' ), $report->timing( DeliveryTiming::Cancelled ), __( 'Shipments set to Cancelled in an order that was not cancelled.', 'cetech-woocommerce-delivery-engine' ) ],
		];

		foreach ( $not_known as [ $label, $count, $counted ] ) {
			if ( $count > 0 ) {
				$figures[] = self::number( $label, $count, $counted );
			}
		}

		return $figures;
	}

	/** @return list<ReportFigure> */
	public function failed( DeliveryReport $report ): array {
		$figures = [
			self::share(
				__( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ),
				$report->failed,
				$report->sent,
				__( 'Staff or a rider recorded "Delivery attempt failed" or "Returned to store" at least once, also when a later attempt worked. Two failed attempts of one delivery count once. A failure that staff took back with a correction is not counted. Counted out of all deliveries that left the shop. A failed delivery can be late too.', 'cetech-woocommerce-delivery-engine' )
			),
		];

		if ( $report->failed > 0 ) {
			$figures[] = self::number( __( 'Failed, then delivered', 'cetech-woocommerce-delivery-engine' ), $report->failed_then_delivered, __( 'A later attempt worked.', 'cetech-woocommerce-delivery-engine' ) );
			$figures[] = self::number( __( 'Failed, and not delivered', 'cetech-woocommerce-delivery-engine' ), $report->failed - $report->failed_then_delivered, __( 'Still open, back in the store or cancelled.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return $figures;
	}

	/** @return list<ReportFigure> */
	public function income( DeliveryReport $report, string $currency ): array {
		$money  = $report->money[ $currency ];
		$paid   = $money->paid_orders > 0 || abs( $money->fees ) > 0;
		$amount = static fn ( string $label, float $value, string $counted, bool $main = false ): ReportFigure => self::money( $label, $value, $currency, $counted, $main );

		if ( $paid ) {
			$figures = [
				$amount(
					__( 'Delivery income', 'cetech-woocommerce-delivery-engine' ),
					$money->income(),
					__( 'What customers paid for delivery, without tax: charged at checkout, plus fees agreed after the order, minus what was given back. Only orders whose payment is recorded. It is not profit: what a delivery costs you is not known here.', 'cetech-woocommerce-delivery-engine' ),
					true
				),
				$amount( __( 'Charged at checkout', 'cetech-woocommerce-delivery-engine' ), $money->charged, __( 'The shipping amount of paid orders in WooCommerce, without tax. A price for pickup is in it too, if you ask one.', 'cetech-woocommerce-delivery-engine' ) ),
				$amount( __( 'Fees agreed after the order', 'cetech-woocommerce-delivery-engine' ), $money->fees, __( 'Delivery fees that the customer accepted later and paid, without tax.', 'cetech-woocommerce-delivery-engine' ) ),
				$amount( __( 'Given back', 'cetech-woocommerce-delivery-engine' ), $money->given_back, __( 'Delivery money in WooCommerce refunds of these orders, whenever the refund was made, without tax. When a whole order was refunded, its delivery money counts as given back. Money given back for returned goods does not change delivery income.', 'cetech-woocommerce-delivery-engine' ) ),
				$amount( __( 'Tax on delivery', 'cetech-woocommerce-delivery-engine' ), $money->income_tax(), __( 'Tax on the delivery income, after refunds. Not in the income above.', 'cetech-woocommerce-delivery-engine' ) ),
			];
		} else {
			$figures = [
				new ReportFigure( __( 'Delivery income', 'cetech-woocommerce-delivery-engine' ), self::no_data(), '', __( 'No order of this period has a recorded payment yet.', 'cetech-woocommerce-delivery-engine' ), true ),
			];
		}

		if ( $money->unclear_refunds > 0 ) {
			$figures[] = $amount( __( 'Not known: refunds that do not say what for', 'cetech-woocommerce-delivery-engine' ), $money->unclear_refunds, __( 'Someone refunded part of an order as one amount. It may hold delivery money. It is not taken off the income.', 'cetech-woocommerce-delivery-engine' ) );
		}

		if ( $money->not_paid > 0 ) {
			$figures[] = $amount( __( 'Not paid yet', 'cetech-woocommerce-delivery-engine' ), $money->not_paid, __( 'Delivery charges with tax on orders without a recorded payment, such as cash on delivery before WooCommerce sets the order to Completed. Not in the income.', 'cetech-woocommerce-delivery-engine' ) );
		}

		return $figures;
	}

	/** Shown once, under the money, because it has no currency until there is a fee. */
	public function fees_waiting( DeliveryReport $report ): ?ReportFigure {
		return $report->fee_not_agreed < 1 ? null : self::number( __( 'Orders whose delivery fee is not agreed yet', 'cetech-woocommerce-delivery-engine' ), $report->fee_not_agreed, __( 'Their fee is not in any amount here.', 'cetech-woocommerce-delivery-engine' ) );
	}

	public static function plain_amount( float $amount ): string {
		$plain = number_format( $amount, wc_get_price_decimals(), '.', '' );

		return 0.0 === (float) $plain ? ltrim( $plain, '-' ) : $plain;
	}

	/** An amount as people read it, with the sign of its own currency. */
	public static function shown_amount( float $amount, string $currency ): string {
		return html_entity_decode( wp_strip_all_tags( ShopCurrency::price_html( (float) self::plain_amount( $amount ), $currency ) ), ENT_QUOTES, 'UTF-8' );
	}

	private static function number( string $label, ?int $count, string $counted, bool $main = false ): ReportFigure {
		return null === $count
			? new ReportFigure( $label, self::no_data(), '', $counted, $main )
			: new ReportFigure( $label, number_format_i18n( $count ), (string) $count, $counted, $main );
	}

	private static function share( string $label, int $part, int $whole, string $counted ): ReportFigure {
		if ( $whole < 1 ) {
			return new ReportFigure( $label, self::no_data(), '', $counted, true );
		}

		return new ReportFigure(
			$label,
			sprintf(
				/* translators: 1: number of deliveries, 2: number of all deliveries they are counted out of, 3: percentage */
				__( '%1$s of %2$s (%3$s%%)', 'cetech-woocommerce-delivery-engine' ),
				number_format_i18n( $part ),
				number_format_i18n( $whole ),
				number_format_i18n( 100 * $part / $whole, 0 )
			),
			(string) $part,
			$counted,
			true
		);
	}

	private static function money( string $label, float $amount, string $currency, string $counted, bool $main ): ReportFigure {
		$plain = self::plain_amount( $amount );

		return new ReportFigure( $label, self::shown_amount( $amount, $currency ), $plain, $counted, $main );
	}

	/** A stored day the way the shop writes dates. */
	public static function day( string $day ): string {
		$noon = new \DateTimeImmutable( $day . ' 12:00:00', new \DateTimeZone( 'UTC' ) );

		return (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $noon->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}
}
