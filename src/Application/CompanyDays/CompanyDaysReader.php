<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CompanyDays;

use CetechDeliveryEngine\Domain\CompanyDays\CompanyDays;

/**
 * Asks the company's ERPNext for its days. Runs in the background or when staff press the button,
 * never while a customer waits. Whatever goes wrong, the last good document stays.
 */
final class CompanyDaysReader {

	public const OK            = 'ok';
	public const NOT_CONNECTED = 'not_connected';
	public const KEY_LOST      = 'key_lost';
	public const KEY_REFUSED   = 'key_refused';
	public const NOT_ALLOWED   = 'not_allowed';
	public const NOT_FOUND     = 'not_found';
	public const UNREACHABLE   = 'unreachable';
	public const UNREADABLE    = 'unreadable';

	/** A document from further ahead would block every later one. */
	private const CLOCK_DIFFERENCE = 3600;

	private \Closure $get;

	private \Closure $now;

	/**
	 * @param callable(string, string): array{code: int, body: string} $get Asks an address with an Authorization header. Code 0: no answer.
	 * @param (callable(): int)|null                                   $now Only for tests; Unix time.
	 */
	public function __construct( private readonly CompanyDaysConnection $connection, private readonly CompanyDaysStore $store, callable $get, ?callable $now = null ) {
		$this->get = \Closure::fromCallable( $get );
		$this->now = \Closure::fromCallable( $now ?? time( ... ) );
	}

	public function read(): string {
		if ( ! $this->connection->exists() ) {
			return self::NOT_CONNECTED;
		}
		$result = $this->ask();
		if ( self::OK !== $result ) {
			$this->store->failed( $result );
		}

		return $result;
	}

	private function ask(): string {
		$request = $this->connection->request();
		if ( null === $request ) {
			return self::KEY_LOST;
		}
		$answer = ( $this->get )( $request['url'], $request['authorization'] );
		if ( 200 !== $answer['code'] ) {
			return match ( $answer['code'] ) {
				401     => self::KEY_REFUSED,
				403     => self::NOT_ALLOWED,
				404     => self::NOT_FOUND,
				default => self::UNREACHABLE,
			};
		}
		$days = CompanyDays::from_answer( json_decode( $answer['body'], true, 16 ) );
		$now  = ( $this->now )();
		if ( null === $days || strtotime( $days->as_of ) > $now + self::CLOCK_DIFFERENCE ) {
			return self::UNREADABLE;
		}
		$kept = $this->store->days();
		// An older document can arrive from a cache. The newer one stays.
		$this->store->keep( null !== $kept && strcmp( $days->as_of, $kept->as_of ) < 0 ? $kept : $days->after( $kept ), self::OK, $now );

		return self::OK;
	}
}
