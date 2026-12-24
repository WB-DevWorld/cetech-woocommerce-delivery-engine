<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CleanStart;

/**
 * The copy of everything a clean start removes: one JSON object per line, gzip where PHP has it.
 *
 * First line `header`, then `row` lines ({"t": dataset, "row": {...}}), last line `footer` with the row
 * count of each dataset. A value that is not UTF-8 is written as {"b64": "..."}. The file may hold
 * customers' order details, so its name cannot be guessed and the folder refuses web visitors.
 */
final class CleanStartBackup {

	private const NAME = '/\Aclean-start-\d{8}T\d{6}Z-[a-f0-9]{32}\.ndjson(\.gz)?\z/D';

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
	 * @param array<string, mixed>                         $header
	 * @param iterable<string, iterable<array<string, mixed>>> $datasets
	 * @return array{file: string, bytes: int, sha256: string, rows: array<string, int>}
	 */
	public function write( array $header, iterable $datasets ): array {
		if ( ! $this->ready() ) {
			throw new \RuntimeException( 'The backup folder is not writable.' );
		}
		$gzip = function_exists( 'gzopen' );
		$name = 'clean-start-' . gmdate( 'Ymd\THis\Z' ) . '-' . bin2hex( random_bytes( 16 ) ) . '.ndjson' . ( $gzip ? '.gz' : '' );
		$path = $this->directory . '/' . $name;
		$rows = [];
		$hash = hash_init( 'sha256' );
		$out  = $gzip ? gzopen( $path, 'wb6' ) : fopen( $path, 'wb' );
		if ( false === $out ) {
			throw new \RuntimeException( 'The backup file could not be created.' );
		}
		$put = static function ( array $line ) use ( $out, $hash, $gzip ): void {
			$text = json_encode( $line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
			hash_update( $hash, $text );
			if ( strlen( $text ) !== ( $gzip ? gzwrite( $out, $text ) : fwrite( $out, $text ) ) ) {
				throw new \RuntimeException( 'The backup file could not be written in full.' );
			}
		};
		try {
			try {
				@chmod( $path, 0640 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$put( [ 'type' => 'header', 'format' => 1 ] + $header );
				foreach ( $datasets as $dataset => $records ) {
					$rows[ $dataset ] = 0;
					foreach ( $records as $record ) {
						$put( [ 't' => $dataset, 'row' => array_map( self::portable( ... ), $record ) ] );
						++$rows[ $dataset ];
					}
				}
				$put( [ 'type' => 'footer', 'rows' => $rows ] );
			} finally {
				$closed = $gzip ? gzclose( $out ) : fclose( $out );
			}
			if ( ! $closed || $this->read_back( $path ) !== [ hash_final( $hash ), $rows ] ) {
				throw new \RuntimeException( 'The backup file does not match the data.' );
			}
		} catch ( \Throwable $error ) {
			$this->delete( $name );
			throw $error;
		}

		return [ 'file' => $name, 'bytes' => (int) filesize( $path ), 'sha256' => (string) hash_file( 'sha256', $path ), 'rows' => $rows ];
	}

	/**
	 * Every line of a backup file, for checks and for putting data back by hand.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function lines( string $name ): \Generator {
		$path = $this->path( $name );
		if ( null === $path ) {
			throw new \RuntimeException( 'The backup file is not there.' );
		}
		foreach ( self::text_lines( $path ) as $text ) {
			$line = json_decode( $text, true, 16, JSON_THROW_ON_ERROR );
			if ( isset( $line['row'] ) ) {
				$line['row'] = array_map( static fn ( mixed $value ): mixed => is_array( $value ) ? base64_decode( (string) $value['b64'], true ) : $value, $line['row'] );
			}
			yield $line;
		}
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
		foreach ( is_dir( $this->directory ) ? (array) scandir( $this->directory ) : [] as $name ) {
			if ( ! in_array( $name, $keep, true ) ) {
				$this->delete( (string) $name );
			}
		}
	}

	/** @return array{0: string, 1: array<string, int>} */
	private function read_back( string $path ): array {
		$hash = hash_init( 'sha256' );
		$rows = [];
		$last = [];
		foreach ( self::text_lines( $path ) as $text ) {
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
	private static function text_lines( string $path ): \Generator {
		$gzip = str_ends_with( $path, '.gz' );
		$in   = $gzip ? gzopen( $path, 'rb' ) : fopen( $path, 'rb' );
		if ( false === $in ) {
			throw new \RuntimeException( 'The backup file could not be read.' );
		}
		try {
			while ( false !== ( $text = $gzip ? gzgets( $in ) : fgets( $in ) ) ) {
				yield $text;
			}
		} finally {
			$gzip ? gzclose( $in ) : fclose( $in );
		}
	}

	private static function portable( mixed $value ): mixed {
		return is_string( $value ) && 1 !== preg_match( '//u', $value ) ? [ 'b64' => base64_encode( $value ) ] : $value;
	}
}
