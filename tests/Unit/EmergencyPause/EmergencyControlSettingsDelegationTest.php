<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyControlSettings;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\TestCase;

/** The Settings section hands over to the pause screen, and the earlier form parses without PHP 8.5 warnings. */
final class EmergencyControlSettingsDelegationTest extends TestCase {

	private const GLOBAL_KEYS = [ 'cetech_de_test_is_admin', 'cetech_de_test_logged_in', 'cetech_de_test_user_id', 'cetech_de_test_caps', 'cetech_de_test_transients' ];

	/** @var array<string, mixed> */
	private array $saved = [];
	/** @var array<string, mixed> */
	private array $saved_post = [];
	private EmergencyPauseFixture $f;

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
		AdminPageAccess::bind( null );
		$this->f = new EmergencyPauseFixture();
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

	private function settings(): EmergencyControlSettings {
		$closed  = new class() implements OperationConnectionFactory {
			public function open(): OperationSession { throw new \LogicException( 'The earlier transport must not be opened.' ); }
		};
		$pause   = $this->f->service();
		$actions = new AdminActionHandler( new AdminNoticeService() );
		$service = new EmergencyControlService( $closed, static fn (): bool => true, null, null, null, false, $pause );

		return new EmergencyControlSettings( $service, $actions, false, new EmergencyPauseControlScreen( $pause, $actions, new EmergencyPauseStaffView( static fn (): \DateTimeZone => new \DateTimeZone( 'UTC' ) ) ) );
	}

	public function test_the_section_renders_the_pause_screen(): void {
		ob_start();
		$this->settings()->render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'id="cetech-de-emergency-pause"', $html );
		self::assertStringContainsString( 'Emergency checkout pause', $html );
		self::assertStringNotContainsString( 'name="desired_state"', $html, 'The earlier form is gone.' );
	}

	public function test_the_section_handles_the_pause_actions(): void {
		$_POST = [ 'cetech_de_action' => EmergencyPauseControlScreen::ACTION_PAUSE, 'cetech_de_nonce' => 'test-nonce-' . EmergencyPauseControlScreen::ACTION_PAUSE, 'expected_revision' => '1', 'reason' => 'Courier strike', 'end_time' => '' ];
		try {
			$this->settings()->handle_actions();
			self::fail( 'A handled POST redirects.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		self::assertTrue( $this->f->service()->current()->record->paused() );
	}

	public function test_a_post_of_the_earlier_form_is_refused_and_changes_nothing(): void {
		$_POST = [ 'cetech_de_action' => EmergencyControlSettings::ACTION, 'cetech_de_nonce' => 'test-nonce-' . EmergencyControlSettings::ACTION, 'opened_row_id' => '0', 'opened_revision' => '1', 'opened_bytes' => '', 'desired_state' => 'checkout_suspended', 'reason_code' => 'incident_pause', 'request_token' => RequestContext::create()->request_id ];
		try {
			$this->settings()->handle_actions();
			self::fail( 'A handled POST redirects.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		$flash = $GLOBALS['cetech_de_test_transients'][ 'cetech_de_admin_notice_' . EmergencyPauseFixture::ADMIN ];
		self::assertSame( 'error', $flash['type'] );
		self::assertStringContainsString( 'replaced by the emergency checkout pause', $flash['message'] );
		self::assertSame( 0, $this->f->store->writes );
	}

	public function test_an_out_of_range_identity_is_refused_without_a_php_warning(): void {
		$warnings = [];
		set_error_handler( static function ( int $level, string $message ) use ( &$warnings ): bool {
			$warnings[] = $message;

			return true;
		} );
		try {
			foreach ( [ 'opened_row_id', 'opened_revision' ] as $key ) {
				foreach ( [ '9223372036854775808', '9999999999999999999' ] as $value ) {
					$form         = [ 'opened_row_id' => '0', 'opened_revision' => '1', 'opened_bytes' => '', 'desired_state' => 'checkout_suspended', 'reason_code' => 'incident_pause', 'request_token' => RequestContext::create()->request_id ];
					$form[ $key ] = $value;
					try {
						EmergencyControlSettings::parse_form( $form );
						self::fail( 'An out-of-range identity must be refused.' );
					} catch ( \InvalidArgumentException ) {
						self::addToAssertionCount( 1 );
					}
				}
			}
			$form = [ 'opened_row_id' => '9223372036854775807', 'opened_revision' => '9223372036854775807', 'opened_bytes' => '', 'desired_state' => 'checkout_suspended', 'reason_code' => 'incident_pause', 'request_token' => RequestContext::create()->request_id ];
			self::assertSame( PHP_INT_MAX, EmergencyControlSettings::parse_form( $form )['opened_row_id'], 'The largest integer still parses.' );
		} finally {
			restore_error_handler();
		}
		self::assertSame( [], $warnings );
	}
}
