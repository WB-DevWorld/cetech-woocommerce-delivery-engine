<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseDates;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRequestFactory;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\PromiseDates\PromiseSurfaceTexts;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\Module\PromiseDatesModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromiseCartLineScope;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromisePageCacheGuard;
use PHPUnit\Framework\TestCase;

/**
 * The lane module: off by default, and with the switch off it installs nothing and adds no hook.
 */
final class PromiseDatesModuleTest extends TestCase {

	/** @var array<string, mixed> */
	private array $saved = [];

	protected function setUp(): void {
		parent::setUp();
		foreach ( [ 'cetech_de_test_options', 'cetech_de_test_actions', 'cetech_de_test_filters' ] as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
			$GLOBALS[ $key ]     = [];
		}
		PromiseDatesTestKit::reset();
	}

	protected function tearDown(): void {
		PromiseDatesTestKit::reset();
		foreach ( $this->saved as $key => $value ) {
			$GLOBALS[ $key ] = $value;
		}
		parent::tearDown();
	}

	public function test_switch_off_installs_nothing_and_adds_no_hook(): void {
		$container = $this->container( false );
		PromiseDateSurfaces::install( PromiseDatesTestKit::texts() );

		( new PromiseDatesModule() )->boot( $container );

		self::assertNull( PromiseDateSurfaces::current() );
		self::assertSame( [], $GLOBALS['cetech_de_test_actions'] );
		self::assertSame( [], $GLOBALS['cetech_de_test_filters'] );
	}

	public function test_switch_ships_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ PromiseDatesModule::SWITCH ] );
	}

	public function test_switch_on_installs_the_texts_lazily_and_opens_the_cart_line_scope_around_two_hooks(): void {
		$container = $this->container( true );

		( new PromiseDatesModule() )->boot( $container );

		$actions = $GLOBALS['cetech_de_test_actions'][ PromiseCartLineScope::CART_LINE_HOOK ] ?? [];
		self::assertSame( [ 19, 21 ], array_column( $actions, 'priority' ) );
		self::assertCount( 2, $GLOBALS['cetech_de_test_filters'][ PromiseCartLineScope::ITEM_DATA_HOOK ] ?? [] );
		self::assertInstanceOf( PromiseSurfaceTexts::class, PromiseDateSurfaces::current() );
		self::assertSame( $container->get( PromiseSurfaceTexts::class ), PromiseDateSurfaces::current() );
	}

	public function test_turning_the_switch_off_at_runtime_stops_every_surface(): void {
		$container = $this->container( true );
		( new PromiseDatesModule() )->boot( $container );
		self::assertNotNull( PromiseDateSurfaces::current() );

		$container->get( FeatureFlags::class )->set( PromiseDatesModule::SWITCH, false );

		self::assertNull( PromiseDateSurfaces::current() );
	}

	public function test_registered_services_use_the_contract_defaults_and_the_page_cache_guard(): void {
		$container = $this->container( true );

		self::assertInstanceOf( PromiseDateRequestFactory::class, $container->get( PromiseDateRequestFactory::class ) );
		$texts = $container->get( PromiseSurfaceTexts::class );
		self::assertNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ), 'The default provider has no rules, so the M2 text stays.' );
		self::assertTrue( is_callable( [ PromisePageCacheGuard::class, 'may_be_page_cached' ] ) );
		self::assertFalse( method_exists( PromisePageCacheGuard::class, 'mark' ), 'Nothing marks a page uncacheable any more.' );
	}

	public function test_the_wired_texts_withhold_product_dates_from_a_page_response_but_not_from_the_cart(): void {
		$container = $this->container( true );
		$provider  = new FakePromiseDateProvider( PromiseDatesTestKit::window() );
		$container->singleton( \CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider::class, static fn (): FakePromiseDateProvider => $provider );
		$texts  = $container->get( PromiseSurfaceTexts::class );
		$option = PromiseDatesSurfaceHarness::delivery_card();
		$rule   = new \CetechDeliveryEngine\Application\ProductRule\ResolvedProductDeliveryRule( 11, 'product', PromiseDatesTestKit::PRODUCT_ID, null, 1, 'in_warehouse', 'delivery', [ PromiseDatesTestKit::OFFER_ID ], 5, null, null, 1 );
		$result = new \CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult( true, null, 'product', PromiseDatesTestKit::PRODUCT_ID, null, [], '', [], [ 'in_warehouse' => $rule ], [], [], [], null );

		self::assertTrue( PromisePageCacheGuard::may_be_page_cached(), 'A unit test request is a normal page response.' );
		self::assertSame( $option, $texts->decorate_product_option( $option, $result ), 'Product page HTML keeps the M2 card.' );
		self::assertSame( [], $provider->calls, 'A cacheable product page asks nothing.' );
		self::assertNotNull( $texts->text_for_cart_item( PromiseDatesTestKit::cart_item() ), 'The cart is not page-cached and keeps server rendering.' );
	}

	public function test_page_cache_guard_treats_ajax_rest_and_json_as_uncached_and_everything_else_as_cacheable(): void {
		self::assertSame( ! PromisePageCacheGuard::is_uncached_request(), PromisePageCacheGuard::may_be_page_cached() );
		self::assertFalse( PromisePageCacheGuard::is_uncached_request(), 'No AJAX, REST or JSON request in a unit test.' );

		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Presentation/Frontend/PromiseDates/PromisePageCacheGuard.php' );
		foreach ( [ "wp_doing_ajax()", "REST_REQUEST", "wp_is_json_request()" ] as $signal ) {
			self::assertStringContainsString( $signal, $source );
		}
		self::assertStringNotContainsString( "define( 'DONOTCACHEPAGE'", $source );
	}

	private function container( bool $on ): ServiceContainer {
		$container = new ServiceContainer();
		$flags     = new FeatureFlags();
		$flags->set( PromiseDatesModule::SWITCH, $on );
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => $flags );
		PluginModules::register_all( $container, PluginModules::all() );

		return $container;
	}
}
