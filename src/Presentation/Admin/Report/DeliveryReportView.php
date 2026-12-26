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

	/** Below this many deliveries one more or less changes the percentage too much to call a period better or worse. */
	private const ENOUGH_TO_COMPARE = 10;

	private const ORDERS_SHOWN = 10;

	public function __construct( private readonly DeliveryReportFigures $figures ) {
	}

	public function render( DeliveryReport $report, bool $with_money, ?DeliveryReport $before = null ): void {
		$points = $this->open_points( $report, $with_money );
		$this->verdict( $report, $before, count( $points ) );
		echo '<div class="cetech-de-report-cards">';
		$this->orders_card( $report, $before );
		$this->share_card(
			__( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ),
			$report->late(),
			$report->judged(),
			__( 'Every delivery that was due came on time.', 'cetech-woocommerce-delivery-engine' ),
			__( 'No delivery with a promised day was due yet.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: number of deliveries */
			sprintf( __( '%s on time', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->timing( DeliveryTiming::OnTime ) ) ),
			self::share_before( $before?->late(), $before?->judged() )
		);
		$this->share_card(
			__( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ),
			$report->failed,
			$report->sent,
			__( 'No failed attempt was recorded.', 'cetech-woocommerce-delivery-engine' ),
			__( 'No delivery has left the shop yet.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: number of deliveries */
			sprintf( __( '%s delivered at a later attempt', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->failed_then_delivered ) ),
			self::share_before( $before?->failed, $before?->sent )
		);
		if ( $with_money ) {
			$this->income_card( $report, $before );
		}
		echo '</div>';
		if ( null !== $before ) {
			/* translators: 1: first day, 2: last day */
			echo '<p class="cetech-de-report-before">' . esc_html( sprintf( __( 'Period before: orders placed from %1$s to %2$s.', 'cetech-woocommerce-delivery-engine' ), DeliveryReportFigures::day( $before->period->from ), DeliveryReportFigures::day( $before->period->to ) ) ) . '</p>';
		}

		$this->show_points( $points );
		$this->details( $report, $with_money );
	}

	/** How it went, in words, before any figure. */
	private function verdict( DeliveryReport $report, ?DeliveryReport $before, int $open ): void {
		$late = $report->late();
		$all  = $report->judged();
		$tone = 0 === $all || ( $late > 0 && 2 * $late < $all ) ? '' : ( 0 === $late ? ' is-good' : ' is-bad' );
		$text = match ( true ) {
			0 === $all        => __( 'It is not known yet whether these deliveries were on time.', 'cetech-woocommerce-delivery-engine' ),
			0 === $late       => __( 'Every delivery that was due came on time.', 'cetech-woocommerce-delivery-engine' ),
			$late === $all    => __( 'Every delivery that was due was late.', 'cetech-woocommerce-delivery-engine' ),
			2 * $late > $all  => __( 'More than half of the deliveries were late.', 'cetech-woocommerce-delivery-engine' ),
			2 * $late === $all => __( 'Half of the deliveries were late.', 'cetech-woocommerce-delivery-engine' ),
			default           => __( 'Most deliveries came on time.', 'cetech-woocommerce-delivery-engine' ),
		};

		echo '<section class="cetech-de-report-verdict' . esc_attr( $tone ) . '"><h2>' . esc_html( $text ) . '</h2><p>';
		if ( null !== $before && min( $all, $before->judged() ) >= self::ENOUGH_TO_COMPARE ) {
			$change = 100 * $late / $all - 100 * $before->late() / $before->judged();
			echo esc_html(
				match ( true ) {
					$change <= -5 => __( 'That is better than the period before.', 'cetech-woocommerce-delivery-engine' ),
					$change >= 5  => __( 'That is worse than the period before.', 'cetech-woocommerce-delivery-engine' ),
					default       => __( 'That is about the same as the period before.', 'cetech-woocommerce-delivery-engine' ),
				}
			) . ' ';
		}
		echo esc_html(
			0 === $open
				? __( 'Nothing in this report is waiting for you.', 'cetech-woocommerce-delivery-engine' )
				/* translators: %s: number of points listed below */
				: sprintf( _n( '%s point below is worth a look.', '%s points below are worth a look.', $open, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $open ) )
		) . '</p></section>';
	}

	private function orders_card( DeliveryReport $report, ?DeliveryReport $before ): void {
		$this->open_card( __( 'Orders', 'cetech-woocommerce-delivery-engine' ) );
		echo '<p class="cetech-de-report-value">' . esc_html( number_format_i18n( $report->orders() ) ) . '</p>';
		/* translators: %s: number of orders */
		$this->note( sprintf( __( '%s with a delivery', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->with_delivery ) ) );
		/* translators: %s: number of orders */
		$this->note( sprintf( __( '%s with a pickup', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->with_pickup ) ) );
		if ( $report->with_neither > 0 ) {
			/* translators: %s: number of orders */
			$this->note( sprintf( __( '%s without a delivery or a pickup', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->with_neither ) ) );
		}
		$this->before( null === $before ? null : number_format_i18n( $before->orders() ) );
		echo '</section>';
	}

	/** Something that went wrong, out of all that could: the less, the better. */
	private function share_card( string $title, int $wrong, int $all, string $none_wrong, string $nothing_known, string $rest, ?string $before ): void {
		$this->open_card( $title );

		if ( $all < 1 ) {
			echo '<p class="cetech-de-report-value is-unknown">' . esc_html( DeliveryReportFigures::no_data() ) . '</p>';
			$this->note( $nothing_known );
			$this->before( $before );
			echo '</section>';
			return;
		}

		$percentage = 100 * $wrong / $all;
		echo '<p class="cetech-de-report-value">' . esc_html( number_format_i18n( $wrong ) ) . ' <small>';
		echo esc_html( self::out_of( $wrong, $all ) ) . '</small></p>';
		// The words beside it say the same.
		echo '<span class="cetech-de-report-bar" aria-hidden="true"><span style="width:' . esc_attr( number_format( $percentage, 2, '.', '' ) ) . '%"></span></span>';
		$this->note( 0 === $wrong ? $none_wrong : $rest );
		$this->before( $before );
		echo '</section>';
	}

	private static function out_of( int $wrong, int $all ): string {
		/* translators: 1: number of all deliveries that were counted, 2: percentage */
		return sprintf( __( 'of %1$s (%2$s%%)', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $all ), number_format_i18n( 100 * $wrong / $all, 0 ) );
	}

	private static function share_before( ?int $wrong, ?int $all ): ?string {
		if ( null === $wrong || null === $all ) {
			return null;
		}

		return $all < 1 ? DeliveryReportFigures::no_data() : number_format_i18n( $wrong ) . ' ' . self::out_of( $wrong, $all );
	}

	private function income_card( DeliveryReport $report, ?DeliveryReport $before ): void {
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
		if ( null !== $before ) {
			$shown = [];
			foreach ( array_keys( $before->money ) as $currency ) {
				$income = $this->figures->income( $before, (string) $currency )[0];
				if ( '' !== $income->plain ) {
					$shown[] = $income->shown;
				}
			}
			$this->before( [] === $shown ? DeliveryReportFigures::no_data() : implode( ' · ', $shown ) );
		}
		echo '</section>';
	}

	/**
	 * What someone can still do about this period.
	 *
	 * @return list<array{0: string, 1: string, 2: list<int>, 3: \Closure(\WC_Order): string, 4: string}> Title, text, orders, where an order opens, and a page for more orders than are shown.
	 */
	private function open_points( DeliveryReport $report, bool $with_money ): array {
		$work   = static fn ( \WC_Order $order ): string => add_query_arg( 's', rawurlencode( (string) $order->get_order_number() ), DeliveryWorkPage::url() );
		$points = [];
		$late   = $report->timing( DeliveryTiming::Overdue );

		if ( $late > 0 ) {
			$points[] = [
				/* translators: %s: number of deliveries */
				sprintf( _n( '%s delivery is past its promised day', '%s deliveries are past their promised day', $late, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $late ) ),
				__( 'If the goods did arrive, mark the delivery as delivered.', 'cetech-woocommerce-delivery-engine' ),
				$report->overdue_orders,
				$work,
				DeliveryWorkPage::url(),
			];
		}
		if ( $report->without_shipment > 0 ) {
			$points[] = [
				/* translators: %s: number of orders */
				sprintf( _n( '%s order has no delivery record', '%s orders have no delivery record', $report->without_shipment, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->without_shipment ) ),
				__( 'Without a record, late or failed can\'t be counted. New cash on delivery orders are normal here until staff check them.', 'cetech-woocommerce-delivery-engine' ),
				$report->orders_without_shipment,
				$work,
				DeliveryWorkPage::url(),
			];
		}
		if ( $report->fee_not_agreed > 0 ) {
			$points[] = [
				/* translators: %s: number of orders */
				sprintf( _n( '%s order waits for its delivery fee to be agreed', '%s orders wait for their delivery fee to be agreed', $report->fee_not_agreed, 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $report->fee_not_agreed ) ),
				__( 'The fee is not in the delivery income yet.', 'cetech-woocommerce-delivery-engine' ),
				$report->orders_without_fee,
				static fn ( \WC_Order $order ): string => DeliveryFeesPage::order_url( $order->get_id() ),
				AdminPageRenderer::list_url( DeliveryFeesPage::SLUG ),
			];
		}
		foreach ( $with_money ? $report->money : [] as $currency => $money ) {
			if ( $money->unclear_refunds > 0 ) {
				$orders = [];
				foreach ( $report->lines as $line ) {
					if ( $line->currency === (string) $currency && $line->money->unclear_refunds > 0 ) {
						$orders[] = $line->order_id;
					}
				}
				$points[] = [
					/* translators: %s: amount of money */
					sprintf( __( '%s was refunded without saying what for', 'cetech-woocommerce-delivery-engine' ), DeliveryReportFigures::shown_amount( $money->unclear_refunds, (string) $currency ) ),
					__( 'It may hold delivery money, so the real delivery income can be lower.', 'cetech-woocommerce-delivery-engine' ),
					$orders,
					static fn ( \WC_Order $order ): string => current_user_can( 'edit_shop_orders' ) ? (string) $order->get_edit_order_url() : '',
					'',
				];
			}
		}

		return $points;
	}

	/** @param list<array{0: string, 1: string, 2: list<int>, 3: \Closure(\WC_Order): string, 4: string}> $points Nothing is shown when there is nothing to do. */
	private function show_points( array $points ): void {
		if ( [] === $points ) {
			return;
		}

		echo '<section class="cetech-de-report-panel"><h2>' . esc_html__( 'Worth a look', 'cetech-woocommerce-delivery-engine' ) . '</h2><ul class="cetech-de-report-points">';
		foreach ( $points as [ $title, $text, $orders, $url, $more_url ] ) {
			echo '<li><div><strong>' . esc_html( $title ) . '</strong><span>' . esc_html( $text ) . '</span></div><p class="cetech-de-report-orders">';
			foreach ( array_slice( $orders, 0, self::ORDERS_SHOWN ) as $id ) {
				$order = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
				/* translators: %s: order number */
				$label = sprintf( __( 'Order %s', 'cetech-woocommerce-delivery-engine' ), $order instanceof \WC_Order ? $order->get_order_number() : (string) $id );
				$link  = $order instanceof \WC_Order ? $url( $order ) : '';
				echo '' === $link ? '<span>' . esc_html( $label ) . '</span> ' : '<a class="button" href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a> ';
			}
			$more = count( $orders ) - self::ORDERS_SHOWN;
			if ( $more > 0 ) {
				/* translators: %s: number of orders that are not listed */
				$label = sprintf( __( 'and %s more', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( $more ) );
				echo '' === $more_url ? '<span>' . esc_html( $label ) . '</span>' : '<a href="' . esc_url( $more_url ) . '">' . esc_html( $label ) . '</a>';
			}
			echo '</p></li>';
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

	private function before( ?string $figure ): void {
		if ( null !== $figure ) {
			/* translators: %s: the same figure for the period before */
			echo '<p class="cetech-de-report-note is-before">' . esc_html( sprintf( __( 'Period before: %s', 'cetech-woocommerce-delivery-engine' ), $figure ) ) . '</p>';
		}
	}

	private function note( string $text ): void {
		echo '<p class="cetech-de-report-note">' . esc_html( $text ) . '</p>';
	}
}
