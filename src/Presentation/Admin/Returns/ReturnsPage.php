<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnPolicyHistory;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Application\Returns\ReturnRequestWords;
use CetechDeliveryEngine\Application\Returns\ReturnService;
use CetechDeliveryEngine\Application\Returns\ReturnWording;
use CetechDeliveryEngine\Application\Shipment\ShipmentDispatchDate;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Domain\Enum\ShipmentStatus;
use CetechDeliveryEngine\Domain\Returns\GoodsReturn;
use CetechDeliveryEngine\Domain\Returns\ItemCondition;
use CetechDeliveryEngine\Domain\Returns\ReturnChoice;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnOutcome;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Domain\Returns\ReturnStatus;
use CetechDeliveryEngine\Domain\Returns\ReturnStore;
use CetechDeliveryEngine\Domain\Shipment\Shipment;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkPage;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Admin\StaffReturn;

/** Delivery Engine → Returns: goods that come back, one return in detail, and the shop's returns policy. */
final class ReturnsPage {

	public const SLUG = 'cetech-delivery-engine-returns';

	/** Returns belong to shipments, so they need the same right. */
	public const CAPABILITY = 'manage_shipments';

	public const SETTINGS_CAPABILITY = 'manage_delivery_settings';

	private const ACTION        = 'cetech_de_returns';
	private const ACTION_POLICY = 'cetech_de_returns_policy';

	private const ACTION_CHOICES = 'cetech_de_return_choices';

	/** Empty lines for new entries in each list. */
	private const NEW_LINES = 2;

	private const OPEN_LIMIT   = 200;
	private const CLOSED_LIMIT = 30;

	public function __construct(
		private readonly ReturnStore $returns,
		private readonly ReturnService $service,
		private readonly ReturnPolicyHistory $policies,
		private readonly ShipmentRepositoryInterface $shipments,
		private readonly ShipmentWorkspaceQuery $workspace,
		private readonly AdminActionHandler $actions,
		private readonly ReturnRefundPanel $refund_panel,
		private readonly bool $customers_ask = false,
		private readonly ReturnChoices $choices = new ReturnChoices()
	) {
	}

	public function register(): void {
		add_action( 'admin_menu', [ $this, 'add_menu' ], 20 );
		add_action( 'admin_init', [ $this, 'handle_actions' ] );
		add_action( ShipmentsPage::DETAIL_PANELS_ACTION, [ $this, 'render_shipment_panel' ] );
		add_action( DeliveryWorkPage::NOTICES_ACTION, [ $this, 'render_waiting_returns' ] );
	}

	public function add_menu(): void {
		if ( AdminPageAccess::current_user_is_restricted() ) {
			return;
		}
		$parent     = isset( $GLOBALS['admin_page_hooks'][ AdminMenu::PARENT_SLUG ] ) ? AdminMenu::PARENT_SLUG : SetupWizardPage::SLUG;
		$title      = __( 'Returns', 'cetech-woocommerce-delivery-engine' );
		$capability = current_user_can( self::CAPABILITY ) ? self::CAPABILITY : self::SETTINGS_CAPABILITY;
		add_submenu_page( $parent, $title, $title, $capability, self::SLUG, [ $this, 'render' ] );
	}

	/** @param array<string, int> $args */
	public static function url( array $args = [] ): string {
		return add_query_arg( [ 'page' => self::SLUG ] + $args, admin_url( 'admin.php' ) );
	}

	public function handle_actions(): void {
		if ( $this->actions->verify_post( self::ACTION_POLICY, self::ACTION_POLICY, self::SETTINGS_CAPABILITY, self::SLUG ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
			$this->save_policy( wp_unslash( $_POST ) );
		}
		if ( $this->actions->verify_post( self::ACTION_CHOICES, self::ACTION_CHOICES, self::SETTINGS_CAPABILITY, self::SLUG ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
			$this->save_choices( wp_unslash( $_POST ) );
		}
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, self::CAPABILITY, self::SLUG ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by AdminActionHandler::verify_post().
		$post     = wp_unslash( $_POST );
		$id       = absint( self::text( $post, 'return_id' ) );
		$revision = absint( self::text( $post, 'revision' ) );
		$do       = self::text( $post, 'do' );
		try {
			$saved = match ( $do ) {
				'record'     => $this->record( $post ),
				'accept'     => $this->service->accept( $id, $revision, self::text( $post, 'method' ), ReturnPayer::tryFrom( self::text( $post, 'payer' ) ) ?? ReturnPayer::Undecided, self::long_text( $post, 'customer_note' ), self::long_text( $post, 'staff_note' ) ),
				'refuse'     => $this->service->refuse( $id, $revision, self::long_text( $post, 'customer_note' ), self::long_text( $post, 'staff_note' ) ),
				'refund'     => $this->refund_panel->pay( $id, $revision, $post ),
				'on_the_way' => $this->service->move( $id, $revision, ReturnStatus::OnTheWay ),
				'cancel'     => $this->service->move( $id, $revision, ReturnStatus::Cancelled ),
				'not_here'   => $this->service->move( $id, $revision, ReturnStatus::Expected ),
				'arrived'    => $this->service->arrived( $id, $revision, self::quantities( $post, 'arrived' ), self::conditions( $post ) ),
				'finish'     => $this->service->finish( $id, $revision, ReturnOutcome::tryFrom( self::text( $post, 'outcome' ) ) ?? throw new ReturnRefused( ReturnRefused::INCOMPLETE ), absint( self::text( $post, 'refund_id' ) ) ),
				'notes'      => $this->service->write_notes( $id, $revision, ReturnPayer::tryFrom( self::text( $post, 'payer' ) ) ?? ReturnPayer::Undecided, self::long_text( $post, 'customer_note' ), self::long_text( $post, 'staff_note' ) ),
				default      => throw new ReturnRefused( ReturnRefused::NOT_POSSIBLE ),
			};
		} catch ( ReturnRefused $refused ) {
			$this->actions->notices()->flash_error( trim( self::refusal( $refused->reason ) . ' ' . $refused->detail ) );
			$this->actions->redirect( self::SLUG, 'record' === $do ? [ 'shipment' => (string) absint( self::text( $post, 'shipment_id' ) ) ] : [ 'return' => (string) $id ] );
		}
		$this->actions->notices()->flash_success(
			match ( $do ) {
				'record' => __( 'The return was recorded. Come back here when the goods arrive.', 'cetech-woocommerce-delivery-engine' ),
				'accept' => __( 'The request was accepted. Come back here when the goods arrive.', 'cetech-woocommerce-delivery-engine' ),
				'refuse' => __( 'The request was refused. The customer sees your message with the order.', 'cetech-woocommerce-delivery-engine' ),
				'refund' => ReturnRefundPanel::BY_GATEWAY === self::text( $post, 'refund_by' )
					? __( 'The refund was made and the payment method accepted it. The return is finished.', 'cetech-woocommerce-delivery-engine' )
					: __( 'The refund was recorded and the return is finished. No money moved by itself: pay the customer now.', 'cetech-woocommerce-delivery-engine' ),
				default  => __( 'The return was saved.', 'cetech-woocommerce-delivery-engine' ),
			}
		);
		$this->actions->redirect( self::SLUG, [ 'return' => (string) $saved->id ] );
	}

	/** @param array<string, mixed> $post */
	private function record( array $post ): GoodsReturn {
		$reason      = self::text( $post, 'reason' );
		$shipment_id = absint( self::text( $post, 'shipment_id' ) );
		$payer       = self::text( $post, 'payer' );
		if ( 'policy' === $payer ) {
			$order = wc_get_order( (int) $this->shipments->findById( $shipment_id )?->order_id );
			$payer = $order instanceof \WC_Order ? $this->policies->for_order( $order )->payer_for( $this->choices->reason_kind( $reason ) )->value : '';
		}

		return $this->service->record( $shipment_id, $reason, self::text( $post, 'method' ), ReturnPayer::tryFrom( $payer ) ?? ReturnPayer::Undecided, self::quantities( $post, 'items' ), self::long_text( $post, 'customer_note' ), self::long_text( $post, 'staff_note' ), get_current_user_id() );
	}

	/** @param array<string, mixed> $post */
	private function save_policy( array $post ): never {
		$policy = ReturnPolicy::from_array(
			[
				'days'                      => absint( self::text( $post, 'days' ) ),
				'change_of_mind'            => '1' === self::text( $post, 'change_of_mind' ),
				'payer'                     => self::text( $post, 'payer' ),
				'excluded'                  => self::long_text( $post, 'excluded' ),
				'text'                      => self::long_text( $post, 'policy_text' ),
				'refund_all_if_fee_refused' => '1' === self::text( $post, 'refund_all_if_fee_refused' ),
			]
		);
		$this->policies->save( $policy, time(), get_current_user_id() );
		$this->actions->notices()->flash_success( __( 'The returns policy was saved. It applies to orders placed from now on.', 'cetech-woocommerce-delivery-engine' ) );
		$this->actions->redirect( self::SLUG );
	}

	public function render(): void {
		AdminPageAccess::require_any_capability( self::CAPABILITY, self::SETTINGS_CAPABILITY );
		$may = current_user_can( self::CAPABILITY );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- chooses what to show.
		$return   = $may && isset( $_GET['return'] ) ? $this->returns->find( absint( wp_unslash( (string) $_GET['return'] ) ) ) : null;
		$shipment = $may && isset( $_GET['shipment'] ) ? $this->shipments->findById( absint( wp_unslash( (string) $_GET['shipment'] ) ) ) : null;
		// phpcs:enable
		AdminPageLayout::open_page( 'cetech-de-returns' );
		$this->actions->notices()->render_notices();
		if ( null !== $return ) {
			$this->render_return( $return );
		} elseif ( null !== $shipment ) {
			$this->render_new( $shipment );
		} else {
			$this->render_overview( $may );
		}
		AdminPageLayout::close_page();
	}

	private function render_overview( bool $may ): void {
		AdminPageLayout::render_page_header(
			__( 'Delivery Engine', 'cetech-woocommerce-delivery-engine' ),
			__( 'Returns', 'cetech-woocommerce-delivery-engine' ),
			__( 'Goods that come back after a delivery or pickup, or because a delivery failed. To record one, find the order in Delivery Work and choose “Record a return”.', 'cetech-woocommerce-delivery-engine' ),
			null,
			$may ? [ 'label' => __( 'Delivery Work', 'cetech-woocommerce-delivery-engine' ), 'url' => DeliveryWorkPage::url() ] : null
		);
		if ( $may ) {
			$asked = $this->returns->with_status( [ ReturnStatus::Requested ], self::OPEN_LIMIT );
			if ( $this->customers_ask || [] !== $asked ) {
				$this->render_list( __( 'Requests from customers: accept or refuse', 'cetech-woocommerce-delivery-engine' ), __( 'Oldest first. The customer waits for your answer.', 'cetech-woocommerce-delivery-engine' ), $asked, self::OPEN_LIMIT );
			}
			$this->render_list( __( 'Arrived: decide what happens', 'cetech-woocommerce-delivery-engine' ), __( 'The goods are here. Check them, refund or replace, and finish the return.', 'cetech-woocommerce-delivery-engine' ), $this->returns->with_status( [ ReturnStatus::Received ], self::OPEN_LIMIT ), self::OPEN_LIMIT );
			$this->render_list( __( 'Waiting for the goods', 'cetech-woocommerce-delivery-engine' ), __( 'Oldest first.', 'cetech-woocommerce-delivery-engine' ), $this->returns->with_status( [ ReturnStatus::Expected, ReturnStatus::OnTheWay ], self::OPEN_LIMIT ), self::OPEN_LIMIT );
			$this->render_list( __( 'Finished and cancelled', 'cetech-woocommerce-delivery-engine' ), __( 'Newest first.', 'cetech-woocommerce-delivery-engine' ), $this->returns->with_status( [ ReturnStatus::Completed, ReturnStatus::Cancelled ], self::CLOSED_LIMIT, true ), self::CLOSED_LIMIT );
		}
		if ( current_user_can( self::SETTINGS_CAPABILITY ) ) {
			$this->render_policy();
			$this->render_choices();
		}
	}

	/** @param list<GoodsReturn> $returns */
	private function render_list( string $title, string $help, array $returns, int $limit ): void {
		AdminPageLayout::open_section( $title, [] === $returns ? null : $help );
		if ( [] === $returns ) {
			echo '<p>' . esc_html__( 'None.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			AdminPageLayout::close_section();

			return;
		}
		$shipments = $this->shipments->findByIds( array_map( static fn ( GoodsReturn $return ): int => $return->shipment_id, $returns ) );
		$orders    = $this->workspace->orders_for( array_values( $shipments ) );
		self::open_table( [ __( 'Return', 'cetech-woocommerce-delivery-engine' ), __( 'Order', 'cetech-woocommerce-delivery-engine' ), __( 'Goods', 'cetech-woocommerce-delivery-engine' ), __( 'Reason', 'cetech-woocommerce-delivery-engine' ), __( 'Status', 'cetech-woocommerce-delivery-engine' ), __( 'Recorded', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $returns as $return ) {
			$shipment = $shipments[ $return->shipment_id ] ?? null;
			$number   = null === $shipment ? '#' . $return->order_id : $this->workspace->order_number( $shipment, $orders[ $return->order_id ] ?? null );
			echo '<tr><td><a href="' . esc_url( self::url( [ 'return' => $return->id ] ) ) . '"><strong>' . esc_html( $return->reference() ) . '</strong></a></td><td>' . esc_html( $number ) . '</td><td>' . esc_html( self::goods( $return ) ) . '</td><td>' . esc_html( $this->choices->reason_name( $return ) ) . '</td><td>' . esc_html( self::state( $return ) ) . '</td><td>' . esc_html( ShipmentDispatchDate::to_display( $return->created_at ) ) . '</td></tr>';
		}
		self::close_table();
		if ( count( $returns ) === $limit ) {
			/* translators: %d: number of returns */
			echo '<p>' . esc_html( sprintf( __( 'Only %d returns are shown.', 'cetech-woocommerce-delivery-engine' ), $limit ) ) . '</p>';
		}
		AdminPageLayout::close_section();
	}

	private function render_policy(): void {
		$policy = $this->policies->current();
		AdminPageLayout::open_section( __( 'Your returns policy', 'cetech-woocommerce-delivery-engine' ), __( 'Customers read this with their order. While everything is empty, the shop promises nothing and customers see no policy. An order keeps the policy it was placed under.', 'cetech-woocommerce-delivery-engine' ) );
		$sentences = $policy->sentences();
		if ( [] === $sentences ) {
			AdminPageLayout::render_info_notice( __( 'No returns policy is shown to customers.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			echo '<p><strong>' . esc_html__( 'Customers read now:', 'cetech-woocommerce-delivery-engine' ) . '</strong></p><blockquote>';
			foreach ( $sentences as $sentence ) {
				echo '<p>' . nl2br( esc_html( $sentence ) ) . '</p>';
			}
			echo '</blockquote>';
		}
		$this->render_switch( $policy );
		$this->open_form( self::ACTION_POLICY );
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="cetech-de-return-days">' . esc_html__( 'Days to return goods', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td><input type="number" class="small-text" min="0" max="' . esc_attr( (string) ReturnPolicy::MAX_DAYS ) . '" id="cetech-de-return-days" name="days" value="' . esc_attr( (string) $policy->days ) . '" /><p class="description">' . esc_html__( 'Counted from the day the customer gets the goods. 0 promises no number of days.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		self::checkbox( 'change_of_mind', $policy->change_of_mind, __( 'Also when the customer only changed their mind', 'cetech-woocommerce-delivery-engine' ) );
		echo '</td></tr><tr><th scope="row"><label for="cetech-de-return-policy-payer">' . esc_html__( 'Who pays for the return', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select(
			'cetech-de-return-policy-payer',
			'payer',
			[
				''                           => __( 'Say nothing about it', 'cetech-woocommerce-delivery-engine' ),
				ReturnPolicy::PAYER_BY_FAULT => __( 'The shop for wrong, damaged or faulty goods, otherwise the customer', 'cetech-woocommerce-delivery-engine' ),
				'shop'                       => ReturnPayer::Shop->label(),
				'customer'                   => ReturnPayer::Customer->label(),
			],
			$policy->payer
		);
		echo '<p class="description">' . esc_html__( 'Shown only with a number of days.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';
		self::textarea_row( 'excluded', __( 'Goods that can’t come back', 'cetech-woocommerce-delivery-engine' ), $policy->excluded, __( 'For example cut cable or opened paint. Staff check this themselves: the plugin does not stop a return.', 'cetech-woocommerce-delivery-engine' ), ReturnPolicy::TEXT_MAX );
		self::textarea_row( 'policy_text', __( 'Anything else customers should read', 'cetech-woocommerce-delivery-engine' ), $policy->text, '', ReturnPolicy::TEXT_MAX );
		echo '<tr><th scope="row">' . esc_html__( 'For staff only', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		self::checkbox( 'refund_all_if_fee_refused', $policy->refund_all_if_fee_refused, __( 'When a customer refuses the onward delivery price at a station, tell staff to give back everything the customer paid, the delivery included', 'cetech-woocommerce-delivery-engine' ) );
		echo '</td></tr></table>';
		submit_button( __( 'Save returns policy', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/** Whether customers can ask online now, and where that is changed. */
	private function render_switch( ReturnPolicy $policy ): void {
		$text = match ( true ) {
			! $this->customers_ask => __( 'Customers can’t ask for a return online. They contact you, and staff record the return.', 'cetech-woocommerce-delivery-engine' ),
			$policy->days < 1      => __( 'Customers can ask for a return online, but only for orders whose policy has a number of days. Yours has none now.', 'cetech-woocommerce-delivery-engine' ),
			default                => __( 'Customers can ask for a return online, from the order in their account and from the delivery status page. You accept or refuse each request.', 'cetech-woocommerce-delivery-engine' ),
		};
		echo '<p>' . esc_html( $text ) . ' <a href="' . esc_url( add_query_arg( [ 'page' => DeliverySettingsPage::SLUG ], admin_url( 'admin.php' ) ) ) . '">' . esc_html__( 'Turn this on or off in Settings', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
	}

	private function render_choices(): void {
		AdminPageLayout::open_section( __( 'Reasons and ways back', 'cetech-woocommerce-delivery-engine' ), __( 'What staff can choose when they record a return, and what customers can choose when they ask for one online. Rename an entry, take it out of use, or add your own.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<details><summary>' . esc_html__( 'Edit the lists', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		$this->open_form( self::ACTION_CHOICES );
		$this->render_choice_table( ReturnChoices::REASONS, __( 'Reasons', 'cetech-woocommerce-delivery-engine' ), __( 'Name of the reason', 'cetech-woocommerce-delivery-engine' ), $this->choices->reasons() );
		$this->render_choice_table( ReturnChoices::METHODS, __( 'Ways back', 'cetech-woocommerce-delivery-engine' ), __( 'Name of the way back', 'cetech-woocommerce-delivery-engine' ), $this->choices->methods() );
		echo '<p class="description">' . esc_html__( '“Works like” decides who pays under your policy, what the customer reads and which rules apply. It can’t be changed later. A new name also shows on earlier returns. Entries can’t be deleted, because earlier returns name them: untick “In use” instead.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		submit_button( __( 'Save the lists', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form></details>';
		AdminPageLayout::close_section();
	}

	/** @param array<string, ReturnChoice> $choices */
	private function render_choice_table( string $list, string $title, string $name_label, array $choices ): void {
		$methods = ReturnChoices::METHODS === $list;
		$kinds   = ReturnChoices::kinds( $list );
		echo '<h3>' . esc_html( $title ) . '</h3>';
		$headers = [ __( 'In use', 'cetech-woocommerce-delivery-engine' ), __( 'Name', 'cetech-woocommerce-delivery-engine' ), __( 'Works like', 'cetech-woocommerce-delivery-engine' ) ];
		self::open_table( [ ...$headers, $methods ? __( 'What the customer reads', 'cetech-woocommerce-delivery-engine' ) : __( 'What the customer chooses', 'cetech-woocommerce-delivery-engine' ) ] );
		for ( $line = 0, $rows = [ ...array_values( $choices ), ...array_fill( 0, self::NEW_LINES, null ) ]; $line < count( $rows ); $line++ ) {
			$choice = $rows[ $line ];
			$field  = "{$list}[{$line}]";
			$name   = null === $choice ? __( 'New entry', 'cetech-woocommerce-delivery-engine' ) : ReturnChoices::name( $list, $choice );
			/* translators: %s: name of a reason or of a way back */
			$in_use = sprintf( __( 'In use: %s', 'cetech-woocommerce-delivery-engine' ), $name );
			echo '<tr><td><input type="hidden" name="' . esc_attr( $field . '[key]' ) . '" value="' . esc_attr( $choice->key ?? '' ) . '" /><input type="checkbox" name="' . esc_attr( $field . '[offered]' ) . '" value="1" ' . checked( $choice->offered ?? true, true, false ) . ' aria-label="' . esc_attr( $in_use ) . '" /></td>';
			echo '<td><input type="text" class="regular-text" style="max-width:100%" maxlength="' . esc_attr( (string) ReturnChoices::NAME_MAX ) . '" name="' . esc_attr( $field . '[words]' ) . '" value="' . esc_attr( null === $choice ? '' : $name ) . '" aria-label="' . esc_attr( $name_label . ': ' . $name ) . '"' . ( null === $choice ? ' placeholder="' . esc_attr( $name ) . '"' : '' ) . ' /></td><td>';
			if ( null === $choice ) {
				/* translators: %s: name of a reason or of a way back */
				self::select( '', $field . '[kind]', [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + $kinds, '', false, sprintf( __( 'Works like: %s', 'cetech-woocommerce-delivery-engine' ), $name ) );
			} else {
				echo $choice->is_own() ? esc_html( $kinds[ $choice->kind ] ) : '—';
			}
			echo '</td>';
			$own_words = null === $choice || $methods || $choice->is_own() ? '' : ReturnReason::from( $choice->kind )->customer_label();
			if ( ! $methods && null !== $choice && ReturnReason::from( $choice->kind )->is_undelivered() ) {
				echo '<td>' . esc_html__( 'Only for staff', 'cetech-woocommerce-delivery-engine' ) . '</td>';
			} else {
				$label = sprintf(
					$methods
						/* translators: %s: name of a way back */
						? __( 'What the customer reads: %s', 'cetech-woocommerce-delivery-engine' )
						/* translators: %s: name of a reason */
						: __( 'What the customer chooses: %s', 'cetech-woocommerce-delivery-engine' ),
					$name
				);
				$empty = match ( true ) {
					$methods          => __( 'Empty: the plugin’s own sentence', 'cetech-woocommerce-delivery-engine' ),
					'' !== $own_words => $own_words,
					default           => __( 'Empty: only staff can choose it', 'cetech-woocommerce-delivery-engine' ),
				};
				echo '<td><textarea rows="2" style="width:100%;min-width:14em" maxlength="' . esc_attr( (string) ReturnChoices::SENTENCE_MAX ) . '" name="' . esc_attr( $field . '[customer_words]' ) . '" placeholder="' . esc_attr( $empty ) . '" aria-label="' . esc_attr( $label ) . '">' . esc_textarea( $choice->customer_words ?? '' ) . '</textarea></td>';
			}
			echo '</tr>';
		}
		self::close_table();
	}

	/** @param array<string, mixed> $post */
	private function save_choices( array $post ): never {
		$lists = [];
		foreach ( [ ReturnChoices::REASONS, ReturnChoices::METHODS ] as $list ) {
			$lists[ $list ] = [];
			foreach ( is_array( $post[ $list ] ?? null ) ? $post[ $list ] : [] as $row ) {
				if ( is_array( $row ) ) {
					$lists[ $list ][] = [
						'key'            => self::text( $row, 'key' ),
						'kind'           => self::text( $row, 'kind' ),
						'words'          => sanitize_text_field( self::text( $row, 'words' ) ),
						'customer_words' => sanitize_text_field( self::text( $row, 'customer_words' ) ),
						'offered'        => '1' === self::text( $row, 'offered' ),
					];
				}
			}
		}
		$problem = $this->choices->save( $lists );
		if ( '' === $problem ) {
			$this->actions->notices()->flash_success( __( 'The lists were saved.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$this->actions->notices()->flash_error(
				match ( $problem ) {
					'name'         => __( 'Not saved. Each of your own entries needs a name. To stop using one, untick “In use”.', 'cetech-woocommerce-delivery-engine' ),
					'kind'         => __( 'Not saved. Choose what the new entry works like.', 'cetech-woocommerce-delivery-engine' ),
					'none_offered' => __( 'Not saved. Keep at least one entry of each list in use.', 'cetech-woocommerce-delivery-engine' ),
					default        => __( 'Not saved. The list is full. Rename an entry that is not in use instead.', 'cetech-woocommerce-delivery-engine' ),
				}
			);
		}
		$this->actions->redirect( self::SLUG );
	}

	private function render_new( Shipment $shipment ): void {
		$order = $this->workspace->orders_for( [ $shipment ] )[ $shipment->order_id ] ?? null;
		AdminPageLayout::render_page_header(
			__( 'Returns', 'cetech-woocommerce-delivery-engine' ),
			/* translators: %s: order number */
			sprintf( __( 'Record a return for order %s', 'cetech-woocommerce-delivery-engine' ), $this->workspace->order_number( $shipment, $order ) ),
			__( 'This changes no order, stock or payment. The customer sees the return with their order.', 'cetech-woocommerce-delivery-engine' ),
			[ 'label' => __( 'Back to the shipment', 'cetech-woocommerce-delivery-engine' ), 'url' => self::shipment_url( $shipment->id ) ]
		);
		if ( ! ReturnService::may_return( $shipment ) ) {
			AdminPageLayout::render_info_notice( self::refusal( ReturnRefused::NOT_SENT_YET ) );

			return;
		}
		$left = $this->service->returnable( $shipment );
		if ( [] === $left ) {
			AdminPageLayout::render_info_notice( __( 'Everything in this shipment is already in a return.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$policy = null === $order ? new ReturnPolicy() : $this->policies->for_order( $order );
		$this->render_deadline( $shipment, $policy );

		$undelivered = in_array( $shipment->status, [ ShipmentStatus::FailedAttempt, ShipmentStatus::ReturnedToStore ], true );
		AdminPageLayout::open_section( __( 'What comes back', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION, 'record' );
		echo '<input type="hidden" name="shipment_id" value="' . esc_attr( (string) $shipment->id ) . '" />';
		self::open_table( [ __( 'Product', 'cetech-woocommerce-delivery-engine' ), __( 'How many come back', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $left as $item_id => $line ) {
			/* translators: %s: product name */
			$label = sprintf( __( 'How many of %s come back', 'cetech-woocommerce-delivery-engine' ), $line['name'] );
			echo '<tr><td>' . esc_html( $line['name'] ) . '</td><td>' . self::number( "items[{$item_id}]", $label, $line['left'], $undelivered || 1 === count( $left ) ? $line['left'] : 0 ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number().
		}
		self::close_table();
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="cetech-de-return-reason">' . esc_html__( 'Reason', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-reason', 'reason', [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + $this->choices->offered( ReturnChoices::REASONS ), $undelivered ? ReturnReason::DeliveryFailed->value : '', true );
		echo '</td></tr><tr><th scope="row"><label for="cetech-de-return-method">' . esc_html__( 'How it comes back', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-method', 'method', [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + $this->choices->offered( ReturnChoices::METHODS ), $undelivered ? ReturnMethod::Undelivered->value : '', true );
		echo '</td></tr><tr><th scope="row"><label for="cetech-de-return-payer">' . esc_html__( 'Who pays for the return', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-payer', 'payer', [ 'policy' => __( 'As your returns policy says', 'cetech-woocommerce-delivery-engine' ) ] + self::labels( ReturnPayer::cases() ), 'policy' );
		echo '</td></tr>';
		self::note_rows( '', '' );
		echo '</table>';
		submit_button( __( 'Record the return', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/** Tells staff, but never stops them: the shop may always be kinder than its policy. */
	private function render_deadline( Shipment $shipment, ReturnPolicy $policy ): void {
		$received = $this->service->customer_received_at( $shipment );
		$last     = null === $received ? null : $policy->last_day( $received->setTimezone( wp_timezone() ) );
		if ( null !== $last ) {
			$over = $last->format( 'Y-m-d' ) < ( new \DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );
			$day  = ShipmentDispatchDate::to_display( $last->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ) );
			AdminPageLayout::render_info_notice(
				sprintf(
					$over
						/* translators: %s: date */
						? __( 'The days to return this order ended on %s. You can still accept it.', 'cetech-woocommerce-delivery-engine' )
						/* translators: %s: date */
						: __( 'The customer may return this order until %s.', 'cetech-woocommerce-delivery-engine' ),
					$day
				),
				$over ? 'warning' : 'info'
			);
		}
		if ( '' !== $policy->excluded ) {
			/* translators: %s: the goods, in the shop's own words */
			AdminPageLayout::render_info_notice( sprintf( __( 'Can’t come back, by the policy of this order: %s', 'cetech-woocommerce-delivery-engine' ), $policy->excluded ) );
		}
	}

	private function render_return( GoodsReturn $return ): void {
		$shipment = $this->shipments->findById( $return->shipment_id );
		$order    = ReturnService::order( $return );
		AdminPageLayout::render_page_header(
			__( 'Returns', 'cetech-woocommerce-delivery-engine' ),
			$return->reference(),
			self::state( $return ),
			null,
			[ 'label' => __( 'All returns', 'cetech-woocommerce-delivery-engine' ), 'url' => self::url() ]
		);
		self::render_steps( $return );
		if ( ReturnReason::FeeRefused === $return->reason && $return->status->is_open() && null !== $order && $this->policies->for_order( $order )->refund_all_if_fee_refused ) {
			AdminPageLayout::render_info_notice( __( 'The customer refused the onward price. Your rule: give back everything they paid, the delivery included.', 'cetech-woocommerce-delivery-engine' ), 'warning' );
		}

		if ( ReturnStatus::Requested === $return->status ) {
			$this->render_answer( $return, $shipment, $order );
		} elseif ( ReturnStatus::Received === $return->status ) {
			if ( null !== $order ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- chooses what to show.
				$this->refund_panel->render( $return, $order, wp_unslash( $_GET ), fn ( string $do ) => $this->open_form( self::ACTION, $do, $return ) );
			}
			$this->render_finish( $return, $shipment, $order );
		} elseif ( $return->status->is_open() ) {
			$this->render_arrival( $return );
		}

		AdminPageLayout::open_section( __( 'Details', 'cetech-woocommerce-delivery-engine' ) );
		$number = null === $shipment ? '#' . $return->order_id : $this->workspace->order_number( $shipment, $order );
		echo '<table class="form-table" role="presentation">';
		self::fact( __( 'Order', 'cetech-woocommerce-delivery-engine' ), $number, null === $order ? '' : $order->get_edit_order_url() );
		if ( null !== $shipment ) {
			self::fact( __( 'Shipment', 'cetech-woocommerce-delivery-engine' ), $shipment->shipment_number, self::shipment_url( $shipment->id, $return->id ) );
		}
		self::fact( __( 'Reason', 'cetech-woocommerce-delivery-engine' ), $this->choices->reason_name( $return ) );
		self::fact( __( 'The customer wrote', 'cetech-woocommerce-delivery-engine' ), ReturnRequestWords::read( $order, $return->id ) );
		self::fact( __( 'How it comes back', 'cetech-woocommerce-delivery-engine' ), $this->choices->method_name( $return ) );
		self::fact( __( 'Recorded', 'cetech-woocommerce-delivery-engine' ), ShipmentDispatchDate::to_display_with_time( $return->created_at ) );
		self::fact( __( 'Arrived', 'cetech-woocommerce-delivery-engine' ), ShipmentDispatchDate::to_display_with_time( $return->received_at ) );
		self::fact( __( 'Closed', 'cetech-woocommerce-delivery-engine' ), ShipmentDispatchDate::to_display_with_time( $return->closed_at ) );
		if ( null !== $return->refund_id ) {
			self::fact( __( 'Refund in WooCommerce', 'cetech-woocommerce-delivery-engine' ), '#' . $return->refund_id );
		}
		echo '</table>';
		self::open_table( [ __( 'Product', 'cetech-woocommerce-delivery-engine' ), ReturnStatus::Requested === $return->status ? __( 'Asked for', 'cetech-woocommerce-delivery-engine' ) : __( 'Agreed', 'cetech-woocommerce-delivery-engine' ), __( 'Arrived', 'cetech-woocommerce-delivery-engine' ), __( 'Condition', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $return->items as $item ) {
			echo '<tr><td>' . esc_html( $item->name ) . '</td><td>' . esc_html( (string) $item->quantity ) . '</td><td>' . esc_html( null === $item->received ? '—' : (string) $item->received ) . '</td><td>' . esc_html( $item->condition?->label() ?? '—' ) . '</td></tr>';
		}
		self::close_table();
		AdminPageLayout::close_section();
		if ( ReturnStatus::Requested === $return->status ) {
			return;
		}

		AdminPageLayout::open_section( __( 'Notes and cost', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION, 'notes', $return );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="cetech-de-return-payer">' . esc_html__( 'Who pays for the return', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-payer', 'payer', self::labels( ReturnPayer::cases() ), $return->payer->value );
		echo '</td></tr>';
		self::note_rows( $return->customer_note, $return->staff_note );
		echo '</table>';
		submit_button( __( 'Save', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	private function render_answer( GoodsReturn $return, ?Shipment $shipment, ?\WC_Order $order ): void {
		if ( null !== $shipment && null !== $order ) {
			$this->render_deadline( $shipment, $this->policies->for_order( $order ) );
		}
		AdminPageLayout::open_section( __( 'Accept the request', 'cetech-woocommerce-delivery-engine' ), __( 'The customer sees your answer with the order. Nothing is refunded by this.', 'cetech-woocommerce-delivery-engine' ) );
		/* translators: 1: goods, 2: reason */
		echo '<p><strong>' . esc_html( sprintf( __( '%1$s. Reason: %2$s', 'cetech-woocommerce-delivery-engine' ), self::goods( $return ), $this->choices->reason_name( $return ) ) ) . '</strong></p>';
		$words = ReturnRequestWords::read( $order, $return->id );
		if ( '' !== $words ) {
			echo '<blockquote>' . nl2br( esc_html( $words ) ) . '</blockquote>';
		}
		$this->open_form( self::ACTION, 'accept', $return );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="cetech-de-return-method">' . esc_html__( 'How it comes back', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-method', 'method', [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + $this->choices->offered( ReturnChoices::METHODS ), '', true );
		echo '</td></tr><tr><th scope="row"><label for="cetech-de-return-payer">' . esc_html__( 'Who pays for the return', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-payer', 'payer', self::labels( ReturnPayer::cases() ), $return->payer->value );
		echo '<p class="description">' . esc_html__( 'Filled in from the returns policy of this order.', 'cetech-woocommerce-delivery-engine' ) . '</p></td></tr>';
		self::note_rows( '', '' );
		echo '</table>';
		submit_button( __( 'Accept the return', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();

		AdminPageLayout::open_section( __( 'Or refuse it', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION, 'refuse', $return );
		echo '<p><label for="cetech-de-return-refuse-note">' . esc_html__( 'Tell the customer why', 'cetech-woocommerce-delivery-engine' ) . '</label></p><p><textarea class="large-text" rows="3" id="cetech-de-return-refuse-note" name="customer_note" maxlength="' . esc_attr( (string) GoodsReturn::NOTE_MAX ) . '" required></textarea></p>';
		submit_button( __( 'Refuse the request', 'cetech-woocommerce-delivery-engine' ), 'secondary' );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	private function render_arrival( GoodsReturn $return ): void {
		AdminPageLayout::open_section( __( 'When the goods arrive', 'cetech-woocommerce-delivery-engine' ), __( 'Count and check them first. Enter 0 for a product that did not arrive.', 'cetech-woocommerce-delivery-engine' ) );
		$this->open_form( self::ACTION, 'arrived', $return );
		self::open_table( [ __( 'Product', 'cetech-woocommerce-delivery-engine' ), __( 'Arrived', 'cetech-woocommerce-delivery-engine' ), __( 'Condition', 'cetech-woocommerce-delivery-engine' ) ] );
		foreach ( $return->items as $item ) {
			/* translators: %s: product name */
			$count = sprintf( __( 'How many of %s arrived', 'cetech-woocommerce-delivery-engine' ), $item->name );
			/* translators: %s: product name */
			$state = sprintf( __( 'Condition of %s', 'cetech-woocommerce-delivery-engine' ), $item->name );
			echo '<tr><td>' . esc_html( $item->name ) . '</td><td>' . self::number( "arrived[{$item->order_item_id}]", $count, $item->quantity, $item->quantity ) . '</td><td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in number().
			self::select( '', "condition[{$item->order_item_id}]", [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + self::labels( ItemCondition::cases() ), '', false, $state );
			echo '</td></tr>';
		}
		self::close_table();
		submit_button( __( 'The goods arrived', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		echo '<div style="display:flex;gap:8px;flex-wrap:wrap">';
		if ( ReturnStatus::Expected === $return->status ) {
			$this->button( $return, 'on_the_way', __( 'They are on the way back', 'cetech-woocommerce-delivery-engine' ) );
		}
		$this->button( $return, 'cancel', __( 'Cancel this return', 'cetech-woocommerce-delivery-engine' ) );
		echo '</div>';
		AdminPageLayout::close_section();
	}

	private function render_finish( GoodsReturn $return, ?Shipment $shipment, ?\WC_Order $order ): void {
		AdminPageLayout::open_section( __( 'Finish the return', 'cetech-woocommerce-delivery-engine' ) );
		if ( $return->reason->is_undelivered() && null !== $shipment && in_array( $shipment->status, [ ShipmentStatus::FailedAttempt, ShipmentStatus::Dispatched, ShipmentStatus::InTransit, ShipmentStatus::OutForDelivery ], true ) ) {
			echo '<p><a href="' . esc_url( self::shipment_url( $shipment->id, $return->id ) ) . '">' . esc_html__( 'The delivery is still open. Record there that the goods are back in the shop.', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
		echo '<p>' . esc_html__( 'For a replacement, a repair, or a refund that was already made on the WooCommerce order: choose that refund below. This part gives no money back and changes no stock.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		if ( null !== $order ) {
			echo '<p><a class="button" href="' . esc_url( $order->get_edit_order_url() ) . '">' . esc_html__( 'Open the order', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
		$this->open_form( self::ACTION, 'finish', $return );
		$refunds = [ '' => __( 'No refund', 'cetech-woocommerce-delivery-engine' ) ];
		foreach ( $this->service->refunds( $return ) as $id => $refund ) {
			/* translators: 1: refund number, 2: amount of money, 3: currency */
			$refunds[ $id ] = sprintf( __( 'Refund #%1$d: %2$s %3$s', 'cetech-woocommerce-delivery-engine' ), $id, wc_format_decimal( $refund->get_amount(), wc_get_price_decimals() ), (string) $order?->get_currency() );
		}
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="cetech-de-return-outcome">' . esc_html__( 'How it ended', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-outcome', 'outcome', [ '' => __( 'Choose…', 'cetech-woocommerce-delivery-engine' ) ] + self::labels( ReturnOutcome::cases() ), '', true );
		echo '</td></tr><tr><th scope="row"><label for="cetech-de-return-refund">' . esc_html__( 'Refund in WooCommerce', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		self::select( 'cetech-de-return-refund', 'refund_id', $refunds, '' );
		echo '</td></tr></table>';
		submit_button( __( 'Finish the return', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		$this->button( $return, 'not_here', __( 'Marked by mistake: the goods are not here', 'cetech-woocommerce-delivery-engine' ) );
		AdminPageLayout::close_section();
	}

	/** In Delivery Work: goods that came back wait for a decision that no shipment shows. */
	public function render_waiting_returns(): void {
		$asked = count( $this->returns->with_status( [ ReturnStatus::Requested ], self::OPEN_LIMIT ) );

		if ( $asked > 0 ) {
			AdminPageLayout::render_warning(
				/* translators: %d: number of returns */
				sprintf( _n( '%d customer asks for a return', '%d customers ask for a return', $asked, 'cetech-woocommerce-delivery-engine' ), $asked ),
				__( 'They wait for your answer: accept or refuse.', 'cetech-woocommerce-delivery-engine' ),
				__( 'Open Returns', 'cetech-woocommerce-delivery-engine' ),
				self::url()
			);
		}

		$count = count( $this->returns->with_status( [ ReturnStatus::Received ], self::OPEN_LIMIT ) );

		if ( $count < 1 ) {
			return;
		}

		AdminPageLayout::render_warning(
			/* translators: %d: number of returns */
			sprintf( _n( '%d return has arrived and waits for a decision', '%d returns have arrived and wait for a decision', $count, 'cetech-woocommerce-delivery-engine' ), $count ),
			__( 'Check the goods, refund or replace, and finish the return.', 'cetech-woocommerce-delivery-engine' ),
			__( 'Open Returns', 'cetech-woocommerce-delivery-engine' ),
			self::url()
		);
	}

	/** The three steps of a return, with where this one is. */
	private static function render_steps( GoodsReturn $return ): void {
		if ( ReturnStatus::Cancelled === $return->status ) {
			return;
		}

		$here = match ( $return->status ) {
			ReturnStatus::Requested => 0,
			ReturnStatus::Received  => 2,
			ReturnStatus::Completed => 3,
			default                 => 1,
		};

		echo '<ol class="cetech-de-guide-steps" aria-label="' . esc_attr__( 'Steps of this return', 'cetech-woocommerce-delivery-engine' ) . '">';
		foreach ( [ $return->is_from_customer() ? __( 'Answer the request', 'cetech-woocommerce-delivery-engine' ) : __( 'Record the return', 'cetech-woocommerce-delivery-engine' ), __( 'Check the goods when they arrive', 'cetech-woocommerce-delivery-engine' ), __( 'Decide what happens', 'cetech-woocommerce-delivery-engine' ) ] as $index => $name ) {
			[ $class, $mark, $state ] = match ( true ) {
				$index < $here   => [ 'is-done', '✓', __( 'Done', 'cetech-woocommerce-delivery-engine' ) ],
				$index === $here => [ 'is-here', (string) ( $index + 1 ), 1 === $here ? __( 'Waiting', 'cetech-woocommerce-delivery-engine' ) : __( 'You are here', 'cetech-woocommerce-delivery-engine' ) ],
				default          => [ 'is-later', (string) ( $index + 1 ), __( 'Later', 'cetech-woocommerce-delivery-engine' ) ],
			};
			echo '<li class="' . esc_attr( $class ) . '"' . ( $index === $here ? ' aria-current="step"' : '' ) . '><span class="cetech-de-guide-step-mark" aria-hidden="true">' . esc_html( $mark ) . '</span><span class="cetech-de-guide-step-text"><span class="cetech-de-guide-step-name">' . esc_html( $name ) . '</span><span class="cetech-de-guide-step-state">' . esc_html( $state ) . '</span></span></li>';
		}
		echo '</ol>';
	}

	/** On the shipment's own page: its returns, and the way to record one. */
	public function render_shipment_panel( mixed $shipment ): void {
		if ( ! $shipment instanceof Shipment || ! current_user_can( self::CAPABILITY ) || ! ReturnService::may_return( $shipment ) ) {
			return;
		}
		AdminPageLayout::open_section( __( 'Returns', 'cetech-woocommerce-delivery-engine' ) );
		foreach ( $this->returns->for_shipment( $shipment->id ) as $return ) {
			echo '<p><a href="' . esc_url( self::url( [ 'return' => $return->id ] ) ) . '">' . esc_html( $return->reference() ) . '</a>: ' . esc_html( self::goods( $return ) . '. ' . self::state( $return ) ) . '</p>';
		}
		if ( [] !== $this->service->returnable( $shipment ) ) {
			echo '<p><a class="button" href="' . esc_url( self::url( [ 'shipment' => $shipment->id ] ) ) . '">' . esc_html__( 'Record a return', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		}
		AdminPageLayout::close_section();
	}

	private static function refusal( string $reason ): string {
		return match ( $reason ) {
			ReturnRefused::NOT_FOUND       => __( 'That return or shipment could not be found.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::NOT_SENT_YET    => __( 'These goods have not left the shop yet, so nothing can come back. Cancel the shipment instead.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::NO_ITEMS        => __( 'Not saved. Enter how many come back for at least one product.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::TOO_MANY        => __( 'Not saved. More would come back than was sent. Check the other returns of this shipment.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::INCOMPLETE      => __( 'Not saved. Something is not filled in: choose an answer in every list, and enter how many arrived.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::CHANGED         => __( 'Not saved. Someone else changed this return while the page was open. Look at it again.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::NEEDS_MESSAGE   => __( 'Not saved. Tell the customer why you refuse.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::REFUND_AMOUNT   => __( 'Nothing was refunded. The amount is no longer right, or this payment method can’t send it. Work it out again.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::REFUND_FAILED   => __( 'The refund was not made and the return is still open. Before you try again, look at the order and at your payment provider, so that nothing is paid twice.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::REFUND_NOT_LINKED => __( 'The refund was made, but the return could not be finished. Do not refund again: choose the refund below and finish the return.', 'cetech-woocommerce-delivery-engine' ),
			ReturnRefused::REFUND_REQUIRED => __( 'Not saved. Make the refund on the WooCommerce order first, then choose it here.', 'cetech-woocommerce-delivery-engine' ),
			default                        => __( 'Not saved. This step is not possible for this return now.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private static function state( GoodsReturn $return ): string {
		if ( $return->was_refused() ) {
			return __( 'Request refused', 'cetech-woocommerce-delivery-engine' );
		}

		return null === $return->outcome ? $return->status->label() : $return->status->label() . ': ' . $return->outcome->label();
	}

	private static function goods( GoodsReturn $return ): string {
		return ReturnWording::goods( $return );
	}

	private static function shipment_url( int $shipment_id, int $return_id = 0 ): string {
		return StaffReturn::to( StaffReturn::RETURNS, [ 'return' => $return_id > 0 ? $return_id : '' ] )->shipment_url( $shipment_id );
	}

	private function button( GoodsReturn $return, string $do, string $label ): void {
		$this->open_form( self::ACTION, $do, $return );
		submit_button( $label, 'secondary', 'submit', false );
		echo '</form>';
	}

	private function open_form( string $action, string $do = '', ?GoodsReturn $return = null ): void {
		echo '<form method="post" action="' . esc_url( self::url() ) . '">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
		if ( null !== $return ) {
			echo '<input type="hidden" name="return_id" value="' . esc_attr( (string) $return->id ) . '" /><input type="hidden" name="revision" value="' . esc_attr( (string) $return->revision ) . '" />';
		}
	}

	private static function note_rows( string $customer_note, string $staff_note ): void {
		self::textarea_row( 'customer_note', __( 'Message to the customer', 'cetech-woocommerce-delivery-engine' ), $customer_note, __( 'Optional. The customer sees it with the return.', 'cetech-woocommerce-delivery-engine' ), GoodsReturn::NOTE_MAX );
		self::textarea_row( 'staff_note', __( 'Note for staff', 'cetech-woocommerce-delivery-engine' ), $staff_note, __( 'Optional. The customer never sees it.', 'cetech-woocommerce-delivery-engine' ), GoodsReturn::NOTE_MAX );
	}

	private static function textarea_row( string $name, string $label, string $value, string $help, int $max ): void {
		$id = 'cetech-de-return-' . str_replace( '_', '-', $name );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><textarea class="large-text" rows="3" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) $max ) . '">' . esc_textarea( $value ) . '</textarea>';
		echo '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>';
		echo '</td></tr>';
	}

	private static function checkbox( string $name, bool $on, string $label ): void {
		echo '<p><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" ' . checked( $on, true, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
	}

	private static function number( string $name, string $label, int $max, int $value ): string {
		return '<input type="number" class="small-text" min="0" max="' . esc_attr( (string) $max ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" aria-label="' . esc_attr( $label ) . '" /> / ' . esc_html( (string) $max );
	}

	/** @param array<int|string, string> $options */
	private static function select( string $id, string $name, array $options, string $chosen, bool $required = false, string $aria_label = '' ): void {
		echo '<select name="' . esc_attr( $name ) . '"' . ( '' === $id ? '' : ' id="' . esc_attr( $id ) . '"' ) . ( '' === $aria_label ? '' : ' aria-label="' . esc_attr( $aria_label ) . '"' ) . ( $required ? ' required' : '' ) . '>';
		foreach ( $options as $value => $label ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $value, $chosen, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * @param array<ReturnPayer|ReturnOutcome|ItemCondition> $cases
	 * @return array<string, string>
	 */
	private static function labels( array $cases ): array {
		$out = [];
		foreach ( $cases as $case ) {
			$out[ $case->value ] = $case->label();
		}

		return $out;
	}

	private static function fact( string $label, string $value, string $url = '' ): void {
		if ( '' !== $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . ( '' === $url ? esc_html( $value ) : '<a href="' . esc_url( $url ) . '">' . esc_html( $value ) . '</a>' ) . '</td></tr>';
		}
	}

	/** @param list<string> $headers */
	private static function open_table( array $headers ): void {
		echo '<div class="cetech-de-admin-table-wrap" style="overflow-x:auto"><table class="widefat striped cetech-de-admin-table"><thead><tr>';
		foreach ( $headers as $header ) {
			echo '<th scope="col" style="white-space:nowrap">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	private static function close_table(): void {
		echo '</tbody></table></div>';
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<int, int> Only whole numbers. Anything else is left out, and is then refused as missing.
	 */
	public static function quantities( array $post, string $name ): array {
		$out = [];
		foreach ( is_array( $post[ $name ] ?? null ) ? $post[ $name ] : [] as $id => $value ) {
			if ( is_string( $value ) && 1 === preg_match( '/\A[0-9]{1,9}\z/D', trim( $value ) ) ) {
				$out[ absint( $id ) ] = (int) trim( $value );
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $post
	 * @return array<int, ItemCondition>
	 */
	private static function conditions( array $post ): array {
		$out = [];
		foreach ( is_array( $post['condition'] ?? null ) ? $post['condition'] : [] as $id => $value ) {
			$condition = is_string( $value ) ? ItemCondition::tryFrom( $value ) : null;
			if ( null !== $condition ) {
				$out[ absint( $id ) ] = $condition;
			}
		}

		return $out;
	}

	/** @param array<string, mixed> $values */
	private static function text( array $values, string $name ): string {
		return isset( $values[ $name ] ) && is_string( $values[ $name ] ) ? trim( $values[ $name ] ) : '';
	}

	/** @param array<string, mixed> $values */
	private static function long_text( array $values, string $name ): string {
		return sanitize_textarea_field( self::text( $values, $name ) );
	}
}
