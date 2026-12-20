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
		self::assertTrue( is_callable( [ PromisePageCacheGuard::class, 'mark' ] ) );
	}

	public function test_page_cache_guard_leaves_ajax_and_rest_responses_alone(): void {
		$GLOBALS['cetech_de_test_doing_ajax'] = true;
		try {
			self::assertSame( function_exists( 'wp_doing_ajax' ), PromisePageCacheGuard::is_uncached_request() );
		} finally {
			unset( $GLOBALS['cetech_de_test_doing_ajax'] );
		}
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
