<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Operation;

/** A session that can also hold a transaction in which the database itself refuses every write. */
interface OperationReadSession extends OperationSession {
	/** One consistent, read-only snapshot. Ends with rollback(), never with commit(). */
	public function begin_read(): bool;
}
