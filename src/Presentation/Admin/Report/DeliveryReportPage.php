<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Report;

use CetechDeliveryEngine\Application\Report\DeliveryReport;
use CetechDeliveryEngine\Application\Report\DeliveryReportService;
use CetechDeliveryEngine\Domain\Report\ReportPeriod;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Support\Logger;

/** Delivery Engine → Delivery Report: orders, late and failed deliveries and delivery income of a period. */
final class DeliveryReportPage {

	public const SLUG = 'cetech-delivery-engine-report';

	/** The figures come from shipments, so they need the same right. */
	public const CAPABILITY = 'manage_shipments';

	/** WooCommerce's own right to see what the shop earns. */
	public const MONEY_CAPABILITY = 'view_woocommerce_reports';

	public const DOWNLOAD = 'cetech_de_delivery_report';

	public function __construct(
		private readonly DeliveryReportService $service,
		private readonly DeliveryReportFigures $figures,
		private readonly DeliveryReportSheet $sheet,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_post_' . self::DOWNLOAD, [ $this, 'download' ] );
	}

	public function add_menu(): void {
		if ( AdminPageAccess::current_user_is_restricted() ) {
			return;
		}
		$parent = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title  = __( 'Delivery Report', 'cetech-woocommerce-delivery-engine' );
		add_submenu_page( $parent, $title, $title, self::CAPABILITY, self::SLUG, [ $this, 'render' ] );
	}

	public function render(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice of a period.
		$chosen = $this->period_from( $_GET );
		$period = $chosen ?? ReportPeriod::this_month( $this->service->now() );
		$report = $this->read( $period );

		AdminPageLayout::open_page( 'cetech-de-report' );
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Delivery Report', 'cetech-woocommerce-delivery-engine' ),
			/* translators: 1: first day, 2: last day */
			sprintf( __( 'Orders placed from %1$s to %2$s', 'cetech-woocommerce-delivery-engine' ), self::date_label( $period->from ), self::date_label( $period->to ) )
		);

		if ( null === $chosen ) {
			AdminPageLayout::render_warning(
				__( 'That period can\'t be shown', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %d: number of days */
				sprintf( __( 'Choose a first day, and a last day that is not before it and at most %d days in all. This month is shown instead.', 'cetech-woocommerce-delivery-engine' ), ReportPeriod::MAX_DAYS )
			);
		}

		$this->render_period_form( $period );

		if ( null === $report ) {
			AdminPageLayout::render_warning( __( 'The report could not be made', 'cetech-woocommerce-delivery-engine' ), __( 'The shop\'s records could not be read. Try again. If it happens again, ask your administrator to look at the WooCommerce logs.', 'cetech-woocommerce-delivery-engine' ) );
		} elseif ( $report->too_many ) {
			AdminPageLayout::render_warning(
				__( 'Too many orders for one report', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %s: number of orders */
				sprintf( __( 'This period has more than %s orders. Choose a shorter one.', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( DeliveryReportService::LIMIT ) )
			);
		} elseif ( ! $report->has_orders() ) {
			AdminPageLayout::render_empty_state( DeliveryReportFigures::no_data(), __( 'No order was placed in this period.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->render_report( $report );
		}

		AdminPageLayout::close_page();
	}

	public function download(): void {
		AdminPageAccess::require_capability( self::CAPABILITY );
		check_admin_referer( self::DOWNLOAD );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified above.
		$period = $this->period_from( $_GET );
		$kind   = DeliveryReportSheet::ORDERS === ( $_GET['sheet'] ?? '' ) ? DeliveryReportSheet::ORDERS : DeliveryReportSheet::FIGURES;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$report = null === $period ? null : $this->read( $period );

		if ( null === $report || $report->too_many ) {
			wp_die( esc_html__( 'This report could not be made. Go back and choose another period.', 'cetech-woocommerce-delivery-engine' ) );
		}

		$text = $this->sheet->text( $kind, $report, self::may_see_money() );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( sprintf( 'Content-Disposition: attachment; filename="delivery-report-%s-%s-to-%s.csv"', $kind, $report->period->from, $report->period->to ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file, not HTML. Its cells are made safe in DeliveryReportSheet.
		echo $text;
		exit;
	}

	private function read( ReportPeriod $period ): ?DeliveryReport {
		try {
			return $this->service->report( $period );
		} catch ( \Throwable $error ) {
			$this->logger->error( 'The delivery report could not be made.', [ 'error' => $error->getMessage() ] );

			return null;
		}
	}

	private static function may_see_money(): bool {
		return current_user_can( self::MONEY_CAPABILITY );
	}

	private function render_period_form( ReportPeriod $period ): void {
		echo '<nav class="cetech-de-report-choices" aria-label="' . esc_attr__( 'Period', 'cetech-woocommerce-delivery-engine' ) . '">';
		foreach ( ReportPeriod::choices( $this->service->now() ) as $name => $choice ) {
			$label = match ( $name ) {
				'last_7_days' => __( 'Last 7 days', 'cetech-woocommerce-delivery-engine' ),
				'this_month'  => __( 'This month', 'cetech-woocommerce-delivery-engine' ),
				'last_month'  => __( 'Last month', 'cetech-woocommerce-delivery-engine' ),
				default       => __( 'This year', 'cetech-woocommerce-delivery-engine' ),
			};
			$shown = $choice->from === $period->from && $choice->to === $period->to;
			echo '<a class="button' . ( $shown ? ' button-primary' : '' ) . '" href="' . esc_url( self::url( $choice ) ) . '"' . ( $shown ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a> ';
		}
		echo '</nav>';

		echo '<form method="get" class="cetech-de-list-toolbar" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<label for="cetech-de-report-from">' . esc_html__( 'Orders placed from', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<input type="date" id="cetech-de-report-from" name="from" required value="' . esc_attr( $period->from ) . '" />';
		echo '<label for="cetech-de-report-to">' . esc_html__( 'Orders placed until', 'cetech-woocommerce-delivery-engine' ) . '</label>';
		echo '<input type="date" id="cetech-de-report-to" name="to" required value="' . esc_attr( $period->to ) . '" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Show', 'cetech-woocommerce-delivery-engine' ) . '</button>';
		echo '</form>';
	}

	private function render_report( DeliveryReport $report ): void {
		$money    = self::may_see_money();
		$sections = [
			[ __( 'Orders', 'cetech-woocommerce-delivery-engine' ), $this->figures->orders( $report ) ],
			[ __( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ), $this->figures->late( $report ) ],
			[ __( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ), $this->figures->failed( $report ) ],
		];

		if ( $money ) {
			$waiting = $this->figures->fees_waiting( $report );
			foreach ( array_keys( $report->money ) as $currency ) {
				$title      = count( $report->money ) > 1
					/* translators: %s: currency code, such as GHS */
					? sprintf( __( 'Delivery income in %s', 'cetech-woocommerce-delivery-engine' ), (string) $currency )
					: __( 'Delivery income', 'cetech-woocommerce-delivery-engine' );
				$sections[] = [ $title, $this->figures->income( $report, (string) $currency ) ];
			}
			if ( null !== $waiting ) {
				$sections[ count( $sections ) - 1 ][1][] = $waiting;
			}
		}

		$stats = [];
		foreach ( $sections as [ $title, $figures ] ) {
			$stats[] = [ 'label' => $title, 'value' => $figures[0]->shown, 'empty' => '' === $figures[0]->plain ];
		}
		AdminPageLayout::render_summary_stats( $stats );

		echo '<p>' . esc_html__( 'Everything here is about the orders placed in this period, also what happened to them later. So the figures of a past period can still change. Days are days in the shop\'s time zone.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		echo '<p class="cetech-de-report-downloads">';
		foreach ( [
			DeliveryReportSheet::FIGURES => __( 'Download these figures', 'cetech-woocommerce-delivery-engine' ),
			DeliveryReportSheet::ORDERS  => __( 'Download the orders behind them', 'cetech-woocommerce-delivery-engine' ),
		] as $kind => $label ) {
			echo '<a class="button" href="' . esc_url( self::download_url( $report->period, $kind ) ) . '">' . esc_html( $label ) . '</a> ';
		}
		echo '<span class="description">' . esc_html__( 'Spreadsheet files (CSV) for Excel or Google Sheets. The second has one row for each order, without customer names, to check the figures with.', 'cetech-woocommerce-delivery-engine' ) . '</span></p>';

		foreach ( $sections as [ $title, $figures ] ) {
			$this->render_section( $title, $figures );
		}

		if ( ! $money ) {
			echo '<p class="description">' . esc_html__( 'Delivery income is only shown to people who may see WooCommerce reports.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
	}

	/** @param list<ReportFigure> $figures */
	private function render_section( string $title, array $figures ): void {
		echo '<table class="widefat striped cetech-de-report-table"><caption>' . esc_html( $title ) . '</caption><thead><tr>';
		foreach ( [ __( 'What', 'cetech-woocommerce-delivery-engine' ), __( 'Figure', 'cetech-woocommerce-delivery-engine' ), __( 'How it is counted', 'cetech-woocommerce-delivery-engine' ) ] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $figures as $figure ) {
			echo '<tr' . ( $figure->main ? ' class="is-main"' : '' ) . '><th scope="row">' . esc_html( $figure->label ) . '</th><td>' . esc_html( $figure->shown ) . '</td><td>' . esc_html( $figure->counted ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * This month without a choice; null for a period that can't be shown.
	 *
	 * @param array<mixed> $request
	 */
	private function period_from( array $request ): ?ReportPeriod {
		$now = $this->service->now();

		if ( ! isset( $request['from'] ) && ! isset( $request['to'] ) ) {
			return ReportPeriod::this_month( $now );
		}

		$from = $request['from'] ?? '';
		$to   = $request['to'] ?? '';

		return is_string( $from ) && is_string( $to ) ? ReportPeriod::between( $from, $to, $now->getTimezone() ) : null;
	}

	private static function url( ReportPeriod $period ): string {
		return add_query_arg( [ 'page' => self::SLUG, 'from' => $period->from, 'to' => $period->to ], admin_url( 'admin.php' ) );
	}

	private static function download_url( ReportPeriod $period, string $kind ): string {
		return wp_nonce_url( add_query_arg( [ 'action' => self::DOWNLOAD, 'sheet' => $kind, 'from' => $period->from, 'to' => $period->to ], admin_url( 'admin-post.php' ) ), self::DOWNLOAD );
	}

	private static function date_label( string $day ): string {
		$noon = new \DateTimeImmutable( $day . ' 12:00:00', new \DateTimeZone( 'UTC' ) );

		return (string) wp_date( (string) get_option( 'date_format', 'Y-m-d' ), $noon->getTimestamp(), new \DateTimeZone( 'UTC' ) );
	}
}
