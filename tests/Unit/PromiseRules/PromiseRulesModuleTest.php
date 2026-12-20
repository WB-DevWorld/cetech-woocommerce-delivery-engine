<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\{NullPromiseDateProvider, PromiseDateProvider, PromiseDateRequest};
use CetechDeliveryEngine\Application\PromiseRules\PromiseRulesDateProvider;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\PromiseRulesModule;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Operation\{OperationConnectionFactory, OperationSession};
use PHPUnit\Framework\TestCase;

/** PromiseRulesModule binds the rules provider only while `enable_promised_dates` is on. */
final class PromiseRulesModuleTest extends TestCase {
	protected function tearDown(): void { unset( $GLOBALS['cetech_de_test_options'] ); }

	private static function container( ?bool $switch ): ServiceContainer {
		$container = new ServiceContainer();
		$container->singleton( FeatureFlags::class, static fn(): FeatureFlags => new FeatureFlags() );
		$container->singleton( OperationConnectionFactory::class, static fn(): OperationConnectionFactory => new class implements OperationConnectionFactory { public function open(): OperationSession { throw new \LogicException( 'No storage read is expected here.' ); } } );
		if ( null !== $switch ) { $GLOBALS['cetech_de_test_options'][ ( new FeatureFlags() )->option_name( PromiseRulesModule::SWITCH ) ] = $switch ? '1' : '0'; }
		( new PromiseRulesModule() )->register( $container );
		return $container;
	}

	public function test_switch_off_or_default_binds_the_null_provider(): void {
		foreach ( [ null, false ] as $switch ) {
			self::assertInstanceOf( NullPromiseDateProvider::class, self::container( $switch )->get( PromiseDateProvider::class ) );
		}
		$bare = new ServiceContainer(); ( new PromiseRulesModule() )->register( $bare );
		self::assertInstanceOf( NullPromiseDateProvider::class, $bare->get( PromiseDateProvider::class ), 'No switch service means off.' );
	}

	public function test_switch_on_binds_the_rules_provider_which_reads_nothing_without_configuration(): void {
		$provider = self::container( true )->get( PromiseDateProvider::class );
		self::assertInstanceOf( PromiseRulesDateProvider::class, $provider );
		self::assertNull( $provider->promise_for( new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, 12, null, null, null, new \DateTimeImmutable( '2026-11-30 10:00:00', new \DateTimeZone( 'UTC' ) ) ) ) );
	}

	public function test_switching_off_mid_request_stops_the_bound_provider(): void {
		$container = self::container( true ); $provider = $container->get( PromiseDateProvider::class );
		$GLOBALS['cetech_de_test_options'][ ( new FeatureFlags() )->option_name( PromiseRulesModule::SWITCH ) ] = '0';
		self::assertNull( $provider->promise_for( new PromiseDateRequest( 41, 0, PromiseDateRequest::CHOICE_DELIVERY, 12, null, null, null, new \DateTimeImmutable( '2026-11-30 10:00:00', new \DateTimeZone( 'UTC' ) ) ) ) );
	}
}
