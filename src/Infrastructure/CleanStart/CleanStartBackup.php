<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CleanStart;

/**
 * The copy of everything a clean start removes: one JSON object per line, gzip where PHP has it, encrypted.
 *
 * First line `header`, then `row` lines ({"t": dataset, "row": {...}}), last line `footer` with the row
 * count of each dataset. A value that is not UTF-8 is written as {"b64": "..."}. The file may hold
 * customers' order details and lies in the uploads folder, where a web server may hand out any file by
 * its address. So it is encrypted with a key of its own, which is only in the receipt in the database.
 */
final class CleanStartBackup {

	/** After this many days the file is deleted, whether or not anyone downloaded it. */
	public const KEEP_DAYS = 30;

	private const NAME = '/\Aclean-start-(\d{8}T\d{6}Z)-[a-f0-9]{32}\.ndjson(\.gz)?\.enc\z/D';

	private const CHUNK = 65536;

	public function __construct( private string $directory ) {
	}

	/** Creates the folder and its guards. False when it cannot be written to. */
	public function ready(): bool {
		if ( '' === $this->directory || ( ! is_dir( $this->directory ) && ! @mkdir( $this->directory, 0750, true ) && ! is_dir( $this->directory ) ) || ! is_writable( $this->directory ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}
		foreach ( [
			'index.html' => '',
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		] as $name => $content ) {
			if ( ! is_file( $this->directory . '/' . $name ) && false === file_put_contents( $this->directory . '/' . $name, $content ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Write the file, then read it back in full and compare.
	 *
	 * Size and checksum are those of the file an administrator downloads, so without the encryption.
	 *
	 * @param array<string, mixed>                         $header
	 * @param iterable<string, iterable<array<string, mixed>>> $datasets
	 * @return array{file: string, key: string, bytes: int, sha256: string, rows: array<string, int>}
	 */
	public function write( array $header, iterable $datasets ): array {
		if ( ! $this->ready() ) {
			throw new \RuntimeException( 'The backup folder is not writable.' );
		}
		$gzip = function_exists( 'deflate_init' ) ? deflate_init( ZLIB_ENCODING_GZIP ) : false;
		$name = 'clean-start-' . gmdate( 'Ymd\THis\Z' ) . '-' . bin2hex( random_bytes( 16 ) ) . '.ndjson' . ( false === $gzip ? '' : '.gz' ) . '.enc';
		$path = $this->directory . '/' . $name;
		$key  = sodium_crypto_secretstream_xchacha20poly1305_keygen();
		$rows = [];
		$text = hash_init( 'sha256' );
		$file = hash_init( 'sha256' );
		$size = 0;
		$wait = '';
		$out  = fopen( $path, 'xb' );
		if ( false === $out ) {
			throw new \RuntimeException( 'The backup file could not be created.' );
		}
		[ $state, $start ] = sodium_crypto_secretstream_xchacha20poly1305_init_push( $key );

		$write = static function ( string $bytes ) use ( $out ): void {
			if ( strlen( $bytes ) !== fwrite( $out, $bytes ) ) {
				throw new \RuntimeException( 'The backup file could not be written in full.' );
			}
		};
		$put   = static function ( ?array $line ) use ( $write, $gzip, $text, $file, &$state, &$size, &$wait ): void {
			$last  = null === $line;
			$bytes = $last ? '' : json_encode( $line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
			hash_update( $text, $bytes );
			$bytes = false === $gzip ? $bytes : (string) deflate_add( $gzip, $bytes, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH );
			hash_update( $file, $bytes );
			$size += strlen( $bytes );
			$wait .= $bytes;
			while ( strlen( $wait ) > self::CHUNK ) {
				$write( sodium_crypto_secretstream_xchacha20poly1305_push( $state, substr( $wait, 0, self::CHUNK ) ) );
				$wait = substr( $wait, self::CHUNK );
			}
			if ( $last ) {
				$write( sodium_crypto_secretstream_xchacha20poly1305_push( $state, $wait, '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL ) );
			}
		};
		try {
			try {
				@chmod( $path, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$write( $start );
				$put( [ 'type' => 'header', 'format' => 1 ] + $header );
				foreach ( $datasets as $dataset => $records ) {
					$rows[ $dataset ] = 0;
					foreach ( $records as $record ) {
						$put( [ 't' => $dataset, 'row' => array_map( self::portable( ... ), $record ) ] );
						++$rows[ $dataset ];
					}
				}
				$put( [ 'type' => 'footer', 'rows' => $rows ] );
				$put( null );
			} finally {
				$closed = fclose( $out );
			}
			$key = base64_encode( $key );
			if ( ! $closed || $this->read_back( $name, $key ) !== [ hash_final( $text ), $rows ] ) {
				throw new \RuntimeException( 'The backup file does not match the data.' );
			}
		} catch ( \Throwable $error ) {
			$this->delete( $name );
			throw $error;
		}

		return [ 'file' => $name, 'key' => $key, 'bytes' => $size, 'sha256' => hash_final( $file ), 'rows' => $rows ];
	}

	/**
	 * Every line of a backup file, for checks and for putting data back by hand.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function lines( string $name, string $key ): \Generator {
		foreach ( $this->text_lines( $name, $key ) as $text ) {
			$line = json_decode( $text, true, 16, JSON_THROW_ON_ERROR );
			if ( isset( $line['row'] ) ) {
				$line['row'] = array_map( static fn ( mixed $value ): mixed => is_array( $value ) ? base64_decode( (string) $value['b64'], true ) : $value, $line['row'] );
			}
			yield $line;
		}
	}

	/**
	 * The file without its encryption, piece by piece. Throws when the key is wrong or a byte was changed.
	 *
	 * @return \Generator<int, string>
	 */
	public function decrypted( string $name, string $key ): \Generator {
		$path = $this->path( $name );
		$raw  = base64_decode( $key, true );
		$in   = null === $path || false === $raw || SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES !== strlen( $raw ) ? false : fopen( $path, 'rb' );
		if ( false === $in ) {
			throw new \RuntimeException( 'The backup file could not be opened.' );
		}
		try {
			$start = (string) fread( $in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES );
			if ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES !== strlen( $start ) ) {
				throw new \RuntimeException( 'The backup file is damaged.' );
			}
			$state = sodium_crypto_secretstream_xchacha20poly1305_init_pull( $start, $raw );
			do {
				$sealed = (string) stream_get_contents( $in, self::CHUNK + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES );
				$opened = strlen( $sealed ) < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES ? false : sodium_crypto_secretstream_xchacha20poly1305_pull( $state, $sealed );
				if ( false === $opened ) {
					throw new \RuntimeException( 'The backup file is damaged.' );
				}
				yield $opened[0];
			} while ( SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL !== $opened[1] );
		} finally {
			fclose( $in );
		}
	}

	/** When the file is deleted by itself. */
	public static function deleted_after( string $name ): int {
		$made = 1 === preg_match( self::NAME, $name, $found ) ? \DateTimeImmutable::createFromFormat( 'Ymd\THis\Z', $found[1], new \DateTimeZone( 'UTC' ) ) : false;

		return false === $made ? 0 : $made->getTimestamp() + self::KEEP_DAYS * 86400;
	}

	/** @return list<string> Backup files that are past their time. */
	public function expired(): array {
		return array_values( array_filter( $this->names(), static fn ( string $name ): bool => self::deleted_after( $name ) <= time() ) );
	}

	/** The full path of an existing backup file, or null. Only names this class makes are accepted. */
	public function path( string $name ): ?string {
		$path = $this->directory . '/' . $name;

		return 1 === preg_match( self::NAME, $name ) && is_file( $path ) ? $path : null;
	}

	public function delete( string $name ): bool {
		$path = $this->path( $name );

		return null !== $path && unlink( $path );
	}

	/**
	 * Files left behind by a run that was cut off. They belong to no receipt, and nothing was removed.
	 *
	 * @param list<string> $keep
	 */
	public function delete_others( array $keep ): void {
		foreach ( array_diff( $this->names(), $keep ) as $name ) {
			$this->delete( $name );
		}
	}

	/** @return list<string> */
	private function names(): array {
		$found = is_dir( $this->directory ) ? scandir( $this->directory ) : false;

		return array_values( array_filter( false === $found ? [] : $found, fn ( string $name ): bool => null !== $this->path( $name ) ) );
	}

	/** @return array{0: string, 1: array<string, int>} */
	private function read_back( string $name, string $key ): array {
		$hash = hash_init( 'sha256' );
		$rows = [];
		$last = [];
		foreach ( $this->text_lines( $name, $key ) as $text ) {
			hash_update( $hash, $text );
			$last = json_decode( $text, true, 16, JSON_THROW_ON_ERROR );
			if ( isset( $last['t'] ) ) {
				$rows[ $last['t'] ] = ( $rows[ $last['t'] ] ?? 0 ) + 1;
			}
		}
		$footer = 'footer' === ( $last['type'] ?? '' ) ? $last['rows'] : [];

		return [ hash_final( $hash ), array_filter( $footer ) === $rows ? $footer : [] ];
	}

	/** @return \Generator<int, string> */
	private function text_lines( string $name, string $key ): \Generator {
		$gzip = str_contains( $name, '.gz.' ) ? inflate_init( ZLIB_ENCODING_GZIP ) : null;
		$rest = '';
		foreach ( $this->decrypted( $name, $key ) as $bytes ) {
			$text = null === $gzip ? $bytes : inflate_add( $gzip, $bytes );
			if ( false === $text ) {
				throw new \RuntimeException( 'The backup file could not be unpacked.' );
			}
			$lines = explode( "\n", $rest . $text );
			$rest  = array_pop( $lines );
			foreach ( $lines as $line ) {
				yield $line . "\n";
			}
		}
		if ( '' !== $rest ) {
			throw new \RuntimeException( 'The backup file stops halfway.' );
		}
	}

	private static function portable( mixed $value ): mixed {
		return is_string( $value ) && 1 !== preg_match( '//u', $value ) ? [ 'b64' => base64_encode( $value ) ] : $value;
	}
}
