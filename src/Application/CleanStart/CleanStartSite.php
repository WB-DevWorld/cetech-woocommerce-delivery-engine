<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\CleanStart;

/** What a clean start needs to know from, and tell, WordPress, WooCommerce and Action Scheduler. */
interface CleanStartSite {

	/** A network shares users between shops, so one shop cannot be cleaned on its own. */
	public function is_network(): bool;

	public function database_is_current(): bool;

	public function bulk_worker_is_running(): bool;

	/** Events are being collected or sent to connected systems at this moment. */
	public function event_worker_is_running(): bool;

	/** The one-time update that turns old Delivery Areas into places is at work. */
	public function coverage_update_is_running(): bool;

	/** @return array{url: string, environment: string, plugin: string, database: string} */
	public function identity(): array;

	/**
	 * Drop cached copies of removed data and queued bulk work, and mark Needs Attention for a new check.
	 *
	 * @param array{orders?: list<int>, items?: list<int>, users?: list<int>, options?: list<string>} $touched
	 */
	public function forget( array $touched ): void;
}
