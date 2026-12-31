<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Core\Capabilities\RoleAccessService;
use CetechDeliveryEngine\Application\Configuration\OperationalStateService;
use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Application\Privacy\DeliveryDetailsRetention;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\ContactNumber;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Application\Shipping\WooCommerceShippingReadiness;
use CetechDeliveryEngine\Application\WhatsApp\OrderConfirmationSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\RefusedCheckoutEmailsModule;
use CetechDeliveryEngine\Bootstrap\Uninstaller;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Integrations\Status\IntegrationStatus;
use CetechDeliveryEngine\Integrations\Status\IntegrationStatusCatalog;

/**
 * Friendly delivery settings page for store administrators.
 */
final class DeliverySettingsPage {

	public const SLUG = 'cetech-delivery-engine-settings';

	private const ACTION_SAVE = 'cetech_de_save_delivery_settings';

	private const ACTION_SETUP_AGAIN = 'cetech_de_run_setup_guide_again';

	private const ACTION_ACTIVATE = 'cetech_de_activate_delivery_engine';

	/**
	 * Ordinary Settings checkboxes. Internal runtime/compatibility flags are not written from this form.
	 *
	 * @var list<string>
	 */
	private const ADMINISTRATOR_EDITABLE_FLAGS = [
		'enable_customer_order_delivery_summary',
		'enable_customer_email_delivery_summary',
		'enable_order_delivery_snapshot_persistence',
		'enable_pickup_schedule',
		'enable_shipment_records',
		'enable_tracking_links',
		'enable_pickup_collection',
		'enable_shipment_status_emails',
		'enable_complete_order_on_delivery',
		'enable_delivery_status_page',
		'enable_whatsapp_updates',
		'enable_whatsapp_order_confirmation',
		'enable_clean_start',
		'enable_search_delivery_details',
		'enable_delivery_fee_after_order',
		'enable_rider_page',
		'enable_delivery_labels',
		'enable_returns',
		'enable_return_requests',
		'enable_product_messages',
		'enable_refused_checkout_emails',
		'enable_company_days',
	];

	public function __construct(
		private FeatureFlags $feature_flags,
		private Requirements $requirements,
		private RateCardRepositoryInterface $rate_card_repository,
		private ShippingRateCalculationGate $shipping_gate,
		private AdminActionHandler $action_handler,
		private ?SetupWizardProgress $wizard_progress = null,
		private ?ClassicCheckoutRuntimeActivation $runtime = null,
		private ?WooCommerceShippingReadiness $shipping_readiness = null,
		private ?SiteWideDefaultsSettings $defaults_settings = null,
		private ?OperationalStateService $operational_state = null,
		private ?RoleAccessService $role_access = null,
		private ?IntegrationStatusCatalog $integration_status = null,
		private ?EmergencyControlSettings $emergency_control = null,
		private ?QuotePlacementSettings $quote_placement = null,
		private ?CashOnDeliveryGateways $cash_on_delivery = null,
		private ContactNumber $contact_number = new ContactNumber(),
		private DeliveryStatusSettings $delivery_status = new DeliveryStatusSettings(),
		private DeliveryDetailsRetention $details_retention = new DeliveryDetailsRetention(),
		private ?FullDeleteSettings $full_delete = null,
		private RefusedCheckoutEmailSettings $refused_checkouts = new RefusedCheckoutEmailSettings(),
		private OrderConfirmationSettingsRows $order_confirmation = new OrderConfirmationSettingsRows()
	) {
	}

	public function handle_actions(): void {
		$this->emergency_control?->handle_actions();
		$this->quote_placement?->handle_actions();
		$this->full_delete?->handle_actions();
		$this->refused_checkouts->handle_actions( $this->action_handler );
		if ( $this->action_handler->verify_post( self::ACTION_SAVE, self::ACTION_SAVE, 'manage_delivery_settings', self::SLUG ) ) {
			$this->handle_save();
		}

		if ( $this->action_handler->verify_post( self::ACTION_SETUP_AGAIN, self::ACTION_SETUP_AGAIN, 'manage_delivery_settings', self::SLUG ) ) {
			$this->handle_setup_again();
		}

		if ( $this->action_handler->verify_post( self::ACTION_ACTIVATE, self::ACTION_ACTIVATE, 'manage_delivery_settings', self::SLUG ) ) {
			$this->handle_activate();
		}
	}

	public function render(): void {
		AdminPageAccess::require_capability( 'manage_delivery_settings' );

		$this->action_handler->notices()->render_notices();

		$flags  = $this->feature_flags->all();
		$state  = $this->build_summary_state( $flags );
		$delete = (bool) (int) get_option( Uninstaller::DELETE_DATA_OPTION, 0 );

		AdminPageLayout::open_page();
		AdminPageLayout::render_page_header(
			__( 'Delivery configuration', 'cetech-woocommerce-delivery-engine' ),
			__( 'Settings', 'cetech-woocommerce-delivery-engine' ),
			__( 'Control how the Delivery Engine works across your store.', 'cetech-woocommerce-delivery-engine' ),
			[
				'label' => __( 'Back to Overview', 'cetech-woocommerce-delivery-engine' ),
				'url'   => AdminPageRenderer::list_url( AdminMenu::PARENT_SLUG ),
			]
		);
		PluginIdentityBadge::render();
		$this->full_delete?->render_pending_warning();

		$shipping_ready = $this->shipping_readiness?->is_ready() ?? false;
		$runtime_active = $this->runtime?->is_active() ?? false;
		$setup_complete = $this->defaults_settings?->is_setup_complete() ?? false;
		$op             = $this->operational_state?->current();
		$primary        = $this->defaults_settings?->primary_profile_key();
		$primary_label  = FulfilmentProfileRegistry::get( (string) $primary )?->label ?? __( 'Not chosen', 'cetech-woocommerce-delivery-engine' );
		$status_label   = $op?->settings_status_label
			?? ( $runtime_active
				? __( 'Active', 'cetech-woocommerce-delivery-engine' )
				: __( 'Not active', 'cetech-woocommerce-delivery-engine' ) );
		$status_empty   = $op
			? ! $op->customers_use_sitewide_runtime()
			: ! $runtime_active;

		AdminPageLayout::open_section(
			__( 'General', 'cetech-woocommerce-delivery-engine' ),
			__( 'Delivery Engine status and store setup.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminPageLayout::render_summary_stats(
			[
				[
					'label' => __( 'Delivery Engine status', 'cetech-woocommerce-delivery-engine' ),
					'value' => $status_label,
					'empty' => $status_empty,
				],
				[
					'label' => __( 'Primary fulfilment', 'cetech-woocommerce-delivery-engine' ),
					'value' => $primary_label,
				],
				[
					'label' => __( 'Setup', 'cetech-woocommerce-delivery-engine' ),
					'value' => $setup_complete
						? __( 'Complete', 'cetech-woocommerce-delivery-engine' )
						: __( 'In progress', 'cetech-woocommerce-delivery-engine' ),
					'empty' => ! $setup_complete,
				],
				[
					'label' => __( 'WooCommerce shipping', 'cetech-woocommerce-delivery-engine' ),
					'value' => $shipping_ready
						? __( 'Ready', 'cetech-woocommerce-delivery-engine' )
						: __( 'Action needed', 'cetech-woocommerce-delivery-engine' ),
					'empty' => ! $shipping_ready,
				],
			]
		);
		if ( null !== $op ) {
			echo '<p class="description">' . esc_html( $op->settings_status_detail ) . '</p>';
		}
		if ( ! $shipping_ready ) {
			AdminPageLayout::render_warning(
				__( 'WooCommerce shipping needs configuration', 'cetech-woocommerce-delivery-engine' ),
				$this->shipping_readiness?->explanation() ?? $state['checkout_warning'],
				__( 'Configure WooCommerce Shipping', 'cetech-woocommerce-delivery-engine' ),
				$this->shipping_readiness?->settings_url() ?? $this->woocommerce_shipping_settings_url()
			);
		}
		if ( $setup_complete && $shipping_ready && ! $runtime_active && null !== $this->runtime ) {
			echo '<form method="post" action="">';
			AdminFormHelper::nonce_field( self::ACTION_ACTIVATE );
			echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_ACTIVATE ) . '" />';
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Activate Delivery Engine', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
			echo '<p class="description">' . esc_html__( 'This also turns on delivery details on order pages and in emails, pickup hours, shipment records, store pickup records and delivery emails to customers. You can turn each of them off below.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			echo '</form>';
		}
		AdminPageLayout::close_section();

		$this->emergency_control?->render();

		echo '<form id="cetech-de-settings-form" method="post" action="">';
		AdminFormHelper::nonce_field( self::ACTION_SAVE );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_SAVE ) . '" />';

		AdminPageLayout::open_section(
			__( 'Basic settings', 'cetech-woocommerce-delivery-engine' ),
			__( 'These are the settings most shops need. Everything else is under Advanced settings below.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminPageLayout::open_form_panel(
			__( 'Customer experience', 'cetech-woocommerce-delivery-engine' ),
			__( 'What customers see in their order and in emails.', 'cetech-woocommerce-delivery-engine' )
		);
		foreach ( $this->customer_experience_settings() as $setting ) {
			$this->render_setting_checkbox( $setting, $flags );
		}
		$this->render_contact_number();
		AdminPageLayout::close_form_panel();

		AdminPageLayout::open_form_panel(
			__( 'Orders', 'cetech-woocommerce-delivery-engine' ),
			__( 'What staff do after a customer orders.', 'cetech-woocommerce-delivery-engine' )
		);
		foreach ( $this->order_work_settings() as $setting ) {
			$this->render_setting_checkbox( $setting, $flags );
		}
		$this->render_cash_on_delivery_methods();
		AdminPageLayout::close_form_panel();
		AdminPageLayout::close_section();

		AdminPageLayout::open_advanced(
			__( 'Advanced settings', 'cetech-woocommerce-delivery-engine' ),
			'cetech-de-advanced-settings'
		);
		echo '<p class="description">' . esc_html__(
			'Most shops never need to change these. The button below saves the basic and the advanced settings together.',
			'cetech-woocommerce-delivery-engine'
		) . '</p>';

		AdminPageLayout::open_form_panel(
			__( 'Order details', 'cetech-woocommerce-delivery-engine' )
		);
		foreach ( $this->advanced_order_settings() as $setting ) {
			$this->render_setting_checkbox( $setting, $flags );
		}
		$this->delivery_status->render_rows();
		AdminPageLayout::close_form_panel();

		AdminPageLayout::open_form_panel(
			__( 'Refused checkouts', 'cetech-woocommerce-delivery-engine' ),
			__( 'Who hears about it when customers can’t order. Needs Attention lists them as well.', 'cetech-woocommerce-delivery-engine' )
		);
		$this->render_setting_checkbox(
			[
				'flag'        => RefusedCheckoutEmailsModule::SWITCH,
				'label'       => __( 'Email staff when checkout refuses customers', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sends a short email to the addresses below when the delivery check stops customers from ordering, so that somebody hears of it who is not in WordPress. At most one email an hour about the same problem, and one a day while checkout is paused. It holds no customer details.', 'cetech-woocommerce-delivery-engine' ),
			],
			$flags
		);
		$this->refused_checkouts->render_rows( $flags[ RefusedCheckoutEmailsModule::SWITCH ] );
		AdminPageLayout::close_form_panel();

		AdminPageLayout::open_form_panel(
			__( 'Order confirmation by WhatsApp', 'cetech-woocommerce-delivery-engine' ),
			__( 'Customers send you their order confirmation from their own WhatsApp after they order. Always check the payment on the order itself, because a customer can change the message before sending it.', 'cetech-woocommerce-delivery-engine' )
		);
		$this->render_setting_checkbox(
			[ 'flag' => OrderConfirmationSettings::FLAG ] + FeatureFlagLabels::describe( OrderConfirmationSettings::FLAG ),
			$flags
		);
		$this->order_confirmation->render();
		AdminPageLayout::close_form_panel();

		$this->render_access_section();

		AdminPageLayout::open_form_panel(
			__( 'Data tools', 'cetech-woocommerce-delivery-engine' ),
			__( 'Tools that change stored data. Only administrators can use them.', 'cetech-woocommerce-delivery-engine' )
		);
		foreach ( $this->data_tool_settings() as $setting ) {
			$this->render_setting_checkbox( $setting, $flags );
		}
		$this->render_details_retention();
		AdminPageLayout::close_form_panel();

		AdminPageLayout::open_form_panel(
			__( 'Maintenance', 'cetech-woocommerce-delivery-engine' ),
			__( 'What happens when you uninstall the plugin.', 'cetech-woocommerce-delivery-engine' )
		);
		AdminFormHelper::checkbox_field(
			'delete_data_on_uninstall',
			__( 'Remove temporary data and permissions when uninstalling.', 'cetech-woocommerce-delivery-engine' ),
			$delete,
			__( 'Removes temporary data and the Delivery Engine permissions of each role. Your settings, orders and shipments are kept.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '<tr><th scope="row"></th><td>';
		AdminPageLayout::open_technical_details();
		echo '<p class="description cetech-de-setting-code">' . esc_html(
			Uninstaller::DELETE_DATA_OPTION
		) . '</p>';
		AdminPageLayout::close_technical_details();
		echo '</td></tr>';
		AdminPageLayout::close_form_panel();
		AdminPageLayout::close_advanced();

		echo '<div class="cetech-de-form-actions">';
		submit_button( __( 'Save Changes', 'cetech-woocommerce-delivery-engine' ) );
		echo '</div></form>';
		$this->refused_checkouts->render_test_form();

		$this->quote_placement?->render();

		AdminPageLayout::open_section(
			__( 'Setup Guide', 'cetech-woocommerce-delivery-engine' ),
			__( 'Go through the setup steps again. Nothing is reset.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '<form method="post" action="">';
		AdminFormHelper::nonce_field( self::ACTION_SETUP_AGAIN );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_SETUP_AGAIN ) . '" />';
		echo '<p><button type="submit" class="button">' . esc_html( AdminLanguage::run_setup_guide_again() ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'Your current settings are shown at each step, so you can check or change them.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</form>';
		AdminPageLayout::close_section();

		AdminPageLayout::open_advanced( __( 'Status and support information', 'cetech-woocommerce-delivery-engine' ), 'cetech-de-support-information' );
		echo '<p class="description">' . esc_html__( 'For checking only. Nothing here changes your shop.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$this->render_storefront_status_section( $flags );
		$this->render_integrations_status_section();

		if ( current_user_can( Capabilities::DIAGNOSTICS ) ) {
			echo '<p><a class="button button-secondary" href="' . esc_url( AdminPageRenderer::list_url( AdminMenu::SYSTEM_STATUS_SLUG ) ) . '">' . esc_html__( 'Open Technical Diagnostics', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Details that support staff may ask for. Opening that page changes nothing.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		AdminPageLayout::close_advanced();

		$this->full_delete?->render();

		$this->render_help_section();

		AdminPageLayout::close_page();
	}

	private function handle_save(): void {
		$errors = [];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_flags = isset( $_POST['flags'] ) && is_array( $_POST['flags'] ) ? wp_unslash( $_POST['flags'] ) : [];

		foreach ( self::ADMINISTRATOR_EDITABLE_FLAGS as $flag ) {
			$enabled = isset( $raw_flags[ $flag ] ) && '1' === (string) $raw_flags[ $flag ];
			$this->feature_flags->set( $flag, $enabled );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$delete_on_uninstall = isset( $_POST['delete_data_on_uninstall'] );
		update_option( Uninstaller::DELETE_DATA_OPTION, $delete_on_uninstall ? 1 : 0, false );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( null !== $this->cash_on_delivery && isset( $_POST['cash_on_delivery_present'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$methods = $_POST['cash_on_delivery_methods'] ?? [];
			$this->cash_on_delivery->save_chosen( is_array( $methods ) ? wp_unslash( $methods ) : [] );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST['contact_number'] ) && is_string( $_POST['contact_number'] ) && ! $this->contact_number->save( wp_unslash( $_POST['contact_number'] ) ) ) {
			$errors[] = __( 'The contact phone number was not saved. Use digits, spaces and an optional + at the start.', 'cetech-woocommerce-delivery-engine' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		foreach ( $this->delivery_status->save( wp_unslash( $_POST ), $this->feature_flags->is_enabled( 'enable_delivery_status_page' ) ) as $error ) {
			$errors[] = $error;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$not_saved = $this->order_confirmation->save( wp_unslash( $_POST ) );
		if ( '' !== $not_saved ) {
			$errors[] = $not_saved;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( isset( $_POST[ DeliveryDetailsRetention::OPTION_NAME ] ) && current_user_can( 'manage_options' ) && ! $this->details_retention->save( wp_unslash( $_POST[ DeliveryDetailsRetention::OPTION_NAME ] ) ) ) {
			$errors[] = __( 'The time to keep delivery details was not saved. Choose one of the listed times.', 'cetech-woocommerce-delivery-engine' );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$error = $this->refused_checkouts->save( wp_unslash( $_POST ) );
		if ( '' !== $error ) {
			$errors[] = $error;
		}

		if ( null !== $this->role_access && $this->role_access->can_edit() && isset( $_POST['access'] ) && is_array( $_POST['access'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			$this->role_access->apply( wp_unslash( $_POST['access'] ) );
		}

		// One message at a time is shown, so what went wrong must not be followed by "saved".
		if ( [] === $errors ) {
			$this->action_handler->notices()->flash_success( __( 'Delivery settings saved.', 'cetech-woocommerce-delivery-engine' ) );
		} else {
			$errors[] = __( 'Your other changes were saved.', 'cetech-woocommerce-delivery-engine' );
			$this->action_handler->notices()->flash_error( implode( ' ', $errors ) );
		}
		$this->action_handler->redirect( self::SLUG );
	}

	private function handle_activate(): void {
		if ( null === $this->runtime || ! $this->runtime->can_activate() ) {
			$this->action_handler->notices()->flash_error( __( 'Finish delivery setup before activating the Delivery Engine for customers.', 'cetech-woocommerce-delivery-engine' ) );
			$this->action_handler->redirect( self::SLUG );
			return;
		}

		if ( null !== $this->shipping_readiness && ! $this->shipping_readiness->is_ready() ) {
			$this->action_handler->notices()->flash_error( $this->shipping_readiness->explanation() );
			$this->action_handler->redirect( self::SLUG );
			return;
		}

		$this->runtime->activate();
		$this->action_handler->notices()->flash_success( __( 'The Delivery Engine is active. Customers can now choose a delivery at checkout.', 'cetech-woocommerce-delivery-engine' ) );
		$this->action_handler->redirect( self::SLUG );
	}

	private function handle_setup_again(): void {
		if ( null !== $this->wizard_progress ) {
			$this->wizard_progress->begin_review();
		}

		$this->action_handler->notices()->flash_success(
			__( 'The Setup Guide shows your current settings. Your Product Exceptions are not changed.', 'cetech-woocommerce-delivery-engine' )
		);
		$this->action_handler->redirect( SetupWizardPage::SLUG, [ 'step' => 1 ] );
	}

	/**
	 * @param array<string, bool> $flags
	 *
	 * @return array{
	 *     engine_status: string,
	 *     checkout_visibility: string,
	 *     checkout_ready: bool,
	 *     rate_calculation: string,
	 *     rates_ready: bool,
	 *     checkout_warning: string
	 * }
	 */
	private function build_summary_state( array $flags ): array {
		$woocommerce_active = $this->requirements->is_woocommerce_active();
		$checkout_ready     = $this->shipping_gate->is_runtime_active();
		$active_rate_cards  = $this->count_active_rate_cards();
		$rates_ready        = $flags[ ShippingRateCalculationGate::SHIPPING_FLAG ] && $active_rate_cards > 0;

		$checkout_warning = __( 'Customers do not see delivery prices at checkout until setup is finished and you have a Delivery Charge.', 'cetech-woocommerce-delivery-engine' );

		if ( $flags[ ShippingRateCalculationGate::SHIPPING_FLAG ] && ! $this->shipping_gate->is_upstream_ready() ) {
			$checkout_warning = __( 'Delivery prices are on, but customers can’t choose a delivery yet. Finish the Setup Guide and activate the Delivery Engine.', 'cetech-woocommerce-delivery-engine' );
		} elseif ( ! $flags[ ShippingRateCalculationGate::SHIPPING_FLAG ] ) {
			$checkout_warning = __( 'Activate the Delivery Engine when you are ready for customers to see delivery prices.', 'cetech-woocommerce-delivery-engine' );
		} elseif ( 0 === $active_rate_cards ) {
			$checkout_warning = __( 'Add at least one active Delivery Charge so checkout has a delivery price to show.', 'cetech-woocommerce-delivery-engine' );
		} elseif ( ! $woocommerce_active ) {
			$checkout_warning = __( 'WooCommerce must be active before delivery options can appear at checkout.', 'cetech-woocommerce-delivery-engine' );
		}

		return [
			'engine_status'       => $woocommerce_active
				? __( 'Active', 'cetech-woocommerce-delivery-engine' )
				: __( 'Not active', 'cetech-woocommerce-delivery-engine' ),
			'checkout_visibility' => $checkout_ready
				? __( 'Ready', 'cetech-woocommerce-delivery-engine' )
				: __( 'Not showing yet', 'cetech-woocommerce-delivery-engine' ),
			'checkout_ready'      => $checkout_ready,
			'rate_calculation'    => $rates_ready
				? __( 'Ready', 'cetech-woocommerce-delivery-engine' )
				: __( 'Needs setup', 'cetech-woocommerce-delivery-engine' ),
			'rates_ready'         => $rates_ready,
			'checkout_warning'    => $checkout_warning,
		];
	}

	private function count_active_rate_cards(): int {
		$count = 0;

		foreach ( $this->rate_card_repository->list( [ 'limit' => 500 ] ) as $rate_card ) {
			if ( RecordStatus::Active->value === (string) ( $rate_card['status'] ?? '' ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * @param array<string, bool> $flags
	 */
	private function render_storefront_status_section( array $flags ): void {
		$ecr_active      = ! empty( $flags[ ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG ] );
		$variable_active = $ecr_active && ! empty( $flags[ ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG ] );
		$blocks          = $this->integration_status?->blocks();
		$runtime_active  = $this->runtime?->is_active() ?? false;

		AdminPageLayout::open_section(
			__( 'Checkout and storefront', 'cetech-woocommerce-delivery-engine' ),
			__( 'Which kinds of checkout page work with the Delivery Engine.', 'cetech-woocommerce-delivery-engine' )
		);

		echo '<table class="widefat striped cetech-de-integration-status"><thead><tr>';
		echo '<th>' . esc_html__( 'What', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Currently in use', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '</tr></thead><tbody>';

		echo '<tr><th scope="row">' . esc_html__( 'Classic WooCommerce checkout', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<td>' . esc_html__( 'Supported', 'cetech-woocommerce-delivery-engine' ) . '</td>';
		echo '<td>' . esc_html__( 'Automatically available', 'cetech-woocommerce-delivery-engine' ) . '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Site-wide Defaults at checkout', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<td>' . esc_html( $ecr_active ? __( 'Active', 'cetech-woocommerce-delivery-engine' ) : __( 'Not active yet. Use the “Activate Delivery Engine” button', 'cetech-woocommerce-delivery-engine' ) ) . '</td>';
		echo '<td>' . esc_html( $runtime_active ? __( 'Yes', 'cetech-woocommerce-delivery-engine' ) : __( 'No', 'cetech-woocommerce-delivery-engine' ) ) . '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Product variations use the defaults', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<td>' . esc_html( $variable_active ? __( 'Active', 'cetech-woocommerce-delivery-engine' ) : __( 'Starts together with Site-wide Defaults', 'cetech-woocommerce-delivery-engine' ) ) . '</td>';
		echo '<td>' . esc_html( $variable_active ? __( 'Yes', 'cetech-woocommerce-delivery-engine' ) : __( 'No', 'cetech-woocommerce-delivery-engine' ) ) . '</td></tr>';

		$blocks_status = $blocks?->state_label() ?? __( 'Supported', 'cetech-woocommerce-delivery-engine' );
		$blocks_in_use = $blocks?->currently_in_use_label() ?? __( 'No', 'cetech-woocommerce-delivery-engine' );
		echo '<tr><th scope="row">' . esc_html__( 'WooCommerce Cart & Checkout Blocks', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<td>' . esc_html( $blocks_status ) . '</td>';
		echo '<td>' . esc_html( $blocks_in_use ) . '</td></tr>';

		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__(
			'Every kind of checkout page uses the same delivery prices and checks. Only support can turn Site-wide Defaults off again.',
			'cetech-woocommerce-delivery-engine'
		) . '</p>';
		AdminPageLayout::close_section();
	}

	private function render_integrations_status_section(): void {
		AdminPageLayout::open_section(
			__( 'Optional integrations', 'cetech-woocommerce-delivery-engine' ),
			__( 'Other plugins and themes found on your site, and whether the Delivery Engine has special support for them.', 'cetech-woocommerce-delivery-engine' )
		);

		$statuses = $this->integration_status?->all() ?? [];

		echo '<table class="widefat striped cetech-de-integration-status"><thead><tr>';
		echo '<th>' . esc_html__( 'Integration', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Status', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Version', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Special support', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '<th>' . esc_html__( 'Currently in use', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( [] === $statuses ) {
			echo '<tr><td colspan="5">' . esc_html__( 'This information is not available right now.', 'cetech-woocommerce-delivery-engine' ) . '</td></tr>';
		}

		foreach ( $statuses as $status ) {
			if ( ! $status instanceof IntegrationStatus || 'blocks' === $status->key ) {
				continue;
			}

			echo '<tr>';
			echo '<th scope="row">' . esc_html( $status->label ) . '</th>';
			echo '<td>' . esc_html( $status->state_label() ) . '</td>';
			echo '<td>' . esc_html( $status->version ?? '—' ) . '</td>';
			echo '<td>' . esc_html( $status->adapter_label() ) . '</td>';
			echo '<td>' . esc_html( $status->currently_in_use_label() ) . '</td>';
			echo '</tr>';
			echo '<tr class="cetech-de-integration-status__detail"><td colspan="5"><p class="description">' . esc_html( $status->detail ) . '</p></td></tr>';
		}

		echo '</tbody></table>';
		AdminPageLayout::close_section();
	}

	/**
	 * @param array{flag: string, label: string, description: string, caution?: string} $setting
	 * @param array<string, bool>                                                         $flags
	 */
	private function render_setting_checkbox( array $setting, array $flags ): void {
		$flag    = $setting['flag'];
		$name    = 'flags[' . $flag . ']';
		$checked = ! empty( $flags[ $flag ] );

		echo '<tr><th scope="row"><label for="' . esc_attr( $flag ) . '">' . esc_html( $setting['label'] ) . '</label></th><td>';
		printf(
			'<input type="checkbox" id="%1$s" name="%2$s" value="1" aria-describedby="%1$s-help" %3$s />',
			esc_attr( $flag ),
			esc_attr( $name ),
			checked( $checked, true, false )
		);
		echo '<p class="description" id="' . esc_attr( $flag . '-help' ) . '">' . esc_html( $setting['description'] ) . '</p>';

		if ( ! empty( $setting['caution'] ) ) {
			echo '<p class="description" style="color:#996800;"><strong>' . esc_html__( 'Caution:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
			echo esc_html( (string) $setting['caution'] ) . '</p>';
		}

		echo '</td></tr>';
	}

	private function render_access_section(): void {
		$access = $this->role_access ?? new RoleAccessService();
		$roles  = $access->editable_roles();
		$can_edit = $access->can_edit();
		$matrix = $access->current_matrix();
		$permissions = RoleAccessService::permissions();

		AdminPageLayout::open_section(
			__( 'Access', 'cetech-woocommerce-delivery-engine' ),
			__( 'Administrators always retain full Delivery Engine access. Tick what each other role may do.', 'cetech-woocommerce-delivery-engine' )
		);

		echo '<div class="cetech-de-access-protected-admin" data-cetech-de-access-protected-admin="1">';
		echo '<p class="cetech-de-access-protected-title"><span class="cetech-de-access-protected-role">' . esc_html__( 'Administrator', 'cetech-woocommerce-delivery-engine' ) . '</span> ';
		echo '<span class="cetech-de-access-protected-lock" aria-hidden="true">🔒</span></p>';
		echo '<p class="cetech-de-access-protected-status"><strong>' . esc_html__( 'Full Delivery Engine access', 'cetech-woocommerce-delivery-engine' ) . '</strong></p>';
		echo '<p class="description">' . esc_html__( 'Administrators always retain full Delivery Engine access.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</div>';

		if ( [] === $roles ) {
			echo '<p class="description">' . esc_html__( 'No other WordPress roles are available to configure.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			AdminPageLayout::close_section();
			return;
		}

		if ( ! $can_edit ) {
			echo '<p class="description">' . esc_html__( 'Only a WordPress administrator can change these permissions.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		echo '<div class="cetech-de-access-table-wrap">';
		echo '<table class="widefat striped cetech-de-access-table" data-cetech-de-access-table>';
		echo '<thead><tr><th scope="col">' . esc_html__( 'Role', 'cetech-woocommerce-delivery-engine' ) . '</th>';
		foreach ( $permissions as $permission ) {
			echo '<th scope="col">' . esc_html( $permission['label'] ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $roles as $role ) {
			$slug = $role['slug'];
			echo '<tr data-cetech-de-access-role="' . esc_attr( $slug ) . '">';
			echo '<th scope="row">' . esc_html( $role['name'] ) . '</th>';
			foreach ( $permissions as $permission ) {
				$checked  = ! empty( $matrix[ $slug ][ $permission['key'] ] );
				$disabled = ! $can_edit;
				$name     = 'access[' . $slug . '][' . $permission['key'] . ']';
				echo '<td>';
				printf(
					'<input type="checkbox" class="cetech-de-access-cap" name="%1$s" value="1" aria-label="%7$s" %2$s %3$s data-cetech-de-access-cap="%4$s" %5$s %6$s />',
					esc_attr( $name ),
					checked( $checked, true, false ),
					disabled( $disabled, true, false ),
					esc_attr( $permission['key'] ),
					$permission['implies_view'] ? 'data-cetech-de-implies-view="1"' : '',
					RoleAccessService::PERMISSION_VIEW === $permission['key'] ? 'data-cetech-de-access-view="1"' : '',
					/* translators: 1: role name, such as Shop manager, 2: permission, such as Manage Shipments */
					esc_attr( sprintf( __( '%1$s: %2$s', 'cetech-woocommerce-delivery-engine' ), $role['name'], $permission['label'] ) )
				);
				echo '</td>';
			}
			echo '</tr>';
		}

		echo '</tbody></table></div>';
		AdminPageLayout::open_technical_details();
		echo '<p class="description">' . esc_html__( 'Each tick gives or takes away one WordPress permission for that role. Administrator permissions can’t be removed here.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		AdminPageLayout::close_technical_details();
		AdminPageLayout::close_section();
	}

	private function render_help_section(): void {
		AdminPageLayout::open_section(
			__( 'Help', 'cetech-woocommerce-delivery-engine' ),
			__( 'If delivery prices do not show at checkout, check these first.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '<div class="cetech-de-help-card">';
		echo '<ol class="cetech-de-help-steps">';
		echo '<li>' . esc_html__( 'Complete the Setup Guide so site-wide defaults are saved.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'Load your country’s town list in Location Packs, and make sure at least one Delivery Area exists.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'Make sure at least one Delivery Option exists.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'Make sure at least one active Delivery Charge exists.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'In WooCommerce Shipping, open each zone where you deliver, press Add shipping method and choose Delivery.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '<li>' . esc_html__( 'Activate the Delivery Engine, then test with an address inside one of your Delivery Areas.', 'cetech-woocommerce-delivery-engine' ) . '</li>';
		echo '</ol>';
		printf(
			'<p class="cetech-de-help-action"><a class="button button-secondary" href="%1$s">%2$s</a> ',
			esc_url( AdminPageRenderer::list_url( AdminMenu::PARENT_SLUG ) ),
			esc_html__( 'Back to Overview', 'cetech-woocommerce-delivery-engine' )
		);
		if ( $this->requirements->is_woocommerce_active() ) {
			printf(
				'<a class="button button-secondary" href="%1$s">%2$s</a></p>',
				esc_url( $this->woocommerce_shipping_settings_url() ),
				esc_html__( 'Open WooCommerce Shipping', 'cetech-woocommerce-delivery-engine' )
			);
		} else {
			echo '</p>';
		}
		echo '</div>';
		AdminPageLayout::close_section();
	}

	/**
	 * @return list<array{flag: string, label: string, description: string, caution?: string}>
	 */
	private function customer_experience_settings(): array {
		return [
			[
				'flag'        => 'enable_customer_order_delivery_summary',
				'label'       => __( 'Show delivery details on the customer’s order page', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Customers see the delivery they chose, the place and the estimated day.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_customer_email_delivery_summary',
				'label'       => __( 'Show delivery details in order emails', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds the same details to the emails WooCommerce sends about an order.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_shipment_status_emails',
				'label'       => __( 'Email customers about their delivery', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sends an email when staff mark an order as dispatched, out for delivery, delivered, not delivered, delayed or ready for collection. Needs shipment records. Change the wording in WooCommerce → Settings → Emails.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_tracking_links',
				'label'       => __( 'Show tracking links to customers', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows a “Track shipment” button when staff have added a tracking link to the shipment. Needs shipment records. It does not contact the carrier or update by itself.', 'cetech-woocommerce-delivery-engine' ),
			],
		];
	}

	/**
	 * @return list<array{flag: string, label: string, description: string}>
	 */
	private function order_work_settings(): array {
		return [
			[
				'flag'        => 'enable_shipment_records',
				'label'       => __( 'Keep shipment records', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Creates a shipment for each paid delivery order and shows the Shipments page to staff.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_pickup_collection',
				'label'       => __( 'Record store pickups', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets staff mark store pickups as ready for collection and collected. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_pickup_schedule',
				'label'       => __( 'Use pickup hours, closed days and daily limits', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Customers see their planned collection day, and can’t choose a Pickup Location that is closed or full. Locations with nothing set work as before. Needs “Save delivery details on orders” under Advanced settings.', 'cetech-woocommerce-delivery-engine' ),
			],
		];
	}

	/**
	 * @return list<array{flag: string, label: string, description: string}>
	 */
	private function advanced_order_settings(): array {
		return [
			[
				'flag'        => 'enable_order_delivery_snapshot_persistence',
				'label'       => __( 'Save delivery details on orders', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Keeps a copy of what the customer chose with each order, so later changes to your settings don’t change old orders. Shipments and pickup hours need it, so leave it on.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_complete_order_on_delivery',
				'label'       => __( 'Delivered completes the order', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Sets a paid order from Processing to Completed when staff record that everything in it was delivered or collected. WooCommerce then sends its own “order completed” email. An order whose payment is not confirmed, such as cash on delivery, stays open for staff. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_rider_page',
				'label'       => __( 'Riders and their phone page', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds Delivery Engine → Riders. Staff give deliveries to a rider and send them a private link. The rider sees addresses and phone numbers on their phone, and records what was delivered and the cash collected. Turning this off closes every rider link. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_delivery_labels',
				'label'       => __( 'Printed parcel labels', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds a “Print labels” button to Today’s deliveries, to a rider’s page and to each shipment. Staff print a label with the customer’s name, address and phone number, the order number, what is still to be paid and a code that opens the shipment for staff. On A4 paper or on a label printer. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_returns',
				'label'       => __( 'Returns', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds Delivery Engine → Returns. Staff record goods that come back after a delivery or pickup, or because a delivery failed: why, which items, how they come back, whether they arrived and how it ended. The customer sees where the return stands with their order. Staff can start the WooCommerce refund from the return; a person always confirms the amount. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_return_requests',
				'label'       => __( 'Customers can ask for a return online', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Customers who received an order can ask for a return themselves, with a “Request a return” button on the order in their account and on the delivery status page. Staff accept or refuse each request under Delivery Engine → Returns, and the customer gets an email at each step. Off: customers contact the shop, and staff record the return. Needs Returns, and a number of days in your returns policy.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_product_messages',
				'label'       => __( 'Messages with products', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows short messages with products, such as “Pre-order – Ready in 2 to 3 weeks”, on product pages, in lists, in the cart and on orders. Write them under Delivery Engine → Product Messages; until you do, nothing changes. They inform only: prices, stock and delivery stay as they are.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_company_days',
				'label'       => __( 'Follow the company’s closed days in ERPNext', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'For companies that use ERPNext with the CETECH Commerce Bridge app. The shop reads every hour which days the company closes or keeps open, and uses them for promised dates; those days win over the shop’s own holidays. Set it up under Delivery Engine → Holidays; until you do, nothing changes. When ERPNext can’t be reached, the last days stay and customers can go on ordering. Shops without ERPNext leave this off.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_delivery_status_page',
				'label'       => __( 'Let customers follow their delivery', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds a page where a customer sees each delivery or pickup step without signing in, with the order number and the email address or phone number on the order. Order emails, shipment status emails and the page after checkout link to it. It shows no name, address or price. Needs shipment records.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_whatsapp_updates',
				'label'       => __( 'WhatsApp messages about shipment status', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Lets a customer ask for WhatsApp messages on the delivery status page, and stop them there. Each message costs money, paid to WhatsApp. Does nothing until the page above is on and the connection below is complete.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_search_delivery_details',
				'label'       => __( 'Delivery details for search engines', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Adds the delivery price and the number of days to the product data that WooCommerce prints for search engines, which may show them in results. A country is included only when every address in it can get the product delivered. Where areas have different prices it says “at most”. Delivery Options with an estimate typed as text are left out, so fill in their days. Nothing changes for shoppers on the page.', 'cetech-woocommerce-delivery-engine' ),
			],
			[
				'flag'        => 'enable_delivery_fee_after_order',
				'label'       => __( 'Agree the delivery fee after the order', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'For places without a delivery price: the customer orders and pays for the products, you send a delivery fee, and the customer accepts it or collects the goods. Then choose the Delivery Options under Delivery Engine → Delivery Fees; until you do, nothing changes. Needs delivery details saved on orders.', 'cetech-woocommerce-delivery-engine' ),
			],
		];
	}

	private function render_contact_number(): void {
		echo '<tr><th scope="row"><label for="cetech-de-contact-number">' . esc_html__( 'Contact phone number', 'cetech-woocommerce-delivery-engine' ) . '</label></th><td>';
		printf(
			'<input type="tel" class="regular-text" id="cetech-de-contact-number" name="contact_number" value="%1$s" maxlength="%2$d" aria-describedby="cetech-de-contact-number-help" />',
			esc_attr( $this->contact_number->get() ),
			ContactNumber::MAX_LENGTH
		);
		echo '<p class="description" id="cetech-de-contact-number-help">' . esc_html__(
			'Customers are asked to call or message this number in the Delivered, Delivery attempt failed and Ready for collection emails. The delivery status page shows it too. Leave it empty and they are only asked to reply by email.',
			'cetech-woocommerce-delivery-engine'
		) . '</p></td></tr>';
	}

	/** Removal can't be undone, so only administrators choose the time; the same rule applies when saving. */
	private function render_details_retention(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$options = [];
		foreach ( DeliveryDetailsRetention::CHOICES as $months ) {
			$options[ (string) $months ] = match ( $months ) {
				DeliveryDetailsRetention::KEEP                    => __( 'Keep them (nothing is removed by age)', 'cetech-woocommerce-delivery-engine' ),
				DeliveryDetailsRetention::FIVE_YEARS_THREE_MONTHS => __( 'Remove after 5 years and 3 months', 'cetech-woocommerce-delivery-engine' ),
				/* translators: %d: number of months. */
				default                                           => sprintf( __( 'Remove after %d months', 'cetech-woocommerce-delivery-engine' ), $months ),
			};
		}
		AdminFormHelper::select_field(
			DeliveryDetailsRetention::OPTION_NAME,
			__( 'Delivery details of finished orders', 'cetech-woocommerce-delivery-engine' ),
			$options,
			(string) $this->details_retention->months(),
			__( 'Counted from the last change to the order and its shipments. Once a day this removes the Delivery Engine\'s copy of the address and recipient, tracking details and shipment notes. This cannot be undone. The order, its address, products and prices stay. WooCommerce has its own times for orders under Accounts & Privacy.', 'cetech-woocommerce-delivery-engine' )
		);
	}

	private function render_cash_on_delivery_methods(): void {
		$methods = $this->cash_on_delivery?->installed() ?? [];

		if ( [] === $methods ) {
			return;
		}

		echo '<tr><th scope="row">' . esc_html__( 'Cash on Delivery methods', 'cetech-woocommerce-delivery-engine' ) . '</th><td>';
		echo '<input type="hidden" name="cash_on_delivery_present" value="1" />';
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Cash on Delivery methods', 'cetech-woocommerce-delivery-engine' ) . '</legend>';

		foreach ( $methods as $method ) {
			$label = $method['label'];

			if ( $method['automatic'] ) {
				/* translators: %s: payment method name */
				$label = sprintf( __( '%s (always included)', 'cetech-woocommerce-delivery-engine' ), $label );
			}

			printf(
				'<label><input type="checkbox" name="cash_on_delivery_methods[]" value="%1$s" %2$s %3$s /> %4$s</label><br />',
				esc_attr( $method['id'] ),
				checked( $method['recognised'], true, false ),
				disabled( $method['automatic'], true, false ),
				esc_html( $label )
			);
		}

		echo '</fieldset>';
		echo '<p class="description">' . esc_html__(
			'Tick every payment method where the customer pays when the order arrives. These orders wait in Needs Attention for staff to create the shipment. Leave methods that take payment online unticked.',
			'cetech-woocommerce-delivery-engine'
		) . '</p>';
		echo '</td></tr>';
	}

	private function runtime_settings(): array {
		return [];
	}

	/**
	 * @return list<array{flag: string, label: string, description: string, caution?: string}>
	 */
	private function data_tool_settings(): array {
		return [
			[
				'flag'        => 'enable_clean_start',
				'label'       => __( 'Clean start tool', 'cetech-woocommerce-delivery-engine' ),
				'description' => __( 'Shows Delivery Engine → Clean Start to administrators. That page removes all delivery settings, shipments and history, and keeps the installed locations. Turning this on removes nothing.', 'cetech-woocommerce-delivery-engine' ),
				'caution'     => __( 'Meant for test and training shops. Turn it off again when you are done.', 'cetech-woocommerce-delivery-engine' ),
			],
		];
	}

	private function woocommerce_shipping_settings_url(): string {
		if ( ! $this->requirements->is_woocommerce_active() ) {
			return admin_url( 'plugins.php' );
		}

		return admin_url( 'admin.php?page=wc-settings&tab=shipping' );
	}
}
