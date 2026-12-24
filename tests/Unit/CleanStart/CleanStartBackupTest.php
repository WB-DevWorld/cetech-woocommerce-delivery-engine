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
		self::assertSame( $rows, array_column( array_filter( iterator_to_array( $backup->lines( $made['file'], $made['key'] ) ), static fn ( array $line ): bool => 'shipments' === ( $line['t'] ?? '' ) ), 'row' ) );
		self::assertStringContainsString( 'denied', (string) file_get_contents( $this->folder . '/.htaccess' ) );
		self::assertFileExists( $this->folder . '/index.html' );
	}

	public function test_the_file_on_disk_says_nothing_and_only_its_own_key_opens_it(): void {
		$backup = new CleanStartBackup( $this->folder );
		$rows   = [];
		for ( $i = 0; $i < 3000; $i++ ) {
			$rows[] = [ 'id' => $i, 'address' => 'Example Road ' . bin2hex( random_bytes( 60 ) ) ];
		}
		$made = $backup->write( [ 'run_id' => 'r1' ], [ 'shipments' => $rows ] );
		$path = (string) $backup->path( $made['file'] );
		$raw  = (string) file_get_contents( $path );
		self::assertGreaterThan( 3 * 65536, strlen( $raw ), 'It must take several pieces, or this proves too little.' );
		self::assertFalse( @gzdecode( $raw ) );
		self::assertStringNotContainsString( base64_decode( $made['key'], true ), $raw );
		$plain = implode( '', iterator_to_array( $backup->decrypted( $made['file'], $made['key'] ), false ) );
		self::assertSame( [ $made['bytes'], $made['sha256'] ], [ strlen( $plain ), hash( 'sha256', $plain ) ] );
		self::assertStringContainsString( 'Example Road', (string) gzdecode( $plain ) );

		$changed        = $raw;
		$changed[70000] = $changed[70000] ^ "\x01";
		foreach ( [
			'another key'   => [ $raw, base64_encode( random_bytes( 32 ) ) ],
			'no key'        => [ $raw, '' ],
			'a changed byte' => [ $changed, $made['key'] ],
			'cut off'       => [ substr( $raw, 0, 24 + 65536 + 17 ), $made['key'] ],
			'empty'         => [ '', $made['key'] ],
		] as $case => [ $content, $key ] ) {
			file_put_contents( $path, $content );
			try {
				iterator_to_array( $backup->decrypted( $made['file'], $key ), false );
				self::fail( $case . ' was accepted.' );
			} catch ( \RuntimeException $refused ) {
				self::assertStringStartsWith( 'The backup file', $refused->getMessage(), $case );
			}
		}
	}

	public function test_a_file_is_past_its_time_after_thirty_days(): void {
		$backup = new CleanStartBackup( $this->folder );
		self::assertSame( [], $backup->expired(), 'No folder yet.' );
		$new = $backup->write( [], [] )['file'];
		$old = 'clean-start-' . gmdate( 'Ymd\THis\Z', time() - 30 * 86400 ) . '-' . str_repeat( 'a', 32 ) . '.ndjson.gz.enc';
		$not = 'clean-start-' . gmdate( 'Ymd\THis\Z', time() - 30 * 86400 + 60 ) . '-' . str_repeat( 'b', 32 ) . '.ndjson.gz.enc';
		foreach ( [ $old, $not, 'other-20200101T000000Z.txt' ] as $name ) {
			file_put_contents( $this->folder . '/' . $name, 'x' );
		}
		self::assertSame( [ $old ], $backup->expired() );
		self::assertGreaterThan( time() + 29 * 86400, CleanStartBackup::deleted_after( $new ) );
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
