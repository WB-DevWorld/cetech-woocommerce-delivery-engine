<?php
/**
 * Plugin Name: CETECH time split (temporary)
 * Description: Says where the time of one request goes: each plugin, the theme, WordPress. Remove after measuring.
 *
 * Does nothing at all unless a request carries the secret key and the end time is not over. It changes no page, no
 * setting and no database row. For a measured request it writes one line into the file named below: hook names, file folder
 * names, counts and times. No address, customer, price, cookie or database question is written.
 */
( static function (): void {
	$set = [ 'key' => 'FILL-KEY', 'until' => 0, 'out' => 'FILL-OUT' ]; // speed.sh fills these in: secret key, end time, file for the results.
	if ( time() > (int) $set['until'] || strlen( (string) $set['key'] ) < 20 || ! hash_equals( (string) $set['key'], (string) ( $_SERVER['HTTP_X_CETECH_SPLIT'] ?? '' ) ) ) {
		return;
	}
	defined( 'SAVEQUERIES' ) || define( 'SAVEQUERIES', true );

	final class Cetech_Time_Split {
		public static array $self = []; // part => seconds of its own callbacks, without what they call elsewhere through hooks
		public static array $spots = []; // part|hook|callback => [ self, total, calls ]
		public static array $db = []; // part => [ questions, seconds ]
		public static array $web = []; // part => [ calls, seconds ]
		public static array $load = []; // plugin => seconds to load its file
		public static array $marks = [];
		public static array $counts = [];
		public static array $stack = [];
		private static array $files = [];
		private static float $last;
		private static float $web_began = 0.0;
		private const COUNTED = [ 'woocommerce_before_calculate_totals', 'woocommerce_package_rates', 'woocommerce_cart_shipping_packages', 'woocommerce_cart_loaded_from_session', 'gettext', 'http_api_debug' ];
		private const LEFT_ALONE = [ 'gettext' => 1, 'gettext_with_context' => 1, 'ngettext' => 1, 'all' => 1, 'query' => 1, 'log_query_custom_data' => 1 ];

		public static function start(): void {
			self::$last = microtime( true );
			self::mark( 'before plugins' );
			add_action( 'all', [ self::class, 'hook' ], PHP_INT_MIN );
			add_action( 'plugin_loaded', [ self::class, 'plugin' ], PHP_INT_MIN );
			add_filter( 'log_query_custom_data', [ self::class, 'question' ], PHP_INT_MIN, 3 );
			add_filter( 'pre_http_request', [ self::class, 'web_begin' ], PHP_INT_MAX );
			add_action( 'http_api_debug', [ self::class, 'web_end' ], PHP_INT_MIN );
			foreach ( [ 'plugins_loaded', 'init', 'wp_loaded', 'template_redirect', 'wp_footer' ] as $hook ) {
				add_action( $hook, static fn() => self::mark( "to $hook" ), PHP_INT_MIN );
			}
			register_shutdown_function( [ self::class, 'finish' ] );
		}
		public static function mark( string $name ): void {
			self::$marks[ $name ] ??= microtime( true ) - (float) $_SERVER['REQUEST_TIME_FLOAT'];
		}
		public static function plugin( $file ): void {
			$now = microtime( true );
			self::$load[ self::part_of( (string) $file ) ] = $now - self::$last;
			self::$last = microtime( true );
		}
		public static function question( $data, $sql, $seconds ) {
			$part = self::$stack ? self::$stack[ count( self::$stack ) - 1 ][0] : 'outside hooks';
			self::$db[ $part ][0] = ( self::$db[ $part ][0] ?? 0 ) + 1;
			self::$db[ $part ][1] = ( self::$db[ $part ][1] ?? 0 ) + $seconds;
			return $data;
		}
		public static function web_begin( $answer ) { self::$web_began = microtime( true ); return $answer; }
		public static function web_end(): void {
			$part = self::$stack ? self::$stack[ count( self::$stack ) - 1 ][0] : 'outside hooks';
			self::$web[ $part ][0] = ( self::$web[ $part ][0] ?? 0 ) + 1;
			self::$web[ $part ][1] = ( self::$web[ $part ][1] ?? 0 ) + microtime( true ) - self::$web_began;
		}
		/** Before each hook runs: put a watch around callbacks that don't have one yet. */
		public static function hook( $tag ): void {
			if ( in_array( $tag, self::COUNTED, true ) ) {
				self::$counts[ $tag ] = ( self::$counts[ $tag ] ?? 0 ) + 1;
			}
			$hook = $GLOBALS['wp_filter'][ $tag ] ?? null;
			if ( isset( self::LEFT_ALONE[ $tag ] ) || ! $hook instanceof WP_Hook ) {
				return;
			}
			foreach ( $hook->callbacks as $priority => $rows ) {
				foreach ( $rows as $id => $row ) {
					if ( $row['function'] instanceof Cetech_Time_Watch || ( is_array( $row['function'] ) && self::class === $row['function'][0] ) ) {
						continue;
					}
					$about = self::about( $row['function'] );
					if ( null !== $about ) {
						$hook->callbacks[ $priority ][ $id ]['function'] = new Cetech_Time_Watch( $row['function'], $about[0], $about[0] . '|' . $tag . '|' . $about[1] );
					}
				}
			}
		}
		/** @return array{0:string,1:string}|null Null: leave this callback as it is. */
		private static function about( $call ): ?array {
			try {
				if ( is_string( $call ) && str_contains( $call, '::' ) ) { $call = explode( '::', $call, 2 ); }
				if ( is_array( $call ) ) {
					if ( ! method_exists( $call[0], $call[1] ) ) { return null; }
					$is   = new ReflectionMethod( $call[0], $call[1] );
					$name = $is->class . '::' . $is->name;
				} elseif ( $call instanceof Closure || is_string( $call ) ) {
					$is   = new ReflectionFunction( $call );
					$name = $call instanceof Closure ? 'closure ' . basename( (string) $is->getFileName() ) . ':' . $is->getStartLine() : $call;
				} else {
					$is   = new ReflectionMethod( $call, '__invoke' );
					$name = $is->class;
				}
				foreach ( $is->getParameters() as $parameter ) {
					if ( $parameter->isPassedByReference() ) { return null; }
				}
				return [ self::part_of( (string) $is->getFileName() ), $name ];
			} catch ( Throwable ) {
				return null;
			}
		}
		public static function part_of( string $file ): string {
			return self::$files[ $file ] ??= (string) ( static function () use ( $file ): string {
				$path = str_replace( '\\', '/', $file );
				if ( 1 === preg_match( '~/(plugins|mu-plugins|themes)/([^/]+)~', $path, $is ) && ! str_contains( $path, '/wp-includes/' ) ) {
					return [ 'plugins' => 'plugin ', 'mu-plugins' => 'mu-plugin ', 'themes' => 'theme ' ][ $is[1] ] . $is[2];
				}
				return '' === $path || str_contains( $path, '/wp-includes/' ) || str_contains( $path, '/wp-admin/' ) ? 'WordPress' : 'other ' . basename( $path );
			} )();
		}
		public static function finish(): void {
			global $set_cetech_split_out;
			// An answer in the background ends inside a callback. Its watch never came back, so it is read here.
			while ( $open = array_pop( self::$stack ) ) {
				$took = ( hrtime( true ) - $open[2] ) / 1e9;
				$own  = max( 0.0, $took - $open[1] );
				self::$self[ $open[0] ] = ( self::$self[ $open[0] ] ?? 0.0 ) + $own;
				self::$spots[ $open[3] ] = [ ( self::$spots[ $open[3] ][0] ?? 0 ) + $own, ( self::$spots[ $open[3] ][1] ?? 0 ) + $took, ( self::$spots[ $open[3] ][2] ?? 0 ) + 1 ];
				if ( self::$stack ) { self::$stack[ count( self::$stack ) - 1 ][1] += $took; }
			}
			self::mark( 'end' );
			$round = static fn( float $s ): float => round( $s * 1000, 1 );
			uasort( self::$spots, static fn( $a, $b ) => $b[0] <=> $a[0] );
			$end   = self::$marks['end'];
			arsort( self::$self );
			$line = [
				'step'   => substr( preg_replace( '~[^a-z0-9 _-]~i', '', (string) ( $_SERVER['HTTP_X_CETECH_STEP'] ?? '' ) ), 0, 40 ),
				'ms'     => $round( $end ),
				'marks'  => array_map( $round, self::$marks ),
				'load'   => array_map( $round, self::$load ),
				'self'   => array_map( $round, self::$self ),
				'rest'   => $round( $end - array_sum( self::$self ) - array_sum( self::$load ) ), // page templates, WordPress itself, PHP start
				'db'     => array_map( static fn( $r ) => [ $r[0], $round( $r[1] ) ], self::$db ),
				'web'    => array_map( static fn( $r ) => [ $r[0], $round( $r[1] ) ], self::$web ),
				'counts' => self::$counts,
				'top'    => array_map( static fn( $r ) => [ $round( $r[0] ), $round( $r[1] ), $r[2] ], array_slice( self::$spots, 0, 40, true ) ),
				'mb'     => round( memory_get_peak_usage() / 1048576 ),
			];
			@file_put_contents( $set_cetech_split_out, json_encode( $line, JSON_UNESCAPED_SLASHES ) . "\n", FILE_APPEND | LOCK_EX );
		}
	}
	final class Cetech_Time_Watch {
		public function __construct( public $call, private string $part, private string $spot ) {}
		public function __invoke( ...$given ) {
			Cetech_Time_Split::$stack[] = [ $this->part, 0.0, $began = hrtime( true ), $this->spot ];
			try {
				return ( $this->call )( ...$given );
			} finally {
				$took  = ( hrtime( true ) - $began ) / 1e9;
				$inner = array_pop( Cetech_Time_Split::$stack )[1];
				$own   = max( 0.0, $took - $inner );
				$above = count( Cetech_Time_Split::$stack ) - 1;
				if ( $above >= 0 ) { Cetech_Time_Split::$stack[ $above ][1] += $took; }
				Cetech_Time_Split::$self[ $this->part ] = ( Cetech_Time_Split::$self[ $this->part ] ?? 0.0 ) + $own;
				$spot = Cetech_Time_Split::$spots[ $this->spot ] ?? [ 0.0, 0.0, 0 ];
				Cetech_Time_Split::$spots[ $this->spot ] = [ $spot[0] + $own, $spot[1] + $took, $spot[2] + 1 ];
			}
		}
	}
	$GLOBALS['set_cetech_split_out'] = (string) $set['out'];
	Cetech_Time_Split::start();
} )();
