<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CompanyDays;

use CetechDeliveryEngine\Domain\CompanyDays\CompanyDays;

/** The last good document of the company, and how the last reading went. */
final class CompanyDaysStore {

	public const OPTION = 'cetech_de_company_days';

	public function days(): ?CompanyDays {
		return CompanyDays::from_saved( $this->stored()['days'] ?? null );
	}

	/** Unix time of the last reading that brought or confirmed the days; 0 when there was none. */
	public function read_at(): int {
		return max( 0, (int) ( $this->stored()['read_at'] ?? 0 ) );
	}

	/** How the last reading went (CompanyDaysReader), or '' before the first. */
	public function result(): string {
		$result = $this->stored()['result'] ?? '';

		return is_string( $result ) ? $result : '';
	}

	public function keep( CompanyDays $days, string $result, int $now ): void {
		update_option( self::OPTION, [ 'days' => $days->to_array(), 'read_at' => $now, 'result' => $result ], false );
	}

	/** The days stay: a reading that failed changes nothing for customers. */
	public function failed( string $result ): void {
		$stored = $this->stored();
		if ( $result !== $this->result() ) {
			update_option( self::OPTION, [ 'result' => $result ] + $stored, false );
		}
	}

	/** Another key can mean another company, whose document may be older than the one that is kept. */
	public function accept_any_age(): void {
		$days = $this->days();
		if ( null !== $days ) {
			update_option( self::OPTION, [ 'days' => [ 'as_of' => '' ] + $days->to_array() ] + $this->stored(), false );
		}
	}

	public function forget(): void {
		delete_option( self::OPTION );
	}

	/** @return array<string, mixed> */
	private function stored(): array {
		$stored = get_option( self::OPTION, [] );

		return is_array( $stored ) ? $stored : [];
	}
}
