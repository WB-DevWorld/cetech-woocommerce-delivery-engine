<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Checkout;

use CetechDeliveryEngine\Application\Checkout\CheckoutRefusalAlerts;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutEmails;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutEmailText;
use CetechDeliveryEngine\Application\Checkout\RefusedCheckoutReceivers;
use CetechDeliveryEngine\Application\Shipment\AttentionIndexLock;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\RefusedCheckoutEmailsModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Admin\NeedsAttentionPage;
use CetechDeliveryEngine\Presentation\Admin\RefusedCheckoutEmailSettings;
use CetechDeliveryEngine\Tests\Support\ActionSchedulerUniqueStore;
use PHPUnit\Framework\TestCase;

final class RefusedCheckoutEmailsTest extends TestCase {

	private const FAULT = 'control_unavailable';

	private const PAUSED = 'checkout_suspended';

	private ActionSchedulerUniqueStore $queue;

	private RefusedCheckoutEmails $emails;

	protected function setUp(): void {
		parent::setUp();
		require_once dirname( __DIR__, 2 ) . '/Support/action-scheduler-test-functions.php';
		require_once dirname( __DIR__, 2 ) . '/Support/mail-stubs.php';
		$GLOBALS['cetech_de_test_options']      = [];
		$GLOBALS['cetech_de_test_mails']        = [];
		$GLOBALS['cetech_de_test_mail_refuses'] = [];
		$this->queue                            = ActionSchedulerUniqueStore::install();
		$this->emails                           = new RefusedCheckoutEmails();
		AttentionIndexLock::$max_attempts       = 1;
		AttentionIndexLock::$wait_micros        = 0;
	}

	protected function tearDown(): void {
		AttentionIndexLock::$max_attempts = 40;
		AttentionIndexLock::$wait_micros  = 25000;
		ActionSchedulerUniqueStore::uninstall();
		$GLOBALS['cetech_de_test_options'] = [];
		unset( $GLOBALS['cetech_de_test_actions'][ RefusedCheckoutEmails::HOOK ], $GLOBALS['cetech_de_test_actions'][ CheckoutRefusalAlerts::RECORDED_ACTION ] );
		unset( $GLOBALS['cetech_de_test_mails'], $GLOBALS['cetech_de_test_mail_refuses'] );
		parent::tearDown();
	}

	public function test_a_refusal_plans_one_background_email_and_sends_nothing_itself(): void {
		$this->receivers( 'ops@example.com' );

		for ( $i = 1; $i <= 50; $i++ ) {
			$this->refuse( self::FAULT, 'ref-' . $i );
		}

		self::assertSame( [], $GLOBALS['cetech_de_test_mails'] );
		self::assertSame( 1, $this->waiting() );

		$this->emails->send();

		self::assertCount( 1, $GLOBALS['cetech_de_test_mails'] );
		$mail = $GLOBALS['cetech_de_test_mails'][0];
		self::assertSame( 'ops@example.com', $mail['to'] );
		self::assertStringContainsString( 'The plugin could not finish its last check', $mail['subject'] );
		self::assertStringContainsString( '50 times', $mail['body'] );
		self::assertStringContainsString( 'ref-50', $mail['body'] );
		self::assertStringContainsString( 'page=' . NeedsAttentionPage::SLUG, $mail['body'] );
	}

	public function test_nothing_is_planned_or_sent_without_an_address(): void {
		$this->refuse( self::FAULT );
		$this->emails->send();

		self::assertSame( 0, $this->waiting() );
		self::assertSame( [], $GLOBALS['cetech_de_test_mails'] );
		self::assertSame( [ 'sent' => 0, 'of' => 0 ], $this->emails->send_test() );
	}

	public function test_the_same_reason_is_quiet_for_an_hour_and_then_reported_once_more(): void {
		$this->receivers( 'ops@example.com' );
		$this->refuse( self::FAULT, 'ref-1' );
		$this->run_task();

		$this->refuse( self::FAULT, 'ref-2' );
		$this->refuse( self::FAULT, 'ref-3' );
		self::assertSame( 1, $this->waiting() );
		self::assertEqualsWithDelta( time() + 3600, $this->queue->next_scheduled_at( RefusedCheckoutEmails::HOOK, RefusedCheckoutEmails::GROUP ), 2 );

		$this->emails->send();
		self::assertCount( 1, $GLOBALS['cetech_de_test_mails'], 'A task that runs early sends nothing.' );

		$this->told( self::FAULT, 3600 );
		$this->run_task();
		self::assertCount( 2, $GLOBALS['cetech_de_test_mails'] );
		self::assertStringContainsString( 'ref-3', $GLOBALS['cetech_de_test_mails'][1]['body'] );

		$this->told( self::FAULT, 7200 );
		$this->emails->send();
		self::assertCount( 2, $GLOBALS['cetech_de_test_mails'], 'Without a new refusal there is nothing to say.' );
	}

	public function test_a_pause_is_mentioned_once_a_day_and_does_not_hold_back_a_fault(): void {
		$this->receivers( 'ops@example.com' );
		$this->refuse( self::PAUSED, 'ref-1' );
		$this->run_task();
		$this->told( self::PAUSED, 7200 );
		$this->refuse( self::PAUSED, 'ref-2' );
		$this->emails->send();
		self::assertCount( 1, $GLOBALS['cetech_de_test_mails'] );

		// The task for the pause waits until tomorrow. The fault must not wait for it.
		$this->refuse( self::FAULT, 'ref-3' );
		self::assertSame( 2, $this->waiting() );
		$this->emails->send();
		self::assertCount( 2, $GLOBALS['cetech_de_test_mails'] );
		self::assertStringNotContainsString( 'paused checkout', $GLOBALS['cetech_de_test_mails'][1]['body'] );
	}

	public function test_what_staff_marked_as_checked_is_not_sent(): void {
		$this->receivers( 'ops@example.com' );
		$this->refuse( self::FAULT );
		$alerts = new CheckoutRefusalAlerts();
		$alert  = $alerts->all()[ self::FAULT ];
		$alerts->mark_checked( self::FAULT, $alert['count'], $alert['first_at'] );
		$this->emails->send();

		self::assertSame( [], $GLOBALS['cetech_de_test_mails'] );
	}

	public function test_a_failed_email_is_tried_three_times_and_keeps_the_news(): void {
		$this->receivers( 'ops@example.com' );
		$GLOBALS['cetech_de_test_mail_refuses'] = [ 'ops@example.com' => new \RuntimeException( 'ops@example.com refused' ) ];
		$this->refuse( self::FAULT, 'ref-1' );

		$this->run_task();
		self::assertSame( 1, $this->waiting() );
		$this->run_task();
		self::assertSame( 1, $this->waiting() );
		$this->run_task();
		self::assertSame( 0, $this->waiting(), 'After three tries it stops until the next refusal.' );
		self::assertSame( 0, $this->emails->last()['sent'] ?? null );

		$GLOBALS['cetech_de_test_mail_refuses'] = [];
		$this->refuse( self::FAULT, 'ref-2' );
		$this->run_task();
		self::assertStringContainsString( '2 times', $GLOBALS['cetech_de_test_mails'][0]['body'] );
	}

	public function test_one_wrong_address_does_not_stop_the_others_and_nobody_sees_the_rest(): void {
		$this->receivers( 'one@example.com; two@example.com' );
		$GLOBALS['cetech_de_test_mail_refuses'] = [ 'one@example.com' => new \RuntimeException( 'no' ) ];
		$this->refuse( self::FAULT );
		$this->run_task();

		self::assertSame( [ 'two@example.com' ], array_column( $GLOBALS['cetech_de_test_mails'], 'to' ) );
		self::assertSame( 0, $this->waiting() );
		self::assertStringNotContainsString( '@', serialize( $GLOBALS['cetech_de_test_options'][ RefusedCheckoutEmails::STATE ] ) );
	}

	public function test_a_busy_list_moves_the_email_to_later(): void {
		$this->receivers( 'ops@example.com' );
		$this->refuse( self::FAULT );
		$GLOBALS['cetech_de_test_options'][ RefusedCheckoutEmails::STATE . AttentionIndexLock::LOCK_SUFFIX ] = (string) time();
		$this->run_task();

		self::assertSame( [], $GLOBALS['cetech_de_test_mails'] );
		self::assertSame( 1, $this->waiting() );
	}

	public function test_a_broken_task_queue_never_reaches_the_shopper(): void {
		$listener = static function (): void {
			throw new \RuntimeException( 'queue' );
		};
		add_action( CheckoutRefusalAlerts::RECORDED_ACTION, $listener );

		try {
			( new CheckoutRefusalAlerts() )->record( self::FAULT, 'ref-1' );
		} finally {
			remove_action( CheckoutRefusalAlerts::RECORDED_ACTION, $listener );
		}

		self::assertSame( 1, ( new CheckoutRefusalAlerts() )->count() );
	}

	public function test_the_switch_decides_and_a_task_planned_earlier_ends_quietly(): void {
		$this->receivers( 'ops@example.com' );
		$flags     = new FeatureFlags();
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		$module = new RefusedCheckoutEmailsModule();
		$module->register( $container );
		$module->boot( $container );
		( new CheckoutRefusalAlerts() )->record( self::FAULT, 'ref-1' );
		do_action( RefusedCheckoutEmails::HOOK );
		self::assertSame( 0, $this->waiting() );
		self::assertSame( [], $GLOBALS['cetech_de_test_mails'] );

		$flags->set( RefusedCheckoutEmailsModule::SWITCH, true );
		$module->boot( $container );
		( new CheckoutRefusalAlerts() )->record( self::FAULT, 'ref-2' );
		self::assertSame( 1, $this->waiting() );
		do_action( RefusedCheckoutEmails::HOOK );
		self::assertCount( 1, $GLOBALS['cetech_de_test_mails'] );
	}

	public function test_addresses_are_checked_and_a_wrong_one_changes_nothing(): void {
		$receivers = new RefusedCheckoutReceivers();
		$settings  = new RefusedCheckoutEmailSettings();

		self::assertSame( [], $receivers->all() );
		self::assertSame( '', $settings->save( [ 'refused_checkout_receivers' => " Ops@example.com, ops@example.com;\n two@example.com " ] ) );
		self::assertSame( [ 'ops@example.com', 'two@example.com' ], $receivers->all() );
		self::assertNotSame( '', $settings->save( [ 'refused_checkout_receivers' => 'ops@example.com, 0240000000' ] ) );
		self::assertNotSame( '', $settings->save( [ 'refused_checkout_receivers' => implode( ',', array_map( static fn ( int $n ): string => "s{$n}@example.com", range( 1, 6 ) ) ) ] ) );
		self::assertSame( '', $settings->save( [] ), 'A form without the field changes nothing.' );
		self::assertCount( 2, $receivers->all() );
		self::assertSame( '', $settings->save( [ 'refused_checkout_receivers' => '' ] ) );
		self::assertSame( [], $receivers->all() );
	}

	public function test_the_test_email_says_it_is_one_and_can_be_read_in_settings(): void {
		$this->receivers( 'ops@example.com' );
		self::assertSame( [ 'sent' => 1, 'of' => 1 ], $this->emails->send_test() );
		self::assertStringContainsString( 'Test', $GLOBALS['cetech_de_test_mails'][0]['subject'] );
		self::assertStringContainsString( 'Nothing is wrong with the checkout.', $GLOBALS['cetech_de_test_mails'][0]['body'] );

		ob_start();
		( new RefusedCheckoutEmailSettings() )->render_rows( true );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'handed over for 1 of 1 addresses', $html );
		self::assertStringContainsString( 'Nothing is wrong with the checkout.', $html );
	}

	public function test_the_email_names_every_reason_the_most_urgent_first(): void {
		$this->receivers( 'ops@example.com' );
		$this->refuse( self::PAUSED );
		$this->refuse( CheckoutRefusalAlerts::PICKUP_DAY_FAILED );
		[ $subject, $body ] = RefusedCheckoutEmailText::about( ( new CheckoutRefusalAlerts() )->all() );

		self::assertStringContainsString( 'A collection day could not be reserved', $subject );
		self::assertStringContainsString( 'Customers tried to order while checkout was paused', $body );
	}

	private function receivers( string $addresses ): void {
		self::assertTrue( ( new RefusedCheckoutReceivers() )->save( $addresses ) );
	}

	private function refuse( string $reason, string $reference = 'ref' ): void {
		( new CheckoutRefusalAlerts() )->record( $reason, $reference );
		$this->emails->plan( $reason );
	}

	/** Pretends that the last email about this reason left some time ago. */
	private function told( string $reason, int $seconds ): void {
		$GLOBALS['cetech_de_test_options'][ RefusedCheckoutEmails::STATE ]['reasons'][ $reason ]['sent_at'] = time() - $seconds;
	}

	private function waiting(): int {
		return $this->queue->count_by_status( RefusedCheckoutEmails::HOOK, RefusedCheckoutEmails::GROUP, ActionSchedulerUniqueStore::STATUS_PENDING );
	}

	/** Runs the waiting task as Action Scheduler does: it counts as running meanwhile. */
	private function run_task(): void {
		$at = $this->queue->next_scheduled_at( RefusedCheckoutEmails::HOOK, RefusedCheckoutEmails::GROUP );
		$this->queue->set_now( max( time(), $at ) );
		$id = $this->queue->claim_next_pending( RefusedCheckoutEmails::HOOK, RefusedCheckoutEmails::GROUP );
		self::assertGreaterThan( 0, $id );
		$this->queue->mark_running( $id );
		$this->emails->send();
		$this->queue->complete( $id );
		$this->queue->set_now( time() );
	}
}
