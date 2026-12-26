<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\CompanyDays;

use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;

/** The hourly reading of the company's days, and the request it makes. */
final class CompanyDaysSchedule {

	public const HOOK             = 'cetech_de_company_days_read';
	public const GROUP            = 'cetech-delivery-engine-company-days';
	public const INTERVAL_SECONDS = 3600;

	private const TIMEOUT_SECONDS = 10;
	private const ANSWER_BYTES    = 262144;

	private function __construct() {
	}

	public static function ensure(): void {
		if ( function_exists( 'as_schedule_recurring_action' ) && ! ActionSchedulerReadiness::has_active_continuation( self::HOOK, self::GROUP ) ) {
			as_schedule_recurring_action( time(), self::INTERVAL_SECONDS, self::HOOK, [], self::GROUP, true );
		}
	}

	public static function clear(): void {
		ActionSchedulerReadiness::unschedule_all( self::HOOK, self::GROUP );
	}

	/**
	 * WordPress's safe mode refuses private and loopback addresses. A redirect is not followed, so the key goes nowhere else.
	 *
	 * @return array{code: int, body: string}
	 */
	public static function get( string $url, string $authorization ): array {
		$response = wp_safe_remote_get(
			$url,
			[
				'timeout'             => self::TIMEOUT_SECONDS,
				'redirection'         => 0,
				'limit_response_size' => self::ANSWER_BYTES,
				'user-agent'          => 'CETECH-Delivery-Engine/1',
				'headers'             => [ 'authorization' => $authorization, 'accept' => 'application/json' ],
			]
		);
		if ( is_wp_error( $response ) ) {
			return [ 'code' => 0, 'body' => '' ];
		}

		return [ 'code' => (int) wp_remote_retrieve_response_code( $response ), 'body' => wp_remote_retrieve_body( $response ) ];
	}
}
