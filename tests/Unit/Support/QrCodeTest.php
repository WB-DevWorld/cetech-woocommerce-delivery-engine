<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Support;

use CetechDeliveryEngine\Support\QrCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The fingerprints are of codes that the independent reader ZBar read back correctly on
 * 25 December 2026, so a change to the drawing fails here and must be read back again.
 */
final class QrCodeTest extends TestCase {

	/** @return iterable<string, array{int, int, string}> Length of the text, modules per side, fingerprint. */
	public static function codes(): iterable {
		yield 'version 1' => [ 14, 21, 'ae0363effa68dce2208ab6bc20f96920' ];
		yield 'version 2' => [ 26, 25, 'c197ad95ffdf12b631d708cb0252b743' ];
		yield 'version 3' => [ 42, 29, '26c8fa52813fe0aefd4ff6284684ffd8' ];
		yield 'version 4' => [ 62, 33, '24d0eb519219e4dad6eda5d3600def09' ];
		yield 'version 5' => [ 84, 37, 'ab37c71cb6f6ee1fd55fffcb6d4c930b' ];
		yield 'version 6' => [ 106, 41, '7679833de413d816e4f5e40cd18c0f1f' ];
		yield 'version 7' => [ 122, 45, 'f5c683d8691a13ff3b408e13ea55f234' ];
		yield 'version 8' => [ 152, 49, '5337f16222e80f124f46af5d45454c5a' ];
		yield 'version 9' => [ 180, 53, '682dcf18fb3b4bbebf8812ef073e3991' ];
		yield 'version 10' => [ 213, 57, 'fc1bf55ca9a84a105c0ef124df0554bf' ];
	}

	public static function text( int $length ): string {
		return substr( str_repeat( 'https://shop.example/wp-admin/admin.php?page=x&shipment=12345&', 5 ), 0, $length );
	}

	#[DataProvider( 'codes' )]
	public function test_codes_that_a_reader_has_read_stay_the_same( int $length, int $size, string $fingerprint ): void {
		$matrix = QrCode::matrix( self::text( $length ) );

		self::assertCount( $size, $matrix );
		self::assertSame( $fingerprint, md5( (string) json_encode( $matrix ) ) );
	}

	public function test_an_empty_or_too_long_text_gives_no_code(): void {
		self::assertSame( '', QrCode::svg( '' ) );
		self::assertSame( '', QrCode::svg( self::text( 214 ) ) );
	}
}
