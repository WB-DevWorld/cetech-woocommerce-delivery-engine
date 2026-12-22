<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Webhooks;

use CetechDeliveryEngine\Application\Webhooks\WebhookSecretBox;
use CetechDeliveryEngine\Application\Webhooks\WebhookSignature;
use PHPUnit\Framework\TestCase;

final class WebhookSignatureTest extends TestCase {

	private const NOW = 1_800_000_000;

	public function test_it_matches_the_published_standard_webhooks_example(): void {
		// The public example of the Standard Webhooks libraries, not a secret of any site.
		$headers = WebhookSignature::headers( 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}', [ 'whsec_' . 'MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw' ] );

		self::assertSame( 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=', $headers['webhook-signature'] );
	}

	public function test_a_changed_request_is_refused(): void {
		$secret  = WebhookSignature::new_secret();
		$body    = '{"id":"evt_1"}';
		$headers = WebhookSignature::headers( 'evt_1', self::NOW, $body, [ $secret ] );

		self::assertTrue( WebhookSignature::verify( $headers, $body, $secret, self::NOW ) );
		self::assertFalse( WebhookSignature::verify( $headers, $body . ' ', $secret, self::NOW ), 'body' );
		self::assertFalse( WebhookSignature::verify( [ 'webhook-id' => 'evt_2' ] + $headers, $body, $secret, self::NOW ), 'id' );
		self::assertFalse( WebhookSignature::verify( [ 'webhook-timestamp' => (string) ( self::NOW + 1 ) ] + $headers, $body, $secret, self::NOW ), 'time' );
		self::assertFalse( WebhookSignature::verify( $headers, $body, WebhookSignature::new_secret(), self::NOW ), 'secret' );
		foreach ( array_keys( $headers ) as $missing ) {
			self::assertFalse( WebhookSignature::verify( array_diff_key( $headers, [ $missing => 1 ] ), $body, $secret, self::NOW ), $missing );
		}
	}

	public function test_an_old_captured_request_is_refused(): void {
		$secret  = WebhookSignature::new_secret();
		$headers = WebhookSignature::headers( 'evt_1', self::NOW, '{}', [ $secret ] );

		self::assertTrue( WebhookSignature::verify( $headers, '{}', $secret, self::NOW + 300 ) );
		self::assertFalse( WebhookSignature::verify( $headers, '{}', $secret, self::NOW + 301 ) );
		self::assertFalse( WebhookSignature::verify( $headers, '{}', $secret, self::NOW - 301 ) );
	}

	public function test_both_secrets_verify_during_a_rotation(): void {
		$new     = WebhookSignature::new_secret();
		$old     = WebhookSignature::new_secret();
		$headers = WebhookSignature::headers( 'evt_1', self::NOW, '{}', [ $new, $old ] );

		self::assertTrue( WebhookSignature::verify( $headers, '{}', $new, self::NOW ) );
		self::assertTrue( WebhookSignature::verify( $headers, '{}', $old, self::NOW ) );
	}

	public function test_a_weak_or_unknown_secret_never_signs(): void {
		foreach ( [ '', 'whsec_', 'whsec_' . base64_encode( 'short' ), 'whsec_***', 'plain-text-secret' ] as $secret ) {
			try {
				WebhookSignature::headers( 'evt_1', self::NOW, '{}', [ $secret ] );
				self::fail( 'Must be refused.' );
			} catch ( \InvalidArgumentException ) {
				self::addToAssertionCount( 1 );
			}
		}
	}

	public function test_a_stored_secret_opens_only_with_the_same_site_key(): void {
		$box    = new WebhookSecretBox( static fn (): string => str_repeat( 'site-a', 8 ) );
		$other  = new WebhookSecretBox( static fn (): string => str_repeat( 'site-b', 8 ) );
		$secret = WebhookSignature::new_secret();
		$sealed = $box->seal( $secret );

		self::assertStringNotContainsString( $secret, $sealed );
		self::assertNotSame( $sealed, $box->seal( $secret ) );
		self::assertSame( $secret, $box->open( $sealed ) );
		self::assertNull( $other->open( $sealed ) );
		self::assertNull( $box->open( ( 'A' === $sealed[0] ? 'B' : 'A' ) . substr( $sealed, 1 ) ) );
		self::assertNull( $box->open( '' ) );
		$this->expectException( \RuntimeException::class );
		( new WebhookSecretBox( static fn (): string => '' ) )->seal( $secret );
	}
}
