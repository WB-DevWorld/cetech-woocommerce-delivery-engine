<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Cli;

/**
 * Strict readers for command arguments. A malformed value ends the command; it is never turned
 * into a zero, a default or a wider query.
 */
final class CliArguments {

	/**
	 * @param list<string>              $positional
	 * @param array<string, string|int|bool> $named
	 */
	public function __construct( private array $positional, private array $named ) {
	}

	public function format(): string {
		$format = $this->text( 'format', 'table' );
		if ( ! in_array( $format, CliOutput::FORMATS, true ) ) {
			throw new CliFailure( sprintf( '--format must be one of: %s.', implode( ', ', CliOutput::FORMATS ) ) );
		}

		return $format;
	}

	public function flag( string $name ): bool {
		$value = $this->named[ $name ] ?? false;

		return true === $value || in_array( $value, [ '1', 'true', 'yes' ], true );
	}

	/** Whether the option was given at all, even with an empty value. */
	public function given( string $name ): bool {
		return array_key_exists( $name, $this->named );
	}

	public function text( string $name, string $default = '' ): string {
		$value = $this->named[ $name ] ?? $default;
		if ( is_int( $value ) ) {
			// WP-CLI reads a numeric default in a command's help text as a number.
			$value = (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new CliFailure( sprintf( '--%s needs a value.', $name ) );
		}

		return trim( $value );
	}

	public function required_text( string $name ): string {
		$value = $this->text( $name );
		if ( '' === $value ) {
			throw new CliFailure( sprintf( '--%s is required.', $name ) );
		}

		return $value;
	}

	/** @param list<string> $allowed */
	public function choice( string $name, array $allowed ): ?string {
		$value = $this->text( $name );
		if ( '' === $value && ! array_key_exists( $name, $this->named ) ) {
			return null;
		}
		if ( ! in_array( $value, $allowed, true ) ) {
			throw new CliFailure( sprintf( '--%s must be one of: %s.', $name, implode( ', ', $allowed ) ) );
		}

		return $value;
	}

	public function id_argument( int $index, string $label ): int {
		return self::positive( $this->positional[ $index ] ?? '', $label );
	}

	public function argument( int $index, string $label ): string {
		$value = trim( (string) ( $this->positional[ $index ] ?? '' ) );
		if ( '' === $value ) {
			throw new CliFailure( sprintf( '%s is required.', $label ) );
		}

		return $value;
	}

	public function id( string $name ): ?int {
		return array_key_exists( $name, $this->named ) ? self::positive( $this->text( $name ), '--' . $name ) : null;
	}

	public function number( string $name, int $default, int $max ): int {
		$value = $this->id( $name ) ?? $default;
		if ( $value > $max ) {
			throw new CliFailure( sprintf( '--%s must be %d or less.', $name, $max ) );
		}

		return $value;
	}

	private static function positive( string $value, string $label ): int {
		if ( 1 !== preg_match( '/\A[1-9][0-9]{0,17}\z/', trim( $value ) ) ) {
			throw new CliFailure( sprintf( '%s must be a whole number above zero.', $label ) );
		}

		return (int) trim( $value );
	}
}
