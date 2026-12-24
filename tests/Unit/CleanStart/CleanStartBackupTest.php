<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CleanStart;

use CetechDeliveryEngine\Infrastructure\CleanStart\CleanStartBackup;
use PHPUnit\Framework\TestCase;

final class CleanStartBackupTest extends TestCase {

	private string $folder;

	protected function setUp(): void {
		parent::setUp();
		$this->folder = sys_get_temp_dir() . '/cetech-de-backup-' . bin2hex( random_bytes( 6 ) );
	}

	protected function tearDown(): void {
		foreach ( is_dir( $this->folder ) ? (array) scandir( $this->folder ) : [] as $name ) {
			if ( ! in_array( $name, [ '.', '..' ], true ) ) {
				unlink( $this->folder . '/' . $name );
			}
		}
		@rmdir( $this->folder );
		parent::tearDown();
	}

	public function test_what_is_written_is_read_back_exactly(): void {
		$rows   = [ [ 'id' => '1', 'text' => "line\nbreak “quoted” 🎁", 'empty' => '', 'none' => null ], [ 'id' => '2', 'text' => "\xff\x00\xfe", 'empty' => '', 'none' => null ] ];
		$backup = new CleanStartBackup( $this->folder );
		$made   = $backup->write( [ 'run_id' => 'r1' ], [ 'shipments' => $rows, 'suppliers' => [] ] );

		self::assertSame( [ 'shipments' => 2, 'suppliers' => 0 ], $made['rows'] );
		self::assertSame( $rows, array_column( array_filter( iterator_to_array( $backup->lines( $made['file'] ) ), static fn ( array $line ): bool => 'shipments' === ( $line['t'] ?? '' ) ), 'row' ) );
		self::assertStringContainsString( 'denied', (string) file_get_contents( $this->folder . '/.htaccess' ) );
		self::assertFileExists( $this->folder . '/index.html' );
	}

	public function test_nothing_is_left_when_the_data_cannot_be_read_to_the_end(): void {
		$broken = ( static function (): \Generator {
			yield [ 'id' => '1' ];
			throw new \RuntimeException( 'the database stopped' );
		} )();
		try {
			( new CleanStartBackup( $this->folder ) )->write( [], [ 'shipments' => $broken ] );
			self::fail( 'A half backup was accepted.' );
		} catch ( \RuntimeException $error ) {
			self::assertSame( 'the database stopped', $error->getMessage() );
		}
		self::assertSame( [], glob( $this->folder . '/*.ndjson*' ) );
	}

	public function test_only_its_own_files_can_be_named(): void {
		$backup = new CleanStartBackup( $this->folder );
		$made   = $backup->write( [], [] );
		foreach ( [ '', '.htaccess', '../' . basename( $this->folder ) . '/' . $made['file'], $made['file'] . "\n", 'index.html' ] as $name ) {
			self::assertNull( $backup->path( $name ), $name );
			self::assertFalse( $backup->delete( $name ), $name );
		}
		$other = $backup->write( [], [] );
		$backup->delete_others( [ $made['file'] ] );
		self::assertNotNull( $backup->path( $made['file'] ) );
		self::assertNull( $backup->path( $other['file'] ) );
		self::assertFileExists( $this->folder . '/.htaccess' );
	}

	public function test_a_folder_that_cannot_be_made_is_reported(): void {
		file_put_contents( $this->folder, 'a file is in the way' );
		self::assertFalse( ( new CleanStartBackup( $this->folder . '/x' ) )->ready() );
		self::assertFalse( ( new CleanStartBackup( '' ) )->ready() );
		unlink( $this->folder );
	}
}
