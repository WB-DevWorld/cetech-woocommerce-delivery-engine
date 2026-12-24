<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlProjection;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseHistoryEntry;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseOutcome;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseSnapshot;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseEndTime;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseReason;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\AdminPageLayout;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;

/**
 * The emergency pause control (Frank's decision 4), shown in the Settings page's checkout
 * control section: the current state, the pause, change and resume forms for administrators,
 * and the recent history from the audit log.
 *
 * Every action is a POST with its own nonce. `manage_options` is checked on the server here
 * and again by the service.
 */
final class EmergencyPauseControlScreen {

	public const ACTION_PAUSE = 'cetech_de_emergency_pause_start';
	public const ACTION_UPDATE = 'cetech_de_emergency_pause_update';
	public const ACTION_RESUME = 'cetech_de_emergency_pause_resume';
	public const CAPABILITY = 'manage_options';
	public const ANCHOR = 'cetech-de-emergency-pause';
	private const DRAFT_SCOPE = 'cetech-emergency-pause';

	public function __construct(
		private readonly EmergencyPauseService $service,
		private readonly AdminActionHandler $actions,
		private readonly EmergencyPauseStaffView $view,
		private readonly string $page_slug = DeliverySettingsPage::SLUG
	) {}

	public function handle_actions(): void {
		foreach ( [ self::ACTION_PAUSE, self::ACTION_UPDATE, self::ACTION_RESUME ] as $action ) {
			if ( $this->actions->verify_post( $action, $action, self::CAPABILITY, $this->page_slug ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by verify_post().
				$this->handle( $action, $_POST );
			}
		}
	}

	/** @param array<string, mixed> $post */
	private function handle( string $action, array $post ): never {
		AdminPageAccess::require_capability( self::CAPABILITY );
		$actor    = get_current_user_id();
		$revision = self::revision( $post['expected_revision'] ?? null );
		$reason   = self::text( $post['reason'] ?? null );
		$end_time = self::text( $post['end_time'] ?? null );
		if ( null === $revision ) {
			$outcome = EmergencyPauseOutcome::conflict( null );
		} else {
			$outcome = match ( $action ) {
				self::ACTION_PAUSE  => $this->service->pause( $actor, $revision, $reason, $end_time ),
				self::ACTION_UPDATE => $this->service->update( $actor, $revision, $reason, $end_time ),
				default             => $this->service->resume( $actor, $revision ),
			};
		}
		$this->report( $outcome, self::ACTION_RESUME === $action ? null : [ 'reason' => $reason ?? '', 'end_time' => $end_time ?? '' ] );
		$this->actions->redirect( $this->page_slug );
	}

	/** @param array{reason: string, end_time: string}|null $draft */
	private function report( EmergencyPauseOutcome $outcome, ?array $draft ): void {
		$notices = $this->actions->notices();
		if ( $outcome->saved_change() || 'unchanged' === $outcome->status ) {
			$notices->consume_form_draft( self::DRAFT_SCOPE );
			$notices->flash_success( $this->message( $outcome ) );

			return;
		}
		if ( null !== $draft && in_array( $outcome->status, [ 'invalid', 'conflict', 'unavailable' ], true ) ) {
			$notices->stash_form_draft( self::DRAFT_SCOPE, $draft );
		}
		if ( 'conflict' === $outcome->status || 'unavailable' === $outcome->status ) {
			$notices->flash_warning( $this->message( $outcome ) );

			return;
		}
		$notices->flash_error( $this->message( $outcome ) );
	}

	public function message( EmergencyPauseOutcome $outcome ): string {
		return match ( $outcome->status ) {
			'saved' => match ( $outcome->code ) {
				'pause'  => __( 'Delivery checkout is paused. Customers now see the pause message.', 'cetech-woocommerce-delivery-engine' ),
				'resume' => __( 'Delivery checkout is open again.', 'cetech-woocommerce-delivery-engine' ),
				default  => __( 'The pause reason and end time were saved.', 'cetech-woocommerce-delivery-engine' ),
			},
			'unchanged' => __( 'Nothing changed. The reason and end time are the same as before.', 'cetech-woocommerce-delivery-engine' ),
			'conflict' => __( 'Someone else changed the checkout pause after this page was opened. Nothing was saved. Review the current state below and try again.', 'cetech-woocommerce-delivery-engine' ),
			'invalid' => match ( $outcome->code ) {
				'reason_required'       => __( 'Enter a reason for the pause.', 'cetech-woocommerce-delivery-engine' ),
				'reason_too_short'      => __( 'The reason must be at least 3 characters long.', 'cetech-woocommerce-delivery-engine' ),
				'reason_too_long'       => __( 'The reason must be at most 500 characters long.', 'cetech-woocommerce-delivery-engine' ),
				'reason_too_large'      => __( 'The reason is too long to save. Emoji and some rare symbols take extra room, so a reason with many of them must be shorter.', 'cetech-woocommerce-delivery-engine' ),
				'reason_not_plain_text' => __( 'Write the reason as plain text on one line, without HTML.', 'cetech-woocommerce-delivery-engine' ),
				'end_time_past'         => __( 'The end time must be in the future.', 'cetech-woocommerce-delivery-engine' ),
				'state_too_large'       => __( 'The reason is too long to save. Shorten it and try again.', 'cetech-woocommerce-delivery-engine' ),
				default                 => __( 'Enter the end time as a date and time, or leave it empty.', 'cetech-woocommerce-delivery-engine' ),
			},
			'refused' => match ( $outcome->code ) {
				'already_paused' => __( 'Delivery checkout is already paused. Change the reason or end time instead.', 'cetech-woocommerce-delivery-engine' ),
				'not_paused'     => __( 'Delivery checkout is not paused. Nothing changed.', 'cetech-woocommerce-delivery-engine' ),
				default          => __( 'The checkout pause cannot be changed. Contact support.', 'cetech-woocommerce-delivery-engine' ),
			},
			'not_authorized' => __( 'Only administrators can pause or resume delivery checkout.', 'cetech-woocommerce-delivery-engine' ),
			'writer_disabled' => __( 'Changes to the checkout pause are switched off on this site.', 'cetech-woocommerce-delivery-engine' ),
			default => __( 'The change could not be confirmed. Check the current state below before trying again.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	public function render(): void {
		echo '<div id="' . esc_attr( self::ANCHOR ) . '">';
		AdminPageLayout::open_section(
			__( 'Emergency checkout pause', 'cetech-woocommerce-delivery-engine' ),
			__( 'Pause new delivery and pickup checkouts across Classic checkout, Blocks and the Store API. Products without Delivery Engine choices still sell. Paid orders and shipments continue.', 'cetech-woocommerce-delivery-engine' )
		);
		try {
			$snapshot = $this->service->current();
		} catch ( \Throwable ) {
			echo '<p role="status"><strong>' . esc_html__( 'The checkout pause state could not be read.', 'cetech-woocommerce-delivery-engine' ) . '</strong> '
				. esc_html__( 'Until it can be read, checkouts with delivery or pickup choices are refused. Reload this page to try again.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			AdminPageLayout::close_section();
			echo '</div>';

			return;
		}
		$this->render_state( $snapshot );
		$this->render_forms( $snapshot );
		$this->render_history();
		AdminPageLayout::close_section();
		echo '</div>';
	}

	private function render_state( EmergencyPauseSnapshot $snapshot ): void {
		$record = $snapshot->record;
		echo '<div class="cetech-de-emergency-pause-state" role="status">';
		echo '<p><strong>' . esc_html( $this->view->state_sentence( $record ) ) . '</strong></p>';
		if ( $record->paused() ) {
			echo '<ul>';
			/* translators: %s: the reason staff gave for the pause. */
			echo '<li>' . esc_html( sprintf( __( 'Reason: %s', 'cetech-woocommerce-delivery-engine' ), $this->view->reason( $record ) ) ) . '</li>';
			echo '<li>' . esc_html( $this->view->paused_since_sentence( $record ) ) . '</li>';
			echo '<li>' . esc_html( $this->view->end_time_sentence( $record ) ) . '</li>';
			echo '</ul>';
			/* translators: %s: the fixed customer message. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Customers see: "%s"', 'cetech-woocommerce-delivery-engine' ), EmergencyControlProjection::paused_message() ) ) . '</p>';
		} elseif ( 'auto_resume' === $record->last_action && null !== $record->changed_at ) {
			/* translators: %s: date and time. */
			echo '<p class="description">' . esc_html( sprintf( __( 'The last pause ended automatically at its end time, %s.', 'cetech-woocommerce-delivery-engine' ), $this->view->time( $record->changed_at ) ) ) . '</p>';
		}
		if ( ! $snapshot->persisted ) {
			echo '<p class="description">' . esc_html__( 'The end time has passed, so checkout is open. The automatic resume is not recorded yet; changes are available once it is.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</div>';
	}

	private function render_forms( EmergencyPauseSnapshot $snapshot ): void {
		if ( ! $this->service->writer_enabled() ) {
			echo '<p>' . esc_html__( 'Changes to the checkout pause are switched off on this site. The current state is shown above.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		if ( AdminPageAccess::current_user_is_restricted() || ! current_user_can( self::CAPABILITY ) ) {
			echo '<p>' . esc_html__( 'Only administrators can pause or resume delivery checkout.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		if ( ! $snapshot->persisted ) {
			return;
		}
		$record   = $snapshot->record;
		$draft    = $this->actions->notices()->consume_form_draft( self::DRAFT_SCOPE ) ?? [];
		$timezone = $this->view->timezone();
		$reason   = is_string( $draft['reason'] ?? null ) ? $draft['reason'] : ( $record->paused() ? $record->reason : '' );
		$end_time = is_string( $draft['end_time'] ?? null ) ? $draft['end_time'] : ( null !== $record->ends_at ? EmergencyPauseEndTime::to_input( $record->ends_at, $timezone ) : '' );

		if ( ! $record->paused() ) {
			$this->open_form( self::ACTION_PAUSE, $record->revision );
			$this->terms_fields( 'pause', $reason, $end_time, $timezone );
			echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Pause delivery checkout', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';

			return;
		}
		echo '<h3>' . esc_html__( 'Change the reason or end time', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		$this->open_form( self::ACTION_UPDATE, $record->revision );
		$this->terms_fields( 'update', $reason, $end_time, $timezone );
		echo '<p><button type="submit" class="button">' . esc_html__( 'Save reason and end time', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
		echo '<h3>' . esc_html__( 'Resume', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		$this->open_form( self::ACTION_RESUME, $record->revision );
		echo '<p class="description">' . esc_html__( 'Customers can check out delivery and pickup choices again as soon as you resume.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Resume delivery checkout', 'cetech-woocommerce-delivery-engine' ) . '</button></p></form>';
	}

	private function open_form( string $action, int $revision ): void {
		echo '<form method="post" action="" class="cetech-de-emergency-pause-form">';
		AdminFormHelper::nonce_field( $action );
		echo '<input type="hidden" name="cetech_de_action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="expected_revision" value="' . esc_attr( (string) $revision ) . '" />';
	}

	private function terms_fields( string $prefix, string $reason, string $end_time, \DateTimeZone $timezone ): void {
		$reason_id = 'cetech-de-' . $prefix . '-reason';
		$end_id    = 'cetech-de-' . $prefix . '-end-time';
		echo '<p><label for="' . esc_attr( $reason_id ) . '">' . esc_html__( 'Reason (required)', 'cetech-woocommerce-delivery-engine' ) . '</label><br />';
		echo '<input type="text" class="large-text" id="' . esc_attr( $reason_id ) . '" name="reason" required minlength="' . esc_attr( (string) EmergencyPauseReason::MIN_CHARACTERS ) . '" maxlength="' . esc_attr( (string) EmergencyPauseReason::MAX_CHARACTERS ) . '" aria-describedby="' . esc_attr( $reason_id . '-help' ) . '" value="' . esc_attr( $reason ) . '" />';
		echo '<span id="' . esc_attr( $reason_id . '-help' ) . '" class="description">' . esc_html__( 'Plain text on one line, 3 to 500 characters. Emoji and some rare symbols take extra room, so a reason with many of them must be shorter. Staff see this reason; customers see only the fixed pause message.', 'cetech-woocommerce-delivery-engine' ) . '</span></p>';
		echo '<p><label for="' . esc_attr( $end_id ) . '">' . esc_html__( 'End time (optional)', 'cetech-woocommerce-delivery-engine' ) . '</label><br />';
		echo '<input type="datetime-local" id="' . esc_attr( $end_id ) . '" name="end_time" aria-describedby="' . esc_attr( $end_id . '-help' ) . '" value="' . esc_attr( $end_time ) . '" />';
		/* translators: %s: the site time zone, for example UTC or Africa/Accra. */
		echo '<span id="' . esc_attr( $end_id . '-help' ) . '" class="description"> ' . esc_html( sprintf( __( 'Site time zone: %s. Leave empty to keep checkout paused until an administrator resumes it.', 'cetech-woocommerce-delivery-engine' ), $this->view->zone_name( $timezone ) ) ) . '</span></p>';
	}

	private function render_history(): void {
		echo '<h3>' . esc_html__( 'Recent pause history', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		try {
			$entries = $this->service->history();
		} catch ( \Throwable ) {
			echo '<p>' . esc_html__( 'The pause history could not be read.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		if ( [] === $entries ) {
			echo '<p>' . esc_html__( 'No pause changes have been recorded yet.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

			return;
		}
		echo '<table class="widefat striped cetech-de-emergency-pause-history"><thead><tr>';
		foreach ( [ __( 'When', 'cetech-woocommerce-delivery-engine' ), __( 'Change', 'cetech-woocommerce-delivery-engine' ), __( 'By', 'cetech-woocommerce-delivery-engine' ), __( 'State', 'cetech-woocommerce-delivery-engine' ), __( 'Reason', 'cetech-woocommerce-delivery-engine' ), __( 'End time', 'cetech-woocommerce-delivery-engine' ) ] as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $entries as $entry ) {
			$this->render_history_row( $entry );
		}
		echo '</tbody></table>';
	}

	private function render_history_row( EmergencyPauseHistoryEntry $entry ): void {
		$cells = [
			$this->view->time( $entry->at ),
			$this->view->action_label( $entry->action ),
			$this->view->person( $entry->actor_user_id ),
			$this->view->history_state( $entry ),
			$this->view->reason_text( $entry->reason, $entry->legacy_reason_code ),
			null === $entry->ends_at ? __( 'None', 'cetech-woocommerce-delivery-engine' ) : $this->view->time( $entry->ends_at ),
		];
		echo '<tr>';
		foreach ( $cells as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}
		echo '</tr>';
	}

	private static function revision( mixed $value ): ?int {
		$value = is_string( $value ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $value ) : $value ) : null;
		// The range is checked on the digits; casting an out-of-range string warns on PHP 8.5.
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[1-9][0-9]{0,18}\z/D', $value )
			|| ( strlen( $value ) === strlen( (string) PHP_INT_MAX ) && strcmp( $value, (string) PHP_INT_MAX ) > 0 ) ) {
			return null;
		}

		return (int) $value;
	}

	private static function text( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > 4096 ) {
			return null;
		}

		return function_exists( 'wp_unslash' ) ? (string) wp_unslash( $value ) : $value;
	}
}
