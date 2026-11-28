<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\TestCase;

/** The control screen: server-side manage_options on every POST, the staff view and the history. */
final class EmergencyPauseControlScreenTest extends TestCase {

	private const GLOBAL_KEYS = [ 'cetech_de_test_is_admin', 'cetech_de_test_logged_in', 'cetech_de_test_user_id', 'cetech_de_test_caps', 'cetech_de_test_transients', 'cetech_de_test_users', 'cetech_de_test_redirects', 'cetech_de_test_wp_die' ];

	private EmergencyPauseFixture $f;
	/** @var array<string, mixed> */
	private array $saved_globals = [];
	/** @var array<string, mixed> */
	private array $saved_post = [];

	protected function setUp(): void {
		foreach ( self::GLOBAL_KEYS as $key ) {
			$this->saved_globals[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$this->saved_post                     = $_POST;
		$_POST                                = [];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_users']      = [
			EmergencyPauseFixture::ADMIN       => (object) [ 'display_name' => 'Ama Admin' ],
			EmergencyPauseFixture::OTHER_ADMIN => (object) [ 'display_name' => 'Kofi Admin' ],
		];
		$this->as_user( EmergencyPauseFixture::ADMIN, [ 'manage_options' => true, 'manage_delivery_settings' => true ] );
		AdminPageAccess::bind( null );
		$this->f = new EmergencyPauseFixture();
	}

	protected function tearDown(): void {
		foreach ( $this->saved_globals as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		$_POST = $this->saved_post;
	}

	/** @param array<string, bool> $caps */
	private function as_user( int $id, array $caps ): void {
		$GLOBALS['cetech_de_test_user_id'] = $id;
		$GLOBALS['cetech_de_test_caps']    = $caps;
	}

	private function screen(): EmergencyPauseControlScreen {
		return new EmergencyPauseControlScreen( $this->f->service(), new AdminActionHandler( new AdminNoticeService() ), new EmergencyPauseStaffView( static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ) ) );
	}

	/** @param array<string, string> $fields */
	private function post( string $action, array $fields, bool $nonce = true ): void {
		$_POST = [ 'cetech_de_action' => $action ] + $fields + ( $nonce ? [ 'cetech_de_nonce' => 'test-nonce-' . $action ] : [] );
		try {
			$this->screen()->handle_actions();
			self::fail( 'Every handled POST ends in a redirect.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
	}

	private function flash(): array {
		return $GLOBALS['cetech_de_test_transients'][ 'cetech_de_admin_notice_' . get_current_user_id() ] ?? [];
	}

	private function render(): string {
		ob_start();
		try {
			$this->screen()->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	public function test_an_administrator_post_pauses_checkout(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => $this->f->local( 3600 ) ] );
		$record = $this->f->service()->current()->record;
		self::assertTrue( $record->paused() );
		self::assertSame( 'Courier strike', $record->reason );
		self::assertSame( EmergencyPauseFixture::NOW + 3600, $record->ends_at );
		self::assertSame( 'success', $this->flash()['type'] );
		self::assertSame( [ 'emergency_pause.pause' ], $this->f->actions() );
	}

	public function test_a_direct_post_without_manage_options_is_refused_before_any_read_or_write(): void {
		$this->as_user( EmergencyPauseFixture::EDITOR, [ 'manage_delivery_settings' => true, 'manage_shipments' => true ] );
		foreach ( [ EmergencyPauseControlScreen::ACTION_PAUSE, EmergencyPauseControlScreen::ACTION_UPDATE, EmergencyPauseControlScreen::ACTION_RESUME ] as $action ) {
			$this->post( $action, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ] );
			self::assertSame( 'error', $this->flash()['type'] );
			self::assertSame( 'You do not have permission to perform this action.', $this->flash()['message'] );
		}
		self::assertSame( 0, $this->f->store->reads );
		self::assertSame( 0, $this->f->store->writes );
		self::assertSame( [], $this->f->entries() );
	}

	public function test_an_administrator_id_that_the_service_does_not_accept_is_refused(): void {
		// Capability present, but the service's own check (the acting user is an administrator) fails.
		$this->as_user( EmergencyPauseFixture::EDITOR, [ 'manage_options' => true ] );
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ] );
		self::assertSame( 'Only administrators can pause or resume delivery checkout.', $this->flash()['message'] );
		self::assertSame( 0, $this->f->store->writes );
	}

	public function test_a_post_without_a_valid_nonce_changes_nothing(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ], false );
		self::assertSame( 'Security check failed. Please try again.', $this->flash()['message'] );
		self::assertSame( 0, $this->f->store->writes );
	}

	public function test_invalid_input_keeps_the_draft_and_says_which_rule_failed(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'ab', 'end_time' => '' ] );
		self::assertSame( 'error', $this->flash()['type'] );
		self::assertSame( 'The reason must be at least 3 characters long.', $this->flash()['message'] );
		self::assertSame( [ 'reason' => 'ab', 'end_time' => '' ], $GLOBALS['cetech_de_test_transients'][ 'cetech_de_admin_draft_' . EmergencyPauseFixture::ADMIN . '_cetech-emergency-pause' ] );
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => $this->f->local( -600 ) ] );
		self::assertSame( 'The end time must be in the future.', $this->flash()['message'] );
		self::assertSame( 0, $this->f->store->writes );
	}

	public function test_a_stale_or_malformed_revision_is_a_conflict(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ] );
		foreach ( [ '1', '0', '-2', '2.0', '99999999999999999999', '' ] as $revision ) {
			$this->post( EmergencyPauseControlScreen::ACTION_RESUME, [ 'expected_revision' => $revision ] );
			self::assertSame( 'warning', $this->flash()['type'], $revision );
		}
		self::assertTrue( $this->f->service()->current()->record->paused() );
		$this->post( EmergencyPauseControlScreen::ACTION_RESUME, [ 'expected_revision' => '2' ] );
		self::assertFalse( $this->f->service()->current()->record->paused() );
	}

	public function test_the_paused_state_is_shown_in_words_with_reason_person_time_and_end(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike & flooding', 'end_time' => $this->f->local( 3600 ) ] );
		$html = $this->render();
		self::assertStringContainsString( 'Delivery checkout is paused.', $html );
		self::assertStringContainsString( 'Reason: Courier strike &amp; flooding', $html, 'The reason is escaped.' );
		self::assertStringContainsString( 'Paused by Ama Admin since 15 Jan 2027, 08:00 (UTC).', $html );
		self::assertStringContainsString( 'Ends 15 Jan 2027, 09:00 (UTC). Checkout opens again automatically then.', $html );
		self::assertStringContainsString( 'Delivery checkout is temporarily paused; please try again shortly.', $html );
		self::assertStringContainsString( 'name="cetech_de_action" value="cetech_de_emergency_pause_update"', $html );
		self::assertStringContainsString( 'name="cetech_de_action" value="cetech_de_emergency_pause_resume"', $html );
		self::assertStringContainsString( 'value="2027-01-15T09:00"', $html, 'The end time field shows the stored time in the site zone.' );
		self::assertStringNotContainsString( 'cetech_de_emergency_pause_start', $html );
		self::assertStringContainsString( 'Recent pause history', $html );
		self::assertStringContainsString( '<td>Paused</td><td>Ama Admin</td><td>Open to Paused</td><td>Courier strike &amp; flooding</td>', $html );
	}

	public function test_the_open_state_offers_the_pause_form_with_required_reason_and_optional_end_time(): void {
		$html = $this->render();
		self::assertStringContainsString( 'Delivery checkout is open.', $html );
		self::assertStringContainsString( 'value="cetech_de_emergency_pause_start"', $html );
		self::assertStringContainsString( 'name="reason" required minlength="3" maxlength="500"', $html );
		self::assertStringContainsString( 'type="datetime-local"', $html );
		self::assertStringContainsString( 'Site time zone: UTC.', $html );
		self::assertStringContainsString( 'name="cetech_de_nonce" value="test-nonce-cetech_de_emergency_pause_start"', $html );
		self::assertStringContainsString( 'No pause changes have been recorded yet.', $html );
	}

	public function test_staff_without_manage_options_see_the_state_and_history_but_no_forms(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ] );
		$this->as_user( EmergencyPauseFixture::EDITOR, [ 'manage_delivery_settings' => true ] );
		$html = $this->render();
		self::assertStringContainsString( 'Delivery checkout is paused.', $html );
		self::assertStringContainsString( 'No end time. Checkout stays paused until an administrator resumes it.', $html );
		self::assertStringContainsString( 'Only administrators can pause or resume delivery checkout.', $html );
		self::assertStringNotContainsString( '<form', $html );
		self::assertStringContainsString( 'Recent pause history', $html );
	}

	public function test_a_closed_writer_shows_no_forms(): void {
		$this->f->writer = false;
		$html = $this->render();
		self::assertStringContainsString( 'Changes to the checkout pause are switched off on this site.', $html );
		self::assertStringNotContainsString( '<form', $html );
	}

	public function test_an_unreadable_state_is_said_plainly(): void {
		$this->f->store->fail_reads = true;
		$html = $this->render();
		self::assertStringContainsString( 'The checkout pause state could not be read.', $html );
		self::assertStringNotContainsString( '<form', $html );
	}

	public function test_an_automatic_resume_is_shown_in_the_history_without_a_person(): void {
		$this->post( EmergencyPauseControlScreen::ACTION_PAUSE, [ 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => $this->f->local( 600 ) ] );
		$this->f->now += 600;
		$html = $this->render();
		self::assertStringContainsString( 'Delivery checkout is open.', $html );
		self::assertStringContainsString( 'The last pause ended automatically at its end time, 15 Jan 2027, 08:10 (UTC).', $html );
		self::assertStringContainsString( '<td>Opened automatically at the end time</td><td>Automatic (end time reached)</td><td>Paused to Open</td><td>Courier strike</td>', $html );
	}
}
