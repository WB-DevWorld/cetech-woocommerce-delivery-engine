<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\EmergencyPause\WpdbEmergencyPauseStore;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyControlSettings;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseBanner;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseStaffView;
use CetechDeliveryEngine\Support\Logger;

/**
 * Owned by lane L3 (emergency pause, Frank's decision 4); see docs/m3-m8/LANE-PLAN.md.
 *
 * Switch off (the default): this module binds nothing and adds no hooks. Checkout admission
 * and the earlier audited form on the Settings page work as before; that form now opens on the
 * current state, never on a change (see EmergencyControlSettings).
 *
 * Switch on: the readers that resolve `EmergencyControlService` (checkout admission on Classic,
 * Blocks and the Store API, the promise rules guard, diagnostics) read the portable store; the
 * earlier operation-session writer is closed; the Settings page's checkout control section shows
 * the pause screen; and Delivery Engine admin screens show the pause banner. The quote and
 * promise operation readers still read the same option through `EmergencyControlStore`, and
 * `EmergencyControlState` applies the end time for them at read time.
 *
 * `CETECH_DE_EMERGENCY_WRITER_DISABLED` (any truthy value) still closes every writer: the state
 * and history are shown, but nobody can change them. A passed end time still opens checkout:
 * every reader of the option, including the quote and promise operation readers that use
 * `EmergencyControlState` directly, treats an expired pause as open at read time, and the
 * automatic resume is written (and audited) once the constant is removed.
 */
final class EmergencyPauseModule implements PluginModule {

	public const SWITCH = 'enable_emergency_pause_control';
	public const WRITER_DISABLED_CONSTANT = 'CETECH_DE_EMERGENCY_WRITER_DISABLED';

	private bool $active = false;

	public function id(): string {
		return 'emergency_pause';
	}

	public function active(): bool {
		return $this->active;
	}

	public function register( ServiceContainer $container ): void {
		$this->active = self::switched_on( $container );
		if ( ! $this->active ) {
			return;
		}
		$writer = ! self::writer_disabled();

		$container->singleton( EmergencyPauseStore::class, static fn (): EmergencyPauseStore => new WpdbEmergencyPauseStore() );
		$container->singleton(
			EmergencyPauseAuditTrail::class,
			static fn ( ServiceContainer $c ): EmergencyPauseAuditTrail => new EmergencyPauseAuditTrail( $c->get( AuditLogRepositoryInterface::class ) )
		);
		$container->singleton(
			EmergencyPauseService::class,
			static fn ( ServiceContainer $c ): EmergencyPauseService => new EmergencyPauseService(
				$c->get( EmergencyPauseStore::class ),
				$c->get( EmergencyPauseAuditTrail::class ),
				static fn ( int $actor ): bool => $actor === get_current_user_id() && is_admin()
					&& ! AdminPageAccess::current_user_is_restricted() && current_user_can( EmergencyPauseControlScreen::CAPABILITY ),
				null,
				[ AbstractWpdbRepository::class, 'run_shared_unit' ],
				$writer,
				null,
				null,
				$c->has( Logger::class ) ? $c->get( Logger::class ) : null
			)
		);
		$container->singleton( EmergencyPauseStaffView::class, static fn (): EmergencyPauseStaffView => new EmergencyPauseStaffView() );
		$container->singleton(
			EmergencyPauseControlScreen::class,
			static fn ( ServiceContainer $c ): EmergencyPauseControlScreen => new EmergencyPauseControlScreen(
				$c->get( EmergencyPauseService::class ),
				$c->get( AdminActionHandler::class ),
				$c->get( EmergencyPauseStaffView::class )
			)
		);
		$container->singleton(
			EmergencyPauseBanner::class,
			static fn ( ServiceContainer $c ): EmergencyPauseBanner => new EmergencyPauseBanner( $c->get( EmergencyPauseService::class ), $c->get( EmergencyPauseStaffView::class ) )
		);

		// One switch point: every existing consumer resolves this id, so all of them move together.
		$container->singleton(
			EmergencyControlService::class,
			static fn ( ServiceContainer $c ): EmergencyControlService => new EmergencyControlService(
				self::closed_connection_factory(),
				static fn (): bool => false,
				null,
				null,
				null,
				false,
				$c->get( EmergencyPauseService::class )
			)
		);
		$container->singleton(
			EmergencyControlSettings::class,
			static fn ( ServiceContainer $c ): EmergencyControlSettings => new EmergencyControlSettings(
				$c->get( EmergencyControlService::class ),
				$c->get( AdminActionHandler::class ),
				false,
				$c->get( EmergencyPauseControlScreen::class )
			)
		);
	}

	public function boot( ServiceContainer $container ): void {
		if ( $this->active && function_exists( 'is_admin' ) && is_admin() ) {
			$container->get( EmergencyPauseBanner::class )->register();
		}
	}

	public static function writer_disabled(): bool {
		// Same reading as the earlier writer's wiring in Plugin.php: any truthy value closes it.
		return defined( self::WRITER_DISABLED_CONSTANT ) && (bool) constant( self::WRITER_DISABLED_CONSTANT );
	}

	private static function switched_on( ServiceContainer $container ): bool {
		try {
			$flags = $container->has( FeatureFlags::class ) ? $container->get( FeatureFlags::class ) : new FeatureFlags();

			return $flags instanceof FeatureFlags && $flags->is_enabled( self::SWITCH );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** The earlier writer's transport is never opened while the portable store is in charge. */
	private static function closed_connection_factory(): OperationConnectionFactory {
		return new class() implements OperationConnectionFactory {
			public function open(): OperationSession {
				throw new \LogicException( 'The emergency pause reads and writes through the portable store.' );
			}
		};
	}
}
