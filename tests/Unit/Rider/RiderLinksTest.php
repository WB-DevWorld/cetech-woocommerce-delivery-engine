<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Rider;

use CetechDeliveryEngine\Application\Rider\RiderLinks;

final class RiderLinksTest extends RiderTestCase {

	private function token( int $rider_id, int $days = 1 ): string {
		$url = (string) $this->links->start( $rider_id, $days );
		self::assertStringStartsWith( 'https://example.test/?' . RiderLinks::QUERY . '=', $url );

		return substr( $url, strpos( $url, '=' ) + 1 );
	}

	public function test_a_link_opens_its_own_rider_and_no_one_else(): void {
		self::assertSame( $this->kofi, $this->links->open( $this->token( $this->kofi ) )?->id );
		self::assertSame( $this->esi, $this->links->open( $this->token( $this->esi ) )?->id );
	}

	public function test_a_changed_link_opens_nothing(): void {
		$this->token( $this->esi, 30 );
		$token                                   = $this->token( $this->kofi );
		[ $id, $version, $expires, $signature ] = explode( '.', $token );

		foreach (
			[
				"{$this->esi}.{$version}.{$expires}.{$signature}",
				"{$id}." . ( (int) $version + 1 ) . ".{$expires}.{$signature}",
				"{$id}.{$version}." . ( (int) $expires + 86400 ) . ".{$signature}",
				"{$id}.{$version}.{$expires}." . strrev( $signature ),
				"{$id}.{$version}.{$expires}.",
				"{$id}.{$version}.{$expires}",
				"0{$token}",
				"{$token}\n",
				'',
				'1',
			] as $wrong
		) {
			self::assertNull( $this->links->open( $wrong ), $wrong );
		}
	}

	public function test_a_link_signed_with_another_key_opens_nothing(): void {
		$token        = $this->token( $this->kofi );
		$this->secret = 'another-site-secret-long-enough';

		self::assertNull( $this->links->open( $token ) );
	}

	public function test_it_ends_when_its_time_is_over(): void {
		$token     = $this->token( $this->kofi );
		$this->now = $this->now->modify( '+86399 seconds' );
		self::assertNotNull( $this->links->open( $token ) );
		$this->now = $this->now->modify( '+1 second' );
		self::assertNull( $this->links->open( $token ) );
	}

	public function test_stopping_replacing_or_making_the_rider_inactive_ends_it_at_once(): void {
		$first  = $this->token( $this->kofi );
		$second = $this->token( $this->kofi );
		self::assertNull( $this->links->open( $first ) );
		self::assertNotNull( $this->links->open( $second ) );

		$this->links->stop( $this->kofi );
		self::assertNull( $this->links->open( $second ) );
		self::assertNull( $this->links->url( $this->rider( $this->kofi ) ) );

		$third = $this->token( $this->kofi );
		$this->riders->update( $this->kofi, 'Kofi', '', false );
		self::assertNull( $this->links->open( $third ) );
		self::assertNull( $this->links->start( $this->kofi, 1 ) );

		$this->riders->update( $this->kofi, 'Kofi', '', true );
		self::assertNull( $this->links->open( $third ), 'Coming back does not bring the old link back.' );
	}

	public function test_only_the_offered_lengths_are_possible(): void {
		foreach ( [ 0, -1, 2, 365 ] as $days ) {
			self::assertNull( $this->links->start( $this->kofi, $days ) );
		}
		self::assertNull( $this->links->start( 99, 1 ) );
	}

	public function test_without_a_site_key_no_link_is_made_or_opened(): void {
		$token        = $this->token( $this->kofi );
		$this->secret = '';
		$this->expectException( \RuntimeException::class );
		$this->links->open( $token );
	}
}
