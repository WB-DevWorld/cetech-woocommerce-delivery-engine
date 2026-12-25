<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin;

use CetechDeliveryEngine\Bootstrap\DataLifecycleManifest;
use CetechDeliveryEngine\Bootstrap\FullDelete;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\FullDeleteSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Only a typed confirmation of an administrator counts, and it can be taken back. */
#[RunTestsInSeparateProcesses]
final class FullDeleteSettingsTest extends TestCase {

	private FullDeleteSettings $settings;

	protected function setUp(): void {
		parent::setUp();
		// Loaded here and not at the top: these functions would change what other tests see.
		require_once dirname( __DIR__, 3 ) . '/Support/Rider/wordpress-page-stubs.php';
		AdminPageAccess::bind( null );
		$_POST                                = [];
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_logged_in']  = true;
		$GLOBALS['cetech_de_test_user_id']    = 7;
		$GLOBALS['cetech_de_test_options']    = [];
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_options' => true, 'manage_delivery_settings' => true ];
		$this->settings                       = new FullDeleteSettings( new AdminActionHandler( new AdminNoticeService() ) );
	}

	protected function tearDown(): void {
		$_POST                             = [];
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_caps']    = [];
		parent::tearDown();
	}

	public function test_an_administrator_confirms_by_typing_and_can_cancel(): void {
		self::assertStringContainsString( 'This cannot be undone', $this->html() );
		self::assertStringContainsString( 'Do not delete the old version first', $this->html() );
		self::assertSame( '', $this->warning() );

		$this->submit( FullDeleteSettings::ACTION_REQUEST, FullDelete::PHRASE );
		self::assertEqualsWithDelta( time() + FullDelete::VALID_SECONDS, FullDelete::expires_at(), 2 );
		self::assertSame( 7, $GLOBALS['cetech_de_test_options'][ FullDelete::OPTION ]['user_id'] );
		self::assertArrayNotHasKey( DataLifecycleManifest::UNINSTALL_INTENT, $GLOBALS['cetech_de_test_options'], 'The ordinary checkbox is not touched.' );
		self::assertStringContainsString( 'Cancel, keep my data', $this->html() );
		self::assertStringContainsString( 'Do not delete the old version first', $this->html(), 'It matters most once it is confirmed.' );
		self::assertStringContainsString( 'also deletes all Delivery Engine data', $this->warning() );

		$this->submit( FullDeleteSettings::ACTION_CANCEL );
		self::assertNull( FullDelete::expires_at() );
		self::assertArrayNotHasKey( FullDelete::OPTION, $GLOBALS['cetech_de_test_options'] );
	}

	/** @return array<string, array{string}> */
	public static function wrong_words(): array {
		return [ 'nothing' => [ '' ], 'small letters' => [ 'delete all data' ], 'something else' => [ 'yes' ] ];
	}

	#[DataProvider( 'wrong_words' )]
	public function test_other_words_confirm_nothing( string $typed ): void {
		$this->submit( FullDeleteSettings::ACTION_REQUEST, $typed );
		self::assertArrayNotHasKey( FullDelete::OPTION, $GLOBALS['cetech_de_test_options'] );
	}

	public function test_a_shop_manager_and_a_forged_form_confirm_nothing(): void {
		$this->submit( FullDeleteSettings::ACTION_REQUEST, FullDelete::PHRASE, 'another-nonce' );
		self::assertArrayNotHasKey( FullDelete::OPTION, $GLOBALS['cetech_de_test_options'] );

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		$this->submit( FullDeleteSettings::ACTION_REQUEST, FullDelete::PHRASE );
		self::assertArrayNotHasKey( FullDelete::OPTION, $GLOBALS['cetech_de_test_options'] );
		self::assertSame( '', $this->html() );
	}

	private function submit( string $action, string $typed = '', ?string $nonce = null ): void {
		$_POST = [ 'cetech_de_action' => $action, 'cetech_de_nonce' => $nonce ?? 'test-nonce-' . $action, 'confirmation' => $typed ];
		try {
			$this->settings->handle_actions();
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'cetech_de_test_redirect', $error->getMessage() );
		}
		$_POST = [];
	}

	private function html(): string {
		ob_start();
		$this->settings->render();

		return (string) ob_get_clean();
	}

	private function warning(): string {
		ob_start();
		$this->settings->render_pending_warning();

		return (string) ob_get_clean();
	}
}
