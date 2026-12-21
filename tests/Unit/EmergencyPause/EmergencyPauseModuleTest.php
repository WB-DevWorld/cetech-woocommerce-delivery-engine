<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\EmergencyPause;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\EmergencyPauseModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\EmergencyControlSettings;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseBanner;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\EmergencyPauseFixture;
use CetechDeliveryEngine\Tests\Support\EmergencyPause\InMemoryEmergencyPauseStore;
use CetechDeliveryEngine\Tests\Unit\Configuration\Admin\InMemoryAuditLogRepository;
use PHPUnit\Framework\TestCase;

/** The switch: off changes nothing; on moves every checkout-control reader to the portable store. */
final class EmergencyPauseModuleTest extends TestCase {

	private const SWITCH_OPTION = 'cetech_de_enable_emergency_pause_control';

	/** @var array<string, mixed> */
	private array $saved = [];
	private EmergencyControlService $original_service;
	private EmergencyControlSettings $original_settings;

	protected function setUp(): void {
		foreach ( [ 'cetech_de_test_options', 'cetech_de_test_actions', 'cetech_de_test_is_admin' ] as $key ) {
			$this->saved[ $key ] = $GLOBALS[ $key ] ?? null;
		}
		$GLOBALS['cetech_de_test_options']  = [];
		$GLOBALS['cetech_de_test_actions']  = [];
		$GLOBALS['cetech_de_test_is_admin'] = true;
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $key => $value ) {
			if ( null === $value ) {
				unset( $GLOBALS[ $key ] );
			} else {
				$GLOBALS[ $key ] = $value;
			}
		}
	}

	/** The bindings Plugin.php makes, reduced to recognisable instances. */
	private function container(): ServiceContainer {
		$container = new ServiceContainer();
		$closed    = new class() implements OperationConnectionFactory {
			public function open(): OperationSession { throw new \LogicException( 'not opened in this test' ); }
		};
		$this->original_service  = new EmergencyControlService( $closed, static fn (): bool => true );
		$this->original_settings = new EmergencyControlSettings( $this->original_service, new AdminActionHandler( new AdminNoticeService() ) );
		$container->singleton( FeatureFlags::class, static fn (): FeatureFlags => new FeatureFlags() );
		$container->singleton( EmergencyControlService::class, fn (): EmergencyControlService => $this->original_service );
		$container->singleton( EmergencyControlSettings::class, fn (): EmergencyControlSettings => $this->original_settings );
		$container->singleton( AuditLogRepositoryInterface::class, static fn (): AuditLogRepositoryInterface => new InMemoryAuditLogRepository() );
		$container->singleton( AdminActionHandler::class, static fn (): AdminActionHandler => new AdminActionHandler( new AdminNoticeService() ) );

		return $container;
	}

	public function test_the_switch_ships_off(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ EmergencyPauseModule::SWITCH ] );
		self::assertContains( EmergencyPauseModule::class, array_map( static fn ( $m ) => $m::class, PluginModules::all() ) );
	}

	public function test_switch_off_binds_nothing_adds_no_banner_and_keeps_the_earlier_control(): void {
		$container = $this->container();
		$module    = new EmergencyPauseModule();
		$module->register( $container );
		$module->boot( $container );
		self::assertFalse( $module->active() );
		self::assertSame( $this->original_service, $container->get( EmergencyControlService::class ) );
		self::assertSame( $this->original_settings, $container->get( EmergencyControlSettings::class ) );
		self::assertFalse( $container->get( EmergencyControlService::class )->portable() );
		self::assertFalse( $container->has( EmergencyPauseService::class ), 'No pause writer exists.' );
		self::assertFalse( $container->has( EmergencyPauseBanner::class ), 'No banner exists.' );
		self::assertSame( [], $GLOBALS['cetech_de_test_actions'] );
	}

	public function test_an_explicit_zero_keeps_the_switch_off(): void {
		$GLOBALS['cetech_de_test_options'][ self::SWITCH_OPTION ] = 0;
		$module = new EmergencyPauseModule();
		$module->register( $this->container() );
		self::assertFalse( $module->active() );
	}

	public function test_switch_on_moves_every_reader_to_the_portable_store_and_closes_the_earlier_writer(): void {
		$GLOBALS['cetech_de_test_options'][ self::SWITCH_OPTION ] = 1;
		$container = $this->container();
		$module    = new EmergencyPauseModule();
		$module->register( $container );
		self::assertTrue( $module->active() );
		$store = new InMemoryEmergencyPauseStore();
		$store->put( EmergencyPauseFixture::legacy( 'checkout_suspended', 3, 'incident_pause' ) );
		$container->singleton( EmergencyPauseStore::class, static fn (): EmergencyPauseStore => $store );

		$service = $container->get( EmergencyControlService::class );
		self::assertNotSame( $this->original_service, $service );
		self::assertTrue( $service->portable() );
		$read = $service->read( 1 );
		self::assertTrue( $read->available );
		self::assertFalse( $read->state?->enabled(), 'The stored pause is read from the portable store.' );
		self::assertSame( 1, $store->reads );
		$closed = $service->transition( \CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlCommand::identity( 1, 7, \CetechDeliveryEngine\Domain\Contracts\RequestContext::create()->request_id ), [], \CetechDeliveryEngine\Domain\Contracts\RequestContext::create() );
		self::assertSame( 'rejected', $closed->outcome->state, 'The earlier operation-session writer is closed.' );
		self::assertNotSame( $this->original_settings, $container->get( EmergencyControlSettings::class ) );
		self::assertTrue( $container->get( EmergencyPauseService::class )->writer_enabled() );

		$module->boot( $container );
		$notices = $GLOBALS['cetech_de_test_actions']['admin_notices'] ?? [];
		self::assertCount( 1, $notices );
		self::assertInstanceOf( EmergencyPauseBanner::class, $notices[0]['callback'][0] );
	}

	public function test_switch_on_adds_no_banner_outside_wp_admin(): void {
		$GLOBALS['cetech_de_test_options'][ self::SWITCH_OPTION ] = 1;
		$GLOBALS['cetech_de_test_is_admin']                       = false;
		$container = $this->container();
		$module    = new EmergencyPauseModule();
		$module->register( $container );
		$module->boot( $container );
		self::assertSame( [], $GLOBALS['cetech_de_test_actions'] );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_the_earlier_kill_switch_constant_also_closes_the_new_writer(): void {
		define( 'CETECH_DE_EMERGENCY_WRITER_DISABLED', true );
		$GLOBALS['cetech_de_test_options'][ self::SWITCH_OPTION ] = 1;
		$container = $this->container();
		$module    = new EmergencyPauseModule();
		$module->register( $container );
		self::assertTrue( EmergencyPauseModule::writer_disabled() );
		self::assertTrue( $module->active(), 'Reads still use the portable store.' );
		$pause = $container->get( EmergencyPauseService::class );
		self::assertFalse( $pause->writer_enabled() );
		$GLOBALS['cetech_de_test_user_id'] = 7;
		$GLOBALS['cetech_de_test_caps']    = [ 'manage_options' => true ];
		self::assertFalse( $pause->can_change( 7 ), 'Even an administrator cannot change it.' );
		self::assertSame( 'writer_disabled', $pause->pause( 7, 1, 'Courier strike', null )->status );
	}

	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_with_the_kill_switch_a_passed_end_time_opens_every_reader_without_a_write(): void {
		define( 'CETECH_DE_EMERGENCY_WRITER_DISABLED', '1' );
		$GLOBALS['cetech_de_test_options'][ self::SWITCH_OPTION ] = 1;
		$container = $this->container();
		( new EmergencyPauseModule() )->register( $container );
		$store = new InMemoryEmergencyPauseStore();
		// Paused two minutes ago with an end time one minute ago, by the machine clock.
		$store->put( \CetechDeliveryEngine\Domain\EmergencyPause\EmergencyPauseRecord::absent( 1 )->pause( 7, time() - 120, 'Courier strike', time() - 60 )->to_json() );
		$stored = $store->value;
		$container->singleton( EmergencyPauseStore::class, static fn (): EmergencyPauseStore => $store );

		$admission = $container->get( EmergencyControlService::class )->read( 1 );
		self::assertTrue( $admission->state?->enabled(), 'Checkout admission is open.' );
		$quote_view = \CetechDeliveryEngine\Domain\EmergencyControl\EmergencyControlState::from_physical( 1, 41, (string) $store->value );
		self::assertTrue( $quote_view->enabled(), 'The quote and promise readers are open too.' );
		self::assertSame( $admission->state?->revision, $quote_view->revision );
		self::assertSame( $stored, $store->value, 'The closed writer wrote nothing.' );
		self::assertSame( 0, $store->writes );
	}
}
