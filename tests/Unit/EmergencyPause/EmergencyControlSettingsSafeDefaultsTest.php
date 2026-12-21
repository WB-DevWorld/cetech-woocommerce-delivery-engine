<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyAdmissionControlInterface;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlReadResult;
use CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState;
use CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyControlSettings;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\TestCase;

/**
 * Staging finding: with `enable_emergency_pause_control` off, the Settings page showed the
 * earlier checkout control form with "Pause checkouts" pre-selected while checkout was open, so
 * one click on "Save checkout control" paused checkout.
 *
 * With the switch off the earlier form stays (behaviour is otherwise unchanged), but both selects
 * now open on the current state. Submitting the form as rendered therefore asks for the state
 * checkout is already in, which the earlier writer answers with `not_applicable` and no write
 * (EmergencyControlOperationProfile::mutation; proved on MariaDB by
 * EmergencyControlRealDatabaseTest, "noop").
 */
final class EmergencyControlSettingsSafeDefaultsTest extends TestCase {

	private const GLOBAL_KEYS = [ 'cetech_de_test_is_admin', 'cetech_de_test_logged_in', 'cetech_de_test_user_id', 'cetech_de_test_caps', 'cetech_de_test_transients', 'cetech_de_test_users' ];

	/** @var array<string, mixed> */
	private array $saved = [];
	/** @var array<string, mixed> */
	private array $saved_post = [];
	private ?EmergencyControlState $state = null;
	private int $writer_opened = 0;

	protected function setUp(): void {
		foreach ( self::GLOBAL_KEYS as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$this->saved_post                     = $_POST;
		$_POST                                = [];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = EmergencyPauseFixture::ADMIN;
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_options' => true, 'manage_delivery_settings' => true ];
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_users']      = [ 4 => (object) [ 'display_name' => 'Esi Admin' ], EmergencyPauseFixture::ADMIN => (object) [ 'display_name' => 'Ama Admin' ] ];
		AdminPageAccess::bind( null );
		$this->state         = EmergencyControlState::absent( 1 );
		$this->writer_opened = 0;
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
		$_POST = $this->saved_post;
	}

	/**
	 * The Plugin.php wiring with the switch off: no pause screen. The state comes from a stand-in
	 * reader; the earlier writer's transport counts any attempt to open it.
	 */
	private function settings( bool $writer_enabled = true ): EmergencyControlSettings {
		$reader  = new class( $this ) implements EmergencyAdmissionControlInterface {
			public function __construct( private EmergencyControlSettingsSafeDefaultsTest $test ) {}
			public function read( int $site_id, ?RequestContext $request = null ): EmergencyControlReadResult { return $this->test->current( $request ?? RequestContext::create() ); }
			public function confirm_enabled( int $site_id, int $expected_revision, ?callable $unchanged_facts = null, ?RequestContext $request = null ): EmergencyControlReadResult { throw new \LogicException( 'not used' ); }
		};
		$factory = new class( $this ) implements OperationConnectionFactory {
			public function __construct( private EmergencyControlSettingsSafeDefaultsTest $test ) {}
			public function open(): OperationSession { $this->test->writer_opened(); throw new \LogicException( 'The earlier writer is not reached in these tests.' ); }
		};
		$service = new EmergencyControlService( $factory, static fn (): bool => true, null, null, null, false, $reader );

		return new EmergencyControlSettings( $service, new AdminActionHandler( new AdminNoticeService() ), $writer_enabled, null, new EmergencyPauseStaffView( static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ) ) );
	}

	public function current( RequestContext $request ): EmergencyControlReadResult {
		return null === $this->state ? EmergencyControlReadResult::unavailable( 'temporarily_unavailable', $request ) : EmergencyControlReadResult::ready( $this->state );
	}

	public function writer_opened(): void {
		++$this->writer_opened;
	}

	private function render( bool $writer_enabled = true ): string {
		ob_start();
		try {
			$this->settings( $writer_enabled )->render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * What a browser would POST for the form as rendered: every hidden field and, for each select,
	 * the selected option (or the first, as browsers do when none is selected).
	 *
	 * @return array<string, string>
	 */
	private static function submitted_as_rendered( string $html ): array {
		$fields = [];
		preg_match_all( '/<input type="hidden" name="([^"]+)" value="([^"]*)" \/>/', $html, $hidden, PREG_SET_ORDER );
		foreach ( $hidden as $match ) {
			$fields[ $match[1] ] = html_entity_decode( $match[2], ENT_QUOTES, 'UTF-8' );
		}
		preg_match_all( '/<select [^>]*name="([^"]+)">(.*?)<\/select>/s', $html, $selects, PREG_SET_ORDER );
		foreach ( $selects as $select ) {
			preg_match_all( '/<option value="([^"]*)"( selected="selected")?>/', $select[2], $options, PREG_SET_ORDER );
			$chosen = $options[0][1];
			foreach ( $options as $option ) {
				if ( isset( $option[2] ) && '' !== $option[2] ) {
					$chosen = $option[1];
				}
			}
			$fields[ $select[1] ] = $chosen;
		}

		return $fields;
	}

	public function test_open_checkout_opens_the_form_on_enable_never_on_pause(): void {
		$html = $this->render();
		self::assertStringContainsString( 'Checkouts are enabled.', $html );
		self::assertStringContainsString( 'id="cetech-de-emergency-control"', $html, 'The earlier form is still offered with the switch off.' );
		self::assertStringContainsString( '<option value="enabled" selected="selected">Enable checkouts</option>', $html );
		self::assertStringContainsString( '<option value="checkout_suspended">Pause checkouts and unpaid delivery-order payments</option>', $html );
		self::assertStringContainsString( '<option value="resume_verified" selected="selected">Resume after verification</option>', $html );
		self::assertSame( 2, substr_count( $html, 'selected="selected"' ) );
		self::assertStringContainsString( 'Save checkout control', $html );
	}

	public function test_saving_the_form_as_rendered_asks_for_the_current_state_and_no_change(): void {
		$cases = [
			'absent'           => EmergencyControlState::absent( 1 ),
			'format 1 open'    => EmergencyControlState::from_physical( 1, 9, EmergencyPauseFixture::legacy( 'enabled', 4, 'resume_verified' ) ),
			'format 1 paused'  => EmergencyControlState::from_physical( 1, 9, EmergencyPauseFixture::legacy( 'checkout_suspended', 3, 'incident_pause' ) ),
			'format 2 paused'  => EmergencyControlState::from_physical( 1, 9, EmergencyPauseRecord::absent( 1 )->pause( EmergencyPauseFixture::ADMIN, 1800000000, 'Courier strike', null )->to_json() ),
			'format 2 resumed' => EmergencyControlState::from_physical( 1, 9, EmergencyPauseRecord::absent( 1 )->pause( EmergencyPauseFixture::ADMIN, 1800000000, 'Courier strike', null )->resume( EmergencyPauseFixture::ADMIN, 1800000600 )->to_json() ),
		];
		foreach ( $cases as $name => $state ) {
			$this->state = $state;
			$parsed      = EmergencyControlSettings::parse_form( self::submitted_as_rendered( $this->render() ) );
			self::assertSame( $state->state, $parsed['desired_state'], $name . ': the rendered form asks for the current state.' );
			self::assertSame( $state->revision, $parsed['opened_revision'], $name );
			self::assertSame( $state->original_bytes(), $parsed['opened_bytes'], $name );
		}
	}

	public function test_a_format_one_pause_opens_on_pause_with_its_recorded_reason(): void {
		$this->state = EmergencyControlState::from_physical( 1, 9, EmergencyPauseFixture::legacy( 'checkout_suspended', 3, 'maintenance_pause' ) );
		$html        = $this->render();
		self::assertStringContainsString( 'New delivery and pickup checkouts are paused.', $html );
		self::assertStringContainsString( '<option value="checkout_suspended" selected="selected">', $html );
		self::assertStringNotContainsString( '<option value="enabled" selected="selected">', $html, 'Nor does a paused store open on a resume.' );
		self::assertStringContainsString( '<option value="maintenance_pause" selected="selected">', $html );
		self::assertStringNotContainsString( 'cetech-de-emergency-control-state', $html, 'A format 1 pause renders exactly as before.' );
	}

	public function test_a_decision_four_pause_shows_its_reason_and_end_time_above_the_form(): void {
		$json        = EmergencyPauseRecord::absent( 1 )->pause( EmergencyPauseFixture::ADMIN, 1800000000, 'Courier strike', PHP_INT_MAX - 1 )->to_json();
		$this->state = EmergencyControlState::from_physical( 1, 9, $json );
		$html        = $this->render();
		self::assertStringContainsString( 'Reason: Courier strike', $html );
		self::assertStringContainsString( 'Paused by Ama Admin since 15 Jan 2027, 08:00 (UTC).', $html );
		self::assertStringContainsString( 'End time: ', $html );
		self::assertStringContainsString( '<option value="checkout_suspended" selected="selected">', $html );
		self::assertStringContainsString( '<option value="operator_pause" selected="selected">', $html );
	}

	public function test_a_decision_four_pause_whose_end_time_has_passed_reads_and_opens_as_enabled(): void {
		$json        = EmergencyPauseRecord::absent( 1 )->pause( EmergencyPauseFixture::ADMIN, 900, 'Courier strike', 1000 )->to_json();
		$this->state = EmergencyControlState::from_physical( 1, 9, $json );
		$html        = $this->render();
		self::assertStringContainsString( 'Checkouts are enabled.', $html );
		self::assertStringNotContainsString( 'Courier strike', $html );
		self::assertStringContainsString( '<option value="enabled" selected="selected">', $html );
	}

	public function test_the_kill_switch_keeps_the_recorded_state_line_and_no_form(): void {
		$this->state = EmergencyControlState::from_physical( 1, 9, EmergencyPauseFixture::legacy( 'checkout_suspended', 3, 'incident_pause' ) );
		$html        = $this->render( false );
		self::assertStringContainsString( 'New delivery and pickup checkouts are paused.', $html );
		self::assertStringContainsString( 'The recorded state is preserved.', $html );
		self::assertStringNotContainsString( '<form', $html );
	}

	public function test_an_unreadable_state_offers_nothing_to_change(): void {
		$this->state = null;
		$html        = $this->render();
		self::assertStringContainsString( 'Controls are unavailable. The recorded state is preserved.', $html );
		self::assertStringNotContainsString( '<form', $html );
	}

	public function test_a_state_without_a_matching_reason_is_refused_with_the_rule_and_no_write(): void {
		foreach ( [ [ 'checkout_suspended', 'resume_verified' ], [ 'enabled', 'operator_pause' ] ] as [ $desired, $reason ] ) {
			$GLOBALS['cetech_de_test_transients'] = [];
			$_POST = [ 'cetech_de_action' => EmergencyControlSettings::ACTION, 'cetech_de_nonce' => 'test-nonce-' . EmergencyControlSettings::ACTION, 'opened_row_id' => '0', 'opened_revision' => '1', 'opened_bytes' => '', 'desired_state' => $desired, 'reason_code' => $reason, 'request_token' => RequestContext::create()->request_id ];
			try {
				$this->settings()->handle_actions();
				self::fail( 'A handled POST redirects.' );
			} catch ( \RuntimeException $redirect ) {
				self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
			}
			$flash = $GLOBALS['cetech_de_test_transients'][ 'cetech_de_admin_notice_' . EmergencyPauseFixture::ADMIN ];
			self::assertSame( 'error', $flash['type'] );
			self::assertSame( 'Choose a pause reason to pause checkouts, or "Resume after verification" to enable them. Nothing changed.', $flash['message'] );
		}
		self::assertSame( 0, $this->writer_opened );
		self::assertTrue( $this->state?->enabled() );
	}

	public function test_other_invalid_forms_keep_the_earlier_message(): void {
		$_POST = [ 'cetech_de_action' => EmergencyControlSettings::ACTION, 'cetech_de_nonce' => 'test-nonce-' . EmergencyControlSettings::ACTION, 'opened_row_id' => '-1', 'opened_revision' => '1', 'opened_bytes' => '', 'desired_state' => 'checkout_suspended', 'reason_code' => 'operator_pause', 'request_token' => RequestContext::create()->request_id ];
		try {
			$this->settings()->handle_actions();
			self::fail( 'A handled POST redirects.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		$flash = $GLOBALS['cetech_de_test_transients'][ 'cetech_de_admin_notice_' . EmergencyPauseFixture::ADMIN ];
		self::assertSame( 'The checkout-control form is invalid. Reload the current state and try again.', $flash['message'] );
	}
}
