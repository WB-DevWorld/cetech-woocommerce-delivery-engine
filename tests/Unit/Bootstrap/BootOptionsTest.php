<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Bootstrap;

use CetechDeliveryEngine\Bootstrap\BootOptions;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Versioning\SchemaVersion;
use PHPUnit\Framework\TestCase;

final class BootOptionsTest extends TestCase {

	public function test_every_switch_is_read_together_under_its_own_saved_name(): void {
		$names = BootOptions::names();

		foreach ( array_keys( ( new FeatureFlags() )->defaults() ) as $flag ) {
			self::assertContains( 'cetech_de_' . $flag, $names );
		}
		self::assertContains( SchemaVersion::OPTION_NAME, $names );
		self::assertSame( $names, array_values( array_unique( $names ) ) );
	}

	public function test_the_options_are_loaded_before_anything_reads_one(): void {
		$boot = (string) file_get_contents( dirname( __DIR__, 3 ) . '/src/Bootstrap/Plugin.php' );
		$boot = substr( $boot, (int) strpos( $boot, 'public function boot(): void' ) );

		self::assertLessThan( strpos( $boot, '$this->register_services();' ), strpos( $boot, 'BootOptions::prime();' ) );
		self::assertLessThan( strpos( $boot, '$migration_runner->run();' ), strpos( $boot, 'BootOptions::prime();' ) );
	}
}
