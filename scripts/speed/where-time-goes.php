<?php
/** Reads the lines of time-split.php: php where-time-goes.php <file> [number of parts]. Times in milliseconds, middle of all rounds. */
$steps = [];
foreach ( file( $argv[1] ) ?: exit( "No line was written, so nothing was measured.\n" ) as $line ) {
	$one = json_decode( $line, true );
	if ( ! is_array( $one ) ) { continue; }
	$part = $one['self'];
	foreach ( $one['load'] as $name => $ms ) { $part[ $name ] = ( $part[ $name ] ?? 0 ) + $ms; }
	$start                  = $one['marks']['before plugins'] ?? 0;
	$part['PHP and WordPress start'] = $start;
	$part['templates and the rest']  = max( 0, $one['ms'] - array_sum( $part ) );
	// A browser follows the answer to "Add to cart" by a new page to that page: two requests, one step.
	$steps[ $one['step'] ][] = [ 'all' => $one['ms'], 'part' => $part, 'asked' => array_sum( array_column( $one['db'], 0 ) ), 'db' => array_sum( array_column( $one['db'], 1 ) ), 'web' => $one['web'], 'mb' => $one['mb'], 'top' => $one['top'] ];
}
$middle = static function ( array $list ): float { sort( $list ); return (float) $list[ intdiv( count( $list ), 2 ) ]; };
foreach ( $steps as $step => $runs ) {
	if ( 'add by new page' === $step && 0 === count( $runs ) % 2 ) {
		$runs = array_map( static function ( array $two ): array {
			foreach ( $two[1]['part'] as $name => $ms ) { $two[0]['part'][ $name ] = ( $two[0]['part'][ $name ] ?? 0 ) + $ms; }
			foreach ( [ 'all', 'asked', 'db' ] as $key ) { $two[0][ $key ] += $two[1][ $key ]; }
			$two[0]['web'] += $two[1]['web'];
			$two[0]['top'] = $two[1]['top'];
			return $two[0];
		}, array_chunk( $runs, 2 ) );
	}
	$parts = [];
	foreach ( array_unique( array_merge( ...array_map( static fn( array $run ): array => array_keys( $run['part'] ), $runs ) ) ) as $name ) {
		$parts[ $name ] = $middle( array_map( static fn( array $run ) => $run['part'][ $name ] ?? 0, $runs ) );
	}
	arsort( $parts );
	printf( "\n%s: %d ms inside PHP, %d questions (%d ms) over WordPress's own database connection, %d MB, %d rounds\n", $step, $middle( array_column( $runs, 'all' ) ), $middle( array_column( $runs, 'asked' ) ), $middle( array_column( $runs, 'db' ) ), $middle( array_column( $runs, 'mb' ) ), count( $runs ) );
	foreach ( array_slice( $parts, 0, (int) ( $argv[2] ?? 12 ), true ) as $name => $ms ) { printf( "  %6d  %s\n", $ms, $name ); }
	foreach ( $runs[0]['web'] as $name => $web ) { printf( "  WAITS for another website: %s, %d times, %d ms\n", $name, $web[0], $web[1] ); }
	foreach ( array_slice( $runs[0]['top'], 0, 4, true ) as $spot => $time ) { printf( "          %d ms in %s\n", $time[0], str_replace( '|', ' > ', $spot ) ); }
}
