<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests;

use CetechDeliveryHq\WordPress\SecretBox;
use PHPUnit\Framework\TestCase;

final class SecretBoxTest extends TestCase {

	public function test_a_locked_secret_opens_only_with_the_same_site_secret(): void {
		$box    = new SecretBox( str_repeat( 'a', 32 ) );
		$locked = $box->lock( 'a signing secret' );

		self::assertStringNotContainsString( 'a signing secret', (string) base64_decode( $locked, true ) );
		self::assertNotSame( $locked, $box->lock( 'a signing secret' ) );
		self::assertSame( 'a signing secret', $box->open( $locked ) );

		$this->expectException( \RuntimeException::class );
		( new SecretBox( str_repeat( 'b', 32 ) ) )->open( $locked );
	}

	public function test_nothing_is_locked_without_a_long_site_secret(): void {
		$this->expectException( \RuntimeException::class );
		( new SecretBox( 'short' ) )->lock( 'a signing secret' );
	}
}
