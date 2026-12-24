<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Master;

use CetechDeliveryEngine\Domain\Enum\FulfilmentAvailability;
use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\Input;
use CetechDeliveryHq\Store\MasterStore;

/**
 * `PUT /masters/{kind}`: replaces one whole set. The set is checked completely before anything is
 * kept, so a bad entry changes nothing.
 */
final class MasterSets {

	public const KINDS = [ 'origins', 'pickup_points', 'holidays', 'products' ];

	public const FLAGS = [ 'battery', 'flammable', 'dangerous', 'fragile', 'oversize' ];

	private const MAX_ITEMS = 100000;

	private const FIELDS = [
		'origins'  => [ 'id', 'name', 'company', 'country', 'region', 'town', 'latitude', 'longitude', 'opening_hours', 'holiday_list', 'is_pickup_point', 'disabled' ],
		'holidays' => [ 'holiday_list', 'date', 'description' ],
		'products' => [ 'product_code', 'delivery_class', 'packed_weight_kg', 'packed_length_cm', 'packed_width_cm', 'packed_height_cm', 'flags', 'fulfilment_availability', 'pickup_allowed', 'lead_time_days', 'origin_id', 'disabled' ],
	];

	public function __construct( private readonly MasterStore $store ) {
	}

	/**
	 * @param array<string, mixed> $body
	 *
	 * @return array{kind: string, created: int, updated: int, removed: int, unchanged: int}
	 */
	public function replace( string $kind, array $body ): array {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			throw new HqProblem( 'not_found', 'There is no such kind of master data.' );
		}
		$input     = new Input( $body, [ 'source', 'generated_at', 'items' ] );
		$source    = $input->required_text( 'source' );
		$generated = ( $input->moment( 'generated_at' ) ?? throw HqProblem::invalid( 'generated_at is required.' ) )->format( 'Y-m-d\TH:i:s.u\Z' );
		$fields    = self::FIELDS[ 'pickup_points' === $kind ? 'origins' : $kind ];
		$items     = [];
		foreach ( $input->objects( 'items', $fields, self::MAX_ITEMS ) ?? throw HqProblem::invalid( 'items is required.' ) as $row ) {
			[ $key, $item ] = match ( $kind ) {
				'holidays' => self::holiday( $row ),
				'products' => self::product( $row ),
				default    => self::place( $row ),
			};
			if ( isset( $items[ $key ] ) ) {
				throw HqProblem::invalid( "items names the same entry twice: $key." );
			}
			$items[ $key ] = $item;
		}

		$old = $this->store->whole_set( $kind );
		if ( null !== $old && $generated < $old['generated_at'] ) {
			throw new HqProblem( 'stale_masters', 'HQ already has a newer set of this kind.' );
		}
		$before = $old['items'] ?? [];
		// An empty set is what a failed read looks like. Holidays are the one kind that can run out.
		if ( [] === $items && [] !== $before && 'holidays' !== $kind ) {
			throw HqProblem::invalid( 'An empty set would remove every entry. Send each entry with disabled: true instead.' );
		}
		$counts = [ 'kind' => $kind, 'created' => 0, 'updated' => 0, 'removed' => count( array_diff_key( $before, $items ) ), 'unchanged' => 0 ];
		foreach ( $items as $key => $item ) {
			if ( ! isset( $before[ $key ] ) ) {
				++$counts['created'];
			} else {
				++$counts[ CanonicalJson::encode( $before[ $key ] ) === CanonicalJson::encode( $item ) ? 'unchanged' : 'updated' ];
			}
		}
		$this->store->replace( $kind, [ 'source' => $source, 'generated_at' => $generated, 'items' => $items ] );

		return $counts;
	}

	/**
	 * @return array{string, array<string, mixed>}
	 */
	private static function place( Input $row ): array {
		$id = $row->required_text( 'id' );

		return [
			$id,
			self::present(
				[
					'id'              => $id,
					'name'            => $row->text( 'name' ),
					'company'         => $row->required_text( 'company' ),
					'country'         => $row->country( 'country' ) ?? throw HqProblem::invalid( "Place $id needs a country." ),
					'region'          => $row->text( 'region' ),
					'town'            => $row->text( 'town' ),
					'latitude'        => $row->number( 'latitude', -90, 90 ),
					'longitude'       => $row->number( 'longitude', -180, 180 ),
					'opening_hours'   => $row->text( 'opening_hours' ),
					'holiday_list'    => $row->text( 'holiday_list' ),
					'is_pickup_point' => $row->flag( 'is_pickup_point' ),
					'disabled'        => $row->flag( 'disabled' ) ?? false,
				]
			),
		];
	}

	/**
	 * @return array{string, array<string, mixed>}
	 */
	private static function holiday( Input $row ): array {
		$list = $row->required_text( 'holiday_list' );
		$date = $row->date( 'date' ) ?? throw HqProblem::invalid( "A day in $list needs a date." );

		return [ $list . '|' . $date, self::present( [ 'holiday_list' => $list, 'date' => $date, 'description' => $row->text( 'description', 500 ) ] ) ];
	}

	/**
	 * A fact that was not sent stays absent. It is never read as zero, "no" or "allowed".
	 *
	 * @return array{string, array<string, mixed>}
	 */
	private static function product( Input $row ): array {
		$code = $row->required_text( 'product_code' );

		return [
			$code,
			self::present(
				[
					'product_code'            => $code,
					'delivery_class'          => $row->text( 'delivery_class' ),
					'packed_weight_kg'        => $row->number( 'packed_weight_kg', 0.000001, 100000 ),
					'packed_length_cm'        => $row->number( 'packed_length_cm', 0.000001, 100000 ),
					'packed_width_cm'         => $row->number( 'packed_width_cm', 0.000001, 100000 ),
					'packed_height_cm'        => $row->number( 'packed_height_cm', 0.000001, 100000 ),
					'flags'                   => $row->texts( 'flags', count( self::FLAGS ), self::FLAGS ),
					'fulfilment_availability' => $row->one_of( 'fulfilment_availability', array_column( FulfilmentAvailability::cases(), 'value' ) ),
					'pickup_allowed'          => $row->flag( 'pickup_allowed' ),
					'lead_time_days'          => $row->whole_number( 'lead_time_days', 0, 3650 ),
					'origin_id'               => $row->text( 'origin_id' ),
					'disabled'                => $row->flag( 'disabled' ) ?? false,
				]
			),
		];
	}

	/**
	 * @param array<string, mixed> $item
	 *
	 * @return array<string, mixed>
	 */
	private static function present( array $item ): array {
		return array_filter( $item, static fn ( mixed $value ): bool => null !== $value );
	}
}
