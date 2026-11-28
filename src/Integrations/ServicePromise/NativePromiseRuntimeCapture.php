<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Integrations\ServicePromise;

use CetechDeliveryEngine\Application\ServicePromise\Calculation\PromiseRuntimeIdentity;

/**
 * Host capture of the promise runtime identity (PromiseRuntimeIdentity format 2).
 *
 * Computed once per PHP process and then served from a static memo, so a product page that asks
 * several times pays for one capture. The facts are shared by PHP-FPM and the CLI on one host, so
 * a promise captured at checkout stays usable by a later cron or CLI process.
 *
 * It never refuses: a host without `/proc` (Windows), or one whose `open_basedir` hides
 * `/usr/share/zoneinfo`, gets the weaker transition fingerprint instead.
 */
final class NativePromiseRuntimeCapture {

	/** Debian and IANA installs name the release here; the first readable one wins. */
	private const RELEASE_FILES = [ '/usr/share/zoneinfo/tzdata.zi', '/usr/share/zoneinfo/+VERSION' ];

	private static ?array $process = null;
	private ?\Closure $reader;
	private ?array $memo = null;

	/**
	 * @param (callable(): array{timezone_version: string, system_release: ?string, transitions: ?string})|null $reader
	 *        Only for tests; the default reads this host once per process.
	 */
	public function __construct( ?callable $reader = null ) {
		$this->reader = null === $reader ? null : \Closure::fromCallable( $reader );
	}

	/** @return array{timezone_data_version: string, runtime_id: string, digest: string} */
	public function capture(): array {
		if ( null === $this->reader ) {
			return self::$process ??= PromiseRuntimeIdentity::derive( self::native_facts() );
		}

		return $this->memo ??= PromiseRuntimeIdentity::derive( ( $this->reader )() );
	}

	/** @return array{timezone_version: string, system_release: ?string, transitions: ?string} */
	public static function native_facts(): array {
		$version = timezone_version_get();
		$release = null;
		$transitions = null;
		// Debian's `0.system` date extension reads the host database, whose release the version
		// string does not name. Bundled timelib data is named by the version string itself.
		if ( '0.system' === $version ) {
			$release = self::system_release();
			if ( null === $release ) { $transitions = PromiseRuntimeIdentity::transition_digest(); }
		}

		return [ 'timezone_version' => $version, 'system_release' => $release, 'transitions' => $transitions ];
	}

	/**
	 * Reads one short line, never a whole database. Unreadable files (missing, or outside
	 * `open_basedir`) give null rather than a warning.
	 *
	 * @param list<string>|null $files Only for tests.
	 */
	public static function system_release( ?array $files = null ): ?string {
		foreach ( $files ?? self::RELEASE_FILES as $file ) {
			$line = self::first_line( $file );
			if ( null === $line ) { continue; }
			if ( 1 === preg_match( '/\A(?:#\s*version\s+)?([0-9]{4}[a-z]{1,2})\s*\z/D', $line, $match ) ) { return $match[1]; }
		}

		return null;
	}

	private static function first_line( string $file ): ?string {
		$line = false;
		set_error_handler( static fn(): bool => true );
		try {
			if ( ! is_file( $file ) || ! is_readable( $file ) ) { return null; }
			$handle = fopen( $file, 'rb' );
			if ( false === $handle ) { return null; }
			try { $line = fgets( $handle, 128 ); } finally { fclose( $handle ); }
		} finally {
			restore_error_handler();
		}

		return false === $line ? null : rtrim( $line, "\r\n" );
	}
}
