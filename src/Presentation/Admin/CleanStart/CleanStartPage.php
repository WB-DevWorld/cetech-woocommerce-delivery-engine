<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\CleanStart;

use CetechDeliveryEngine\Application\CleanStart\CleanStartService;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartPolicy;
use CetechDeliveryEngine\Domain\CleanStart\CleanStartRefused;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartStore;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\AdminPageRenderer;
use CetechDeliveryEngine\Presentation\Admin\LocationPacksPage;
use CetechDeliveryEngine\Presentation\Admin\NeedsAttentionPage;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;

/** Delivery Engine → Clean Start. Shows what goes and what stays, asks for a typed confirmation, then reports. */
final class CleanStartPage {

	public const SLUG = 'cetech-delivery-engine-clean-start';

	public const ACTION_RUN = 'cetech_de_clean_start_run';

	public const ACTION_DOWNLOAD = 'cetech_de_clean_start_download';

	public const ACTION_DELETE_BACKUP = 'cetech_de_clean_start_delete_backup';

	public function __construct(
		private CleanStartService $service,
		private CleanStartStore $store,
		private CleanStartBackup $backup,
		private AdminActionHandler $handler
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
	}

	/** Both the WordPress administrator right and our own settings right, so no staff role gets here by accident. */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( 'manage_delivery_settings' ) && ! AdminPageAccess::current_user_is_restricted();
	}

	public function add_menu(): void {
		if ( ! self::allowed() ) {
			return;
		}
		// The first-time setup guide takes the place of the top menu entry while it is open.
		$parent = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title  = __( 'Clean Start', 'cetech-woocommerce-delivery-engine' );
		add_submenu_page( $parent, $title, $title, 'manage_options', self::SLUG, [ $this, 'render' ] );
	}

	public function handle_actions(): void {
		if ( $this->submitted( self::ACTION_RUN ) ) {
			$this->run();
		}
		if ( $this->submitted( self::ACTION_DOWNLOAD ) ) {
			$this->download( $this->posted_backup() );
		}
		if ( $this->submitted( self::ACTION_DELETE_BACKUP ) ) {
			if ( $this->service->delete_backup( $this->posted_backup() ) ) {
				$this->handler->notices()->flash_success( __( 'The backup file was deleted.', 'cetech-woocommerce-delivery-engine' ) );
			} else {
				$this->handler->notices()->flash_error( __( 'The backup file could not be deleted.', 'cetech-woocommerce-delivery-engine' ) );
			}
			$this->handler->redirect( self::SLUG );
		}
	}

	public function render(): void {
		if ( ! self::allowed() ) {
			AdminPageAccess::require_capability( 'do_not_allow' );
		}
		$this->service->delete_expired_backups();
		AdminPageLayout::open_page();
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Clean Start', 'cetech-woocommerce-delivery-engine' ),
			__( 'Empty the Delivery Engine and set it up again from the beginning, without downloading locations again.', 'cetech-woocommerce-delivery-engine' )
		);
		$this->handler->notices()->render_notices();
		$receipts = array_reverse( $this->store->receipts() );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what to show.
		$run = isset( $_GET['run'] ) ? sanitize_key( wp_unslash( (string) $_GET['run'] ) ) : '';
		foreach ( $receipts as $receipt ) {
			if ( $receipt['run_id'] === $run && 'done' === $receipt['result'] ) {
				$this->render_result( $receipt );
			}
		}
		$this->render_form( $this->service->preflight() );
		$this->render_receipts( $receipts );
		AdminPageLayout::close_page();
	}

	private function run(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked in submitted().
		$mode         = sanitize_key( wp_unslash( (string) ( $_POST['mode'] ?? '' ) ) );
		$confirmation = sanitize_text_field( wp_unslash( (string) ( $_POST['confirmation'] ?? '' ) ) );
		$accepted     = isset( $_POST['accept_open_orders'] ) ? absint( $_POST['accept_open_orders'] ) : 0;
		// phpcs:enable
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		wp_raise_memory_limit( 'admin' );
		ignore_user_abort( true );
		try {
			$receipt = $this->service->run( $mode, $confirmation, $accepted, get_current_user_id() );
		} catch ( CleanStartRefused $refused ) {
			$this->handler->notices()->flash_error( __( 'Nothing was removed.', 'cetech-woocommerce-delivery-engine' ) . ' ' . implode( ' ', array_map( self::reason( ... ), $refused->reasons ) ) );
			$this->handler->redirect( self::SLUG );
		} catch ( \Throwable ) {
			$this->handler->notices()->flash_error( __( 'The database stopped answering. Look at the numbers below to see whether the clean start happened, and at the log for the cause.', 'cetech-woocommerce-delivery-engine' ) );
			$this->handler->redirect( self::SLUG );
		}
		$this->handler->redirect( self::SLUG, [ 'run' => $receipt['run_id'] ] );
	}

	private function download( string $file ): void {
		$receipt = current( array_filter( $this->store->receipts(), static fn ( array $known ): bool => '' !== $file && $file === ( $known['backup']['file'] ?? '' ) ) );
		try {
			$pieces = $this->backup->decrypted( $file, (string) ( $receipt['backup']['key'] ?? '' ) );
			$pieces->valid(); // Opens the file, before anything is sent.
		} catch ( \RuntimeException ) {
			$this->handler->notices()->flash_error( __( 'The backup file is no longer there, or it is damaged.', 'cetech-woocommerce-delivery-engine' ) );
			$this->handler->redirect( self::SLUG );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . (int) $receipt['backup']['bytes'] );
		header( 'Content-Disposition: attachment; filename="' . substr( $file, 0, -4 ) . '"' );
		foreach ( $pieces as $piece ) {
			echo $piece; // phpcs:ignore WordPress.Security.EscapeOutput -- a file, not a page.
			flush();
		}
		exit;
	}

	private function submitted( string $action ): bool {
		if ( ! $this->handler->verify_post( $action, $action, 'manage_options', self::SLUG ) ) {
			return false;
		}
		if ( ! self::allowed() ) {
			AdminPageAccess::require_capability( 'do_not_allow' );
		}

		return true;
	}

	private function posted_backup(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in submitted().
		return sanitize_file_name( wp_unslash( (string) ( $_POST['backup'] ?? '' ) ) );
	}

	/** @param array{blockers: list<string>, counts: array<string, int>, open_orders: int, packs: list<array<string, mixed>>} $plan */
	private function render_form( array $plan ): void {
		AdminPageLayout::open_section( __( 'What will be removed', 'cetech-woocommerce-delivery-engine' ), __( 'Counted just now.', 'cetech-woocommerce-delivery-engine' ) );
		$rows = [];
		foreach ( self::summary( $plan['counts'] ) as $label => $count ) {
			$rows[] = [ $label, number_format_i18n( $count ) ];
		}
		AdminPageRenderer::render_table( [ __( 'Data', 'cetech-woocommerce-delivery-engine' ), __( 'Records', 'cetech-woocommerce-delivery-engine' ) ], $rows, true );
		echo '<p>' . esc_html__( 'Customers who are shopping now lose the delivery choice in their cart, or the whole cart. Queued bulk work is cancelled, and messages that wait to be sent to connected systems are dropped.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		AdminPageLayout::close_section();

		AdminPageLayout::open_section( __( 'What stays', 'cetech-woocommerce-delivery-engine' ) );
		$rows = [];
		foreach ( $plan['packs'] as $pack ) {
			$rows[] = [ (string) $pack['country_code'], (string) $pack['dataset_version'], (string) $pack['status'], (string) ( $pack['installed_at'] ?? '—' ) ];
		}
		AdminPageRenderer::render_table( [ __( 'Location Pack', 'cetech-woocommerce-delivery-engine' ), __( 'Version', 'cetech-woocommerce-delivery-engine' ), __( 'Status', 'cetech-woocommerce-delivery-engine' ), __( 'Installed', 'cetech-woocommerce-delivery-engine' ) ], $rows, true );
		echo '<ul class="ul-disc">';
		foreach ( [
			__( 'Orders with their products, customers, addresses, totals and shipping lines, and all products and users.', 'cetech-woocommerce-delivery-engine' ),
			__( 'The switches in Settings, the permissions of your staff, and a checkout pause that is on.', 'cetech-woocommerce-delivery-engine' ),
			__( 'The addresses of connected systems (webhooks).', 'cetech-woocommerce-delivery-engine' ),
			__( 'Everything that belongs to WordPress, WooCommerce and other plugins.', 'cetech-woocommerce-delivery-engine' ),
		] as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul>';
		AdminPageLayout::close_section();

		if ( [] !== $plan['blockers'] ) {
			foreach ( $plan['blockers'] as $code ) {
				AdminPageLayout::render_warning(
					__( 'A clean start is not possible now', 'cetech-woocommerce-delivery-engine' ),
					self::reason( $code ),
					'locations_importing' === $code ? __( 'Open Location Packs', 'cetech-woocommerce-delivery-engine' ) : null,
					'locations_importing' === $code ? AdminPageRenderer::list_url( LocationPacksPage::SLUG ) : null
				);
			}

			return;
		}

		AdminPageLayout::open_section( __( 'Danger zone', 'cetech-woocommerce-delivery-engine' ), __( 'This cannot be undone with a button. Make a full backup of the database first: that is the complete way back.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<form method="post" action="' . esc_url( AdminPageRenderer::list_url( self::SLUG ) ) . '">';
		AdminFormHelper::nonce_field( self::ACTION_RUN );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RUN ) . '" />';
		echo '<p><label><input type="radio" name="mode" value="' . esc_attr( CleanStartPolicy::MODE ) . '" required /> <strong>' . esc_html__( 'Clean start, keep Location Packs', 'cetech-woocommerce-delivery-engine' ) . '</strong></label></p>';
		if ( $plan['open_orders'] > 0 ) {
			echo '<p><label><input type="checkbox" name="accept_open_orders" value="' . esc_attr( (string) $plan['open_orders'] ) . '" required /> ';
			echo esc_html(
				sprintf(
					/* translators: %s: number of orders */
					_n(
						'%s order still has to be delivered. I understand that its delivery option, promised date, pickup details and shipment will be gone.',
						'%s orders still have to be delivered. I understand that their delivery options, promised dates, pickup details and shipments will be gone.',
						$plan['open_orders'],
						'cetech-woocommerce-delivery-engine'
					),
					number_format_i18n( $plan['open_orders'] )
				)
			);
			echo '</label></p>';
		}
		echo '<p><label for="cetech-de-clean-start-confirmation">';
		/* translators: %s: the words to type */
		echo esc_html( sprintf( __( 'Type %s to confirm', 'cetech-woocommerce-delivery-engine' ), CleanStartPolicy::CONFIRMATION ) );
		echo '</label><br /><input type="text" id="cetech-de-clean-start-confirmation" name="confirmation" class="regular-text" autocomplete="off" required pattern="' . esc_attr( CleanStartPolicy::CONFIRMATION ) . '" /></p>';
		echo '<p class="description">' . esc_html__( 'The plugin first writes what it removes to a backup file and checks it. If anything goes wrong, or an order comes in meanwhile, nothing is removed. Customers cannot place an order until it is finished. A large shop can take a few minutes: leave this page open.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><button type="submit" class="button button-link-delete">' . esc_html__( 'Remove the data and start clean', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/** @param array<string, mixed> $receipt */
	private function render_result( array $receipt ): void {
		$clean = [] === $receipt['leftovers'] && true === ( $receipt['kept_intact'] ?? null );
		AdminPageLayout::render_status_banner(
			[
				'tone'  => $clean ? 'ready' : 'attention',
				'title' => __( 'The Delivery Engine is empty', 'cetech-woocommerce-delivery-engine' ),
				'text'  => $clean
					? __( 'Checked afterwards: nothing is left of the removed data, and no installed location, location file or kept setting has changed.', 'cetech-woocommerce-delivery-engine' )
					: ( [] === $receipt['leftovers'] || null === $receipt['leftovers']
						? __( 'The check afterwards did not finish, or a location changed in the meantime. Look at Location Packs.', 'cetech-woocommerce-delivery-engine' )
						: __( 'A visitor or a background task saved new delivery data in the meantime. You can run the clean start again.', 'cetech-woocommerce-delivery-engine' ) ),
			]
		);
		AdminPageLayout::open_section( __( 'What to do now', 'cetech-woocommerce-delivery-engine' ) );
		echo '<ul class="ul-disc"><li>' . esc_html__( 'Empty your page cache, if you use one, so no old delivery choices are shown.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'Products show up in Needs Attention until delivery is set up again. That is expected.', 'cetech-woocommerce-delivery-engine' ) . ' <a href="' . esc_url( AdminPageRenderer::list_url( NeedsAttentionPage::SLUG ) ) . '">' . esc_html__( 'Open Needs Attention', 'cetech-woocommerce-delivery-engine' ) . '</a></li>';
		echo '<li><a href="' . esc_url( AdminPageRenderer::list_url( SetupWizardPage::SLUG ) ) . '">' . esc_html__( 'Start the Setup Guide', 'cetech-woocommerce-delivery-engine' ) . '</a></li></ul>';
		AdminPageLayout::close_section();
	}

	/** @param list<array<string, mixed>> $receipts Newest first. */
	private function render_receipts( array $receipts ): void {
		if ( [] === $receipts ) {
			return;
		}
		AdminPageLayout::open_section( __( 'Earlier clean starts', 'cetech-woocommerce-delivery-engine' ), __( 'A backup file can hold order details of customers. On the server it is encrypted, and it is deleted after 30 days. A downloaded file is not encrypted: keep it somewhere safe.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table" style="min-width:640px"><thead><tr>';
		foreach ( [ __( 'When (UTC)', 'cetech-woocommerce-delivery-engine' ), __( 'Who', 'cetech-woocommerce-delivery-engine' ), __( 'Result', 'cetech-woocommerce-delivery-engine' ), __( 'Backup file', 'cetech-woocommerce-delivery-engine' ) ] as $header ) {
			echo '<th scope="col">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $receipts as $receipt ) {
			$user = get_userdata( (int) $receipt['user_id'] );
			$done = 'done' === $receipt['result'];
			echo '<tr><td>' . esc_html( str_replace( [ 'T', 'Z' ], [ ' ', '' ], (string) $receipt['started_at'] ) ) . '<br /><code>' . esc_html( (string) $receipt['run_id'] ) . '</code></td>';
			echo '<td style="white-space:nowrap">' . esc_html( $user ? $user->display_name : '#' . (int) $receipt['user_id'] ) . '</td><td>';
			echo esc_html(
				$done
					/* translators: %s: number of records */
					? sprintf( __( 'Done, %s records removed', 'cetech-woocommerce-delivery-engine' ), number_format_i18n( array_sum( $receipt['removed'] ) ) )
					: __( 'Nothing was removed.', 'cetech-woocommerce-delivery-engine' ) . ' ' . implode( ' ', array_map( self::reason( ... ), $receipt['reasons'] ) )
			);
			echo '</td><td>';
			$file = $done ? (string) $receipt['backup']['file'] : '';
			if ( null !== $this->backup->path( $file ) ) {
				$this->backup_button( self::ACTION_DOWNLOAD, $file, __( 'Download', 'cetech-woocommerce-delivery-engine' ) . ' (' . size_format( (int) $receipt['backup']['bytes'] ) . ')', 'button' );
				$this->backup_button( self::ACTION_DELETE_BACKUP, $file, __( 'Delete', 'cetech-woocommerce-delivery-engine' ), 'button button-link-delete' );
				/* translators: %s: date */
				echo '<p class="description">' . esc_html( sprintf( __( 'Is deleted on %s.', 'cetech-woocommerce-delivery-engine' ), gmdate( 'Y-m-d', CleanStartBackup::deleted_after( $file ) ) ) ) . '</p>';
				echo '<p class="description">SHA-256 <code style="word-break:break-all">' . esc_html( (string) $receipt['backup']['sha256'] ) . '</code></p>';
			} else {
				echo esc_html( $done ? __( 'Deleted', 'cetech-woocommerce-delivery-engine' ) : '—' );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
		AdminPageLayout::close_section();
	}

	private function backup_button( string $action, string $file, string $label, string $class ): void {
		echo '<form method="post" action="' . esc_url( AdminPageRenderer::list_url( self::SLUG ) ) . '" style="display:inline-block;margin-right:8px">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" /><input type="hidden" name="backup" value="' . esc_attr( $file ) . '" />';
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * @param array<string, int> $counts
	 * @return array<string, int>
	 */
	private static function summary( array $counts ): array {
		$groups = [
			__( 'Delivery Options', 'cetech-woocommerce-delivery-engine' ) => [ 'delivery_offers' ],
			__( 'Delivery Areas', 'cetech-woocommerce-delivery-engine' )   => [ 'destination_zones' ],
			__( 'Delivery Charges', 'cetech-woocommerce-delivery-engine' ) => [ 'rate_cards' ],
			__( 'Pickup Locations', 'cetech-woocommerce-delivery-engine' ) => [ 'pickup_locations' ],
			__( 'Site-wide Defaults and Product Exceptions', 'cetech-woocommerce-delivery-engine' ) => [ 'configuration_scopes', 'product_delivery_rules' ],
			__( 'Suppliers, origins and logistics profiles', 'cetech-woocommerce-delivery-engine' ) => [ 'suppliers', 'origins', 'logistics_profiles' ],
			__( 'Delivery promise rules', 'cetech-woocommerce-delivery-engine' ) => [ 'logical_rules' ],
			__( 'Shipments', 'cetech-woocommerce-delivery-engine' )        => [ 'shipments' ],
			__( 'Bulk jobs and saved recipes', 'cetech-woocommerce-delivery-engine' ) => [ 'bulk_jobs', 'bulk_recipes' ],
			__( 'History entries', 'cetech-woocommerce-delivery-engine' )  => [ 'audit_log' ],
			__( 'Delivery details saved on orders', 'cetech-woocommerce-delivery-engine' ) => [ 'orders_meta', 'postmeta', 'order_itemmeta' ],
			__( 'Carts and visits with a delivery choice', 'cetech-woocommerce-delivery-engine' ) => [ 'sessions', 'saved_carts' ],
		];
		$out  = [];
		$rest = $counts;
		foreach ( $groups as $label => $ids ) {
			$out[ $label ] = array_sum( array_intersect_key( $counts, array_flip( $ids ) ) );
			$rest          = array_diff_key( $rest, array_flip( $ids ) );
		}

		return $out + [ __( 'Other records that belong to these', 'cetech-woocommerce-delivery-engine' ) => array_sum( $rest ) ];
	}

	private static function reason( string $code ): string {
		return match ( $code ) {
			'network'              => __( 'This site is part of a WordPress network. Sites in a network share their users, so one site cannot be cleaned on its own.', 'cetech-woocommerce-delivery-engine' ),
			'undecided_data'       => __( 'This version stores data for which nobody has decided yet whether a clean start removes it. Please report this fault.', 'cetech-woocommerce-delivery-engine' ),
			'database_not_current' => __( 'The database update of the plugin has not finished. Open Technical Diagnostics first.', 'cetech-woocommerce-delivery-engine' ),
			'no_rollback'          => __( 'Some database tables do not use InnoDB, so a clean start could not be taken back if it stopped halfway. Ask your host to convert them.', 'cetech-woocommerce-delivery-engine' ),
			'locations_importing'  => __( 'A Location Pack is still being installed. Wait until it is ready, or continue it in Location Packs.', 'cetech-woocommerce-delivery-engine' ),
			'bulk_running'         => __( 'A bulk job is still working. Wait until it is finished, or cancel it in Bulk Tools.', 'cetech-woocommerce-delivery-engine' ),
			'events_running'       => __( 'Messages are being sent to connected systems right now. Try again in a minute.', 'cetech-woocommerce-delivery-engine' ),
			'recent_order'         => __( 'An order was placed or changed less than a minute ago. Wait a minute and open this page again.', 'cetech-woocommerce-delivery-engine' ),
			'order_arrived'        => __( 'An order was placed, paid or changed in the meantime, so everything was put back. Try again in a minute.', 'cetech-woocommerce-delivery-engine' ),
			'update_running'       => __( 'Delivery Areas are being updated in the background. Try again in a few minutes.', 'cetech-woocommerce-delivery-engine' ),
			'backup_folder'        => __( 'The backup file cannot be written. Check that the uploads folder is writable.', 'cetech-woocommerce-delivery-engine' ),
			'already_running'      => __( 'Another clean start is running.', 'cetech-woocommerce-delivery-engine' ),
			'mode'                 => __( 'Choose what kind of clean start you want.', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: the words to type */
			'confirmation'         => sprintf( __( 'Type %s exactly as shown.', 'cetech-woocommerce-delivery-engine' ), CleanStartPolicy::CONFIRMATION ),
			'open_orders'          => __( 'There are orders that still have to be delivered. Tick the box about them first; the number may have changed since you opened the page.', 'cetech-woocommerce-delivery-engine' ),
			'data_changed'         => __( 'Data changed while it was being copied. Try again.', 'cetech-woocommerce-delivery-engine' ),
			'kept_data_changed'    => __( 'Something that must stay had changed, so everything was put back. Try again when no other work is running.', 'cetech-woocommerce-delivery-engine' ),
			'not_empty'            => __( 'New delivery data was saved in the meantime, or some data could not be removed, so everything was put back. Try again.', 'cetech-woocommerce-delivery-engine' ),
			default                => __( 'An error stopped it and everything was put back. The details are in the WooCommerce log.', 'cetech-woocommerce-delivery-engine' ),
		};
	}
}
