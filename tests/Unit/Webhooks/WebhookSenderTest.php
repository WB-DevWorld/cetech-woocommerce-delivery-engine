<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Webhooks;

use CetechDeliveryEngine\Application\Webhooks\WebhookResponse;
use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Application\Webhooks\WebhookSender;
use CetechDeliveryEngine\Application\Webhooks\WebhookSignature;
use CetechDeliveryEngine\Application\Webhooks\WebhookStore;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscription;
use CetechDeliveryEngine\Application\Webhooks\WebhookSubscriptionService;
use CetechDeliveryEngine\Application\Webhooks\WebhookTransport;
use CetechDeliveryEngine\Support\Logger;
use CetechDeliveryEngine\Tests\Support\Events\InMemoryWebhookStore;
use PHPUnit\Framework\TestCase;

final class WebhookSenderTest extends TestCase implements WebhookTransport {

	private const NOW = 1_800_000_000;

	private int $now = self::NOW;

	private string $site = 'site-a';

	private InMemoryWebhookStore $store;

	private WebhookSecretBox $box;

	private WebhookSubscriptionService $service;

	private string $secret;

	/** @var list<WebhookResponse> Answers in order; the last one repeats. */
	private array $answers = [];

	/** @var list<array{url: string, headers: array<string, string>, body: string, at: int}> */
	private array $requests = [];

	private int $request_seconds = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->store   = new InMemoryWebhookStore();
		$this->box     = new WebhookSecretBox( static fn (): string => str_repeat( 'site-key', 8 ) );
		$this->service = new WebhookSubscriptionService( $this->store, $this->box, static fn ( string $url ): bool => str_starts_with( $url, 'https://' ), fn (): string => $this->site, fn (): int => $this->now );
		$this->secret  = $this->service->add( 'Stock system', 'https://receiver.test/one', [] )['secret'];
		$this->answers = [ new WebhookResponse( 200 ) ];
	}

	public function post( string $url, array $headers, string $body ): WebhookResponse {
		$this->requests[] = [ 'url' => $url, 'headers' => $headers, 'body' => $body, 'at' => $this->now ];
		$this->now       += $this->request_seconds;

		return count( $this->answers ) > 1 ? array_shift( $this->answers ) : $this->answers[0];
	}

	private function send(): int {
		return ( new WebhookSender( $this->store, $this, $this->box, new Logger(), fn (): string => $this->site, fn (): int => $this->now ) )->send_due();
	}

	public function test_an_accepted_delivery_is_signed_and_sent_once(): void {
		$id = $this->store->queue( 1 );

		self::assertSame( 1, $this->send() );
		self::assertSame( 0, $this->send() );
		self::assertCount( 1, $this->requests );
		self::assertTrue( WebhookSignature::verify( $this->requests[0]['headers'], $this->requests[0]['body'], $this->secret, $this->now ) );
		self::assertSame( WebhookStore::DELIVERED, $this->store->deliveries[ $id ]['state'] );
	}

	public function test_a_failing_receiver_is_retried_with_growing_gaps_and_then_given_up(): void {
		$this->answers = [ new WebhookResponse( 503 ) ];
		$id            = $this->store->queue( 1 );
		$gaps          = [];
		for ( $attempt = 0; $attempt < 20 && WebhookStore::PENDING === $this->store->deliveries[ $id ]['state']; ++$attempt ) {
			$this->send();
			$gaps[]    = $this->store->deliveries[ $id ]['next'] - $this->now;
			$this->now = max( $this->now, $this->store->deliveries[ $id ]['next'] );
		}

		self::assertCount( count( WebhookSender::RETRY_DELAYS ) + 1, $this->requests );
		foreach ( WebhookSender::RETRY_DELAYS as $index => $delay ) {
			self::assertGreaterThanOrEqual( $delay, $gaps[ $index ] );
			self::assertLessThanOrEqual( (int) ( $delay * 1.1 ), $gaps[ $index ] );
		}
		self::assertSame( WebhookStore::DEAD, $this->store->deliveries[ $id ]['state'] );
		self::assertSame( [ 'evt_1' ], array_values( array_unique( array_column( array_column( $this->requests, 'headers' ), 'webhook-id' ) ) ), 'The id is the same on every attempt.' );
		foreach ( $this->requests as $request ) {
			self::assertSame( (string) $request['at'], $request['headers']['webhook-timestamp'], 'Every attempt is signed with its own time.' );
		}
	}

	public function test_no_answer_and_redirects_count_as_failures(): void {
		foreach ( [ [ null, 'no_answer' ], [ 302, 'http_302' ], [ 400, 'http_400' ] ] as [ $code, $error ] ) {
			$this->answers = [ new WebhookResponse( $code ) ];
			$id            = $this->store->queue( 1 );
			self::assertSame( 0, $this->send() );
			self::assertSame( [ WebhookStore::PENDING, $code, $error ], [ $this->store->deliveries[ $id ]['state'], $this->store->deliveries[ $id ]['response_code'], $this->store->deliveries[ $id ]['error'] ] );
		}
	}

	public function test_retry_after_is_honoured_up_to_a_day(): void {
		$this->answers = [ new WebhookResponse( 429, 7000 ), new WebhookResponse( 429, 999999 ), new WebhookResponse( 429, 1 ) ];
		$id            = $this->store->queue( 1 );
		foreach ( [ 7000, WebhookSender::MAX_RETRY_AFTER ] as $wait ) {
			$this->send();
			self::assertSame( $this->now + $wait, $this->store->deliveries[ $id ]['next'] );
			$this->now += $wait;
		}
		$this->send();
		self::assertGreaterThanOrEqual( $this->now + WebhookSender::RETRY_DELAYS[2], $this->store->deliveries[ $id ]['next'], 'A short wait never shortens the normal gap.' );
	}

	public function test_gone_disables_the_webhook(): void {
		$this->answers = [ new WebhookResponse( 410 ) ];
		$id            = $this->store->queue( 1 );
		$this->send();

		self::assertSame( WebhookStore::DEAD, $this->store->deliveries[ $id ]['state'] );
		self::assertSame( WebhookSubscription::DISABLED, $this->store->subscriptions[1]->state );
	}

	public function test_a_receiver_in_trouble_does_not_hold_up_another(): void {
		$this->service->add( 'Second', 'https://receiver.test/two', [] );
		$this->store->queue( 1, 'evt_1' );
		$this->store->queue( 1, 'evt_2' );
		$this->store->queue( 2, 'evt_1' );
		$this->answers = [ new WebhookResponse( 500 ), new WebhookResponse( 200 ) ];

		self::assertSame( 1, $this->send() );
		self::assertSame( [ 'https://receiver.test/one', 'https://receiver.test/two' ], array_column( $this->requests, 'url' ), 'The second event of the failing receiver waits.' );
	}

	public function test_a_run_stops_at_its_time_budget(): void {
		$this->request_seconds = 10;
		for ( $n = 0; $n < 6; ++$n ) {
			$this->store->queue( 1, 'evt_' . $n );
		}

		self::assertSame( 3, $this->send() );
	}

	public function test_a_crashed_final_attempt_is_not_sent_again(): void {
		$id                                         = $this->store->queue( 1 );
		$this->store->deliveries[ $id ]['attempts'] = count( WebhookSender::RETRY_DELAYS ) + 1;
		$this->send();

		self::assertSame( [], $this->requests );
		self::assertSame( [ WebhookStore::DEAD, 'no_outcome' ], [ $this->store->deliveries[ $id ]['state'], $this->store->deliveries[ $id ]['error'] ] );
	}

	public function test_a_copy_of_the_shop_does_not_send_until_staff_confirm_it(): void {
		$this->store->queue( 1 );
		$this->site = 'copied-site';
		self::assertSame( 0, $this->send() );
		self::assertSame( [], $this->requests );
		self::assertFalse( $this->service->belongs_here( $this->store->subscriptions[1] ) );

		$this->service->confirm_site( 1 );
		self::assertSame( 1, $this->send() );
	}

	public function test_a_paused_webhook_keeps_its_queue(): void {
		$this->store->queue( 1 );
		$this->service->pause( 1 );
		self::assertSame( 0, $this->send() );
		$this->service->resume( 1 );
		self::assertSame( 1, $this->send() );
	}

	public function test_the_old_secret_signs_for_one_day_after_a_rotation(): void {
		$new = $this->service->rotate_secret( 1 );
		$this->store->queue( 1, 'evt_1' );
		$this->send();
		self::assertTrue( WebhookSignature::verify( $this->requests[0]['headers'], $this->requests[0]['body'], $this->secret, $this->now ) );
		self::assertTrue( WebhookSignature::verify( $this->requests[0]['headers'], $this->requests[0]['body'], $new, $this->now ) );

		$this->now += WebhookSubscriptionService::ROTATION_OVERLAP_SECONDS;
		$this->store->queue( 1, 'evt_2' );
		$this->send();
		self::assertFalse( WebhookSignature::verify( $this->requests[1]['headers'], $this->requests[1]['body'], $this->secret, $this->now ) );
		self::assertTrue( WebhookSignature::verify( $this->requests[1]['headers'], $this->requests[1]['body'], $new, $this->now ) );
	}

	public function test_an_unreadable_secret_sends_nothing_unsigned_and_uses_no_attempt(): void {
		$id = $this->store->queue( 1 );
		$this->store->set_secret( 1, 'unreadable', null, null );

		self::assertSame( 0, $this->send() );
		self::assertSame( [], $this->requests );
		self::assertSame( 0, $this->store->deliveries[ $id ]['attempts'] );
	}

	/** @dataProvider refused_webhooks */
	public function test_a_webhook_that_cannot_work_is_refused( string $label, string $url, array $types ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->service->add( $label, $url, $types );
	}

	/** @return iterable<string, array{string, string, list<string>}> */
	public static function refused_webhooks(): iterable {
		yield 'no name' => [ ' ', 'https://receiver.test', [] ];
		yield 'plain http' => [ 'A', 'http://receiver.test', [] ];
		yield 'long address' => [ 'A', 'https://receiver.test/' . str_repeat( 'a', 500 ), [] ];
		yield 'unknown event' => [ 'A', 'https://receiver.test', [ 'order.paid' ] ];
	}

	public function test_a_disabled_webhook_stays_disabled(): void {
		$this->service->disable( 1 );
		foreach ( [ 'pause', 'resume', 'confirm_site', 'rotate_secret' ] as $action ) {
			try {
				$this->service->{$action}( 1 );
				self::fail( $action );
			} catch ( \InvalidArgumentException ) {
				self::assertSame( WebhookSubscription::DISABLED, $this->store->subscriptions[1]->state );
			}
		}
	}
}
