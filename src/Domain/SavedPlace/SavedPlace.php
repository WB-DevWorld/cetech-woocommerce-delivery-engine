<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\SavedPlace;

use CetechDeliveryEngine\Domain\CustomerContext\DeliveryAddress;
use CetechDeliveryEngine\Domain\CustomerContext\LocationNormalizer;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;

/**
 * One delivery place a signed-in customer keeps: a name of their own ("Home"), the whole address,
 * and who receives there. `usual` marks the one a shop may propose by itself.
 */
final class SavedPlace {

	public const MAX_NAME_LENGTH = 40;

	public const MAX_FIELD_LENGTH = 200;

	private function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly DeliveryAddress $address,
		public readonly bool $usual
	) {
	}

	/** @param array<string, mixed> $raw */
	public static function from_input( array $raw, string $id ): self {
		$fields = [];
		foreach ( [ 'country', 'state', 'city', 'postcode', 'area', 'area_key', 'canonical_location_key', 'address_1', 'address_2', 'first_name', 'last_name', 'phone' ] as $field ) {
			$fields[ $field ] = self::plain( $raw[ $field ] ?? '', self::MAX_FIELD_LENGTH );
		}

		return new self( $id, self::plain( $raw['name'] ?? '', self::MAX_NAME_LENGTH ), DeliveryAddress::fromInput( $fields ), ! empty( $raw['usual'] ) );
	}

	public function with( string $name, bool $usual ): self {
		return new self( $this->id, self::plain( $name, self::MAX_NAME_LENGTH ), $this->address, $usual );
	}

	/** @return array<string, string|bool> What is stored and what the customer's own browser gets. */
	public function to_array(): array {
		return [
			'id'         => $this->id,
			'name'       => $this->name,
			'usual'      => $this->usual,
			'address_1'  => $this->address->address_1,
			'address_2'  => $this->address->address_2,
			'first_name' => $this->address->recipient->first_name,
			'last_name'  => $this->address->recipient->last_name,
			'phone'      => $this->address->recipient->phone,
		] + $this->place()->toInput();
	}

	public function place(): MatchingLocation {
		return $this->address->matching;
	}

	/** The same door, whatever it is called and whoever receives there. */
	public function is_same_address_as( self $other ): bool {
		return $this->place()->isSamePlaceAs( $other->place() )
			&& $this->address->address_1_identity === $other->address->address_1_identity
			&& $this->address->address_2_identity === $other->address->address_2_identity;
	}

	public function has_name( string $name ): bool {
		return self::comparable( $this->name ) === self::comparable( $name );
	}

	private static function comparable( string $name ): string {
		return mb_strtolower( LocationNormalizer::collapse_whitespace( $name ) );
	}

	private static function plain( mixed $value, int $length ): string {
		$text = is_scalar( $value ) ? (string) preg_replace( '/[<>\x00-\x1F\x7F]/u', ' ', (string) $value ) : '';

		return trim( mb_substr( LocationNormalizer::collapse_whitespace( $text ), 0, $length ) );
	}
}
