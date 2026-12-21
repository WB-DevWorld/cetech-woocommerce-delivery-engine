<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseBanner;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Decision 4 staff view: the pause banner on every Delivery Engine admin screen, in words. */
final class EmergencyPauseBannerTest extends TestCase {

	private const GLOBAL_KEYS = [ 'cetech_de_test_is_admin', 'cetech_de_test_user_id', 'cetech_de_test_caps', 'cetech_de_test_users', 'cetech_de_test_actions' ];

	private EmergencyPauseFixture $f;
	/** @var array<string, mixed> */
	private array $saved = [];
	/** @var array<string, mixed> */
	private array $saved_get = [];

	protected function setUp(): void {
		foreach ( self::GLOBAL_KEYS as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$this->saved_get                    = $_GET;
		$_GET                               = [ 'page' => 'cetech-delivery-engine-shipments' ];
		$GLOBALS['cetech_de_test_is_admin'] = true;
		$GLOBALS['cetech_de_test_user_id']  = EmergencyPauseFixture::EDITOR;
		$GLOBALS['cetech_de_test_caps']     = [ 'manage_shipments' => true ];
		$GLOBALS['cetech_de_test_users']    = [ EmergencyPauseFixture::ADMIN => (object) [ 'display_name' => 'Ama Admin' ] ];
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
		$_GET = $this->saved_get;
	}

	private function render(): string {
		$banner = new EmergencyPauseBanner( $this->f->service(), new EmergencyPauseStaffView( static fn (): \DateTimeZone => new \DateTimeZone( 'Africa/Accra' ) ) );
		ob_start();
		$banner->render();

		return (string) ob_get_clean();
	}

	private function pause( ?string $end ): void {
		self::assertSame( 'saved', $this->f->service()->pause( EmergencyPauseFixture::ADMIN, 1, 'Courier strike', $end )->status );
	}

	public function test_registers_on_admin_notices(): void {
		$GLOBALS['cetech_de_test_actions'] = [];
		$banner = new EmergencyPauseBanner( $this->f->service(), new EmergencyPauseStaffView() );
		$banner->register();
		self::assertSame( [ $banner, 'render' ], $GLOBALS['cetech_de_test_actions']['admin_notices'][0]['callback'] );
	}

	public function test_paused_banner_states_the_state_reason_person_since_and_end_in_words(): void {
		$this->pause( $this->f->local( 5400 ) );
		$html = $this->render();
		self::assertStringContainsString( 'class="notice notice-error cetech-de-emergency-pause-banner"', $html );
		self::assertStringContainsString( '<strong>Delivery checkout is paused.</strong>', $html, 'The state is in words, not colour alone.' );
		self::assertStringContainsString( 'Reason: Courier strike', $html );
		self::assertStringContainsString( 'Paused by Ama Admin since 15 Jan 2027, 08:00 (Africa/Accra).', $html );
		self::assertStringContainsString( 'Ends 15 Jan 2027, 09:30 (Africa/Accra). Checkout opens again automatically then.', $html );
		self::assertStringNotContainsString( 'Review the checkout pause', $html, 'Shipments staff cannot open the Settings page.' );
	}

	public function test_a_pause_without_end_time_says_an_administrator_must_resume(): void {
		$this->pause( null );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		$html = $this->render();
		self::assertStringContainsString( 'No end time. Checkout stays paused until an administrator resumes it.', $html );
		self::assertStringContainsString( 'page=cetech-delivery-engine-settings#cetech-de-emergency-pause', $html );
	}

	public function test_no_banner_while_checkout_is_open(): void {
		self::assertSame( '', $this->render() );
		$this->pause( $this->f->local( 60 ) );
		$this->f->now += 60;
		self::assertSame( '', $this->render(), 'Open again from the end time.' );
	}

	public function test_the_pause_screen_itself_states_the_open_state(): void {
		$_GET = [ 'page' => 'cetech-delivery-engine-settings' ];
		$html = $this->render();
		self::assertStringContainsString( 'class="notice notice-info cetech-de-emergency-pause-banner"', $html );
		self::assertStringContainsString( '<strong>Delivery checkout is open.</strong>', $html );
		$this->pause( null );
		self::assertStringContainsString( '<strong>Delivery checkout is paused.</strong>', $this->render() );
	}

	public function test_an_unreadable_state_is_a_warning_banner(): void {
		$this->f->store->fail_reads = true;
		$html = $this->render();
		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringContainsString( 'Delivery checkout state could not be read.', $html );
	}

	public function test_no_banner_outside_delivery_engine_screens_or_for_non_staff(): void {
		$this->pause( null );
		foreach ( [ 'woocommerce', 'cetech-other-plugin', '' ] as $page ) {
			$_GET = [ 'page' => $page ];
			self::assertSame( '', $this->render(), $page );
		}
		$_GET = [];
		self::assertSame( '', $this->render(), 'The dashboard has no page parameter.' );
		$_GET                           = [ 'page' => 'cetech-de-promises' ];
		$GLOBALS['cetech_de_test_caps'] = [ 'edit_posts' => true ];
		self::assertSame( '', $this->render(), 'Not Delivery Engine staff.' );
		$GLOBALS['cetech_de_test_caps']     = [ 'manage_shipments' => true ];
		$GLOBALS['cetech_de_test_is_admin'] = false;
		self::assertSame( '', $this->render(), 'Never outside wp-admin.' );
	}

	#[DataProvider( 'pages' )]
	public function test_delivery_engine_page_detection( string $page, bool $expected ): void {
		self::assertSame( $expected, EmergencyPauseBanner::is_delivery_engine_page( $page ) );
	}

	/** @return array<string, array{0: string, 1: bool}> */
	public static function pages(): array {
		return [
			'overview'      => [ 'cetech-delivery-engine', true ],
			'settings'      => [ 'cetech-delivery-engine-settings', true ],
			'system status' => [ 'cetech-delivery-engine-system-status', true ],
			'promises'      => [ 'cetech-de-promises', true ],
			'look-alike'    => [ 'cetech-delivery-engineering', false ],
			'other'         => [ 'wc-settings', false ],
			'empty'         => [ '', false ],
		];
	}
}
