<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Report;

use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Domain\Report\DeliveryTiming;
use CetechDeliveryEngine\Presentation\Admin\AdminPageRenderer;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkPage;
use CetechDeliveryEngine\Presentation\Admin\FeeAfterOrder\DeliveryFeesPage;

/**
 * The report on the screen, in the order people ask: how did it go, what needs me, and only then
 * every figure with how it is counted, closed until someone opens it.
 */
final class DeliveryReportView {

	public function __construct( private readonly DeliveryReportFigures $figures ) {
	}

	public function render( DeliveryReport $report, bool $with_money ): void {
		echo '<div class="cetech-de-report-cards">';
		$this->orders_card( $report );
		$this->share_card(
			__( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ),
			$report->late(),
			$report->judged(),
			__( 'Every delivery that was due came on time.', 'cetech-woocommerce-delivery-engine' ),
			__( 'No delivery with a promised day was due yet.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: number of deliveries */
			sprintf( __( '%s on time', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->timing( DeliveryTiming::OnTime ) ) )
		);
		$this->share_card(
			__( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ),
			$report->failed,
			$report->sent,
			__( 'No failed attempt was recorded.', 'cetech-woocommerce-delivery-engine' ),
			__( 'No delivery has left the shop yet.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: number of deliveries */
			sprintf( __( '%s delivered at a later attempt', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->failed_then_delivered ) )
		);
		if ( $with_money ) {
			$this->income_card( $report );
		}
		echo '</div>';

		$this->open_points( $report, $with_money );
		$this->details( $report, $with_money );
	}

	private function orders_card( DeliveryReport $report ): void {
		$this->open_card( __( 'Orders', 'cetech-woocommerce-delivery-engine' ) );
		echo '<p class="cetech-de-report-value">' . esc_html( number_format_i18n( $report->orders() ) ) . '</p>';
		/* translators: %s: number of orders */
		$this->note( sprintf( __( '%s with a delivery', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->with_delivery ) ) );
		/* translators: %s: number of orders */
		$this->note( sprintf( __( '%s with a pickup', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->with_pickup ) ) );
		echo '</section>';
	}

	/** Something that went wrong, out of all that could: the less, the better. */
	private function share_card( string $title, int $wrong, int $all, string $none_wrong, string $nothing_known, string $rest ): void {
		$this->open_card( $title );

		if ( $all < 1 ) {
			echo '<p class="cetech-de-report-value is-unknown">' . esc_html( DeliveryReportFigures::no_data() ) . '</p>';
			$this->note( $nothing_known );
			echo '</section>';
			return;
		}

		$percentage = 100 * $wrong / $all;
		echo '<p class="cetech-de-report-value">' . esc_html( number_format_i18n( $wrong ) ) . ' <small>';
		/* translators: 1: number of all deliveries that were counted, 2: percentage */
		echo esc_html( sprintf( __( 'of %1$s (%2$s%%)', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $all ), number_format_i18n( $percentage, 0 ) ) ) . '</small></p>';
		// The words beside it say the same.
		echo '<span class="cetech-de-report-bar" aria-hidden="true"><span style="width:' . esc_attr( number_format( $percentage, 2, '.', '' ) ) . '%"></span></span>';
		$this->note( 0 === $wrong ? $none_wrong : $rest );
		echo '</section>';
	}

	private function income_card( DeliveryReport $report ): void {
		$this->open_card( __( 'Delivery income', 'cetech-woocommerce-delivery-engine' ) );
		$known  = false;
		$unpaid = [];

		foreach ( $report->money as $currency => $money ) {
			$income = $this->figures->income( $report, (string) $currency )[0];
			if ( '' !== $income->plain ) {
				$known = true;
				echo '<p class="cetech-de-report-value">' . esc_html( $income->shown ) . '</p>';
			}
			if ( $money->not_paid > 0 ) {
				$unpaid[] = DeliveryReportFigures::shown_amount( $money->not_paid, (string) $currency );
			}
		}

		if ( ! $known ) {
			echo '<p class="cetech-de-report-value is-unknown">' . esc_html( DeliveryReportFigures::no_data() ) . '</p>';
			$this->note( __( 'No payment is recorded yet.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->note( __( 'Paid by customers, without tax, after refunds', 'cetech-woocommerce-delivery-engine' ) );
		}
		if ( [] !== $unpaid ) {
			/* translators: %s: one or more amounts of money */
			$this->note( sprintf( __( '%s not paid yet', 'cetech-woocommerce-delivery-engine' ), implode( ' + ', $unpaid ) ) );
		}
		echo '</section>';
	}

	/** What someone can still do about this period. Nothing is shown when there is nothing to do. */
	private function open_points( DeliveryReport $report, bool $with_money ): void {
		$work   = [ __( 'Open Delivery Work', 'cetech-woocommerce-delivery-engine' ), DeliveryWorkPage::url() ];
		$points = [];
		$late   = $report->timing( DeliveryTiming::Overdue );

		if ( $late > 0 ) {
			$points[] = [
				/* translators: %s: number of deliveries */
				sprintf( _n( '%s delivery is past its promised day', '%s deliveries are past their promised day', $late, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $late ) ),
				__( 'If the goods did arrive, mark the delivery as delivered.', 'cetech-woocommerce-delivery-engine' ),
				$work,
			];
		}
		if ( $report->without_shipment > 0 ) {
			$points[] = [
				/* translators: %s: number of orders */
				sprintf( _n( '%s order has no delivery record', '%s orders have no delivery record', $report->without_shipment, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->without_shipment ) ),
				__( 'Without a record, late or failed can\'t be counted. New cash on delivery orders are normal here until staff check them.', 'cetech-woocommerce-delivery-engine' ),
				$work,
			];
		}
		if ( $report->fee_not_agreed > 0 ) {
			$points[] = [
				/* translators: %s: number of orders */
				sprintf( _n( '%s order waits for its delivery fee to be agreed', '%s orders wait for their delivery fee to be agreed', $report->fee_not_agreed, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->fee_not_agreed ) ),
				__( 'The fee is not in the delivery income yet.', 'cetech-woocommerce-delivery-engine' ),
				[ __( 'Open Delivery Fees', 'cetech-woocommerce-delivery-engine' ), AdminPageRenderer::list_url( DeliveryFeesPage::SLUG ) ],
			];
		}
		foreach ( $with_money ? $report->money : [] as $currency => $money ) {
			if ( $money->unclear_refunds > 0 ) {
				$points[] = [
					/* translators: %s: amount of money */
					sprintf( __( '%s was refunded without saying what for', 'cetech-woocommerce-delivery-engine' ), DeliveryReportFigures::shown_amount( $money->unclear_refunds, (string) $currency ) ),
					__( 'It may hold delivery money, so the real delivery income can be lower.', 'cetech-woocommerce-delivery-engine' ),
					null,
				];
			}
		}

		if ( [] === $points ) {
			return;
		}

		echo '<section class="cetech-de-report-panel"><h2>' . esc_html__( 'Worth a look', 'cetech-woocommerce-delivery-engine' ) . '</h2><ul class="cetech-de-report-points">';
		foreach ( $points as [ $title, $text, $link ] ) {
			echo '<li><div><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></div>';
			if ( null !== $link ) {
				echo '<a class="button" href="' . esc_url( $link[1] ) . '">' . esc_html( $link[0] ) . '</a>';
			}
			echo '</li>';
		}
		echo '</ul></section>';
	}

	private function details( DeliveryReport $report, bool $with_money ): void {
		echo '<section class="cetech-de-report-panel"><h2>' . esc_html__( 'All figures and how they are counted', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Everything here is about the orders placed in this period, also what happened to them later. So the figures of a past period can still change. Days are days in the shop\'s time zone.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		foreach ( [
			[ __( 'Orders', 'cetech-woocommerce-delivery-engine' ), $this->figures->orders( $report ) ],
			[ __( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ), $this->figures->late( $report ) ],
			[ __( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ), $this->figures->failed( $report ) ],
		] as [ $title, $figures ] ) {
			$this->detail( $title, [ '' => $figures ] );
		}

		if ( $with_money && [] !== $report->money ) {
			$columns = [];
			foreach ( array_keys( $report->money ) as $currency ) {
				$columns[ (string) $currency ] = $this->figures->income( $report, (string) $currency );
			}
			$this->detail( __( 'Delivery income', 'cetech-woocommerce-delivery-engine' ), $columns );
		} elseif ( ! $with_money ) {
			echo '<p class="description">' . esc_html__( 'Delivery income is only shown to people who may see WooCommerce reports.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</section>';
	}

	/** @param array<string, list<ReportFigure>> $columns The same figures once, or once for each currency side by side. */
	private function detail( string $title, array $columns ): void {
		$rows     = [];
		$headline = [];

		foreach ( $columns as $column => $figures ) {
			$headline[] = $figures[0]->shown;
			foreach ( $figures as $figure ) {
				$rows[ $figure->label ]['counted']       ??= $figure->counted;
				$rows[ $figure->label ]['shown'][ $column ] = $figure->shown;
			}
		}

		echo '<details class="cetech-de-report-detail"><summary><span>' . esc_html( $title ) . '</span> <strong>' . esc_html( implode( ' · ', array_unique( $headline ) ) ) . '</strong></summary>';
		echo '<table><caption class="screen-reader-text">' . esc_html( $title ) . '</caption><thead' . ( count( $columns ) > 1 ? '' : ' class="screen-reader-text"' ) . '><tr><th scope="col">' . esc_html__( 'What', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		foreach ( array_keys( $columns ) as $column ) {
			echo '<th scope="col">' . esc_html( '' === $column ? __( 'Figure', 'cetech-woocommerce-delivery-engine' ) : (string) $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $label => $row ) {
			echo '<tr><th scope="row">' . esc_html( (string) $label ) . '<span>' . esc_html( $row['counted'] ) . '</span></th>';
			foreach ( array_keys( $columns ) as $column ) {
				echo '<td>' . esc_html( $row['shown'][ $column ] ?? '–' ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table></details>';
	}

	private function open_card( string $title ): void {
		echo '<section class="cetech-de-report-card"><h2>' . esc_html( $title ) . '</h2>';
	}

	private function note( string $text ): void {
		echo '<p class="cetech-de-report-note">' . esc_html( $text ) . '</p>';
	}
}
