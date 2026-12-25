<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Support;

/**
 * Draws a QR code (ISO/IEC 18004) as SVG, on this server, so no outside service sees what is in it.
 *
 * Only what a short web address needs: byte mode, error correction level M, versions 1 to 10.
 */
final class QrCode {

	/** Error correction bytes per block, then the data bytes of each block, per version at level M. */
	private const BLOCKS = [
		1  => [ 10, [ 16 ] ],
		2  => [ 16, [ 28 ] ],
		3  => [ 26, [ 44 ] ],
		4  => [ 18, [ 32, 32 ] ],
		5  => [ 24, [ 43, 43 ] ],
		6  => [ 16, [ 27, 27, 27, 27 ] ],
		7  => [ 18, [ 31, 31, 31, 31 ] ],
		8  => [ 22, [ 38, 38, 39, 39 ] ],
		9  => [ 22, [ 36, 36, 36, 37, 37 ] ],
		10 => [ 26, [ 43, 43, 43, 43, 44 ] ],
	];

	private const ALIGNMENT = [
		1  => [],
		2  => [ 6, 18 ],
		3  => [ 6, 22 ],
		4  => [ 6, 26 ],
		5  => [ 6, 30 ],
		6  => [ 6, 34 ],
		7  => [ 6, 22, 38 ],
		8  => [ 6, 24, 42 ],
		9  => [ 6, 26, 46 ],
		10 => [ 6, 28, 50 ],
	];

	/** White modules around the code. Readers need four. */
	private const QUIET = 4;

	/** @var array<int, array<int, bool>> Row, column, dark. */
	private array $modules = [];

	/** @var array<int, array<int, bool>> Modules that hold patterns, not data. */
	private array $reserved = [];

	private function __construct( private readonly int $version ) {
	}

	/**
	 * @return string An SVG element, or an empty string when the text is empty or too long for a code this size.
	 */
	public static function svg( string $text ): string {
		$rows = self::matrix( $text );

		if ( [] === $rows ) {
			return '';
		}

		$path = '';
		foreach ( $rows as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $dark ) {
					$path .= 'M' . ( $x + self::QUIET ) . ' ' . ( $y + self::QUIET ) . 'h1v1h-1z';
				}
			}
		}
		$size = count( $rows ) + 2 * self::QUIET;

		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges" aria-hidden="true" focusable="false"><path fill="#fff" d="M0 0h' . $size . 'v' . $size . 'H0z"/><path fill="#000" d="' . $path . '"/></svg>';
	}

	/**
	 * @return array<int, array<int, bool>> Empty when the text does not fit.
	 */
	public static function matrix( string $text ): array {
		$length = strlen( $text );

		foreach ( self::BLOCKS as $version => [ , $blocks ] ) {
			if ( $length > 0 && 4 + self::count_bits( $version ) + 8 * $length <= 8 * array_sum( $blocks ) ) {
				return ( new self( $version ) )->build( $text );
			}
		}

		return [];
	}

	private static function count_bits( int $version ): int {
		return $version < 10 ? 8 : 16;
	}

	private function size(): int {
		return 17 + 4 * $this->version;
	}

	/**
	 * @return array<int, array<int, bool>>
	 */
	private function build( string $text ): array {
		$this->draw_patterns();
		$this->draw_data( $this->codewords( $text ) );

		$unmasked = $this->modules;
		$best     = [];
		$lowest   = PHP_INT_MAX;

		for ( $mask = 0; $mask < 8; ++$mask ) {
			$this->modules = $unmasked;
			$this->apply_mask( $mask );
			$this->draw_format( $mask );
			$penalty = $this->penalty();
			if ( $penalty < $lowest ) {
				$lowest = $penalty;
				$best   = $this->modules;
			}
		}

		return $best;
	}

	/**
	 * Data and error correction bytes, in the order in which they are drawn.
	 *
	 * @return list<int>
	 */
	private function codewords( string $text ): array {
		[ $ec_length, $blocks ] = self::BLOCKS[ $this->version ];
		$capacity               = array_sum( $blocks );
		$bits                   = '0100' . str_pad( decbin( strlen( $text ) ), self::count_bits( $this->version ), '0', STR_PAD_LEFT );

		foreach ( str_split( $text ) as $character ) {
			$bits .= str_pad( decbin( ord( $character ) ), 8, '0', STR_PAD_LEFT );
		}

		$bits  = substr( $bits . '0000', 0, 8 * $capacity );
		$bits  = str_pad( $bits, 8 * (int) ceil( strlen( $bits ) / 8 ), '0' );
		$bytes = array_map( static fn ( string $byte ): int => (int) bindec( $byte ), str_split( $bits, 8 ) );
		for ( $pad = 0xEC; count( $bytes ) < $capacity; $pad ^= 0xEC ^ 0x11 ) {
			$bytes[] = $pad;
		}

		$data       = [];
		$correction = [];
		$offset     = 0;
		foreach ( $blocks as $size ) {
			$block        = array_slice( $bytes, $offset, $size );
			$data[]       = $block;
			$correction[] = self::error_correction( $block, $ec_length );
			$offset      += $size;
		}

		return array_merge( self::interleave( $data ), self::interleave( $correction ) );
	}

	/**
	 * @param list<list<int>> $blocks
	 * @return list<int>
	 */
	private static function interleave( array $blocks ): array {
		$result = [];
		for ( $index = 0, $longest = max( array_map( 'count', $blocks ) ); $index < $longest; ++$index ) {
			foreach ( $blocks as $block ) {
				if ( isset( $block[ $index ] ) ) {
					$result[] = $block[ $index ];
				}
			}
		}

		return $result;
	}

	/**
	 * Reed-Solomon remainder over GF(256).
	 *
	 * @param list<int> $data
	 * @return list<int>
	 */
	private static function error_correction( array $data, int $length ): array {
		$generator = [ 1 ];
		$root      = 1;
		for ( $degree = 0; $degree < $length; ++$degree ) {
			$next = array_fill( 0, count( $generator ) + 1, 0 );
			foreach ( $generator as $index => $factor ) {
				$next[ $index ]     ^= $factor;
				$next[ $index + 1 ] ^= self::multiply( $factor, $root );
			}
			$generator = $next;
			$root      = self::multiply( $root, 2 );
		}

		$remainder = array_fill( 0, $length, 0 );
		foreach ( $data as $byte ) {
			$factor      = $byte ^ array_shift( $remainder );
			$remainder[] = 0;
			for ( $index = 0; $index < $length; ++$index ) {
				$remainder[ $index ] ^= self::multiply( $generator[ $index + 1 ], $factor );
			}
		}

		return array_values( $remainder );
	}

	private static function multiply( int $a, int $b ): int {
		$product = 0;
		for ( $bit = 7; $bit >= 0; --$bit ) {
			$product = ( $product << 1 ) ^ ( ( $product >> 7 ) * 0x11D );
			$product ^= ( ( $b >> $bit ) & 1 ) * $a;
		}

		return $product;
	}

	private function set( int $x, int $y, bool $dark ): void {
		$this->modules[ $y ][ $x ]  = $dark;
		$this->reserved[ $y ][ $x ] = true;
	}

	private function draw_patterns(): void {
		$size           = $this->size();
		$this->modules  = array_fill( 0, $size, array_fill( 0, $size, false ) );
		$this->reserved = $this->modules;

		for ( $index = 0; $index < $size; ++$index ) {
			$this->set( 6, $index, 0 === $index % 2 );
			$this->set( $index, 6, 0 === $index % 2 );
		}

		foreach ( [ [ 3, 3 ], [ $size - 4, 3 ], [ 3, $size - 4 ] ] as [ $center_x, $center_y ] ) {
			for ( $dy = -4; $dy <= 4; ++$dy ) {
				for ( $dx = -4; $dx <= 4; ++$dx ) {
					$x = $center_x + $dx;
					$y = $center_y + $dy;
					if ( $x >= 0 && $x < $size && $y >= 0 && $y < $size ) {
						$ring = max( abs( $dx ), abs( $dy ) );
						$this->set( $x, $y, 2 !== $ring && 4 !== $ring );
					}
				}
			}
		}

		$centers = self::ALIGNMENT[ $this->version ];
		$last    = count( $centers ) - 1;
		foreach ( $centers as $row => $center_y ) {
			foreach ( $centers as $column => $center_x ) {
				if ( ( 0 === $row && ( 0 === $column || $last === $column ) ) || ( $last === $row && 0 === $column ) ) {
					continue; // A finder pattern is there.
				}
				for ( $dy = -2; $dy <= 2; ++$dy ) {
					for ( $dx = -2; $dx <= 2; ++$dx ) {
						$this->set( $center_x + $dx, $center_y + $dy, 1 !== max( abs( $dx ), abs( $dy ) ) );
					}
				}
			}
		}

		$this->draw_format( 0 );
		$this->draw_version();
	}

	/** The mask number and the correction level (M is 00), written twice. */
	private function draw_format( int $mask ): void {
		$size      = $this->size();
		$remainder = $mask;
		for ( $step = 0; $step < 10; ++$step ) {
			$remainder = ( $remainder << 1 ) ^ ( ( $remainder >> 9 ) * 0x537 );
		}
		$bits = ( ( $mask << 10 ) | $remainder ) ^ 0x5412;
		$bit  = static fn ( int $index ): bool => 1 === ( ( $bits >> $index ) & 1 );

		for ( $index = 0; $index <= 5; ++$index ) {
			$this->set( 8, $index, $bit( $index ) );
		}
		$this->set( 8, 7, $bit( 6 ) );
		$this->set( 8, 8, $bit( 7 ) );
		$this->set( 7, 8, $bit( 8 ) );
		for ( $index = 9; $index < 15; ++$index ) {
			$this->set( 14 - $index, 8, $bit( $index ) );
		}

		for ( $index = 0; $index < 8; ++$index ) {
			$this->set( $size - 1 - $index, 8, $bit( $index ) );
		}
		for ( $index = 8; $index < 15; ++$index ) {
			$this->set( 8, $size - 15 + $index, $bit( $index ) );
		}
		$this->set( 8, $size - 8, true );
	}

	private function draw_version(): void {
		if ( $this->version < 7 ) {
			return;
		}

		$remainder = $this->version;
		for ( $step = 0; $step < 12; ++$step ) {
			$remainder = ( $remainder << 1 ) ^ ( ( $remainder >> 11 ) * 0x1F25 );
		}
		$bits = ( $this->version << 12 ) | $remainder;

		for ( $index = 0; $index < 18; ++$index ) {
			$dark = 1 === ( ( $bits >> $index ) & 1 );
			$far  = $this->size() - 11 + $index % 3;
			$near = intdiv( $index, 3 );
			$this->set( $far, $near, $dark );
			$this->set( $near, $far, $dark );
		}
	}

	/**
	 * Two columns at a time, from the right, up and down in turn.
	 *
	 * @param list<int> $codewords
	 */
	private function draw_data( array $codewords ): void {
		$size  = $this->size();
		$index = 0;
		$total = 8 * count( $codewords );

		for ( $right = $size - 1; $right >= 1; $right -= 2 ) {
			if ( 6 === $right ) {
				$right = 5;
			}
			$upward = 0 === ( ( $right + 1 ) & 2 );
			for ( $step = 0; $step < $size; ++$step ) {
				$y = $upward ? $size - 1 - $step : $step;
				foreach ( [ $right, $right - 1 ] as $x ) {
					if ( ! $this->reserved[ $y ][ $x ] && $index < $total ) {
						$this->modules[ $y ][ $x ] = 1 === ( ( $codewords[ $index >> 3 ] >> ( 7 - ( $index & 7 ) ) ) & 1 );
						++$index;
					}
				}
			}
		}
	}

	private function apply_mask( int $mask ): void {
		foreach ( $this->modules as $y => $row ) {
			foreach ( $row as $x => $dark ) {
				if ( $this->reserved[ $y ][ $x ] ) {
					continue;
				}
				$flip = match ( $mask ) {
					0       => 0 === ( $x + $y ) % 2,
					1       => 0 === $y % 2,
					2       => 0 === $x % 3,
					3       => 0 === ( $x + $y ) % 3,
					4       => 0 === ( intdiv( $x, 3 ) + intdiv( $y, 2 ) ) % 2,
					5       => 0 === $x * $y % 2 + $x * $y % 3,
					6       => 0 === ( $x * $y % 2 + $x * $y % 3 ) % 2,
					default => 0 === ( ( $x + $y ) % 2 + $x * $y % 3 ) % 2,
				};
				$this->modules[ $y ][ $x ] = $dark !== $flip;
			}
		}
	}

	/** How hard the code is to read: long runs, blocks, shapes like a finder pattern, uneven dark and light. */
	private function penalty(): int {
		$size  = $this->size();
		$lines = array_map( static fn ( array $row ): string => implode( '', array_map( static fn ( bool $dark ): string => $dark ? '1' : '0', $row ) ), $this->modules );
		for ( $x = 0; $x < $size; ++$x ) {
			$lines[] = implode( '', array_map( static fn ( array $row ): string => $row[ $x ] ? '1' : '0', $this->modules ) );
		}

		$penalty = 0;
		foreach ( $lines as $line ) {
			preg_match_all( '/0{5,}|1{5,}/', $line, $runs );
			foreach ( $runs[0] as $run ) {
				$penalty += strlen( $run ) - 2;
			}
			$penalty += 40 * (int) preg_match_all( '/(?=00001011101|10111010000)/', $line );
		}

		$dark = 0;
		for ( $y = 0; $y < $size; ++$y ) {
			$dark += substr_count( $lines[ $y ], '1' );
			for ( $x = 0; $x < $size - 1 && $y < $size - 1; ++$x ) {
				$pair = substr( $lines[ $y ], $x, 2 );
				if ( ( '00' === $pair || '11' === $pair ) && substr( $lines[ $y + 1 ], $x, 2 ) === $pair ) {
					$penalty += 3;
				}
			}
		}

		return $penalty + 10 * (int) floor( abs( 100 * $dark / ( $size * $size ) - 50 ) / 5 );
	}
}
