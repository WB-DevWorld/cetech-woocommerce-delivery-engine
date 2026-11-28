<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\EmergencyPause;

/**
 * WP_Error's insertion order and data behaviour for tests that run without WordPress. Same
 * behaviour as the double in tests/Unit/EmergencyControl/EmergencyCheckoutHooksTest.php, so
 * whichever loads first serves both.
 */
final class PauseTestWpError {

	/** @var array<string, list<string>> */
	private array $errors = [];
	/** @var array<string, mixed> */
	private array $data = [];

	public function __construct( string $code = '', string $message = '', mixed $data = null ) {
		if ( '' !== $code ) {
			$this->add( $code, $message, $data );
		}
	}

	public function add( string $code, string $message, mixed $data = null ): void {
		$this->errors[ $code ][] = $message;
		if ( null !== $data ) {
			$this->data[ $code ] = $data;
		}
	}

	/** @return list<string> */
	public function get_error_codes(): array {
		return array_keys( $this->errors );
	}

	public function get_error_code(): string {
		return $this->get_error_codes()[0] ?? '';
	}

	public function get_error_message( string $code = '' ): string {
		return $this->errors[ '' === $code ? $this->get_error_code() : $code ][0] ?? '';
	}

	public function get_error_data( string $code = '' ): mixed {
		return $this->data[ '' === $code ? $this->get_error_code() : $code ] ?? null;
	}

	public static function install(): void {
		if ( ! class_exists( '\WP_Error' ) ) {
			class_alias( self::class, '\WP_Error' );
		}
	}
}
