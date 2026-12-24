<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CleanStart;

/** Reads the installed location files, so a clean start can show that none of them changed. */
final class LocationFiles {

	public function __construct( private string $directory ) {
	}

	/** @return array{files: int, bytes: int, sum: string} */
	public function fingerprint(): array {
		$files = [];
		$bytes = 0;
		foreach ( is_dir( $this->directory ) ? (array) scandir( $this->directory ) : [] as $name ) {
			$path = $this->directory . '/' . $name;
			if ( is_file( $path ) ) {
				$files[ $name ] = hash_file( 'sha256', $path );
				$bytes         += (int) filesize( $path );
			}
		}

		return [ 'files' => count( $files ), 'bytes' => $bytes, 'sum' => hash( 'sha256', serialize( $files ) ) ];
	}
}
