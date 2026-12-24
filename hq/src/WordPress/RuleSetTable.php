<?php

declare(strict_types=1);

namespace CetechDeliveryHq\WordPress;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Store\RuleSetStore;

/** Every published rule set is kept, so an old quote can always be explained. The newest is in force. */
final class RuleSetTable implements RuleSetStore {

	private ?RuleSet $read = null;

	public function __construct( private readonly Database $database ) {
	}

	public function current(): ?RuleSet {
		if ( null === $this->read ) {
			$rows       = $this->database->rows( 'SELECT document FROM ' . $this->database->table( 'rule_sets' ) . ' ORDER BY id DESC LIMIT 1' );
			$this->read = [] === $rows ? null : RuleSet::from_array( Database::unpack( $rows[0]['document'] ) );
		}

		return $this->read;
	}

	/**
	 * @param array<string, mixed> $document
	 *
	 * @throws HqProblem When the set has a mistake or its version was used before.
	 */
	public function publish( array $document ): RuleSet {
		$rules = RuleSet::from_array( $document );
		$table = $this->database->table( 'rule_sets' );
		if ( [] !== $this->database->rows( "SELECT id FROM $table WHERE version = %s", $rules->version ) ) {
			throw HqProblem::invalid( 'This version was already published. Give a changed rule set a new version.' );
		}
		$this->database->run( "INSERT INTO $table (version, document, created_at) VALUES (%s, %s, UTC_TIMESTAMP())", $rules->version, Database::pack( $document ) );

		return $this->read = $rules;
	}
}
