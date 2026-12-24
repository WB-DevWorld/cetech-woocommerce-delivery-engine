<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Rules;

/**
 * The parts of the engine's repository interfaces that a published rule set refuses. A set is never
 * edited in place, and the lists a WordPress screen would ask for have no meaning here.
 */
trait ReadOnlyRows {

	public function save( array $data ): int {
		throw self::refused();
	}

	public function softDelete( int $id ): bool {
		throw self::refused();
	}

	public function hardDelete( int $id ): bool {
		throw self::refused();
	}

	private static function refused(): \LogicException {
		return new \LogicException( 'A published rule set is read only and serves pricing only.' );
	}
}
