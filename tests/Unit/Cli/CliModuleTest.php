<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Cli;

use CetechDeliveryEngine\Bootstrap\Module\CliModule;
use CetechDeliveryEngine\Bootstrap\Module\PluginModules;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Presentation\Cli\CliCommand;
use CetechDeliveryEngine\Presentation\Cli\CliOutput;
use PHPUnit\Framework\TestCase;

final class CliModuleTest extends TestCase {

	private const COMMANDS = [
		'cetech-de status',
		'cetech-de doctor',
		'cetech-de config switches',
		'cetech-de config effective',
		'cetech-de config validate',
		'cetech-de config import',
		'cetech-de bulk preview',
		'cetech-de bulk apply',
		'cetech-de bulk status',
		'cetech-de bulk cancel',
		'cetech-de bulk continue',
		'cetech-de bulk rollback',
		'cetech-de simulate product',
		'cetech-de simulate area',
		'cetech-de simulate price',
		'cetech-de simulate date',
		'cetech-de shipment list',
		'cetech-de shipment get',
		'cetech-de shipment history',
		'cetech-de shipment set-status',
		'cetech-de shipment set-tracking',
		'cetech-de shipment set-estimate',
		'cetech-de pause status',
		'cetech-de pause history',
		'cetech-de pause start',
		'cetech-de pause change',
		'cetech-de pause resume',
	];

	public function test_outside_wp_cli_it_binds_and_registers_nothing(): void {
		self::assertFalse( defined( 'WP_CLI' ) );
		$container = new ServiceContainer();
		$before    = serialize( array_keys( ( new \ReflectionProperty( $container, 'bindings' ) )->getValue( $container ) ) );
		$module    = new CliModule();
		$module->register( $container );
		$module->boot( $container );

		self::assertSame( $before, serialize( array_keys( ( new \ReflectionProperty( $container, 'bindings' ) )->getValue( $container ) ) ) );
	}

	public function test_in_wp_cli_it_registers_the_commands_without_resolving_a_service(): void {
		// An empty container: resolving any service here would throw.
		self::assertSame( self::COMMANDS, array_keys( $this->registered() ) );
	}

	public function test_it_runs_through_the_module_seam(): void {
		self::assertContains( CliModule::class, array_map( static fn ( object $m ): string => $m::class, PluginModules::all() ) );
	}

	/** WP-CLI builds the accepted options from the doc comment, and refuses the ones not listed there. */
	public function test_every_command_documents_its_purpose_an_example_and_every_format(): void {
		foreach ( $this->registered() as $name => [ $command, $method ] ) {
			$doc = (string) ( new \ReflectionMethod( $command, $method ) )->getDocComment();
			self::assertStringContainsString( '## OPTIONS', $doc, $name );
			self::assertStringContainsString( 'wp ' . $name, $doc, $name );
			foreach ( CliOutput::FORMATS as $format ) {
				self::assertStringContainsString( '*   - ' . $format, $doc, $name );
			}
		}
	}

	/** @return array<string, array{CliCommand, string}> */
	private function registered(): array {
		$added = [];
		( new CliModule(
			static function ( string $name, array $callable ) use ( &$added ): void {
				self::assertIsCallable( $callable, $name );
				$added[ $name ] = $callable;
			}
		) )->register( new ServiceContainer() );

		return $added;
	}
}
