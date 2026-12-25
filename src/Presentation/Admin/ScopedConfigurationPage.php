<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\Configuration\Admin\ConfigurationFieldCatalog;
use CetechDeliveryEngine\Application\Configuration\Admin\ProductVariationScopeGuard;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationTargetGuard;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationAdminService;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationAuthorization;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationNotices;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationWriteCommand;
use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Domain\Enum\ProductTargetType;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;

/**
 * Admin UX for Global / Product / Variation scoped configuration (Stage 4).
 *
 * Does not dual-write legacy product_delivery_rules. Does not affect customer runtime.
 */
final class ScopedConfigurationPage {

	public const SLUG = 'cetech-delivery-engine-scoped-config';

	public const ACTION_SAVE = 'cetech_de_save_scoped_configuration';

	public const ACTION_RESET = 'cetech_de_reset_scoped_configuration';

	public function __construct(
		private ScopedConfigurationAdminService $admin_service,
		private ProductTargetResolver $product_target_resolver,
		private AdminActionHandler $action_handler,
		private ScopedConfigurationAuthorization $authorization,
		private ?SiteWideDefaultsService $defaults = null,
		private ?DeliveryOfferRepositoryInterface $offers = null,
		private ?ClassicCheckoutRuntimeActivation $runtime = null
	) {
	}

	/** @var array<string, mixed>|null */
	private ?array $unsaved_draft = null;

	/** @var array<string, string> */
	private array $return_filters = [];

	/** @var array<string, mixed>|null */
	private ?array $form_envelope = null;

	private ?string $generated_save_token = null;

	private ?string $generated_reset_token = null;

	public function handle_actions(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['cetech_de_action'] ) || ! is_string( $_POST['cetech_de_action'] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$action = sanitize_key( wp_unslash( (string) $_POST['cetech_de_action'] ) );
		if ( self::ACTION_RESET === $action ) {
			$this->handle_reset();
			return;
		}
		if ( self::ACTION_SAVE !== $action ) {
			return;
		}

		$scope_type_raw = $_POST['scope_type'] ?? 'global';
		$scope_type = is_string( $scope_type_raw ) ? ConfigurationScopeType::tryFrom( wp_unslash( $scope_type_raw ) ) : null;
		if ( null === $scope_type ) {
			$this->action_handler->notices()->flash_error( __( 'Choose what to set up: the whole shop, a product or a variation.', 'cetech-woocommerce-delivery-engine' ) );
			$this->action_handler->redirect( self::SLUG );
		}
		$capability = ConfigurationScopeType::Global === $scope_type
			? ScopedConfigurationAuthorization::CAPABILITY_GLOBAL
			: ScopedConfigurationAuthorization::CAPABILITY_PRODUCT;

		$auth_errors = $this->authorization->verify_write( $capability, self::ACTION_SAVE, true );
		if ( [] !== $auth_errors ) {
			$this->action_handler->notices()->flash_error( $auth_errors[0] );
			$this->action_handler->redirect( self::SLUG, $this->redirect_args_from_post() );
		}

		if ( ! $this->action_handler->verify_post( self::ACTION_SAVE, self::ACTION_SAVE, $capability, self::SLUG ) ) {
			return;
		}

		$this->handle_save();
	}

	public function render(): void {
		$raw_type = $_GET['scope_type'] ?? 'global';
		$scope_type = is_string( $raw_type ) ? ConfigurationScopeType::tryFrom( wp_unslash( $raw_type ) ) : null;
		if ( null === $scope_type ) {
			wp_die( esc_html__( 'Choose what to set up: the whole shop, a product or a variation.', 'cetech-woocommerce-delivery-engine' ) );
			return;
		}
		AdminPageAccess::require_capability( ConfigurationScopeType::Global === $scope_type ? ScopedConfigurationAuthorization::CAPABILITY_GLOBAL : ScopedConfigurationAuthorization::CAPABILITY_PRODUCT );
		try {
			$target = $this->target_guard()->resolve( wp_unslash( $_GET ), true );
		} catch ( \InvalidArgumentException $exception ) {
			wp_die( esc_html( $exception->getMessage() ) );
			return;
		}
		$scope_id = $target['scope_id'];
		$slice_key = $target['slice_key'];
		$parent_product_id = $target['parent_product_id'];
		$this->action_handler->notices()->render_notices();

		$product_label   = null;
		$variation_label = null;
		$category_ids    = [];

		if ( ConfigurationScopeType::Product === $scope_type && $scope_id > 0 ) {
			$product_label = $this->product_target_resolver->resolve_label( ProductTargetType::Product->value, $scope_id );
			$category_ids  = $this->resolve_product_category_ids( $scope_id );
		}

		if ( ConfigurationScopeType::Variation === $scope_type && $scope_id > 0 ) {
			$variation_label = $this->product_target_resolver->resolve_label( ProductTargetType::Variation->value, $scope_id );
			if ( null !== $parent_product_id ) {
				$product_label = $this->product_target_resolver->resolve_label( ProductTargetType::Product->value, $parent_product_id );
				$category_ids  = $this->resolve_product_category_ids( $parent_product_id );
			}
		}

		$this->unsaved_draft = $this->matching_draft( $scope_type, $scope_id, $slice_key, $parent_product_id );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list context.
		$this->return_filters = $this->return_filters_from( wp_unslash( $_GET ) );

		$model = $this->admin_service->load_edit_model(
			$scope_type,
			$scope_id,
			$slice_key,
			$parent_product_id,
			$product_label,
			$variation_label,
			$category_ids
		);
		$this->form_envelope = $this->retry_envelope( $model );

		AdminPageLayout::open_page();
		AdminPageLayout::render_page_header(
			__( 'Delivery configuration', 'cetech-woocommerce-delivery-engine' ),
			__( 'Delivery Settings', 'cetech-woocommerce-delivery-engine' ),
			__( 'Most products should use site-wide defaults. Only customize a product or variation when it genuinely needs different delivery rules.', 'cetech-woocommerce-delivery-engine' ),
			[
				'label' => __( 'Site-wide Defaults', 'cetech-woocommerce-delivery-engine' ),
				'url'   => AdminPageRenderer::list_url( DeliverySettingsHomePage::SLUG ),
			],
			[
				'label' => __( 'Delivery Settings Preview', 'cetech-woocommerce-delivery-engine' ),
				'url'   => AdminPageRenderer::list_url( EffectiveConfigurationPreviewPage::SLUG ),
			]
		);
		$this->render_return_link();
		$this->render_inactive_scope_notice( $model );

		$this->render_state_notice( $model );
		$customize = $this->wants_customize( $model );
		if ( ! $customize ) {
			$this->render_scope_switcher( $scope_type, $scope_id, $slice_key, $parent_product_id );
		}

		if ( ConfigurationScopeType::Global !== $scope_type && $scope_id <= 0 ) {
			$this->render_target_picker( $scope_type );
			AdminPageLayout::close_page();
			return;
		}

		if ( ! empty( $model->category_warning['has_legacy_category_rules'] ) ) {
			AdminPageLayout::render_warning(
				$model->category_warning['warning_title'],
				$model->category_warning['warning_message']
			);
		}

		if ( $customize && ConfigurationScopeType::Global !== $scope_type && null !== $this->offers ) {
			$this->render_current_authority_notice();
			( new StaffDeliveryCustomizeView( $this->offers ) )->render( $model, $this->form_envelope ?? [], $this->return_context_inputs_html() );
			AdminPageLayout::close_page();
			return;
		}

		$this->render_current_authority_notice();
		$this->render_context_summary( $model );
		if ( ! $customize && $this->render_simplified_scope_intro( $model ) ) {
			AdminPageLayout::close_page();
			return;
		}
		$this->render_empty_state( $model );
		$this->render_reset_action( $model );
		$this->render_editor_form( $model );
		AdminPageLayout::close_page();
	}

	private function handle_reset(): void {
		if ( ! $this->action_handler->verify_post( self::ACTION_RESET, self::ACTION_RESET, ScopedConfigurationAuthorization::CAPABILITY_PRODUCT, self::SLUG ) ) {
			return;
		}

		$target = $this->resolve_post_target();
		$scope_type_raw = $target['scope_type']->value;
		$scope_id = $target['scope_id'];
		$slice_key = $target['slice_key'];
		$parent_id = $target['parent_product_id'];
		if ( ConfigurationScopeType::Global === $target['scope_type'] ) {
			$this->action_handler->notices()->flash_error( __( 'Global settings cannot be reset here.', 'cetech-woocommerce-delivery-engine' ) );
			$this->action_handler->redirect( self::SLUG );
		}
		try {
			$ok = $this->admin_service->reset(
				$target['scope_type'],
				$scope_id,
				$slice_key,
				$parent_id,
				isset( $_POST['expected_revision'] ) ? (int) wp_unslash( $_POST['expected_revision'] ) : null,
				isset( $_POST['request_token'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['request_token'] ) ) : null,
				isset( $_POST['expected_scope_row_id'] ) ? (int) wp_unslash( $_POST['expected_scope_row_id'] ) : null
			);
		} catch ( \RuntimeException $exception ) {
			$this->retain_failed_draft( $scope_type_raw, $scope_id, $slice_key, $parent_id, [], isset( $_POST['expected_revision'] ) ? (int) wp_unslash( $_POST['expected_revision'] ) : null, isset( $_POST['expected_scope_row_id'] ) ? (int) wp_unslash( $_POST['expected_scope_row_id'] ) : null, isset( $_POST['request_token'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['request_token'] ) ) : '', true, str_contains( $exception->getMessage(), 'out of date' ) );
			$this->action_handler->notices()->flash_error( $exception->getMessage() );
			$redirect = [
				'scope_type' => $scope_type_raw,
				'scope_id'   => $scope_id,
				'slice_key'  => $slice_key,
				'customize'  => 1,
			];
			if ( null !== $parent_id ) {
				$redirect['parent_product_id'] = $parent_id;
			}
			$this->action_handler->redirect( self::SLUG, $this->with_return_context( $redirect ) );
		}

		$redirect = [
			'scope_type' => $scope_type_raw,
			'scope_id'   => $scope_id,
			'slice_key'  => $slice_key,
			'customize'  => 1,
		];
		if ( null !== $parent_id ) {
			$redirect['parent_product_id'] = $parent_id;
		}
		$redirect = $this->with_return_context( $redirect );

		if ( $ok ) {
			delete_transient( $this->draft_key( $scope_type_raw, $scope_id, $slice_key, $parent_id ) );
		}
		if ( $ok && $this->admin_service->reset_was_replayed() ) {
			$this->action_handler->notices()->flash_success(
				__( 'This reset was already completed. The recorded settings were not changed again.', 'cetech-woocommerce-delivery-engine' )
			);
		} else {
			$this->action_handler->notices()->flash_success(
				$ok
					? __( 'The special delivery settings were removed. This item uses the settings of the level above again.', 'cetech-woocommerce-delivery-engine' )
					: __( 'There were no custom delivery settings to remove.', 'cetech-woocommerce-delivery-engine' )
			);
		}
		$this->action_handler->redirect( self::SLUG, $redirect );
	}

	private function handle_save(): void {
		$create_slice = isset( $_POST['create_slice'] ) && '1' === $_POST['create_slice'];
		$input = wp_unslash( $_POST );
		if ( $create_slice && isset( $input['new_slice_key'] ) && '' !== $input['new_slice_key'] ) {
			$input['slice_key'] = $input['new_slice_key'];
		}
		$target = $this->resolve_post_target( $input );
		$scope_type = $target['scope_type'];
		$scope_id = $target['scope_id'];
		$slice_key = $target['slice_key'];
		$parent_product_id = $target['parent_product_id'];

		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$raw_fields_input = isset( $_POST['fields'] ) && is_array( $_POST['fields'] ) ? wp_unslash( $_POST['fields'] ) : [];
		$raw_fields       = [];

		foreach ( $raw_fields_input as $field_key => $payload ) {
			$field_key = sanitize_key( (string) $field_key );
			if ( ! is_array( $payload ) ) {
				continue;
			}

			$mode = isset( $payload['mode'] ) ? sanitize_key( (string) $payload['mode'] ) : '';
			$entry = [ 'mode' => $mode ];

			if ( isset( $payload['value'] ) ) {
				$entry['value'] = sanitize_text_field( (string) $payload['value'] );
			}

			if ( isset( $payload['members'] ) ) {
				$members = $payload['members'];
				if ( is_string( $members ) ) {
					$members = preg_split( '/[\s,]+/', $members ) ?: [];
				}
				if ( ! is_array( $members ) ) {
					$members = [];
				}
				$entry['members'] = array_map( static fn ( $m ): string => sanitize_text_field( (string) $m ), $members );
			} elseif ( in_array( $mode, [ 'add', 'remove', 'replace' ], true ) ) {
				// An unchecked collection submits no members key. That is an empty list, not "keep the saved members".
				$entry['members'] = [];
			}

			$raw_fields[ $field_key ] = $entry;
		}

		$expected_revision = isset( $_POST['expected_revision'] ) ? (int) wp_unslash( $_POST['expected_revision'] ) : null;
		$request_token     = isset( $_POST['request_token'] ) ? sanitize_text_field( (string) wp_unslash( $_POST['request_token'] ) ) : null;
		$expected_row_id   = isset( $_POST['expected_scope_row_id'] ) ? (int) wp_unslash( $_POST['expected_scope_row_id'] ) : null;
		$result = $this->admin_service->save(
			new ScopedConfigurationWriteCommand(
				$scope_type,
				$scope_id,
				$slice_key,
				$parent_product_id,
				$raw_fields,
				$create_slice || ConfigurationScopeType::Global === $scope_type || ConfigurationScope::DEFAULT_SLICE_KEY === $slice_key,
				$expected_revision,
				$request_token,
				$expected_row_id
			)
		);

		$customize = isset( $_POST['customize'] ) && '1' === (string) wp_unslash( $_POST['customize'] );
		$redirect = [
			'scope_type' => $scope_type->value,
			'scope_id'   => $scope_id,
			'slice_key'  => $slice_key,
		];
		if ( null !== $parent_product_id ) {
			$redirect['parent_product_id'] = $parent_product_id;
		}
		if ( $customize ) {
			$redirect['customize'] = 1;
		}
		$redirect = $this->with_return_context( $redirect );

		if ( ! $result->success ) {
			$this->retain_failed_draft( $scope_type->value, $scope_id, $slice_key, $parent_product_id, $raw_fields, $expected_revision, $expected_row_id, (string) $request_token, false, $this->is_known_stale( $result->errors ) );
			$this->action_handler->notices()->flash_error(
				implode( ' ', $result->errors )
			);
			$this->action_handler->redirect( self::SLUG, $redirect );
		}
		delete_transient( $this->draft_key( $scope_type->value, $scope_id, $slice_key, $parent_product_id ) );

		if ( $result->replayed ) {
			$this->action_handler->notices()->flash_success(
				__( 'This save was already completed. The recorded settings were not changed again.', 'cetech-woocommerce-delivery-engine' )
			);
		} elseif ( ! $result->version_changed ) {
			$this->action_handler->notices()->flash_success(
				__( 'No semantic changes detected. Configuration version unchanged.', 'cetech-woocommerce-delivery-engine' )
			);
		} elseif ( $customize ) {
			$this->action_handler->notices()->flash_success(
				__( 'Delivery settings saved.', 'cetech-woocommerce-delivery-engine' )
			);
		} elseif ( $result->version_changed ) {
			$this->action_handler->notices()->flash_success(
				sprintf(
					/* translators: %d: configuration version */
					__( 'Delivery settings saved (version %d).', 'cetech-woocommerce-delivery-engine' ),
					$result->version_after
				)
			);
		}

		$this->action_handler->redirect( self::SLUG, $redirect );
	}

	private function target_guard(): ScopedConfigurationTargetGuard {
		return new ScopedConfigurationTargetGuard( new ProductVariationScopeGuard( $this->product_target_resolver ), $this->authorization );
	}

	/**
	 * List filters to return to, when this editor was opened from the Product Exceptions list.
	 *
	 * @param array<string, mixed> $source Unslashed GET or POST data.
	 * @return array<string, string>
	 */
	private function return_filters_from( array $source ): array {
		if ( ProductExceptionsPage::SLUG !== (string) ( $source[ ProductExceptionsPage::RETURN_TO_KEY ] ?? '' ) ) {
			return [];
		}

		return ProductExceptionsPage::sanitize_return_filters( $source );
	}

	/**
	 * Adds the posted return context to a redirect so the list filters survive a save or reset.
	 *
	 * @param array<string, mixed> $redirect
	 * @return array<string, mixed>
	 */
	private function with_return_context( array $redirect ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verified the action nonce.
		return $redirect + ProductExceptionsPage::return_context_args( $this->return_filters_from( wp_unslash( $_POST ) ) );
	}

	/**
	 * COR-012 (D3a): a saved but inactive scope is ignored at runtime; say so where it is edited.
	 *
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_inactive_scope_notice( $model ): void {
		if ( 'inactive' !== (string) ( $model->technical_details['status'] ?? '' ) ) {
			return;
		}
		AdminPageLayout::render_info_notice(
			__( 'These saved delivery settings are switched off, so customers see the settings of the level above. Save them again to use them.', 'cetech-woocommerce-delivery-engine' ),
			'warning'
		);
	}

	private function render_return_link(): void {
		if ( [] === $this->return_filters ) {
			return;
		}
		echo '<p class="cetech-de-back-link"><a href="' . esc_url( ProductExceptionsPage::filtered_list_url( $this->return_filters ) ) . '">&larr; ' . esc_html__( 'Back to Product Exceptions', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
	}

	private function return_context_inputs_html(): string {
		return ProductExceptionsPage::return_context_hidden_inputs( ProductExceptionsPage::return_context_args( $this->return_filters ) );
	}

	private function render_return_context_inputs(): void {
		echo $this->return_context_inputs_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the helper.
	}

	/**
	 * @param array<string, mixed>|null $input
	 * @return array{scope_type: ConfigurationScopeType, scope_id: int, slice_key: string, parent_product_id: ?int}
	 */
	private function resolve_post_target( ?array $input = null ): array {
		try {
			return $this->target_guard()->resolve( $input ?? wp_unslash( $_POST ) );
		} catch ( \InvalidArgumentException $exception ) {
			$this->action_handler->notices()->flash_error( $exception->getMessage() );
			$this->action_handler->redirect( self::SLUG );
		}
	}

	/**
	 * Rejected input must not be reflected as a different, sanitized scope.
	 * @return array<string, scalar>
	 */
	private function redirect_args_from_post(): array {
		return [];
	}

	private function render_state_notice( $model ): void {
		$engine_active = $this->runtime?->is_active() ?? false;
		$legacy_product = ! empty( $model->legacy_rule_id ) || ! empty( $model->category_warning['has_legacy_category_rules'] );
		if ( $engine_active && $legacy_product ) {
			AdminPageLayout::render_warning(
				ScopedConfigurationNotices::product_legacy_title(),
				ScopedConfigurationNotices::product_legacy_message()
			);
			return;
		}
		if ( $engine_active ) {
			return;
		}

		echo '<div class="notice notice-info cetech-de-scoped-transitional" role="status">';
		echo '<p><strong>' . esc_html( $model->transitional_title ) . '</strong></p>';
		echo '<p>' . esc_html( $model->transitional_message ) . '</p>';
		echo '</div>';
	}

	private function render_scope_switcher(
		ConfigurationScopeType $scope_type,
		int $scope_id,
		string $slice_key,
		?int $parent_product_id
	): void {
		$engine_active = $this->runtime?->is_active() ?? false;
		AdminPageLayout::open_section(
			__( 'Which settings are you editing?', 'cetech-woocommerce-delivery-engine' ),
			$engine_active
				? __( 'Site-wide Defaults apply unless a product or variation sets a different value.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Site-wide Defaults apply unless a product or variation sets a different value. Existing delivery configuration is still serving customers while you finish Delivery Engine setup.', 'cetech-woocommerce-delivery-engine' )
		);

		$tabs = [
			'global'    => __( 'Default Settings', 'cetech-woocommerce-delivery-engine' ),
			'product'   => __( 'Product-Specific Settings', 'cetech-woocommerce-delivery-engine' ),
			'variation' => __( 'Variation-Specific Settings', 'cetech-woocommerce-delivery-engine' ),
		];

		echo '<nav class="cetech-de-scoped-tabs" aria-label="' . esc_attr__( 'Delivery settings levels', 'cetech-woocommerce-delivery-engine' ) . '">';
		echo '<ul class="cetech-de-scoped-tab-list">';
		foreach ( $tabs as $key => $label ) {
			$url = add_query_arg(
				[
					'page'       => self::SLUG,
					'scope_type' => $key,
				],
				admin_url( 'admin.php' )
			);
			$class = $scope_type->value === $key ? ' class="is-active"' : '';
			printf(
				'<li%s><a href="%s">%s</a></li>',
				$class, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				esc_url( $url ),
				esc_html( $label )
			);
		}
		echo '</ul></nav>';
		AdminPageLayout::close_section();
	}

	private function render_target_picker( ConfigurationScopeType $scope_type ): void {
		AdminPageLayout::open_section(
			ConfigurationScopeType::Variation === $scope_type
				? __( 'Select parent product and variation', 'cetech-woocommerce-delivery-engine' )
				: __( 'Select a product', 'cetech-woocommerce-delivery-engine' ),
			__( 'Enter WooCommerce IDs. Variation must belong to the selected parent product.', 'cetech-woocommerce-delivery-engine' )
		);

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="cetech-de-scoped-target-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '" />';
		echo '<input type="hidden" name="scope_type" value="' . esc_attr( $scope_type->value ) . '" />';
		echo '<table class="form-table" role="presentation"><tbody>';

		if ( ConfigurationScopeType::Variation === $scope_type ) {
			echo '<tr><th scope="row"><label for="parent_product_id">' . esc_html__( 'Parent product ID', 'cetech-woocommerce-delivery-engine' ) . '</label></th>';
			echo '<td><input type="number" min="1" class="small-text" id="parent_product_id" name="parent_product_id" required /></td></tr>';
			echo '<tr><th scope="row"><label for="scope_id">' . esc_html__( 'Variation ID', 'cetech-woocommerce-delivery-engine' ) . '</label></th>';
			echo '<td><input type="number" min="1" class="small-text" id="scope_id" name="scope_id" required /></td></tr>';
		} else {
			echo '<tr><th scope="row"><label for="scope_id">' . esc_html__( 'Product ID', 'cetech-woocommerce-delivery-engine' ) . '</label></th>';
			echo '<td><input type="number" min="1" class="small-text" id="scope_id" name="scope_id" required /></td></tr>';
		}

		echo '</tbody></table>';
		submit_button( __( 'Load settings', 'cetech-woocommerce-delivery-engine' ), 'secondary', 'submit', false );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function wants_customize( $model ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['customize'] ) && '1' === (string) wp_unslash( $_GET['customize'] ) ) {
			return true;
		}

		foreach ( $model->fields as $field ) {
			if ( 'inherit' !== $field->current_mode && 'not_configured' !== $field->current_mode && __( 'Not configured', 'cetech-woocommerce-delivery-engine' ) !== $field->configured_state_label ) {
				if ( 'fulfilment_availability' === $field->field_key ) {
					continue;
				}
				return true;
			}
		}

		return false;
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_simplified_scope_intro( $model ): bool {
		if ( 'product' !== $model->scope_type && 'variation' !== $model->scope_type ) {
			return false;
		}

		$profile_label = $this->current_profile_label( $model );
		$using         = 'variation' === $model->scope_type
			? __( 'Product Settings', 'cetech-woocommerce-delivery-engine' )
			: sprintf(
				/* translators: %s fulfilment type */
				__( '%s Site-wide Defaults', 'cetech-woocommerce-delivery-engine' ),
				$profile_label
			);

		echo '<div class="cetech-de-form-panel">';
		echo '<h2>' . esc_html__( 'Currently using:', 'cetech-woocommerce-delivery-engine' ) . ' ' . esc_html( $using ) . '</h2>';
		if ( 'product' === $model->scope_type ) {
			echo '<p>' . esc_html__( 'This product has no special delivery settings.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			echo '<p><strong>' . esc_html__( 'Use Site-wide Defaults', 'cetech-woocommerce-delivery-engine' ) . '</strong> — ' . esc_html__( 'Recommended', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'This variation uses the same delivery settings as its product, unless you customize it.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		$customize_url = add_query_arg(
			[
				'page'               => self::SLUG,
				'scope_type'         => $model->scope_type,
				'scope_id'           => $model->scope_id,
				'slice_key'          => $model->slice_key,
				'customize'          => 1,
			] + ( null !== $model->parent_product_id ? [ 'parent_product_id' => $model->parent_product_id ] : [] ),
			admin_url( 'admin.php' )
		);

			echo '<p><a class="button" href="' . esc_url( $customize_url ) . '">';
		echo 'variation' === $model->scope_type
			? esc_html( AdminLanguage::customize_this_variation() )
			: esc_html( AdminLanguage::customize_this_product() );
		echo '</a></p></div>';

		return true;
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function current_profile_label( $model ): string {
		foreach ( $model->fields as $field ) {
			if ( 'fulfilment_availability' !== $field->field_key ) {
				continue;
			}
			$value = is_string( $field->effective_value ) ? $field->effective_value : (string) $field->configured_value;
			$profile = FulfilmentProfileRegistry::get( $value );
			if ( null !== $profile ) {
				return $profile->label;
			}
		}

		return __( 'Site-wide', 'cetech-woocommerce-delivery-engine' );
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_reset_action( $model ): void {
		if ( 'product' !== $model->scope_type && 'variation' !== $model->scope_type ) {
			return;
		}

		echo '<form method="post" class="cetech-de-reset-form" onsubmit="return confirm(\'' . esc_js( __( 'Remove custom delivery settings for this item?', 'cetech-woocommerce-delivery-engine' ) ) . '\');">';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_RESET ) . '" />';
		echo '<input type="hidden" name="scope_type" value="' . esc_attr( $model->scope_type ) . '" />';
		echo '<input type="hidden" name="scope_id" value="' . esc_attr( (string) $model->scope_id ) . '" />';
		echo '<input type="hidden" name="slice_key" value="' . esc_attr( $model->slice_key ) . '" />';
		$this->guard_inputs( 'reset' );
		$this->render_return_context_inputs();
		if ( null !== $model->parent_product_id ) {
			echo '<input type="hidden" name="parent_product_id" value="' . esc_attr( (string) $model->parent_product_id ) . '" />';
		}
		AdminFormHelper::nonce_field( self::ACTION_RESET );
		echo '<p><button type="submit" class="button">';
		echo 'variation' === $model->scope_type
			? esc_html__( 'Reset this variation to product settings', 'cetech-woocommerce-delivery-engine' )
			: esc_html__( 'Reset this product to Site-wide Defaults', 'cetech-woocommerce-delivery-engine' );
		echo '</button></p></form>';
	}

	private function render_context_summary( $model ): void {
		$stats = [
			[
				'label' => __( 'Settings level', 'cetech-woocommerce-delivery-engine' ),
				'value' => match ( $model->scope_type ) {
					'global' => __( 'Site-wide Defaults', 'cetech-woocommerce-delivery-engine' ),
					'product' => __( 'Product-Specific Settings', 'cetech-woocommerce-delivery-engine' ),
					'variation' => __( 'Variation-Specific Settings', 'cetech-woocommerce-delivery-engine' ),
					default => ucfirst( $model->scope_type ),
				},
			],
			[
				'label' => __( 'Delivery setup', 'cetech-woocommerce-delivery-engine' ),
				'value' => $model->slice_label,
			],
		];

		if ( $model->is_migrated && null !== $model->legacy_rule_id ) {
			$stats[] = [
				'label' => __( 'Migration', 'cetech-woocommerce-delivery-engine' ),
				'value' => sprintf(
					/* translators: %d: legacy rule id */
					__( 'Made from older rule %d', 'cetech-woocommerce-delivery-engine' ),
					$model->legacy_rule_id
				),
			];
		}

		AdminPageLayout::render_summary_stats( $stats );

		if ( null !== $model->product_label || null !== $model->variation_label ) {
			echo '<p class="description">';
			if ( null !== $model->product_label ) {
				echo esc_html__( 'Product:', 'cetech-woocommerce-delivery-engine' ) . ' ' . esc_html( $model->product_label ) . ' ';
			}
			if ( null !== $model->variation_label ) {
				echo esc_html__( 'Variation:', 'cetech-woocommerce-delivery-engine' ) . ' ' . esc_html( $model->variation_label );
			}
			echo '</p>';
		}
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_empty_state( $model ): void {
		$message = '';

		if ( 'product' === $model->scope_type && 0 === $model->config_version ) {
			$message = AdminLanguage::empty_product_settings();
		} elseif ( 'variation' === $model->scope_type && 0 === $model->config_version ) {
			$message = AdminLanguage::empty_variation_settings();
		} elseif ( 'global' === $model->scope_type ) {
			$all_unconfigured = true;
			foreach ( $model->fields as $field ) {
				if ( __( 'Not configured', 'cetech-woocommerce-delivery-engine' ) !== $field->configured_state_label ) {
					$all_unconfigured = false;
					break;
				}
			}
			if ( $all_unconfigured ) {
				$message = AdminLanguage::empty_default_settings();
			}
		}

		if ( '' === $message ) {
			return;
		}

		echo '<div class="notice notice-info cetech-de-empty-state" role="status">';
		echo '<p>' . esc_html( $message ) . '</p>';
		echo '</div>';
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_editor_form( $model ): void {
		AdminPageLayout::open_section(
			__( 'Delivery settings for this item', 'cetech-woocommerce-delivery-engine' ),
			__( 'For each setting choose: use the default, set a different value here, or turn it off. Changing one setting does not freeze the others.', 'cetech-woocommerce-delivery-engine' )
		);

		echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '" class="cetech-de-scoped-editor">';
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION_SAVE ) . '" />';
		echo '<input type="hidden" name="scope_type" value="' . esc_attr( $model->scope_type ) . '" />';
		echo '<input type="hidden" name="scope_id" value="' . esc_attr( (string) $model->scope_id ) . '" />';
		$this->guard_inputs( 'save' );
		$this->render_return_context_inputs();
		if ( null !== $model->parent_product_id ) {
			echo '<input type="hidden" name="parent_product_id" value="' . esc_attr( (string) $model->parent_product_id ) . '" />';
		}
		AdminFormHelper::nonce_field( self::ACTION_SAVE );

		$this->render_slice_controls( $model );
		if ( 'global' !== $model->scope_type ) {
			echo '<p class="description">' . esc_html__( 'If you do not set a different value here, this product uses the Default Settings. A variation uses the product’s delivery setting unless it has its own.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		$advanced_keys = [ 'logistics_profile_id', 'supplier_id', 'origin_id', 'priority' ];
		foreach ( $model->fields as $field ) {
			if ( in_array( $field->field_key, $advanced_keys, true ) ) {
				continue;
			}
			$this->render_field_editor( $field );
		}
		echo '<details class="cetech-de-advanced"><summary>' . esc_html__( 'Advanced Details', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		foreach ( $model->fields as $field ) {
			if ( ! in_array( $field->field_key, $advanced_keys, true ) ) {
				continue;
			}
			$this->render_field_editor( $field );
		}
		echo '</details>';

		echo '<details class="cetech-de-technical-details"><summary>' . esc_html__( 'Technical details', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
		echo '<ul>';
		foreach ( $model->technical_details as $key => $value ) {
			printf(
				'<li><code>%s</code>: %s</li>',
				esc_html( (string) $key ),
				esc_html( is_scalar( $value ) || null === $value ? (string) $value : wp_json_encode( $value ) )
			);
		}
		echo '</ul></details>';

		submit_button( __( 'Save delivery settings', 'cetech-woocommerce-delivery-engine' ) );
		echo '</form>';
		AdminPageLayout::close_section();
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 */
	private function render_slice_controls( $model ): void {
		if ( 'global' === $model->scope_type ) {
			echo '<input type="hidden" name="slice_key" value="" />';
			echo '<p><strong>' . esc_html__( 'Delivery setup:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
			echo esc_html( $model->slice_label ) . '</p>';
			return;
		}

		echo '<fieldset class="cetech-de-slice-controls">';
		echo '<legend>' . esc_html__( 'Delivery setup', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<label for="slice_key">' . esc_html__( 'Delivery setup', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<select id="slice_key" name="slice_key">';
		foreach ( $model->available_slices as $slice ) {
			$label = $slice['label'];
			if ( ! empty( $slice['migrated'] ) && ! empty( $slice['legacy_rule_id'] ) ) {
				$label .= ' (' . sprintf(
					/* translators: %d: legacy rule id */
					__( 'made from older rule %d', 'cetech-woocommerce-delivery-engine' ),
					(int) $slice['legacy_rule_id']
				) . ')';
			}
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $slice['key'] ),
				selected( $model->slice_key, $slice['key'], false ),
				esc_html( $label )
			);
		}
		echo '</select>';

		$availability = ConfigurationFieldCatalog::enum_options( \CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey::FULFILMENT_AVAILABILITY ) ?? [];
		echo '<p><label for="new_slice_key">' . esc_html__( 'Or add another delivery setup', 'cetech-woocommerce-delivery-engine' ) . '</label> ';
		echo '<select id="new_slice_key" name="new_slice_key"><option value="">' . esc_html__( '—', 'cetech-woocommerce-delivery-engine' ) . '</option>';
		foreach ( $availability as $key => $label ) {
			printf( '<option value="%1$s">%2$s</option>', esc_attr( $key ), esc_html( $label ) );
		}
		echo '</select> ';
		echo '<label><input type="checkbox" name="create_slice" value="1" /> ' . esc_html__( 'Save using this additional delivery setup', 'cetech-woocommerce-delivery-engine' ) . '</label></p>';
		echo '<p class="description">' . esc_html__( 'Choose the delivery setup you mean to edit before saving. Internal setup codes are listed under Technical details.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\FieldEditViewModel $field
	 */
	private function render_field_editor( $field ): void {
		$field_id = 'field_' . $field->field_key;
		echo '<div class="cetech-de-field-editor" data-field-key="' . esc_attr( $field->field_key ) . '" data-is-collection="' . ( $field->is_collection ? '1' : '0' ) . '">';
		echo '<h3 id="' . esc_attr( $field_id . '_title' ) . '">' . esc_html( $field->label ) . '</h3>';
		echo '<p class="description" id="' . esc_attr( $field_id . '_desc' ) . '">' . esc_html( $field->description ) . '</p>';
		echo '<p><span class="cetech-de-state cetech-de-state--' . esc_attr( $field->effective_state_tone ) . '">';
		echo esc_html( $field->configured_state_label );
		echo '</span>';
		if ( '' !== $field->effective_state_label ) {
			echo ' · ' . esc_html__( 'Will apply:', 'cetech-woocommerce-delivery-engine' ) . ' ';
			echo '<span class="cetech-de-state cetech-de-state--' . esc_attr( $field->effective_state_tone ) . '">' . esc_html( $field->effective_state_label ) . '</span>';
		}
		echo '</p>';

		echo '<fieldset aria-describedby="' . esc_attr( $field_id . '_desc' ) . '">';
		echo '<legend>' . esc_html__( 'How this setting is applied', 'cetech-woocommerce-delivery-engine' ) . '</legend>';

		$modes = $field->allowed_modes;
		if ( $field->is_global_root ) {
			array_unshift( $modes, 'not_configured' );
			$mode_labels = [ 'not_configured' => __( 'Not configured', 'cetech-woocommerce-delivery-engine' ) ] + $field->mode_labels;
		} else {
			$mode_labels = $field->mode_labels;
		}

		$draft_field   = $this->draft_field( $field->field_key );
		$selected_mode = is_array( $draft_field ) && isset( $draft_field['mode'] )
			? (string) $draft_field['mode']
			: ( '' === $field->current_mode && $field->is_global_root ? 'not_configured' : $field->current_mode );

		// COR-012 (D3b): an invalid saved list needs an explicit Replace; Add/Remove stay unavailable.
		$needs_replace = $field->is_collection && 'invalid' === $field->effective_state;
		if ( $needs_replace && in_array( $selected_mode, [ 'add', 'remove' ], true ) ) {
			$selected_mode = 'replace';
		}

		foreach ( $modes as $mode ) {
			$input_id = $field_id . '_mode_' . $mode;
			$disabled = $needs_replace && in_array( $mode, [ 'add', 'remove' ], true ) ? ' disabled="disabled"' : '';
			printf(
				'<label class="cetech-de-mode-option" for="%1$s"><input type="radio" id="%1$s" name="fields[%2$s][mode]" value="%3$s" %4$s data-mode="%3$s"%6$s /> %5$s</label> ',
				esc_attr( $input_id ),
				esc_attr( $field->field_key ),
				esc_attr( $mode ),
				checked( $selected_mode, $mode, false ),
				esc_html( $mode_labels[ $mode ] ?? $mode ),
				$disabled
			);
		}
		echo '</fieldset>';
		if ( $needs_replace ) {
			echo '<p class="description">' . esc_html__( 'Choose "Use only these options" and select the complete list to fix this. "Add options" and "Remove options" are unavailable until then.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}

		if ( $field->is_collection ) {
			$this->render_collection_inputs( $field, $field_id );
		} else {
			$this->render_scalar_inputs( $field, $field_id );
		}

		if ( '' !== $field->provenance_label ) {
			echo '<p><strong>' . esc_html__( 'Currently using:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html( $field->provenance_label ) . '</p>';
		}
		if ( [] !== $field->provenance_lines ) {
			echo '<details class="cetech-de-field-source"><summary>' . esc_html__( 'Setting source', 'cetech-woocommerce-delivery-engine' ) . '</summary>';
			echo '<ul class="cetech-de-provenance-lines">';
			foreach ( $field->provenance_lines as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul>';
			echo '</details>';
		}
		if ( [] !== $field->validation_messages ) {
			echo '<ul class="cetech-de-validation-messages" role="status">';
			foreach ( $field->validation_messages as $message ) {
				echo '<li>' . esc_html( $message ) . '</li>';
			}
			echo '</ul>';
		}

		if ( ! $field->is_global_root ) {
			if ( $field->is_collection ) {
				echo '<p><strong>' . esc_html__( 'Delivery options that will apply:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
				echo esc_html( [] === $field->effective_members ? __( 'No delivery options for this setup', 'cetech-woocommerce-delivery-engine' ) : implode( ', ', array_map( 'strval', $field->effective_members ) ) );
				echo '</p>';
			} else {
				echo '<p><strong>' . esc_html__( 'Value that will apply:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
				if ( 'disabled' === $field->effective_state ) {
					echo esc_html__( 'Turned off', 'cetech-woocommerce-delivery-engine' );
				} elseif ( null === $field->effective_value ) {
					echo esc_html__( 'Needs configuration', 'cetech-woocommerce-delivery-engine' );
				} else {
					echo esc_html( is_scalar( $field->effective_value ) ? (string) $field->effective_value : '' );
				}
				echo '</p>';
			}
		}

		echo '</div>';
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\FieldEditViewModel $field
	 */
	private function render_scalar_inputs( $field, string $field_id ): void {
		$value_id = $field_id . '_value';
		echo '<div class="cetech-de-mode-panel" data-show-for="override">';
		echo '<label for="' . esc_attr( $value_id ) . '">' . esc_html__( 'Value to use here', 'cetech-woocommerce-delivery-engine' ) . '</label> ';

		$draft_field = $this->draft_field( $field->field_key );
		$current = is_array( $draft_field ) && isset( $draft_field['value'] )
			? (string) $draft_field['value']
			: ( is_scalar( $field->configured_value ) || null === $field->configured_value
				? (string) ( $field->configured_value ?? '' )
				: '' );

		if ( is_array( $field->enum_options ) ) {
			echo '<select id="' . esc_attr( $value_id ) . '" name="fields[' . esc_attr( $field->field_key ) . '][value]" aria-describedby="' . esc_attr( $field_id . '_desc' ) . '">';
			echo '<option value="">' . esc_html__( 'Select…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
			foreach ( $field->enum_options as $value => $label ) {
				printf(
					'<option value="%1$s" %2$s>%3$s</option>',
					esc_attr( (string) $value ),
					selected( $current, (string) $value, false ),
					esc_html( $label )
				);
			}
			echo '</select>';
		} elseif ( is_array( $field->selector_options ) ) {
			echo '<select id="' . esc_attr( $value_id ) . '" name="fields[' . esc_attr( $field->field_key ) . '][value]" class="cetech-de-entity-select" aria-describedby="' . esc_attr( $field_id . '_desc' ) . '">';
			echo '<option value="">' . esc_html__( 'Select…', 'cetech-woocommerce-delivery-engine' ) . '</option>';
			foreach ( $field->selector_options as $id => $label ) {
				printf(
					'<option value="%1$s" %2$s>%3$s</option>',
					esc_attr( (string) $id ),
					selected( $current, (string) $id, false ),
					esc_html( $label )
				);
			}
			echo '</select>';
		} else {
			printf(
				'<input type="number" step="1" id="%1$s" name="fields[%2$s][value]" value="%3$s" aria-describedby="%4$s" />',
				esc_attr( $value_id ),
				esc_attr( $field->field_key ),
				esc_attr( $current ),
				esc_attr( $field_id . '_desc' )
			);
			echo '<p class="description">' . esc_html__( 'Zero is valid where the field allows it. Invalid numbers are rejected (never treated as free/zero shipping).', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\FieldEditViewModel $field
	 */
	private function render_collection_inputs( $field, string $field_id ): void {
		echo '<div class="cetech-de-mode-panel" data-show-for="add,remove,replace">';
		echo '<p class="description">' . esc_html__( 'The level above is the product, or your Site-wide Defaults. “Add” keeps its options and adds the ones you tick. “Remove” keeps its options without the ones you tick. “Use only these options” ignores its options. If you tick nothing there, this setup has no delivery options.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$members_name = 'fields[' . $field->field_key . '][members][]';
		$draft_field  = $this->draft_field( $field->field_key );
		$draft_members = is_array( $draft_field ) && isset( $draft_field['members'] ) && is_array( $draft_field['members'] )
			? $draft_field['members']
			: null;
		if ( is_array( $field->selector_options ) ) {
			echo '<fieldset><legend>' . esc_html__( 'Members', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
			foreach ( $field->selector_options as $id => $label ) {
				$member_ids = null !== $draft_members ? $draft_members : $field->configured_members;
				$checked = in_array( (int) $id, array_map( 'intval', $member_ids ), true );
				printf(
					'<label style="display:block;"><input type="checkbox" name="%1$s" value="%2$s" %3$s /> %4$s</label>',
					esc_attr( $members_name ),
					esc_attr( (string) $id ),
					checked( $checked, true, false ),
					esc_html( $label )
				);
			}
			echo '</fieldset>';
		} else {
			$value = implode( ', ', array_map( 'strval', null !== $draft_members ? $draft_members : $field->configured_members ) );
			printf(
				'<label for="%1$s">%2$s</label> <input type="text" class="regular-text" id="%1$s" name="fields[%3$s][members]" value="%4$s" />',
				esc_attr( $field_id . '_members' ),
				esc_html__( 'Member IDs (comma-separated, order preserved)', 'cetech-woocommerce-delivery-engine' ),
				esc_attr( $field->field_key ),
				esc_attr( $value )
			);
		}
		echo '</div>';
	}

	/**
	 * @return list<int>
	 */
	private function resolve_product_category_ids( int $product_id ): array {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return [];
		}

		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return [];
		}

		$ids = $product->get_category_ids();
		return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : [] ) ) );
	}

	private function draft_key( string $scope_type, int $scope_id, string $slice_key, ?int $parent_product_id ): string {
		return 'cetech_de_scoped_draft_' . get_current_user_id() . '_' . sanitize_key( $scope_type ) . '_' . $scope_id . '_' . sanitize_key( $slice_key ) . '_' . ( null === $parent_product_id ? 'none' : (string) $parent_product_id );
	}

	private function new_token(): string {
		return function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
	}

	private function guard_inputs( string $action ): void {
		$envelope = $this->form_envelope ?? [];
		$revision = (string) ( $envelope['expected_revision'] ?? 0 );
		$row_id   = (string) ( $envelope['expected_scope_row_id'] ?? 0 );
		$token    = 'reset' === $action ? (string) ( $envelope['reset_token'] ?? '' ) : (string) ( $envelope['save_token'] ?? '' );
		echo '<input type="hidden" name="expected_revision" value="' . esc_attr( $revision ) . '" />';
		echo '<input type="hidden" name="expected_scope_row_id" value="' . esc_attr( $row_id ) . '" />';
		echo '<input type="hidden" name="request_token" value="' . esc_attr( $token ) . '" />';
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function retain_failed_draft( string $scope_type, int $scope_id, string $slice_key, ?int $parent_product_id, array $fields, ?int $expected_revision, ?int $expected_row_id, string $request_token, bool $reset, bool $known_stale = false ): void {
		AbstractWpdbRepository::replace_closed_connection();
		$key      = $this->draft_key( $scope_type, $scope_id, $slice_key, $parent_product_id );
		$existing = get_transient( $key );
		$existing = is_array( $existing ) ? $existing : [];
		$save     = $reset ? (string) ( $existing['save_token'] ?? $this->new_token() ) : $request_token;
		$reset_token = $reset ? $request_token : (string) ( $existing['reset_token'] ?? $this->new_token() );
		if ( '' === $save ) {
			$save = $this->new_token();
		}
		if ( '' === $reset_token || $reset_token === $save ) {
			$reset_token = $this->new_token();
		}
		set_transient(
			$key,
			[
				'scope_type'            => $scope_type,
				'scope_id'              => $scope_id,
				'slice_key'             => $slice_key,
				'parent_product_id'     => $parent_product_id,
				'fields'                => $fields,
				'expected_revision'     => $expected_revision,
				'expected_scope_row_id' => $expected_row_id,
				'save_token'            => $save,
				'reset_token'           => $reset_token,
				'authority'             => $known_stale ? 'current' : 'submitted',
			],
			15 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * @param \CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationEditViewModel $model
	 * @return array<string, mixed>
	 */
	private function render_current_authority_notice(): void {
		if ( ! is_array( $this->form_envelope ) || 'current' !== (string) ( $this->form_envelope['authority'] ?? '' ) ) {
			return;
		}

		echo '<p class="cetech-de-current-authority">' . esc_html__( 'Someone else saved this page while you were working. Your changes are still here but not saved. Save again to keep them.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
	}

	/**
	 * @param list<string> $errors
	 */
	private function is_known_stale( array $errors ): bool {
		foreach ( $errors as $error ) {
			if ( str_contains( $error, ScopedConfigurationNotices::stale_message() ) ) {
				return true;
			}
		}

		return false;
	}

	private function retry_envelope( $model ): array {
		$draft = $this->unsaved_draft;
		if ( is_array( $draft ) && 'current' === (string) ( $draft['authority'] ?? '' ) ) {
			if ( null === $this->generated_save_token ) {
				$this->generated_save_token  = $this->new_token();
				$this->generated_reset_token = $this->new_token();
			}

			return [
				'expected_revision'     => $model->config_version,
				'expected_scope_row_id' => (int) ( $model->technical_details['scope_row_id'] ?? 0 ),
				'save_token'            => (string) $this->generated_save_token,
				'reset_token'           => (string) $this->generated_reset_token,
				'fields'                => is_array( $draft['fields'] ?? null ) ? $draft['fields'] : [],
				'authority'             => 'current',
			];
		}
		if ( is_array( $draft ) && array_key_exists( 'expected_revision', $draft ) && null !== $draft['expected_revision'] ) {
			$save  = (string) ( $draft['save_token'] ?? '' );
			$reset = (string) ( $draft['reset_token'] ?? '' );
			if ( '' === $save ) {
				$save = $this->new_token();
			}
			if ( '' === $reset || $reset === $save ) {
				$reset = $this->new_token();
			}

			return [
				'expected_revision'     => (int) $draft['expected_revision'],
				'expected_scope_row_id' => (int) ( $draft['expected_scope_row_id'] ?? 0 ),
				'save_token'            => $save,
				'reset_token'           => $reset,
				'fields'                => is_array( $draft['fields'] ?? null ) ? $draft['fields'] : [],
			];
		}
		if ( null === $this->generated_save_token ) {
			$this->generated_save_token  = $this->new_token();
			$this->generated_reset_token = $this->new_token();
		}

		return [
			'expected_revision'     => $model->config_version,
			'expected_scope_row_id' => (int) ( $model->technical_details['scope_row_id'] ?? 0 ),
			'save_token'            => (string) $this->generated_save_token,
			'reset_token'           => (string) $this->generated_reset_token,
			'fields'                => [],
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function matching_draft( ConfigurationScopeType $scope_type, int $scope_id, string $slice_key, ?int $parent_product_id ): ?array {
		$draft = get_transient( $this->draft_key( $scope_type->value, $scope_id, $slice_key, $parent_product_id ) );
		if ( ! is_array( $draft ) ) {
			return null;
		}
		if ( (string) ( $draft['scope_type'] ?? '' ) !== $scope_type->value || (int) ( $draft['scope_id'] ?? 0 ) !== $scope_id || (string) ( $draft['slice_key'] ?? '' ) !== $slice_key ) {
			return null;
		}
		$draft_parent = $draft['parent_product_id'] ?? null;
		if ( ( null === $parent_product_id ? null : (int) $parent_product_id ) !== ( null === $draft_parent || '' === $draft_parent ? null : (int) $draft_parent ) ) {
			return null;
		}

		return $draft;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function draft_field( string $field_key ): ?array {
		$fields = is_array( $this->unsaved_draft ) ? ( $this->unsaved_draft['fields'] ?? null ) : null;
		if ( ! is_array( $fields ) || ! isset( $fields[ $field_key ] ) || ! is_array( $fields[ $field_key ] ) ) {
			return null;
		}

		return $fields[ $field_key ];
	}
}
