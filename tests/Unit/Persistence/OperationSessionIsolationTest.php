<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Persistence;

use CetechDeliveryEngine\Infrastructure\Persistence\OperationSessionIsolation;
use PHPUnit\Framework\TestCase;

/** MySQL 8 removed `tx_isolation`; reading it there refused every guarded checkout write. */
final class OperationSessionIsolationTest extends TestCase {

	/** @return iterable<string, array{string, string}> */
	public static function versions(): iterable {
		yield 'MySQL 8.4' => [ '8.4.3', 'transaction_isolation' ];
		yield 'MySQL 8.0' => [ '8.0.40-0ubuntu0.24.04.1', 'transaction_isolation' ];
		yield 'MySQL 9' => [ '9.1.0', 'transaction_isolation' ];
		yield 'MySQL 5.7' => [ '5.7.44-log', 'tx_isolation' ];
		yield 'MariaDB 11.8' => [ '11.8.2-MariaDB-ubu2404', 'tx_isolation' ];
		yield 'MariaDB 10.6' => [ '10.6.20-MariaDB-log', 'tx_isolation' ];
		yield 'MariaDB with the 5.5.5 prefix' => [ '5.5.5-10.11.6-MariaDB', 'tx_isolation' ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'versions' )]
	public function test_the_isolation_variable_matches_the_server( string $version, string $expected ): void {
		self::assertSame( $expected, OperationSessionIsolation::isolation_variable( $version ) );
	}

	public function test_the_stores_no_longer_read_tx_isolation_directly(): void {
		$root = dirname( __DIR__, 3 );
		foreach ( [ 'EmergencyControlStore.php', 'WpdbPromiseHandoffSources.php' ] as $file ) {
			$source = (string) file_get_contents( $root . '/src/Infrastructure/Persistence/' . $file );
			self::assertStringNotContainsString( '@@SESSION.tx_isolation', $source, $file );
			self::assertStringContainsString( 'OperationSessionIsolation::read(', $source, $file );
		}
	}
}
