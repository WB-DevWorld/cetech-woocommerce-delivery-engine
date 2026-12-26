<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Bulk\BulkStaleJobQuery;
use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionCountQuery;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionCatalogListing;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionQuery;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionSnapshotService;
use CetechDeliveryEngine\Application\Configuration\OperationalState;
use CetechDeliveryEngine\Application\Configuration\OperationalStateService;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationIssueQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\ShipmentEventSource;

/**
 * Products whose effective delivery configuration is incomplete, paid-order
 * shipment creation failures, Cash on Delivery orders awaiting shipment
 * creation, operational shipment review items, and refused checkouts.
 */
final class NeedsAttentionPage {

	public const SLUG = 'cetech-delivery-engine-needs-attention';

	public const ACTION_RETRY_SHIPMENT = 'cetech_de_retry_shipment_creation';

	private const CATALOG_ROWS = 200;

	private readonly CheckoutRefusalSection $refusals;

	public function __construct(
		private readonly NeedsAttentionQuery $query,
		private readonly AdminActionHandler $action_handler,
		private readonly OperationalStateService $operational_state,
		private readonly ShipmentCreationIssueQuery $shipment_issues,
		private readonly ShipmentService $shipment_service,
		private readonly FeatureFlags $flags,
		private readonly ShipmentOperationsIssueQuery $operations_issues,
		private readonly NeedsAttentionCountQuery $attention_count,
		private readonly ?CodAwaitingShipmentQuery $cod_actions = null,
		private readonly ?BulkStaleJobQuery $bulk_stale = null,
		private readonly ?NeedsAttentionSnapshotService $attention_snapshot = null,
		CheckoutRefusalAlerts $refusals = new CheckoutRefusalAlerts()
	) {
		$this->refusals = new CheckoutRefusalSection( $refusals, $action_handler );
	}

	public function handle_actions(): void {
		$this->refusals->handle_action();

		if ( ! $this->action_handler->verify_post(
			self::ACTION_RETRY_SHIPMENT,
			self::ACTION_RETRY_SHIPMENT,
			'manage_shipments',
			self::SLUG
		) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$order_id = isset( $_POST['order_id'] ) ? absint( wp_unslash( (string) $_POST['order_id'] ) ) : 0;
		$order    = ( $order_id > 0 && function_exists( 'wc_get_order' ) ) ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof \WC_Order ) {
			$this->action_handler->notices()->flash_error(
				__( 'That order could not be found, so shipment creation was not retried.', 'cetech-woocommerce-delivery-engine' )
			);
			$this->action_handler->redirect( self::SLUG );
		}

		$result = $this->shipment_service->create_for_paid_order( $order, ShipmentEventSource::Retry );

		if ( $result->is_success() ) {
			$this->action_handler->notices()->flash_success(
				__( 'Delivery shipments were created or confirmed for that paid order.', 'cetech-woocommerce-delivery-engine' )
			);
		} else {
			$this->action_handler->notices()->flash_error(
				__( 'Delivery shipments could still not be created for that paid order. The order and payment were left unchanged.', 'cetech-woocommerce-delivery-engine' )
			);
		}

		$this->action_handler->redirect( self::SLUG );
	}

	public function render(): void {
		$can_catalog_attention  = $this->can_see_catalog_attention();
		$can_shipment_attention = $this->can_see_shipment_attention();

		if (
			AdminPageAccess::current_user_is_restricted()
			|| ( ! $can_catalog_attention && ! $can_shipment_attention )
		) {
			AdminPageAccess::require_capability( 'manage_product_delivery_rules' );
		}

		$this->action_handler->notices()->render_notices();

		$listing    = $can_catalog_attention ? $this->catalog_listing() : null;
		$items      = null !== $listing ? $listing->items : [];
		$bulk       = $can_catalog_attention ? $this->bulk_stale_items() : [];
		$shipments  = $can_shipment_attention ? $this->shipment_issues->list( 50 ) : [];
		$operations = $can_shipment_attention ? $this->operations_issues->list( 50 ) : [];
		$cod        = $can_shipment_attention ? $this->cod_action_items() : [];
		$op         = $this->operational_state->current();

		AdminPageLayout::open_page();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Needs Attention', 'cetech-woocommerce-delivery-engine' ),
			__( 'Review delivery setup and fulfilment tasks.', 'cetech-woocommerce-delivery-engine' )
		);

		if ( $op->customers_still_use_previous_rules() && ! $op->sitewide_setup_complete ) {
			AdminPageLayout::render_status_banner(
				[
					'tone'  => $op->overview_tone,
					'title' => $op->overview_title,
					'text'  => $op->overview_text,
				]
			);
		}

		$refused = $this->refusals->render();
		$this->render_cod_actions( $cod );
		$this->render_omitted_rows( count( $cod ), $can_shipment_attention && $this->cod_actions instanceof CodAwaitingShipmentQuery ? $this->cod_actions->count() : 0 );
		$this->render_shipment_issues( $shipments );
		$this->render_omitted_rows( count( $shipments ), $can_shipment_attention ? $this->shipment_issues->count() : 0 );
		$this->render_operations_issues( $operations );
		$this->render_omitted_rows( count( $operations ), $can_shipment_attention ? $this->operations_issues->count() : 0 );
		$this->render_bulk_stale( $bulk );

		if ( ! $refused && [] === $items && [] === $shipments && [] === $operations && [] === $cod && [] === $bulk ) {
			AdminPageLayout::render_empty_state(
				__( 'Nothing needs attention', 'cetech-woocommerce-delivery-engine' ),
				__( 'No items need attention in the sections you can access.', 'cetech-woocommerce-delivery-engine' )
			);
			AdminPageLayout::close_page();
			return;
		}

		if ( [] === $items ) {
			AdminPageLayout::close_page();
			return;
		}

		AdminPageLayout::open_section(
			__( 'Products', 'cetech-woocommerce-delivery-engine' ),
			__( 'Review each problem and update the relevant delivery settings.', 'cetech-woocommerce-delivery-engine' )
		);
		$rows = [];
		foreach ( $items as $item ) {
			$edit_url = add_query_arg(
				[
					'page'       => ScopedConfigurationPage::SLUG,
					'scope_type' => ConfigurationScopeType::Product->value,
					'scope_id'   => $item['id'],
					'slice_key'  => ConfigurationScope::DEFAULT_SLICE_KEY,
				],
				admin_url( 'admin.php' )
			);

			$problem = esc_html( $item['reason'] );
			if ( $op->customers_still_use_previous_rules() ) {
				$problem .= '<br /><span class="description">' . esc_html__( 'Existing delivery configuration is still serving customers while you finish Delivery Engine setup.', 'cetech-woocommerce-delivery-engine' ) . '</span>';
			} elseif ( OperationalState::CUSTOMER_RUNTIME_ECR === $op->customer_runtime ) {
				$problem .= '<br /><span class="description">' . esc_html__( 'Customers cannot currently use delivery for this product.', 'cetech-woocommerce-delivery-engine' ) . '</span>';
			}

			$rows[] = [
				'<a href="' . esc_url( $item['url'] ) . '"><strong>' . esc_html( $item['label'] ) . '</strong></a>',
				$problem,
				'<a class="button" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Fix Now', 'cetech-woocommerce-delivery-engine' ) . '</a>',
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Product', 'cetech-woocommerce-delivery-engine' ),
				__( 'Problem', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
		if ( null !== $listing && ! $listing->complete ) {
			$this->render_catalog_omitted_rows( count( $items ) );
		}
		AdminPageLayout::close_section();

		AdminPageLayout::close_page();
	}

	/**
	 * The page stays the live, authoritative product list. When its scan
	 * covered the whole catalog it also refreshes the site-wide snapshot, so
	 * the badge catches up at once (unless a write happened meanwhile).
	 */
	private function catalog_listing(): NeedsAttentionCatalogListing {
		$generation = $this->attention_snapshot?->generation();
		$listing    = $this->query->listing( self::CATALOG_ROWS );

		if ( null !== $generation && $listing->complete ) {
			$this->attention_snapshot->record_complete_scan( count( $listing->items ), $listing->scanned, $generation );
		}

		return $listing;
	}

	private function render_catalog_omitted_rows( int $shown ): void {
		$total = $this->attention_snapshot?->current_snapshot()?->count;
		if ( null !== $total && $total > $shown ) {
			$this->render_omitted_rows( $shown, $total );

			return;
		}

		echo '<p class="description cetech-de-attention-omitted">' . esc_html(
			sprintf(
				/* translators: %d: product rows shown */
				__( 'Showing the first %d products. There may be more. Fix these to see the next ones.', 'cetech-woocommerce-delivery-engine' ),
				$shown
			)
		) . '</p>';
	}

	/**
	 * @return list<array{order_id: int, order_number: string, url: string, payment_method_label: string, title: string, detail: string}>
	 */
	private function can_see_catalog_attention(): bool {
		return $this->attention_count->current_user_can_see_catalog_attention();
	}

	private function can_see_shipment_attention(): bool {
		return $this->attention_count->current_user_can_see_shipment_attention();
	}

	private function cod_action_items(): array {
		if ( ! $this->can_see_shipment_attention() ) {
			return [];
		}

		if ( ! $this->cod_actions instanceof CodAwaitingShipmentQuery ) {
			return [];
		}

		return $this->cod_actions->list( 50 );
	}

	/**
	 * @return list<\CetechDeliveryEngine\Domain\Bulk\BulkJob>
	 */
	private function bulk_stale_items(): array {
		if ( ! $this->can_see_catalog_attention() || ! $this->bulk_stale instanceof BulkStaleJobQuery ) {
			return [];
		}

		return $this->bulk_stale->list( 20 );
	}

	/**
	 * @param list<\CetechDeliveryEngine\Domain\Bulk\BulkJob> $jobs
	 */
	private function render_bulk_stale( array $jobs ): void {
		if ( [] === $jobs ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Bulk jobs waiting for background processing', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These jobs have not moved for ten minutes. Open the job and press Process next batch, or wait for it to go on by itself. Closing the browser did not stop the job.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows = [];
		foreach ( $jobs as $job ) {
			$url = add_query_arg(
				[
					'page' => BulkToolsPage::SLUG,
					'tab'  => 'jobs',
					'job'  => (string) $job->id,
				],
				admin_url( 'admin.php' )
			);
			$rows[] = [
				'<a href="' . esc_url( $url ) . '"><strong>' . esc_html( $job->job_code ) . '</strong></a>',
				esc_html( BulkJobAdminCopy::public_status_label( $job ) ),
				esc_html( (string) $job->processed_count . ' / ' . (string) $job->total_count ),
				'<a class="button" href="' . esc_url( $url ) . '">' . esc_html__( 'Open job', 'cetech-woocommerce-delivery-engine' ) . '</a>',
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Job', 'cetech-woocommerce-delivery-engine' ),
				__( 'Status', 'cetech-woocommerce-delivery-engine' ),
				__( 'Progress', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
	}

	/**
	 * COR-033: a bounded page says how many rows it leaves out instead of implying the list is complete.
	 */
	private function render_omitted_rows( int $shown, int $total ): void {
		if ( $shown <= 0 || $total <= $shown ) {
			return;
		}

		echo '<p class="description cetech-de-attention-omitted">' . esc_html(
			sprintf(
				/* translators: 1: rows shown, 2: total open rows */
				__( 'Showing the first %1$d of %2$d. The others stay open and are counted in the menu. Deal with these to see the next ones.', 'cetech-woocommerce-delivery-engine' ),
				$shown,
				$total
			)
		) . '</p>';
	}

	/**
	 * @param list<array{order_id: int, order_number: string, url: string, payment_method_label: string, title: string, detail: string}> $items
	 */
	private function render_cod_actions( array $items ): void {
		if ( [] === $items ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Cash on Delivery — action required', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These Cash on Delivery orders need a delivery shipment created from the historical order record. This is expected until staff create the shipment. Opening this page does not clear the task.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows = [];

		foreach ( $items as $item ) {
			$order = '<strong>' . esc_html(
				sprintf(
					/* translators: %s: order number */
					__( 'Order %s', 'cetech-woocommerce-delivery-engine' ),
					$item['order_number']
				)
			) . '</strong>';

			if ( '' !== $item['url'] ) {
				$order = '<a href="' . esc_url( $item['url'] ) . '">' . $order . '</a>';
			}

			$detail  = esc_html( $item['title'] );
			$detail .= '<br /><span class="description">' . esc_html( $item['payment_method_label'] ) . '</span>';
			$detail .= '<br /><span class="description">' . esc_html( $item['detail'] ) . '</span>';

			$actions = '';

			if ( '' !== $item['url'] ) {
				$actions .= '<a class="button" href="' . esc_url( $item['url'] ) . '">' . esc_html__( 'View Order', 'cetech-woocommerce-delivery-engine' ) . '</a>';
			}

			if ( current_user_can( 'manage_shipments' ) ) {
				$create = StaffReturn::to( StaffReturn::ATTENTION )->create_url( $item['order_id'] );
				$actions .= ( '' !== $actions ? ' ' : '' ) . '<a class="button button-primary" href="' . esc_url( $create ) . '">' . esc_html__( 'Check the order', 'cetech-woocommerce-delivery-engine' ) . '</a>';
			}

			$rows[] = [
				$order,
				$detail,
				$actions,
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Order', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action required', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
	}

	/**
	 * @param list<array{order_id: int, order_number: string, url: string, reason: string, attempted_at: ?string, error_code: string}> $shipments
	 */
	private function render_shipment_issues( array $shipments ): void {
		if ( [] === $shipments ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Paid order shipment problems', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These paid orders still need delivery shipments. Product setup problems are listed separately below.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows = [];

		foreach ( $shipments as $issue ) {
			$attempted = '';

			if ( is_string( $issue['attempted_at'] ) && '' !== $issue['attempted_at'] ) {
				$attempted = '<br /><span class="description">' . esc_html(
					sprintf(
						/* translators: %s: timestamp */
						__( 'Tried at %s.', 'cetech-woocommerce-delivery-engine' ),
						$issue['attempted_at']
					)
				) . '</span>';
			}

			$action = '';

			if ( current_user_can( 'manage_shipments' ) ) {
				$action  = '<form method="post" action="">';
				$action .= AdminFormHelper::nonce_field_html( self::ACTION_RETRY_SHIPMENT );
				$action .= '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RETRY_SHIPMENT ) . '" />';
				$action .= '<input type="hidden" name="order_id" value="' . esc_attr( (string) $issue['order_id'] ) . '" />';
				$action .= '<button type="submit" class="button">' . esc_html__( 'Retry shipment creation', 'cetech-woocommerce-delivery-engine' ) . '</button>';
				$action .= '</form>';
			}

			if ( $this->flags->is_enabled( 'enable_shipment_records' ) && current_user_can( 'manage_shipments' ) ) {
				$view = add_query_arg(
					[
						'page' => ShipmentsPage::SLUG,
						's'    => (string) $issue['order_id'],
					],
					admin_url( 'admin.php' )
				);
				$action .= ( '' !== $action ? '<br />' : '' ) . '<a href="' . esc_url( $view ) . '">' . esc_html__( 'View shipments', 'cetech-woocommerce-delivery-engine' ) . '</a>';
			}

			$rows[] = [
				'<a href="' . esc_url( $issue['url'] ) . '"><strong>' . esc_html(
					sprintf(
						/* translators: %s: order number */
						__( 'Order %s', 'cetech-woocommerce-delivery-engine' ),
						$issue['order_number']
					)
				) . '</strong></a>',
				esc_html( $issue['reason'] ) . $attempted,
				$action,
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Order', 'cetech-woocommerce-delivery-engine' ),
				__( 'Problem', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
	}

	/**
	 * @param list<array{shipment_id: int, shipment_number: string, order_id: int, order_number: string, order_url: string, shipment_url: string, codes: list<string>, reasons: list<string>}> $issues
	 */
	private function render_operations_issues( array $issues ): void {
		if ( [] === $issues ) {
			return;
		}

		echo '<h2>' . esc_html__( 'Shipment operations', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'These shipments need a fulfilment review. Delayed shipments appear here until they leave the delayed state. Pickups appear here when the customer has not collected them in time, until they are collected or cancelled. Cancel-after-progress and refund-review rows clear when the shipment is cancelled or marked delivered. A refund recorded after delivery still needs review.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$rows = [];

		foreach ( $issues as $issue ) {
			$review = StaffReturn::to( StaffReturn::ATTENTION )->shipment_url( $issue['shipment_id'] );
			$order  = esc_html(
				sprintf(
					/* translators: %s: order number */
					__( 'Order %s', 'cetech-woocommerce-delivery-engine' ),
					$issue['order_number']
				)
			);

			if ( '' !== $issue['order_url'] ) {
				$order = '<a href="' . esc_url( $issue['order_url'] ) . '">' . $order . '</a>';
			}

			$rows[] = [
				'<a href="' . esc_url( $review ) . '"><strong>' . esc_html( $issue['shipment_number'] ) . '</strong></a>',
				$order,
				esc_html( implode( ' ', $issue['reasons'] ) ),
				'<a class="button" href="' . esc_url( $review ) . '">' . esc_html__( 'Solve the problem', 'cetech-woocommerce-delivery-engine' ) . '</a>',
			];
		}

		AdminPageRenderer::render_table(
			[
				__( 'Shipment', 'cetech-woocommerce-delivery-engine' ),
				__( 'Order', 'cetech-woocommerce-delivery-engine' ),
				__( 'Problem', 'cetech-woocommerce-delivery-engine' ),
				__( 'Action', 'cetech-woocommerce-delivery-engine' ),
			],
			$rows,
			true
		);
	}
}
