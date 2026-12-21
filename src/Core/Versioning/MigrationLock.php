<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Core\Versioning;

/**
 * One upgrade at a time per site.
 *
 * Migrations run on `plugins_loaded`, so two requests that arrive during an upgrade could both run
 * the same DDL. The runner takes this lock only when a migration is pending, so ordinary requests
 * never touch it.
 */
interface MigrationLock {

	/** True when this request may upgrade, false when another request holds the lock now. */
	public function acquire(): bool;

	public function release(): void;
}
