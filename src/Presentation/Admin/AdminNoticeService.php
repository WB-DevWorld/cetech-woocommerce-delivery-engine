<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin;

/**
 * Flash admin notices across redirect-after-POST.
 */
final class AdminNoticeService {

	private const TRANSIENT_PREFIX = 'cetech_de_admin_notice_';

	private const DRAFT_PREFIX = 'cetech_de_admin_draft_';

	public function flash_success( string $message ): void {
		$this->flash( 'success', $message );
	}

	public function flash_error( string $message ): void {
		$this->flash( 'error', $message );
	}

	public function flash_warning( string $message ): void {
		$this->flash( 'warning', $message );
	}

	/**
	 * @param array<string, mixed> $input
	 */
	public function stash_form_draft( string $page_slug, array $input ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		set_transient(
			self::DRAFT_PREFIX . get_current_user_id() . '_' . sanitize_key( $page_slug ),
			$input,
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function consume_form_draft( string $page_slug ): ?array {
		if ( ! is_user_logged_in() ) {
			return null;
		}

		$key    = self::DRAFT_PREFIX . get_current_user_id() . '_' . sanitize_key( $page_slug );
		$stored = get_transient( $key );

		delete_transient( $key );

		return is_array( $stored ) ? $stored : null;
	}

	public function render_notices(): void {
		$notice = $this->take_notice();

		if ( null === $notice ) {
			return;
		}

		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( 'info' === $notice['type'] ? 'notice-info' : 'notice-' . $notice['type'] ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * The waiting notice, for a page that shows it in its own place. It is shown once.
	 *
	 * @return array{type: string, message: string}|null
	 */
	public function take_notice(): ?array {
		if ( ! is_admin() || ! is_user_logged_in() ) {
			return null;
		}

		$key    = self::TRANSIENT_PREFIX . get_current_user_id();
		$stored = get_transient( $key );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		delete_transient( $key );

		$type    = sanitize_key( (string) ( $stored['type'] ?? 'info' ) );
		$message = (string) ( $stored['message'] ?? '' );

		if ( '' === $message ) {
			return null;
		}

		return [
			'type'    => in_array( $type, [ 'success', 'error', 'warning' ], true ) ? $type : 'info',
			'message' => $message,
		];
	}

	private function flash( string $type, string $message ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		set_transient(
			self::TRANSIENT_PREFIX . get_current_user_id(),
			[
				'type'    => $type,
				'message' => $message,
			],
			MINUTE_IN_SECONDS
		);
	}
}
