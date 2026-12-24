<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap\Module;

use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseAuditTrail;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseService;
use CetechDeliveryEngine\Application\EmergencyPause\EmergencyPauseStore;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\EmergencyPause\WpdbEmergencyPauseStore;
use CetechDeliveryEngine\Infrastructure\Persistence\AbstractWpdbRepository;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\EmergencyPause\EmergencyPauseControlScreen;
use CetechDeliveryEngine\Presentation\Cli\BulkCommand;
use CetechDeliveryEngine\Presentation\Cli\CliCommand;
use CetechDeliveryEngine\Presentation\Cli\ConfigImportCommand;
use CetechDeliveryEngine\Presentation\Cli\ConfigReadCommand;
use CetechDeliveryEngine\Presentation\Cli\PauseReadCommand;
use CetechDeliveryEngine\Presentation\Cli\PauseWriteCommand;
use CetechDeliveryEngine\Presentation\Cli\ShipmentReadCommand;
use CetechDeliveryEngine\Presentation\Cli\ShipmentWriteCommand;
use CetechDeliveryEngine\Presentation\Cli\SimulateCommand;
use CetechDeliveryEngine\Presentation\Cli\StatusCommand;
use CetechDeliveryEngine\Presentation\Cli\WpCliOutput;
use CetechDeliveryEngine\Support\Logger;

/**
 * Owned by lane L7 (WP-CLI, wave B); see docs/m3-m8/LANE-PLAN.md.
 *
 * There is no feature switch: outside WP-CLI this module does nothing at all, and a person who can
 * run WP-CLI already controls the site. Commands that change something still need `--user` with the
 * wp-admin permission for that change, and a confirmation; shipment and pause changes also need
 * their feature switch.
 *
 * Commands are added in register(), not boot(), because boot() is skipped while WooCommerce is
 * inactive and `status` has to work then. Nothing is resolved from the container until a command
 * runs.
 */
final class CliModule implements PluginModule {

	public const ROOT = 'cetech-de';

	/** @var list<class-string<CliCommand>> */
	public const COMMANDS = [
		StatusCommand::class,
		ConfigReadCommand::class,
		ConfigImportCommand::class,
		BulkCommand::class,
		SimulateCommand::class,
		ShipmentReadCommand::class,
		ShipmentWriteCommand::class,
		PauseReadCommand::class,
		PauseWriteCommand::class,
	];

	/** @var \Closure(string, array{CliCommand, string}): mixed|null */
	private ?\Closure $add_command;

	/** @param callable(string, array{CliCommand, string}): mixed|null $add_command Null uses WP-CLI when it is running. */
	public function __construct( ?callable $add_command = null ) {
		$this->add_command = null === $add_command ? null : \Closure::fromCallable( $add_command );
	}

	public function id(): string {
		return 'cli';
	}

	public function register( ServiceContainer $container ): void {
		$add = $this->add_command ?? self::wp_cli();
		if ( null === $add ) {
			return;
		}
		if ( ! $container->has( EmergencyPauseStore::class ) ) {
			// The pause module binds its store only while its switch is on; the state is readable either way.
			$container->singleton( EmergencyPauseStore::class, static fn (): EmergencyPauseStore => new WpdbEmergencyPauseStore() );
		}
		// The same service as EmergencyPauseModule, for WP-CLI, where is_admin() is false.
		$container->singleton(
			PauseWriteCommand::SERVICE,
			static fn ( ServiceContainer $c ): EmergencyPauseService => new EmergencyPauseService(
				$c->get( EmergencyPauseStore::class ),
				new EmergencyPauseAuditTrail( $c->get( AuditLogRepositoryInterface::class ) ),
				static fn ( int $actor ): bool => $actor === get_current_user_id()
					&& ! AdminPageAccess::current_user_is_restricted() && current_user_can( EmergencyPauseControlScreen::CAPABILITY ),
				null,
				[ AbstractWpdbRepository::class, 'run_shared_unit' ],
				! EmergencyPauseModule::writer_disabled(),
				null,
				null,
				$c->has( Logger::class ) ? $c->get( Logger::class ) : null
			)
		);
		$out = new WpCliOutput();
		foreach ( self::COMMANDS as $class ) {
			$command = new $class( $container, $out );
			foreach ( $class::commands() as $name => $method ) {
				$add( self::ROOT . ' ' . $name, [ $command, $method ] );
			}
		}
	}

	public function boot( ServiceContainer $container ): void {
	}

	private static function wp_cli(): ?\Closure {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return null;
		}

		return static fn ( string $name, array $callable ): mixed => \WP_CLI::add_command( $name, $callable );
	}
}
