<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\CleanStart;

/** A clean start that did not happen: nothing was removed. The reasons are machine codes, never data. */
final class CleanStartRefused extends \RuntimeException {

	/** @param list<string> $reasons */
	public function __construct( public readonly array $reasons, string $detail = '' ) {
		parent::__construct( trim( 'Clean start refused: ' . implode( ', ', $reasons ) . '. ' . $detail ) );
	}
}
