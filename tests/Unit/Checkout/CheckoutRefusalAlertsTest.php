<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Checkout;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyAdmissionResult;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnership;
use CetechDeliveryEngine\Application\Shipment\AttentionIndexLock;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlResponse;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\CheckoutRefusalSection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CheckoutRefusalAlertsTest extends TestCase {

	private const STALE = 'checkout_revalidation_required';

	private CheckoutRefusalAlerts $alerts;

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['cetech_de_test_options']  = [];
		$GLOBALS['cetech_de_test_caps']     = [ 'manage_product_delivery_rules' => true, 'manage_woocommerce' => true ];
		$GLOBALS['cetech_de_test_is_admin'] = true;
		$_POST                              = [];
		$this->alerts                       = new CheckoutRefusalAlerts();
	}

	protected function tearDown(): void {
		$_POST                              = [];
		$GLOBALS['cetech_de_test_is_admin'] = false;
		$GLOBALS['cetech_de_test_options']  = [];
		$GLOBALS['cetech_de_test_failing_options'] = [];
		parent::tearDown();
	}

	public function test_repeated_refusals_raise_a_number_and_never_add_a_row(): void {
		for ( $i = 1; $i <= 500; $i++ ) {
			$this->alerts->record( self::STALE, 'ref-' . $i );
		}

		$entry = $this->alerts->all()[ self::STALE ];
		self::assertSame( 1, $this->alerts->count() );
		self::assertSame( 500, $entry['count'] );
		self::assertSame( 'ref-500', $entry['reference'] );
		self::assertGreaterThanOrEqual( $entry['first_at'], $entry['last_at'] );
	}

	/** @return array<string, array{string, bool}> */
	public static function refusal_codes(): array {
		return [
			'technical fault'       => [ 'control_unavailable', true ],
			'unknown route'         => [ 'unsupported_activation_policy', true ],
			'stale delivery choice' => [ self::STALE, true ],
			'paused'                => [ 'checkout_suspended', true ],
			'pause changed midway'  => [ 'stale_control_revision', false ],
		];
	}

	#[DataProvider( 'refusal_codes' )]
	public function test_a_refused_checkout_is_listed_under_the_shoppers_reference( string $code, bool $listed ): void {
		$request = RequestContext::create();
		EmergencyControlResponse::log_refusal( new EmergencyAdmissionResult( false, $code, EmergencyOwnership::Managed ), $request );

		self::assertSame( $listed ? $request->correlation_id : null, $this->alerts->all()[ $code ]['reference'] ?? null );
	}

	public function test_only_the_four_agreed_facts_are_stored(): void {
		$this->alerts->record( self::STALE, 'Ama Mensah, 024 000 0000' );
		$this->alerts->record( 'Ama Mensah', 'ref-1' );

		$stored = $GLOBALS['cetech_de_test_options'][ CheckoutRefusalAlerts::OPTION ];
		self::assertSame( [ self::STALE ], array_keys( $stored ) );
		self::assertSame( [ 'count', 'first_at', 'last_at', 'reference' ], array_keys( $stored[ self::STALE ] ) );
		self::assertStringNotContainsString( 'Ama', serialize( $stored ) );
	}

	public function test_a_busy_or_broken_store_does_not_change_the_refusal(): void {
		$lock = CheckoutRefusalAlerts::OPTION . AttentionIndexLock::LOCK_SUFFIX;
		$GLOBALS['cetech_de_test_options'][ $lock ] = (string) time();
		$started = microtime( true );
		$message = EmergencyControlResponse::refusal_message( new EmergencyAdmissionResult( false, self::STALE, EmergencyOwnership::Managed ) );

		self::assertLessThan( 0.5, microtime( true ) - $started, 'The shopper does not wait for the list.' );
		self::assertStringContainsString( 'Your delivery choices need to be checked again', $message );
		self::assertSame( 0, $this->alerts->count() );
		self::assertFalse( $this->alerts->mark_checked( self::STALE, 1, 1 ) );

		$GLOBALS['cetech_de_test_options'] = [ CheckoutRefusalAlerts::OPTION => 'damaged' ];
		self::assertSame( [], $this->alerts->all() );
		$this->alerts->record( self::STALE );
		self::assertSame( 1, $this->alerts->count() );
	}

	public function test_checking_removes_what_was_seen_and_keeps_what_came_later(): void {
		$this->store( 5, 100, 200 );
		self::assertTrue( $this->alerts->mark_checked( self::STALE, 3, 100 ) );
		self::assertSame( [ 'count' => 2, 'first_at' => 200, 'last_at' => 200, 'reference' => 'ref-5' ], $this->alerts->all()[ self::STALE ] );

		// The same page sent again, by a colleague who opened it earlier.
		self::assertTrue( $this->alerts->mark_checked( self::STALE, 3, 100 ) );
		self::assertSame( 2, $this->alerts->all()[ self::STALE ]['count'] );

		self::assertTrue( $this->alerts->mark_checked( self::STALE, 2, 200 ) );
		self::assertSame( 0, $this->alerts->count() );
	}

	public function test_the_list_shows_reason_number_reference_and_the_button(): void {
		self::assertSame( '', $this->render() );
		$this->store( 5, 100, 200 );

		$html = $this->render();
		foreach ( [ 'Refused checkouts', 'A delivery choice did not pass the last check', '5 times', 'Last reference: ref-5', 'name="seen_count" value="5"', 'name="seen_first_at" value="100"', 'Mark as checked', 'tab=logs' ] as $expected ) {
			self::assertStringContainsString( $expected, $html );
		}

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_shipments' => true ];
		$html = $this->render();
		self::assertStringContainsString( 'Refused checkouts', $html );
		self::assertStringNotContainsString( 'Mark as checked', $html );
		self::assertStringNotContainsString( 'tab=logs', $html );
	}

	public function test_every_reason_has_its_own_advice_where_staff_can_act(): void {
		foreach ( CheckoutRefusalAlerts::REASONS as $reason ) {
			$this->alerts->record( $reason );
		}
		$html = $this->render();
		foreach ( [ 'while checkout was paused', 'did not pass the last check', 'collection day could not be reserved' ] as $title ) {
			self::assertSame( 1, substr_count( $html, $title ) );
		}
		self::assertSame( 2, substr_count( $html, 'could not finish its last check' ) );
	}

	public function test_the_button_needs_the_permission_and_the_security_token(): void {
		$this->store( 5, 100, 200 );

		$this->submit( 'wrong' );
		self::assertSame( 1, $this->alerts->count() );

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_shipments' => true ];
		$this->submit( 'test-nonce-' . CheckoutRefusalSection::ACTION_MARK_CHECKED );
		self::assertSame( 1, $this->alerts->count() );

		$GLOBALS['cetech_de_test_caps'] = [ 'manage_product_delivery_rules' => true ];
		$this->submit( 'test-nonce-' . CheckoutRefusalSection::ACTION_MARK_CHECKED );
		self::assertSame( 0, $this->alerts->count() );
	}

	private function store( int $count, int $first_at, int $last_at ): void {
		$GLOBALS['cetech_de_test_options'][ CheckoutRefusalAlerts::OPTION ] = [
			self::STALE => [ 'count' => $count, 'first_at' => $first_at, 'last_at' => $last_at, 'reference' => 'ref-' . $count ],
		];
	}

	private function section(): CheckoutRefusalSection {
		return new CheckoutRefusalSection( $this->alerts, new AdminActionHandler( new AdminNoticeService() ) );
	}

	private function render(): string {
		ob_start();
		$listed = $this->section()->render();
		$html   = (string) ob_get_clean();
		self::assertSame( '' !== $html, $listed );

		return $html;
	}

	private function submit( string $nonce ): void {
		$_POST = [
			'cetech_de_action' => CheckoutRefusalSection::ACTION_MARK_CHECKED,
			'cetech_de_nonce'  => $nonce,
			'reason'           => self::STALE,
			'seen_count'       => '5',
			'seen_first_at'    => '100',
		];
		try {
			$this->section()->handle_action();
			self::fail( 'The form always ends in a redirect.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
	}
}
