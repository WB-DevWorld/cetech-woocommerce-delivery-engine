<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Api;

use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Master\MasterSets;
use CetechDeliveryHq\Quote\QuoteService;
use CetechDeliveryHq\Record\RecordService;
use CetechDeliveryHq\Store\ClientStore;

/**
 * The whole HQ contract behind one method, with no web framework in it. Whatever serves HQ turns an
 * HTTP request into a Request and the Response back. It answers nothing until `$switched_on` is true.
 */
final class HqApi {

	private const BOTH = [ Client::SHOP, Client::BRIDGE ];

	/** Method, path template, roles, whether the call must be signed. The contract file lists the same. */
	public const ROUTES = [
		'options'  => [ 'GET', '/options', [ Client::SHOP ], false ],
		'quote'    => [ 'POST', '/quotes', [ Client::SHOP ], false ],
		'confirm'  => [ 'POST', '/quotes/{quote_id}/confirm', self::BOTH, true ],
		'record'   => [ 'GET', '/records/{channel}/{store_order_id}', [ Client::BRIDGE ], false ],
		'event'    => [ 'POST', '/records/{record_id}/events', [ Client::BRIDGE ], true ],
		'masters'  => [ 'PUT', '/masters/{kind}', [ Client::BRIDGE ], true ],
		'rule_set' => [ 'GET', '/rule-sets/current', [ Client::SHOP ], false ],
	];

	private const MAX_BODY = 1048576;

	/** A whole product list is far larger than a cart. */
	private const MAX_MASTERS_BODY = 33554432;

	/**
	 * @param \Closure(): \DateTimeImmutable         $clock
	 * @param (\Closure(\Throwable): void)|null      $report Told about faults; the client is not.
	 */
	public function __construct(
		private readonly bool $switched_on,
		private readonly ClientStore $clients,
		private readonly QuoteService $quotes,
		private readonly RecordService $records,
		private readonly MasterSets $masters,
		private readonly \Closure $clock,
		private readonly ?\Closure $report = null
	) {
	}

	public function handle( Request $request ): Response {
		try {
			return $this->answer( $request );
		} catch ( HqProblem $problem ) {
			return self::problem( $problem );
		} catch ( \Throwable $fault ) {
			if ( null !== $this->report ) {
				( $this->report )( $fault );
			}

			return self::problem( new HqProblem( 'internal', 'HQ could not answer. Try again, or use the fallback.' ) );
		}
	}

	private function answer( Request $request ): Response {
		if ( ! $this->switched_on ) {
			throw new HqProblem( 'hq_paused', 'Delivery HQ is switched off.' );
		}
		$now    = ( $this->clock )();
		$client = $this->client( $request );
		[ $call, $path ] = self::route( $request );
		[ , , $roles, $signed ] = self::ROUTES[ $call ];
		if ( ! in_array( $client->role, $roles, true ) ) {
			throw new HqProblem( 'forbidden_call', 'This key may not make this call.' );
		}
		if ( strlen( $request->body ) > ( 'masters' === $call ? self::MAX_MASTERS_BODY : self::MAX_BODY ) ) {
			throw HqProblem::invalid( 'The request body is too large.' );
		}
		if ( $signed ) {
			self::check_signature( $client, $request, $now );
		}
		$body = 'GET' === $request->method ? [] : self::json( $request->body );

		switch ( $call ) {
			case 'options':
				self::check_channel( $client, $request->query['channel'] ?? null );

				return new Response( 200, $this->quotes->options( $request->query ), [ 'Cache-Control' => 'private, max-age=300' ] );
			case 'quote':
				self::check_channel( $client, $body['channel'] ?? null );

				return self::fresh( 200, $this->quotes->quote( $body, $now ) );
			case 'confirm':
				self::check_channel( $client, $body['channel'] ?? null );

				return self::fresh( 200, $this->records->confirm( $path['quote_id'], $body, $now ) );
			case 'record':
				self::check_channel( $client, $path['channel'] );

				return self::fresh( 200, $this->records->read( $path['channel'], $path['store_order_id'] ) );
			case 'event':
				return self::fresh( 202, $this->records->add_event( $path['record_id'], $body, $now, $client->may_use( ... ) ) );
			case 'masters':
				return self::fresh( 200, $this->masters->replace( $path['kind'], $body ) );
			default:
				return $this->rule_set( $client, $request );
		}
	}

	private function rule_set( Client $client, Request $request ): Response {
		$channel = $request->query['channel'] ?? null;
		self::check_channel( $client, $channel );
		$rules = $this->quotes->rules();
		QuoteService::open_channel( $rules, $channel );
		$document = $rules->for_channel( $channel );
		$text     = CanonicalJson::encode( $document );
		$etag     = '"' . hash( 'sha256', $text ) . '"';
		$headers  = [ 'ETag' => $etag, 'Cache-Control' => 'private, no-cache' ];
		$known    = array_map( static fn ( string $tag ): string => preg_replace( '/\AW\//', '', trim( $tag ) ), explode( ',', $request->header( 'If-None-Match' ) ) );
		if ( in_array( $etag, $known, true ) ) {
			return new Response( 304, null, $headers );
		}

		return new Response(
			200,
			[
				'version'      => $rules->version,
				'published_at' => $rules->published_at,
				'format'       => $document['format'],
				'rules'        => $document,
				'signature'    => base64_encode( hash_hmac( 'sha256', $text, $client->signing_secret, true ) ),
			],
			$headers
		);
	}

	private function client( Request $request ): Client {
		$client = 1 === preg_match( '/\ABearer ([!-~]{16,512})\z/i', $request->header( 'Authorization' ), $found )
			? $this->clients->find_by_key_hash( hash( 'sha256', $found[1] ) )
			: null;

		return $client ?? throw new HqProblem( 'unauthorised', 'A valid key is needed.' );
	}

	private static function check_signature( Client $client, Request $request, \DateTimeImmutable $now ): void {
		$timestamp = $request->header( 'X-HQ-Timestamp' );
		$expected  = 1 === preg_match( '/\A[0-9]{1,12}\z/', $timestamp )
			? Signature::make( $client->signing_secret, (int) $timestamp, $request->method, $request->path, $request->body )
			: '';
		if ( '' === $expected || ! hash_equals( $expected, $request->header( 'X-HQ-Signature' ) ) ) {
			throw new HqProblem( 'bad_signature', 'The signature does not fit this call.' );
		}
		if ( ! Signature::is_fresh( (int) $timestamp, $now->getTimestamp() ) ) {
			throw new HqProblem( 'stale_timestamp', 'The timestamp is more than 5 minutes off.' );
		}
	}

	private static function check_channel( Client $client, mixed $channel ): void {
		if ( ! is_string( $channel ) || '' === $channel ) {
			throw HqProblem::invalid( 'channel is required.' );
		}
		if ( ! $client->may_use( $channel ) ) {
			throw new HqProblem( 'forbidden_channel', 'This key may not speak for this channel.' );
		}
	}

	/**
	 * @return array{string, array<string, string>}
	 */
	private static function route( Request $request ): array {
		foreach ( self::ROUTES as $call => [ $method, $template ] ) {
			$pattern = '~\A' . preg_replace( '/\{([a-z_]+)\}/', '(?<$1>[^/]+)', $template ) . '\z~';
			if ( $method === $request->method && 1 === preg_match( $pattern, $request->path, $found ) ) {
				return [ $call, array_map( 'rawurldecode', array_filter( $found, 'is_string', ARRAY_FILTER_USE_KEY ) ) ];
			}
		}
		throw new HqProblem( 'not_found', 'HQ has no such call.' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function json( string $text ): array {
		try {
			$body = json_decode( $text, true, 32, JSON_THROW_ON_ERROR );
		} catch ( \JsonException ) {
			throw HqProblem::invalid( 'The body is not valid JSON.' );
		}
		if ( ! is_array( $body ) || [] === $body || array_is_list( $body ) ) {
			throw HqProblem::invalid( 'The body must be a JSON object.' );
		}

		return $body;
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private static function fresh( int $status, array $body ): Response {
		return new Response( $status, $body, [ 'Cache-Control' => 'no-store' ] );
	}

	private static function problem( HqProblem $problem ): Response {
		return new Response( $problem->status(), $problem->to_array(), [ 'Content-Type' => 'application/problem+json', 'Cache-Control' => 'no-store' ] );
	}
}
