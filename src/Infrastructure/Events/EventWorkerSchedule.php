<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Infrastructure\Events;

use CetechDeliveryEngine\Infrastructure\WordPress\ActionSchedulerReadiness;

/** The recurring Action Scheduler action that runs EventWorker every minute while events are on. */
final class EventWorkerSchedule {

	public const HOOK             = 'cetech_de_events_run';
	public const GROUP            = 'cetech-delivery-engine-events';
	public const INTERVAL_SECONDS = 60;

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
}
