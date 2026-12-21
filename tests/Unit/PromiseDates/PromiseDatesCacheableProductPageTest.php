<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

/**
 * Gate A follow-up 2.12 (lane L1's half): product pages stay page-cacheable.
 *
 * - A product-page response that a page cache may store keeps the M2 Delivery card and asks the
 *   provider nothing, so no date can be served stale from the cache and nothing marks it
 *   uncacheable.
 * - The selector's AJAX option payloads (variation and matching-location endpoints, never
 *   page-cached) carry the exact formatter text.
 * - Cart, checkout, thank-you, My Account and both emails are not page-cached and keep server
 *   rendering.
 * - Switch off: page and AJAX responses are exactly what they were before M3.
 */
final class PromiseDatesCacheableProductPageTest extends PromiseDatesSurfaceHarness {

	private const PRODUCT_SURFACES = [ 'product page', 'variation payload' ];

	public function test_a_cacheable_product_page_keeps_the_m2_card_and_asks_nothing(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->on_in( 'page', $provider );

		self::assertSame( '3–6 business days', $this->product_page() );
		self::assertSame( 'Estimated delivery: 3–6 business days', $this->variation_payload() );
		self::assertSame( [], $provider->calls, 'A cacheable product page never asks the provider.' );
	}

	public function test_the_ajax_option_payload_of_the_same_product_carries_the_exact_date(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->on_in( 'ajax', $provider );

		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->product_page() );
		self::assertSame( PromiseDatesTestKit::WINDOW_TEXT, $this->variation_payload() );
		self::assertSame( PromiseDatesTestKit::formatter()->format( PromiseDatesTestKit::window() ), $this->variation_payload() );
		self::assertCount( 1, $provider->calls );
	}

	public function test_surfaces_that_are_not_page_cached_keep_server_rendering(): void {
		$this->on_in( 'page', new FakePromiseDateProvider( PromiseDatesTestKit::window() ), [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::window() ] );
		$surfaces = $this->every_surface();

		foreach ( self::PRODUCT_SURFACES as $product_surface ) {
			unset( $surfaces[ $product_surface ] );
		}
		self::assertSame( [ 'Classic cart line', 'cart item data', 'Classic checkout plan', 'Blocks cart line', 'Blocks summary line', 'thank-you / My Account', 'email HTML', 'email plain text' ], array_keys( $surfaces ) );
		self::assertSame( [ PromiseDatesTestKit::WINDOW_TEXT ], array_values( array_unique( $surfaces ) ) );
	}

	public function test_the_ajax_date_is_identical_to_the_server_rendered_cart_and_order_text(): void {
		$this->on_in( 'ajax', new FakePromiseDateProvider( PromiseDatesTestKit::one_day() ), [ PromiseDatesTestKit::GROUP_ID => PromiseDatesTestKit::one_day() ] );

		self::assertSame( [ PromiseDatesTestKit::ONE_DAY_TEXT ], array_values( array_unique( $this->every_surface() ) ) );
	}

	public function test_switch_off_page_and_ajax_responses_are_exactly_as_before(): void {
		$this->promise_dates( 'never' );
		$before = [ $this->product_page(), $this->variation_payload() ];

		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		foreach ( [ 'page', 'ajax' ] as $response ) {
			$this->off_in( $response, $provider );
			self::assertSame( $before, [ $this->product_page(), $this->variation_payload() ], $response );
		}
		self::assertSame( [ '3–6 business days', 'Estimated delivery: 3–6 business days' ], $before );
		self::assertSame( [], $provider->calls );
	}

	public function test_a_failing_cache_check_keeps_the_date_out_of_the_html(): void {
		$provider = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$this->promise_dates( 'on', $provider );
		PromiseDatesTestKit::install(
			PromiseDatesTestKit::texts(
				$provider,
				[],
				true,
				null,
				static function (): bool {
					throw new \RuntimeException( 'cache check failed' );
				}
			)
		);

		self::assertSame( '3–6 business days', $this->product_page() );
		self::assertSame( [], $provider->calls );
	}

	public function test_no_promise_dates_code_marks_a_page_uncacheable(): void {
		$root  = dirname( __DIR__, 3 );
		$files = array_merge(
			glob( $root . '/src/Application/PromiseDates/*.php' ) ?: [],
			glob( $root . '/src/Presentation/Frontend/PromiseDates/*.php' ) ?: [],
			[ $root . '/src/Bootstrap/Module/PromiseDatesModule.php', $root . '/src/Integrations/ServicePromise/Presentation/NativePromisePdpRuntime.php' ]
		);

		self::assertGreaterThan( 5, count( $files ) );
		foreach ( $files as $file ) {
			$source = (string) file_get_contents( $file );
			self::assertDoesNotMatchRegularExpression( '/define\s*\(\s*[\'"]DONOTCACHEPAGE/', $source, basename( $file ) );
			self::assertStringNotContainsString( 'nocache_headers', $source, basename( $file ) );
		}
	}

	/**
	 * @param array<string, \CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay> $frozen
	 */
	private function on_in( string $response, FakePromiseDateProvider $provider, array $frozen = [] ): void {
		$this->promise_dates( 'on', $provider, $frozen );
		$cacheable = 'page' === $response;
		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( $provider, $frozen, true, null, static fn (): bool => $cacheable ) );
	}

	private function off_in( string $response, FakePromiseDateProvider $provider ): void {
		$this->promise_dates( 'off', $provider );
		$cacheable = 'page' === $response;
		PromiseDatesTestKit::install( PromiseDatesTestKit::texts( $provider, [], false, null, static fn (): bool => $cacheable ) );
	}
}
