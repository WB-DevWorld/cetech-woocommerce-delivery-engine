<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlCommand;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlProjection;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Domain\Contracts\ContractError;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlReadResult;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;

/**
 * The Settings page's checkout control section.
 *
 * - `enable_emergency_pause_control` on: the module passes the decision 4 pause screen, this
 *   section is that screen, and a POST of the earlier form is refused with "Nothing changed".
 * - Switch off (the default): the earlier audited form, as before, with one change found on
 *   staging: it used to open with the opposite of the current state selected ("Pause" while
 *   checkout was open), so one Save paused checkout. Both selects now open on the current state,
 *   so a Save without a deliberate change changes nothing (the writer answers "already in that
 *   state"). A pause recorded by the decision 4 control also shows its reason and end time.
 * - `CETECH_DE_EMERGENCY_WRITER_DISABLED`: no form, the recorded state is preserved.
 */
final class EmergencyControlSettings {

	public const ACTION = 'cetech_de_change_checkout_control';
	private const DRAFT_SCOPE = 'cetech-checkout-control';

	/**
	 * @param bool $writer_enabled False when `CETECH_DE_EMERGENCY_WRITER_DISABLED` closes every writer.
	 */
	public function __construct(
		private readonly EmergencyControlService $service,
		private readonly AdminActionHandler $actions,
		private readonly bool $writer_enabled = true,
		private readonly ?EmergencyPauseControlScreen $pause_screen = null,
		private readonly ?EmergencyPauseStaffView $view = null
	) {}

	public function handle_actions(): void {
		$this->pause_screen?->handle_actions();
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, 'manage_delivery_settings', DeliverySettingsPage::SLUG ) ) { return; }
		if ( null !== $this->pause_screen ) {
			$this->actions->notices()->flash_error( __( 'This checkout control form has been replaced by the emergency checkout pause. Nothing changed. Use the pause form below.', 'cetech-woocommerce-delivery-engine' ) );
			$this->actions->redirect( DeliverySettingsPage::SLUG );
		}
		if ( ! $this->writer_enabled ) {
			$this->actions->notices()->flash_error( __( 'Checkout controls cannot be changed right now.', 'cetech-woocommerce-delivery-engine' ) );
			$this->actions->redirect( DeliverySettingsPage::SLUG );
		}
		$context = RequestContext::create();
		try {
			$input = self::parse_form( $_POST );
			$identity = EmergencyControlCommand::identity( $this->site(), get_current_user_id(), $input['request_token'] );
			$payload = array_diff_key( $input, [ 'request_token' => true ] );
			$result = $this->service->transition( $identity, $payload, $context );
			AdminPageAccess::require_capability( 'manage_delivery_settings' );
			if ( 'unconfirmed' === $result->outcome->state ) {
				// An uncertain retry retains every original precondition and token.
				$this->actions->notices()->stash_form_draft( self::DRAFT_SCOPE, $input );
				$this->actions->notices()->flash_warning( __( 'The control change could not be confirmed. Check the current state or retry this request.', 'cetech-woocommerce-delivery-engine' ) );
			} elseif ( 'accepted' === $result->outcome->state ) {
				$this->actions->notices()->consume_form_draft( self::DRAFT_SCOPE );
				$this->actions->notices()->flash_success( $result->replayed
					? __( 'This request was already completed. The current checkout state is shown below.', 'cetech-woocommerce-delivery-engine' )
					: __( 'Checkout controls were saved. The current checkout state is shown below.', 'cetech-woocommerce-delivery-engine' ) );
			} elseif ( 'not_applicable' === $result->outcome->state ) {
				$this->actions->notices()->consume_form_draft( self::DRAFT_SCOPE );
				$this->actions->notices()->flash_success( __( 'The checkout control was already in that state. Nothing changed.', 'cetech-woocommerce-delivery-engine' ) );
			} else {
				// A known refusal has no uncertain accepted effect. Render a fresh envelope
				// while retaining only the requested semantic draft.
				$this->actions->notices()->stash_form_draft( self::DRAFT_SCOPE, [ 'desired_state' => $input['desired_state'], 'reason_code' => $input['reason_code'] ] );
				$this->actions->notices()->flash_error( __( 'These controls were not changed. Reload the current state before submitting again.', 'cetech-woocommerce-delivery-engine' ) );
			}
		} catch ( \InvalidArgumentException ) {
			// The selects open on the current state, so a change needs both a new state and a
			// matching reason; name that rule rather than calling the form invalid.
			$this->actions->notices()->flash_error( self::state_reason_mismatch( $_POST )
				? __( 'Choose a pause reason to pause checkouts, or "Resume after verification" to enable them. Nothing changed.', 'cetech-woocommerce-delivery-engine' )
				: __( 'The checkout-control form is invalid. Reload the current state and try again.', 'cetech-woocommerce-delivery-engine' ) );
		} catch ( \Throwable ) {
			$this->actions->notices()->flash_error( __( 'Checkout controls could not be confirmed. Reload the current state before trying again.', 'cetech-woocommerce-delivery-engine' ) );
		}
		$this->actions->redirect( DeliverySettingsPage::SLUG );
	}

	public function render(): void {
		if ( null !== $this->pause_screen ) {
			$this->pause_screen->render();
			return;
		}
		$raw = null;
		$site = $this->site();
		$view = EmergencyControlProjection::for_settings( $site, RequestContext::create(),
			static fn( int $requested, string $capability, string $purpose ): bool => $requested === ( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1 )
				&& is_admin() && ! AdminPageAccess::current_user_is_restricted() && current_user_can( $capability ),
			function () use ( $site, &$raw ): EmergencyControlReadResult { return $raw = $this->service->read( $site ); }
		);
		if ( $view instanceof ContractError ) { return; }
		AdminPageLayout::open_section( __( 'Emergency checkout control', 'cetech-woocommerce-delivery-engine' ),
			__( 'Pause new delivery and pickup checkouts and payments on unpaid managed orders. Existing paid orders and shipment work continue.', 'cetech-woocommerce-delivery-engine' ) );
		echo '<p role="status">' . esc_html( $view['message'] ) . '</p>';
		echo '<p class="description">' . esc_html__( 'This control applies to the whole store across Classic checkout, Blocks and Store API. It does not change your saved delivery settings.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$state = $view['ready'] ? $raw?->state : null;
		if ( null !== $state && ! $state->enabled() && EmergencyPauseRecord::is_current_format( $state->original_bytes() ) ) {
			$this->render_paused_details( EmergencyPauseRecord::from_control_state( $state ) );
		}
		if ( ! $this->writer_enabled || null === $state ) {
			echo '<p>' . esc_html__( 'Controls are unavailable. The recorded state is preserved.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		} else {
			$this->render_form( $state );
		}
		AdminPageLayout::close_section();
	}

	/** Strict form transport only; caller identity/site/capability are never accepted. */
	public static function parse_form( array $post ): array {
		$input = [];
		foreach ( [ 'opened_row_id', 'opened_revision', 'opened_bytes', 'desired_state', 'reason_code', 'request_token' ] as $key ) {
			if ( ! isset( $post[$key] ) || ! is_string( $post[$key] ) || strlen( $post[$key] ) > 4096 ) { throw new \InvalidArgumentException( 'Invalid control form.' ); }
			$input[$key] = function_exists( 'wp_unslash' ) ? wp_unslash( $post[$key] ) : $post[$key];
		}
		foreach ( [ 'opened_row_id', 'opened_revision' ] as $key ) {
			// Range is checked on the digits before any cast: PHP 8.5 warns when an out-of-range
			// numeric string is cast to int, so the earlier cast-and-compare check warned here.
			if ( ! is_string( $input[$key] ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]{0,18})$/D', $input[$key] )
				|| ( strlen( $input[$key] ) === strlen( (string) PHP_INT_MAX ) && strcmp( $input[$key], (string) PHP_INT_MAX ) > 0 ) ) { throw new \InvalidArgumentException( 'Invalid control form.' ); }
			$input[$key] = (int) $input[$key];
		}
		$bytes = base64_decode( $input['opened_bytes'], true );
		if ( false === $bytes || strlen( $bytes ) > 2048 || ! RequestContext::is_valid_identifier( $input['request_token'] )
			|| ! in_array( $input['desired_state'], [ 'enabled', 'checkout_suspended' ], true )
			|| ! in_array( $input['reason_code'], [ 'operator_pause', 'incident_pause', 'maintenance_pause', 'resume_verified' ], true )
			|| ( 'enabled' === $input['desired_state'] ) !== ( 'resume_verified' === $input['reason_code'] ) ) { throw new \InvalidArgumentException( 'Invalid control form.' ); }
		$input['opened_bytes'] = $bytes;
		return $input;
	}

	/** True when the state and reason are each known but do not belong together. */
	private static function state_reason_mismatch( array $post ): bool {
		$state  = $post['desired_state'] ?? null;
		$reason = $post['reason_code'] ?? null;

		return is_string( $state ) && is_string( $reason ) && in_array( $state, EmergencyControlState::STATES, true ) && in_array( $reason, EmergencyControlState::REASONS, true )
			&& ( 'enabled' === $state ) !== ( 'resume_verified' === $reason );
	}

	/** The earlier audited form. Both selects open on the current state, never on a change. */
	private function render_form( EmergencyControlState $state ): void {
		$draft = $this->actions->notices()->consume_form_draft( self::DRAFT_SCOPE ) ?? [];
		$input = [ 'opened_row_id' => $state->row_id, 'opened_revision' => $state->revision, 'opened_bytes' => $state->original_bytes(),
			'desired_state' => $state->state,
			'reason_code' => self::current_reason( $state ),
			'request_token' => RequestContext::create()->request_id ];
		if ( isset( $draft['request_token'] ) ) { $input = $draft; }
		else { foreach ( [ 'desired_state', 'reason_code' ] as $key ) { if ( isset( $draft[$key] ) ) { $input[$key] = $draft[$key]; } } }
		AdminPageAccess::require_capability( 'manage_delivery_settings' );
		echo '<form id="cetech-de-emergency-control" method="post" action="">';
		AdminFormHelper::nonce_field( self::ACTION );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( self::ACTION ) . '" />';
		foreach ( [ 'opened_row_id', 'opened_revision', 'request_token' ] as $key ) {
			echo '<input type="hidden" name="' . esc_attr( $key ) . '" value="' . esc_attr( (string) $input[$key] ) . '" />';
		}
		echo '<input type="hidden" name="opened_bytes" value="' . esc_attr( base64_encode( $input['opened_bytes'] ) ) . '" />';
		echo '<p><label for="cetech-de-emergency-state">' . esc_html__( 'Requested state', 'cetech-woocommerce-delivery-engine' ) . '</label> <select id="cetech-de-emergency-state" name="desired_state">';
		foreach ( [ 'enabled' => __( 'Enable checkouts', 'cetech-woocommerce-delivery-engine' ), 'checkout_suspended' => __( 'Pause checkouts and unpaid delivery-order payments', 'cetech-woocommerce-delivery-engine' ) ] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $input['desired_state'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p><label for="cetech-de-emergency-reason">' . esc_html__( 'Reason', 'cetech-woocommerce-delivery-engine' ) . '</label> <select id="cetech-de-emergency-reason" name="reason_code">';
		foreach ( [ 'operator_pause' => __( 'Operator pause', 'cetech-woocommerce-delivery-engine' ), 'incident_pause' => __( 'Incident pause', 'cetech-woocommerce-delivery-engine' ), 'maintenance_pause' => __( 'Maintenance pause', 'cetech-woocommerce-delivery-engine' ), 'resume_verified' => __( 'Resume after verification', 'cetech-woocommerce-delivery-engine' ) ] as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $input['reason_code'], $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p><button type="submit" class="button button-primary">' . esc_html__( 'Save checkout control', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
	}

	/** The reason select's opening value: the recorded reason when it fits the current state. */
	private static function current_reason( EmergencyControlState $state ): string {
		if ( $state->enabled() ) {
			return 'resume_verified';
		}

		return in_array( $state->reason_code, EmergencyControlState::REASONS, true ) && 'resume_verified' !== $state->reason_code ? $state->reason_code : 'operator_pause';
	}

	/** Reason and end time of a decision 4 pause, read-only, in words. */
	private function render_paused_details( EmergencyPauseRecord $record ): void {
		$view = $this->view ?? new EmergencyPauseStaffView();
		echo '<ul class="cetech-de-emergency-control-state">';
		/* translators: %s: the reason staff gave for the pause. */
		echo '<li>' . esc_html( sprintf( __( 'Reason: %s', 'cetech-woocommerce-delivery-engine' ), $view->reason( $record ) ) ) . '</li>';
		echo '<li>' . esc_html( $view->paused_since_sentence( $record ) ) . '</li>';
		if ( null !== $record->ends_at ) {
			/* translators: %s: date and time in the site time zone. */
			echo '<li>' . esc_html( sprintf( __( 'End time: %s.', 'cetech-woocommerce-delivery-engine' ), $view->time( $record->ends_at ) ) ) . '</li>';
		}
		echo '</ul>';
	}

	private function site(): int { return function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1; }
}
