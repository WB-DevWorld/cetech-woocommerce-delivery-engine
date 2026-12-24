<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Contract;

/**
 * Strict reading of one JSON object. A field HQ does not know is refused, not ignored: a client that
 * sends something meant to change the price must never get a price that left it out.
 */
final class Input {

	/**
	 * @param array<mixed>  $data
	 * @param list<string>  $known
	 */
	public function __construct( private readonly array $data, array $known, private readonly string $where = '' ) {
		foreach ( array_keys( $data ) as $key ) {
			if ( ! in_array( $key, $known, true ) ) {
				throw HqProblem::invalid( sprintf( 'Unknown field: %s.', $this->name( (string) $key ) ), (string) $key, 'unknown_field' );
			}
		}
	}

	public function has( string $key ): bool {
		return isset( $this->data[ $key ] );
	}

	public function text( string $key, int $max = 140 ): ?string {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || strlen( $value ) > $max * 4 || 1 !== preg_match( '/\A[^\x00-\x1F\x7F]*\z/u', $value ) || preg_match_all( '/./us', $value ) > $max ) {
			throw HqProblem::invalid( sprintf( '%s must be plain text of at most %d characters.', $this->name( $key ), $max ), $key );
		}
		$value = trim( $value );

		return '' === $value ? null : $value;
	}

	public function required_text( string $key, int $max = 140 ): string {
		return $this->text( $key, $max ) ?? throw HqProblem::invalid( sprintf( '%s is required.', $this->name( $key ) ), $key );
	}

	public function matching( string $key, string $pattern, string $expected ): ?string {
		$value = $this->text( $key );
		if ( null !== $value && 1 !== preg_match( $pattern, $value ) ) {
			throw HqProblem::invalid( sprintf( '%s must be %s.', $this->name( $key ), $expected ), $key );
		}

		return $value;
	}

	public function country( string $key ): ?string {
		return $this->matching( $key, '/\A[A-Z]{2}\z/', 'a two-letter country code in capitals' );
	}

	public function currency( string $key ): ?string {
		return $this->matching( $key, '/\A[A-Z]{3}\z/', 'a three-letter currency code in capitals' );
	}

	/**
	 * @param list<string> $allowed
	 */
	public function one_of( string $key, array $allowed ): ?string {
		$value = $this->text( $key );
		if ( null !== $value && ! in_array( $value, $allowed, true ) ) {
			throw HqProblem::invalid( sprintf( '%s must be one of: %s.', $this->name( $key ), implode( ', ', $allowed ) ), $key, 'unknown_value' );
		}

		return $value;
	}

	public function whole_number( string $key, int $min, int $max ): ?int {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_int( $value ) || $value < $min || $value > $max ) {
			throw HqProblem::invalid( sprintf( '%s must be a whole number from %d to %d.', $this->name( $key ), $min, $max ), $key );
		}

		return $value;
	}

	public function number( string $key, float $min, float $max ): int|float|null {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ( ! is_int( $value ) && ! is_float( $value ) ) || $value < $min || $value > $max ) {
			throw HqProblem::invalid( sprintf( '%s must be a number from %s to %s.', $this->name( $key ), $min, $max ), $key );
		}

		return $value;
	}

	public function flag( string $key ): ?bool {
		$value = $this->data[ $key ] ?? null;
		if ( null !== $value && ! is_bool( $value ) ) {
			throw HqProblem::invalid( sprintf( '%s must be true or false.', $this->name( $key ) ), $key );
		}

		return $value;
	}

	/** A date and time with its offset, as UTC. A time without an offset is refused: HQ does not guess. */
	public function moment( string $key ): ?\DateTimeImmutable {
		$value = $this->text( $key );
		if ( null === $value ) {
			return null;
		}
		if ( 1 === preg_match( '/\A(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?(?:Z|[+-](?:0\d|1[0-4]):[0-5]\d)\z/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return ( new \DateTimeImmutable( $value ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		}
		throw HqProblem::invalid( sprintf( '%s must be a date and time with its offset, such as 2027-01-31T09:00:00Z.', $this->name( $key ) ), $key );
	}

	public function date( string $key ): ?string {
		$value = $this->text( $key );
		if ( null !== $value && ( 1 !== preg_match( '/\A(\d{4})-(\d\d)-(\d\d)\z/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) ) {
			throw HqProblem::invalid( sprintf( '%s must be a date such as 2027-01-31.', $this->name( $key ) ), $key );
		}

		return $value;
	}

	/**
	 * @param list<string> $known
	 */
	public function object( string $key, array $known ): ?self {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ( [] !== $value && array_is_list( $value ) ) ) {
			throw HqProblem::invalid( sprintf( '%s must be an object.', $this->name( $key ) ), $key );
		}

		return new self( $value, $known, $this->name( $key ) );
	}

	/**
	 * @param list<string> $known
	 *
	 * @return list<self>|null
	 */
	public function objects( string $key, array $known, int $max ): ?array {
		$items = [];
		foreach ( $this->raw_objects( $key, $max ) ?? [] as $index => $item ) {
			$items[] = new self( $item, $known, sprintf( '%s[%d]', $this->name( $key ), $index ) );
		}

		return $this->has( $key ) ? $items : null;
	}

	/**
	 * A list of objects whose fields nobody has checked yet.
	 *
	 * @return list<array<mixed>>|null
	 */
	public function raw_objects( string $key, int $max ): ?array {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max ) {
			throw HqProblem::invalid( sprintf( '%s must be a list of at most %d entries.', $this->name( $key ), $max ), $key );
		}
		foreach ( $value as $index => $item ) {
			if ( ! is_array( $item ) || ( [] !== $item && array_is_list( $item ) ) ) {
				throw HqProblem::invalid( sprintf( '%s[%d] must be an object.', $this->name( $key ), $index ), $key );
			}
		}

		return $value;
	}

	/**
	 * @param list<string>|null $allowed
	 *
	 * @return list<string>|null
	 */
	public function texts( string $key, int $max, ?array $allowed = null ): ?array {
		$value = $this->data[ $key ] ?? null;
		if ( null === $value ) {
			return null;
		}
		if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > $max ) {
			throw HqProblem::invalid( sprintf( '%s must be a list of at most %d entries.', $this->name( $key ), $max ), $key );
		}
		foreach ( $value as $text ) {
			if ( ! is_string( $text ) || strlen( $text ) > 560 ) {
				throw HqProblem::invalid( sprintf( '%s has an entry that is not allowed.', $this->name( $key ) ), $key );
			}
			if ( null !== $allowed && ! in_array( $text, $allowed, true ) ) {
				throw HqProblem::invalid( sprintf( '%s has an entry that is not allowed: %s.', $this->name( $key ), $text ), $key, 'unknown_value' );
			}
		}

		return $value;
	}

	public function money( string $key ): ?MinorMoney {
		$money = $this->object( $key, [ 'amount', 'currency', 'tax_inclusive' ] );
		if ( null === $money ) {
			return null;
		}
		$money->flag( 'tax_inclusive' );
		$currency = $money->currency( 'currency' ) ?? throw HqProblem::invalid( sprintf( '%s.currency is required.', $this->name( $key ) ), $key );
		try {
			return MinorMoney::exact( $money->required_text( 'amount' ), $currency );
		} catch ( \InvalidArgumentException $error ) {
			throw HqProblem::invalid( sprintf( '%s.amount: %s', $this->name( $key ), $error->getMessage() ), $key );
		}
	}

	private function name( string $key ): string {
		return '' === $this->where ? $key : $this->where . '.' . $key;
	}
}
