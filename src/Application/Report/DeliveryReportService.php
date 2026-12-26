<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Report;

use CetechDeliveryEngine\Application\Order\PromiseOrderFreezeSnapshot;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\FeeAfterOrder\FeeStatus;
use CetechDeliveryEngine\Domain\Report\DeliveryMoney;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;

/** Counts the stored facts. It reads only, and never guesses: what is not recorded is counted as not known. */
final class DeliveryReportService {

	/** Orders in one report. Beyond it no figure is shown, because a part would look like the whole. */
	public const LIMIT = 50000;

	/** Statuses that can only be reached once the goods left the shop. */
	private const SENT = [
		ShipmentStatus::Dispatched,
		ShipmentStatus::InTransit,
		ShipmentStatus::OutForDelivery,
		ShipmentStatus::FailedAttempt,
		ShipmentStatus::ReturnedToStore,
		ShipmentStatus::Delivered,
	];

	/** Money is stored with more decimals than anyone pays. */
	private const TOLERANCE = 0.005;

	/** @param \Closure(): \DateTimeImmutable $clock Now, in the site's time zone. */
	public function __construct( private readonly DeliveryReportSource $source, private readonly \Closure $clock, private readonly int $limit = self::LIMIT ) {
	}

	public function now(): \DateTimeImmutable {
		return ( $this->clock )();
	}

	public function report( ReportPeriod $period ): DeliveryReport {
		$from   = $period->starts_utc();
		$until  = $period->ends_utc();
		$orders = $this->source->orders( $from, $until, $this->limit + 1 );

		if ( count( $orders ) > $this->limit ) {
			return new DeliveryReport( $period, true );
		}

		$report = new DeliveryReport( $period );

		if ( [] === $orders ) {
			return $report;
		}

		$refunds  = $this->refunds_by_order( $from, $until );
		$promises = [];
		$lines    = [];

		foreach ( $orders as $row ) {
			$id = (int) $row['id'];

			if ( isset( $lines[ $id ] ) || ! $this->counts( (string) $row['status'], $report ) ) {
				continue;
			}

			$money = new DeliveryMoney();
			$this->add_main_order( $money, $row, $refunds[ $id ] ?? [] );
			$lines[ $id ]    = new DeliveryReportLine( $id, (string) $period->day_of( (string) $row['created'] ), (string) $row['status'], (string) $row['currency'], $money );
			$promises[ $id ] = (string) ( $row['promise'] ?? '' );

			if ( in_array( FeeStatus::tryFrom( (string) ( $row['fee_status'] ?? '' ) ), [ FeeStatus::WaitingForOffer, FeeStatus::Offered ], true ) ) {
				++$report->fee_not_agreed;
				$report->orders_without_fee[] = $id;
			}
		}

		foreach ( $this->source->fee_orders( $from, $until ) as $row ) {
			$line = $lines[ (int) $row['main_id'] ] ?? null;

			if ( null !== $line ) {
				$this->add_fee_order( $line->money, $row, $refunds[ (int) $row['id'] ] ?? [] );
			}
		}

		$report->lines = array_values( $lines );
		$this->count_deliveries( $report, $lines, $promises, $this->source->deliveries( $from, $until ), $this->source->history( $from, $until ) );
		$this->count_choices( $report, $lines, $this->source->choices( $from, $until ) );

		foreach ( $lines as $line ) {
			$report->money[ $line->currency ] ??= new DeliveryMoney();
			$report->money[ $line->currency ]->add( $line->money );
		}
		ksort( $report->money );

		return $report;
	}

	private function counts( string $status, DeliveryReport $report ): bool {
		switch ( $status ) {
			case 'pending':
				++$report->waiting_for_payment;
				return false;
			case 'failed':
				++$report->payment_failed;
				return false;
			case 'cancelled':
				++$report->cancelled_orders;
				return false;
		}

		return true;
	}

	/** @return array<int, list<array<string, mixed>>> */
	private function refunds_by_order( string $from, string $until ): array {
		$found = [];

		foreach ( $this->source->refunds( $from, $until ) as $refund ) {
			$found[ (int) $refund['order_id'] ][] = $refund;
		}

		return $found;
	}

	/**
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $refunds
	 */
	private function add_main_order( DeliveryMoney $money, array $row, array $refunds ): void {
		if ( $this->add_money( $money, $row, $refunds ) ) {
			$money->charged     += (float) $row['shipping'];
			$money->charged_tax += (float) $row['shipping_tax'];
			++$money->paid_orders;
		}
	}

	/**
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $refunds
	 */
	private function add_fee_order( DeliveryMoney $money, array $row, array $refunds ): void {
		if ( in_array( (string) $row['status'], [ 'cancelled', 'failed', 'trash', 'auto-draft', 'checkout-draft', 'draft' ], true ) ) {
			return;
		}

		if ( $this->add_money( $money, $row, $refunds ) ) {
			$money->fees     += (float) $row['shipping'];
			$money->fees_tax += (float) $row['shipping_tax'];
		}
	}

	/**
	 * What was given back, or what is still to be paid. Returns whether the order is paid.
	 *
	 * @param array<string, mixed>       $row
	 * @param list<array<string, mixed>> $refunds
	 */
	private function add_money( DeliveryMoney $money, array $row, array $refunds ): bool {
		$charge   = (float) $row['shipping'];
		$tax      = (float) $row['shipping_tax'];
		$refunded = 0.0;
		$back     = 0.0;
		$back_tax = 0.0;
		$unclear  = 0.0;

		foreach ( $refunds as $refund ) {
			// WooCommerce stores the money of a refund as negative amounts.
			$amount    = abs( (float) $refund['total'] );
			$refunded += $amount;
			$back     += abs( (float) $refund['shipping'] );
			$back_tax += abs( (float) $refund['shipping_tax'] );
			$unclear  += 1 === (int) $refund['named'] ? 0.0 : $amount;
		}

		if ( (float) $row['total'] > 0 && $refunded >= (float) $row['total'] - self::TOLERANCE ) {
			// Everything was given back, so the delivery money was too, whether the refund says it or not.
			$back     = $charge;
			$back_tax = $tax;
			$unclear  = 0.0;
		}

		if ( 1 !== (int) $row['paid'] ) {
			$money->not_paid += max( 0.0, $charge + $tax - $back - $back_tax );

			return false;
		}

		$money->given_back      += $back;
		$money->given_back_tax  += $back_tax;
		$money->unclear_refunds += $charge > 0 ? $unclear : 0.0;

		return true;
	}

	/**
	 * @param array<int, DeliveryReportLine>             $lines
	 * @param array<int, string>                         $promises The frozen promise of each order, as stored.
	 * @param list<array<string, mixed>>                 $deliveries
	 * @param array<int, array{failed: int, sent: int, delivered_at: string|null}> $history
	 */
	private function count_deliveries( DeliveryReport $report, array $lines, array $promises, array $deliveries, array $history ): void {
		$today = $this->now()->format( 'Y-m-d' );

		foreach ( $deliveries as $row ) {
			$order = (int) $row['order_id'];
			$line  = $lines[ $order ] ?? null;

			if ( null === $line ) {
				continue;
			}

			$status    = ShipmentStatus::tryFrom( (string) $row['status'] );
			$delivered = ShipmentStatus::Delivered === $status;
			$promise   = PromiseOrderFreezeSnapshot::decode( $promises[ $order ] )['groups'][ (string) $row['delivery_group_id'] ] ?? null;
			$past      = $history[ (int) $row['id'] ] ?? [ 'failed' => 0, 'sent' => 0, 'delivered_at' => null ];
			// Versions before 1.0.0-m3.0-dev.8 stored the time of a delivery in the history only.
			$timing    = DeliveryTiming::of( $delivered, ShipmentStatus::Cancelled === $status, $promise?->to_date, $report->period->day_of( $row['delivered_at'] ?? $past['delivered_at'] ), $today );
			$failed    = $past['failed'] > 0;

			++$line->deliveries;
			++$report->timing[ $timing->value ];
			$line->late += $timing->is_late() ? 1 : 0;

			if ( DeliveryTiming::Overdue === $timing && ! in_array( $order, $report->overdue_orders, true ) ) {
				$report->overdue_orders[] = $order;
			}

			if ( $failed ) {
				++$line->failed;
				++$report->failed;
				$report->failed_then_delivered += $delivered ? 1 : 0;
			}

			// Goods can be delayed or cancelled before or after they left, so only the history can tell.
			if ( $failed || in_array( $status, self::SENT, true ) || ( $past['sent'] > 0 && in_array( $status, [ ShipmentStatus::Delayed, ShipmentStatus::Cancelled ], true ) ) ) {
				++$report->sent;
			}
		}
	}

	/**
	 * @param array<int, DeliveryReportLine>                     $lines
	 * @param array<int, array{delivery: bool, pickup: bool}> $choices
	 */
	private function count_choices( DeliveryReport $report, array $lines, array $choices ): void {
		foreach ( $lines as $id => $line ) {
			$delivery = $line->deliveries > 0 || ( $choices[ $id ]['delivery'] ?? false );
			$pickup   = $choices[ $id ]['pickup'] ?? false;

			$report->with_delivery += $delivery ? 1 : 0;
			$report->with_pickup   += $pickup ? 1 : 0;
			$report->with_neither  += $delivery || $pickup ? 0 : 1;

			if ( $delivery && 0 === $line->deliveries ) {
				++$report->without_shipment;
				$report->orders_without_shipment[] = $id;
			}
		}
	}
}
