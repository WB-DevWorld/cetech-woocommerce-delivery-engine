<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Support;

use CetechDeliveryEngine\Support\StorefrontRequestCheck;
use PHPUnit\Framework\TestCase;

final class StorefrontRequestCheckTest extends TestCase {

	protected function setUp(): void {
		$_SERVER['HTTP_HOST'] = 'shop.example:8080';
		unset( $_SERVER['HTTP_ORIGIN'] );
		$GLOBALS['cetech_de_test_logged_in'] = false;
	}

	protected function tearDown(): void {
		unset( $_SERVER['HTTP_HOST'], $_SERVER['HTTP_ORIGIN'], $GLOBALS['cetech_de_test_logged_in'] );
	}

	public function test_a_valid_nonce_passes_without_an_origin(): void {
		self::assertTrue( StorefrontRequestCheck::passes( 'test-nonce-read', 'read' ) );
		self::assertFalse( StorefrontRequestCheck::passes( 'expired', 'read' ) );
		self::assertFalse( StorefrontRequestCheck::passes( '', 'read' ) );
	}

	/** A page cache served this guest a page older than its nonce. */
	public function test_a_guest_on_an_old_cached_page_passes_from_this_site_only(): void {
		$_SERVER['HTTP_ORIGIN'] = 'https://Shop.example:8080';
		self::assertTrue( StorefrontRequestCheck::passes( 'expired', 'read' ) );

		foreach ( [ 'https://evil.example', 'https://shop.example.evil.example:8080', 'https://shop.example', 'null', '', [ 'https://shop.example:8080' ] ] as $origin ) {
			$_SERVER['HTTP_ORIGIN'] = $origin;
			self::assertFalse( StorefrontRequestCheck::passes( 'expired', 'read' ), json_encode( $origin ) );
		}
	}

	public function test_default_ports_do_not_matter(): void {
		$_SERVER['HTTP_HOST']   = 'shop.example:443';
		$_SERVER['HTTP_ORIGIN'] = 'https://shop.example';
		self::assertTrue( StorefrontRequestCheck::passes( 'expired', 'read' ) );
	}

	public function test_a_signed_in_customer_always_needs_a_valid_nonce(): void {
		$GLOBALS['cetech_de_test_logged_in'] = true;
		$_SERVER['HTTP_ORIGIN']              = 'https://shop.example:8080';
		self::assertFalse( StorefrontRequestCheck::passes( 'expired', 'read' ) );
		self::assertTrue( StorefrontRequestCheck::passes( 'test-nonce-read', 'read' ) );
	}
}
