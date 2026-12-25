<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Report;

use CetechDeliveryEngine\Application\Bulk\ImportExport\CatalogCsvMapper;
use CetechDeliveryEngine\Application\Report\DeliveryReport;

/** The report as a spreadsheet file (CSV): the figures, or one row for each order to check them with. */
final class DeliveryReportSheet {

	public const FIGURES = 'figures';
	public const ORDERS  = 'orders';

	public function __construct( private readonly DeliveryReportFigures $figures ) {
	}

	/** @param bool $with_money Whether the person may see money. */
	public function text( string $kind, DeliveryReport $report, bool $with_money ): string {
		$rows   = self::ORDERS === $kind ? $this->order_rows( $report, $with_money ) : $this->figure_rows( $report, $with_money );
		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			throw new \RuntimeException( 'No room for the delivery report file.' );
		}

		foreach ( $rows as $row ) {
			// Numbers stay numbers: only a text can be mistaken for a formula.
			fputcsv( $handle, array_map( static fn ( string|int $cell ): string => is_numeric( $cell ) ? (string) $cell : CatalogCsvMapper::escape_csv_value( (string) $cell ), $row ), ',', '"', '' );
		}

		rewind( $handle );
		$text = (string) stream_get_contents( $handle );
		fclose( $handle );

		// Excel reads accents and currency signs wrongly without this mark.
		return "\xEF\xBB\xBF" . $text;
	}

	/** @return list<list<string|int>> */
	private function figure_rows( DeliveryReport $report, bool $with_money ): array {
		$rows = [
			[ __( 'Orders placed from', 'cetech-woocommerce-delivery-engine' ), $report->period->from ],
			[ __( 'Orders placed until', 'cetech-woocommerce-delivery-engine' ), $report->period->to ],
			[],
			[
				__( 'What', 'cetech-woocommerce-delivery-engine' ),
				__( 'Figure', 'cetech-woocommerce-delivery-engine' ),
				__( 'Counted out of', 'cetech-woocommerce-delivery-engine' ),
				__( 'Currency', 'cetech-woocommerce-delivery-engine' ),
				__( 'How it is counted', 'cetech-woocommerce-delivery-engine' ),
			],
		];
		$add  = static function ( array $figures, string $out_of = '', string $currency = '' ) use ( &$rows ): void {
			foreach ( $figures as $figure ) {
				$known  = '' !== $figure->plain;
				$rows[] = [ $figure->label, $known ? $figure->plain : $figure->shown, $known && $figure->main ? $out_of : '', $currency, $figure->counted ];
			}
		};

		$add( $this->figures->orders( $report ) );
		$add( $this->figures->late( $report ), (string) $report->judged() );
		$add( $this->figures->failed( $report ), (string) $report->sent );

		if ( $with_money ) {
			foreach ( array_keys( $report->money ) as $currency ) {
				$add( $this->figures->income( $report, (string) $currency ), '', (string) $currency );
			}
			$waiting = $this->figures->fees_waiting( $report );
			$add( null === $waiting ? [] : [ $waiting ] );
		}

		return $rows;
	}

	/** @return list<list<string|int>> */
	private function order_rows( DeliveryReport $report, bool $with_money ): array {
		$head = [
			__( 'Order ID', 'cetech-woocommerce-delivery-engine' ),
			__( 'Placed on', 'cetech-woocommerce-delivery-engine' ),
			__( 'Order status', 'cetech-woocommerce-delivery-engine' ),
			__( 'Deliveries', 'cetech-woocommerce-delivery-engine' ),
			__( 'Late deliveries', 'cetech-woocommerce-delivery-engine' ),
			__( 'Failed deliveries', 'cetech-woocommerce-delivery-engine' ),
		];

		if ( $with_money ) {
			array_push(
				$head,
				__( 'Currency', 'cetech-woocommerce-delivery-engine' ),
				__( 'Charged at checkout', 'cetech-woocommerce-delivery-engine' ),
				__( 'Fees agreed after the order', 'cetech-woocommerce-delivery-engine' ),
				__( 'Given back', 'cetech-woocommerce-delivery-engine' ),
				__( 'Delivery income', 'cetech-woocommerce-delivery-engine' ),
				__( 'Tax on delivery', 'cetech-woocommerce-delivery-engine' ),
				__( 'Refunds that do not say what for', 'cetech-woocommerce-delivery-engine' ),
				__( 'Not paid yet', 'cetech-woocommerce-delivery-engine' )
			);
		}

		$rows = [ $head ];

		foreach ( $report->lines as $line ) {
			$row = [ $line->order_id, $line->placed_on, wc_get_order_status_name( $line->status ), $line->deliveries, $line->late, $line->failed ];

			if ( $with_money ) {
				$money = $line->money;
				$row[] = $line->currency;
				foreach ( [ $money->charged, $money->fees, $money->given_back, $money->income(), $money->income_tax(), $money->unclear_refunds, $money->not_paid ] as $amount ) {
					$row[] = DeliveryReportFigures::plain_amount( $amount );
				}
			}

			$rows[] = $row;
		}

		return $rows;
	}
}
