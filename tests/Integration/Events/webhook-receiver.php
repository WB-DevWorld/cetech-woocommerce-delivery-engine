<?php

declare(strict_types=1);

/**
 * A receiver as an outside developer would write it from docs/api/EVENTS.md, run with `php -S`.
 *
 * It shares no code with the plugin, so the documented signature steps are proven on their own.
 * State lives in the directory named by RECEIVER_DIR; `mode` there chooses how it behaves.
 */

$dir       = (string) getenv( 'RECEIVER_DIR' );
$body      = (string) file_get_contents( 'php://input' );
$id        = (string) ( $_SERVER['HTTP_WEBHOOK_ID'] ?? '' );
$time      = (string) ( $_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? '' );
$signature = (string) ( $_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? '' );
$mode      = trim( (string) @file_get_contents( $dir . '/mode' ) );

$answer = static function ( int $code, string $result ) use ( $dir, $id, $time, $signature, $body ): never {
	file_put_contents( $dir . '/log', json_encode( compact( 'code', 'result', 'id', 'time', 'signature', 'body' ) ) . "\n", FILE_APPEND | LOCK_EX );
	http_response_code( $code );
	echo $result;
	exit;
};

if ( 'ping' === $mode ) {
	http_response_code( 204 );
	exit;
}
if ( 'down' === $mode ) {
	header( 'Retry-After: 600' );
	$answer( 503, 'down' );
}

$key      = base64_decode( substr( trim( (string) file_get_contents( $dir . '/secret' ) ), strlen( 'whsec_' ) ), true );
$expected = 'v1,' . base64_encode( hash_hmac( 'sha256', "{$id}.{$time}.{$body}", (string) $key, true ) );
$matches  = array_filter( explode( ' ', $signature ), static fn ( string $one ): bool => hash_equals( $expected, $one ) );
if ( [] === $matches ) {
	$answer( 401, 'bad_signature' );
}
if ( abs( time() - (int) $time ) > 300 ) {
	$answer( 401, 'too_old' );
}
$seen = $dir . '/seen-' . hash( 'sha256', $id );
if ( file_exists( $seen ) ) {
	// Already processed: accepted, so the sender stops, but not processed twice.
	$answer( 200, 'duplicate' );
}
touch( $seen );
$answer( 'lose_answer' === $mode ? 500 : 200, 'processed' );
