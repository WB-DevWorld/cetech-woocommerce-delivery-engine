<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Translation;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * WordPress loads translations at init. A text asked for earlier stays English, and each page logs a notice.
 */
final class EarlyTextsTest extends TestCase {

	#[TestWith( [ true, 'cetech-de-activated' ] )]
	#[TestWith( [ false, 'cetech-de-woocommerce-missing' ] )]
	public function test_starting_the_plugin_asks_for_no_translation( bool $woocommerce, string $notice ): void {
		$environment = getenv();
		unset( $environment['CETECH_DE_DISABLE_WC_STUB'] );
		if ( ! $woocommerce ) {
			$environment['CETECH_DE_DISABLE_WC_STUB'] = '1';
		}
		$process = proc_open(
			[ PHP_BINARY, dirname( __DIR__, 2 ) . '/Integration/fixtures/boot-early-texts.php' ],
			[ 1 => [ 'pipe', 'w' ], 2 => [ 'file', 'Windows' === PHP_OS_FAMILY ? 'NUL' : '/dev/null', 'w' ] ],
			$pipes,
			null,
			$environment
		);
		self::assertIsResource( $process );
		$output = (string) stream_get_contents( $pipes[1] );
		self::assertSame( 0, proc_close( $process ), $output );
		$result = json_decode( $output, true, 8, JSON_THROW_ON_ERROR );

		self::assertSame( $woocommerce, $result['woocommerce'] );
		self::assertSame( [], $result['early_texts'] );
		self::assertNotEmpty( $result['notices'][ $notice ] ?? '' );
	}
}
