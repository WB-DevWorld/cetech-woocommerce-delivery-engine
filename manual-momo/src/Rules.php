<?php

declare(strict_types=1);

namespace CetechManualMomo;

/**
 * The rules of a manual Mobile Money payment. Plain PHP, so the tests run it without WordPress.
 * They follow the Matlao shop's rules (CETECH_Medusa, src/lib/momo.ts).
 */
final class Rules {

	/** The customer may add this much time once. */
	public const EXTEND_MINUTES = 15;
	/** ... and only when this much or less is left. */
	public const EXTEND_WHEN_LEFT_MINUTES = 5;

	/** A transaction ID as networks print it: 6 to 40 letters, digits, dots and dashes. Null when it can't be one. */
	public static function transaction_id( string $raw ): ?string {
		$id = strtoupper( (string) preg_replace( '/\s+/', '', $raw ) );

		return 1 === preg_match( '/^(?=.*\d)[A-Z0-9.\-]{6,40}$/', $id ) ? $id : null;
	}

	/** A Ghana mobile number, however it is written, as 0XXXXXXXXX. */
	public static function momo_number( string $raw ): ?string {
		$digits = self::digits( $raw );
		if ( 1 === preg_match( '/^(?:00)?2330?([2-9]\d{8})$/', $digits, $found ) || 1 === preg_match( '/^0([2-9]\d{8})$/', $digits, $found ) ) {
			return '0' . $found[1];
		}

		return null;
	}

	/** Whether a customer with this billing country may pay with MoMo. The country is empty until they choose one. */
	public static function from_ghana( string $country ): bool {
		return in_array( strtoupper( $country ), [ '', 'GH' ], true );
	}

	/** A WhatsApp number with its country code and without "+". It may be from any country; a number without a code is from Ghana. */
	public static function whatsapp_number( string $raw ): ?string {
		$ghana = self::momo_number( $raw );
		if ( null !== $ghana ) {
			return '233' . substr( $ghana, 1 );
		}
		$digits = self::digits( $raw );
		if ( str_starts_with( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( ! str_starts_with( ltrim( $raw ), '+' ) ) {
			return null;
		}

		return 1 === preg_match( '/^[1-9]\d{7,14}$/', $digits ) && ! str_starts_with( $digits, '233' ) ? $digits : null;
	}

	/**
	 * Whether the one extension may be used now.
	 *
	 * @param array{status: string, expires_at: int, extended: bool} $payment
	 */
	public static function can_extend( array $payment, int $now ): bool {
		$left = $payment['expires_at'] - $now;

		return 'awaiting' === $payment['status'] && ! $payment['extended'] && $payment['expires_at'] > 0
			&& $left > 0 && $left <= self::EXTEND_WHEN_LEFT_MINUTES * 60;
	}

	/** The same person: the same email, or the same phone however it is written. */
	public static function same_person( string $email, string $phone, string $other_email, string $other_phone ): bool {
		$email = strtolower( trim( $email ) );
		$phone = substr( self::digits( $phone ), -9 );

		return ( '' !== $email && strtolower( trim( $other_email ) ) === $email )
			|| ( 9 === strlen( $phone ) && substr( self::digits( $other_phone ), -9 ) === $phone );
	}

	/**
	 * When staff will have checked a payment that was sent at $sent: 'hour' (within one hour),
	 * or the moment one hour after they next start.
	 *
	 * @param list<int> $days Days on which staff check, 0 is Sunday.
	 * @return 'hour'|\DateTimeImmutable|null Null when no day is set.
	 */
	public static function checked_by( \DateTimeImmutable $sent, string $opens, string $closes, array $days ): string|\DateTimeImmutable|null {
		for ( $ahead = 0; $ahead <= 7; $ahead++ ) {
			$day = $sent->modify( "+$ahead days" );
			if ( ! in_array( (int) $day->format( 'w' ), $days, true ) ) {
				continue;
			}
			$open = $day->modify( $opens );
			if ( $sent < $open ) {
				return $open->modify( '+1 hour' );
			}
			if ( 0 === $ahead && $sent < $day->modify( $closes )->modify( '-1 hour' ) ) {
				return 'hour';
			}
		}

		return null;
	}

	/** "8:30" or "08:30" as "08:30". Null when it isn't a time. */
	public static function time( string $raw ): ?string {
		return 1 === preg_match( '/^([01]?\d|2[0-3]):([0-5]\d)$/', trim( $raw ), $found ) ? sprintf( '%02d:%s', $found[1], $found[2] ) : null;
	}

	/**
	 * The amount to send. Not wc_price(): a currency switcher prints that with the sign of the currency
	 * on screen, so an order of 150 cedis read "$150.00".
	 */
	public static function cedis( string|float $amount ): string {
		return '₵' . number_format( (float) $amount, 2 );
	}

	private static function digits( string $raw ): string {
		return (string) preg_replace( '/\D/', '', $raw );
	}
}
