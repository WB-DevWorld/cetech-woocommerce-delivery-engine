<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\EmergencyPause;

/**
 * The portable store for the checkout pause option (`cetech_de_checkout_control_v1`).
 *
 * Implementations read the authoritative row from the database, never from a persistent
 * object cache, and write only by compare-and-swap so two writers cannot overwrite each other.
 */
interface EmergencyPauseStore {

	/**
	 * @throws EmergencyPauseStorageException when the database cannot answer.
	 */
	public function read(): ?EmergencyPauseStoredRow;

	/**
	 * Create the option row. False when another writer created it first.
	 *
	 * @throws EmergencyPauseStorageException
	 */
	public function insert( string $value ): bool;

	/**
	 * Replace the stored value only if it still equals `$expected`. False on a lost race.
	 *
	 * @throws EmergencyPauseStorageException
	 */
	public function compare_and_swap( string $expected, string $value ): bool;

	/** Delete the option's object-cache keys after a write. */
	public function invalidate(): void;
}
