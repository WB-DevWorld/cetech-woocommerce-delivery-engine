<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api;

/**
 * Static inspection of the plugin's own source for REST route registrations (health check).
 *
 * The plugin's REST API lives in `src/Presentation/Rest/` and is registered only behind its
 * switch. Any other registration under `src/` is unexpected and is reported. A file counts only
 * when it really calls the function (or names it as a callable string); text that merely mentions
 * the name, such as a diagnostic message, does not count, so the health checker no longer finds
 * itself.
 */
final class RestRouteSourceScan {

	/** The plugin's own REST layer, relative to `src/`. */
	public const OWN_DIRECTORY = 'Presentation/Rest';

	public function __construct( private readonly string $src_path ) {
	}

	/**
	 * @return list<string> `src/`-relative paths (forward slashes, sorted) outside the own REST layer.
	 */
	public function foreign_route_files(): array {
		return array_values( array_filter( $this->route_files(), static fn ( string $path ): bool => ! self::is_own( $path ) ) );
	}

	/**
	 * @return list<string> `src/`-relative paths (forward slashes, sorted) inside the own REST layer.
	 */
	public function own_route_files(): array {
		return array_values( array_filter( $this->route_files(), static fn ( string $path ): bool => self::is_own( $path ) ) );
	}

	public static function registers_routes( string $php_source ): bool {
		$name = self::function_name();
		if ( false === stripos( $php_source, $name ) ) {
			return false;
		}
		$tokens = token_get_all( $php_source );
		$count  = count( $tokens );
		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( ! is_array( $token ) ) {
				continue;
			}
			if ( T_CONSTANT_ENCAPSED_STRING === $token[0] && strtolower( substr( $token[1], 1, -1 ) ) === $name ) {
				return true; // A callable string, for example in call_user_func().
			}
			if ( ! in_array( $token[0], [ T_STRING, T_NAME_FULLY_QUALIFIED ], true ) || ltrim( strtolower( $token[1] ), '\\' ) !== $name ) {
				continue;
			}
			$previous = self::neighbour( $tokens, $i, -1 );
			if ( is_array( $previous ) && in_array( $previous[0], [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ], true ) ) {
				continue; // A method or a declaration of the same name, not the WordPress function.
			}
			if ( '(' === self::neighbour( $tokens, $i, 1 ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>
	 */
	private function route_files(): array {
		$root = rtrim( str_replace( '\\', '/', $this->src_path ), '/' );
		if ( ! is_dir( $root ) ) {
			return [];
		}
		$found    = [];
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() ) {
				continue;
			}
			$contents = file_get_contents( $file->getPathname() );
			if ( false !== $contents && self::registers_routes( $contents ) ) {
				$found[] = ltrim( substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) ), '/' );
			}
		}
		sort( $found );

		return $found;
	}

	private static function is_own( string $relative ): bool {
		return str_starts_with( $relative, self::OWN_DIRECTORY . '/' );
	}

	/** Built from parts so this file is not itself a match for a plain text search. */
	private static function function_name(): string {
		return 'register_' . 'rest_route';
	}

	/**
	 * @param list<mixed> $tokens
	 */
	private static function neighbour( array $tokens, int $index, int $step ): mixed {
		for ( $i = $index + $step; isset( $tokens[ $i ] ); $i += $step ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ) ) {
				continue;
			}

			return $token;
		}

		return null;
	}
}
