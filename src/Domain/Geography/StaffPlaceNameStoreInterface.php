<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\Geography;

/**
 * Local names that staff added to places. They are aliases of the type "staff",
 * which place list imports never overwrite.
 */
interface StaffPlaceNameStoreInterface {

	public const ALIAS_TYPE = 'staff';

	/**
	 * @return list<string>
	 */
	public function staff_names( int $location_id ): array;

	/**
	 * Active places in the region that already have this name, as their own or as an extra name.
	 *
	 * @return list<CanonicalLocation>
	 */
	public function places_called( int $region_id, string $normalized_name ): array;

	public function add( int $location_id, string $name, string $normalized_name ): void;

	/**
	 * Removes a name staff added. False when there was none.
	 */
	public function remove( int $location_id, string $normalized_name ): bool;
}
