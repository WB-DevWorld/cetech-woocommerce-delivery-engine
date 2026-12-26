<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin;

use CetechDeliveryEngine\Presentation\Admin\ReturnToCaller;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Support/delivery-status-wordpress-stubs.php';
require_once __DIR__ . '/../../../Support/return-to-caller-stubs.php';

/** Staff whom another system sent to a delivery page find the way back, and only that system's. */
final class ReturnToCallerTest extends TestCase {

	private const PAGE = 'https://shop.example.com/wp-admin/admin.php?page=cetech-delivery-engine-setup';

	private const ERP = 'https://erp.example.com/desk/pim-home?product=7&market=TG#delivery';

	/** @var array<string, mixed> */
	private array $saved = [];

	/** @var list<array{string, bool}> */
	private array $sent = [];

	protected function setUp(): void {
		$this->saved               = [ $_GET, $_COOKIE, $_SERVER ];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = [];
		$_COOKIE                   = [];
	}

	protected function tearDown(): void {
		[ $_GET, $_COOKIE, $_SERVER ] = $this->saved;
	}

	public function test_staff_arrive_see_the_way_back_and_take_it(): void {
		self::assertSame( '', $this->shown(), 'Nobody else sees it.' );

		$this->open( ReturnToCaller::add( self::PAGE, self::ERP, 'Togo, <b>French</b>' ) );
		self::assertFalse( $this->sent[0][1], 'The address is cleaned on this site.' );
		self::assertStringContainsString( 'You came here from erp.example.com', $this->shown() );
		self::assertStringContainsString( 'Back to Togo, French', $this->shown() );

		$_GET = [ ReturnToCaller::PARAM => 'go' ];
		$this->handle();
		self::assertSame( [ self::ERP, true ], $this->sent[1], 'The whole address, with its place in the page.' );
		self::assertSame( '', $this->shown() );
	}

	public function test_it_can_be_hidden(): void {
		$this->open( ReturnToCaller::add( self::PAGE, self::ERP, '' ) );
		self::assertStringContainsString( 'Back to erp.example.com', $this->shown() );
		$_GET = [ ReturnToCaller::PARAM => 'hide' ];
		$this->handle();
		self::assertSame( '', $this->shown() );
	}

	public function test_a_link_that_this_site_did_not_sign_leads_nowhere(): void {
		$sealed = substr( strrchr( ReturnToCaller::add( self::PAGE, self::ERP, '' ), '=' ), 1 );
		$other  = rtrim( strtr( base64_encode( (string) json_encode( [ 'https://evil.example', '', time() + 60 ] ) ), '+/', '-_' ), '=' );
		foreach ( [ $sealed . 'x', $other . strstr( $sealed, '.' ), $other, 'x.y', '.' ] as $forged ) {
			$_GET = [ ReturnToCaller::PARAM => $forged ];
			$this->handle();
			self::assertSame( '', $this->shown(), $forged );
		}
		$_GET = [ ReturnToCaller::PARAM => 'go' ];
		$this->handle();
		self::assertFalse( end( $this->sent )[1] );
	}

	public function test_only_a_plain_https_address_is_a_way_back(): void {
		foreach ( [ 'http://erp.example.com/', 'javascript:alert(1)', '//erp.example.com', '/desk', 'https://', 'https://me:secret@erp.example.com/', "https://erp.example.com/\r\nX: y", 'https://erp.example.com\\@evil.example/' ] as $address ) {
			self::assertSame( self::PAGE, ReturnToCaller::add( self::PAGE, $address, 'x' ), $address );
		}
	}

	private function open( string $url ): void {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $_GET );
		$this->handle();
		$_GET = [];
	}

	private function handle(): void {
		( new ReturnToCaller(
			static function ( string $value, int $until ): void {
				$_COOKIE['cetech_de_back'] = $until > time() ? $value : '';
			},
			function ( string $url, bool $elsewhere ): void {
				$this->sent[] = [ $url, $elsewhere ];
			}
		) )->handle();
	}

	private function shown(): string {
		ob_start();
		( new ReturnToCaller() )->render();

		return (string) ob_get_clean();
	}
}
