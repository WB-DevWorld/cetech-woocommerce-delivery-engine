<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Api\DeliveryOptions;

use CetechDeliveryEngine\Application\Api\ApiCollectionPage;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;

/**
 * Read model for the public `GET /delivery-options`: the active Delivery Options with their public
 * label and description only, in the store's display order.
 *
 * Never projected: internal codes and names, carrier settings, processing and transit days, prices,
 * tax class, rates or costs. An option without a public label is left out rather than shown under
 * its internal name.
 */
final class DeliveryOptionsReadModel {

	public const DEFAULT_PER_PAGE = 20;

	public const MAX_PER_PAGE = 100;

	/** The repository's own list ceiling. */
	private const READ_LIMIT = 500;

	public function __construct( private readonly DeliveryOfferRepositoryInterface $offers ) {
	}

	public function page( int $page = 1, int $per_page = self::DEFAULT_PER_PAGE ): ApiCollectionPage {
		$page     = max( 1, $page );
		$per_page = max( 1, min( self::MAX_PER_PAGE, $per_page ) );
		$options  = [];
		foreach ( $this->offers->list( [ 'status' => RecordStatus::Active->value, 'limit' => self::READ_LIMIT ] ) as $row ) {
			$id    = (int) ( $row['id'] ?? 0 );
			$label = self::text( $row['public_label'] ?? null );
			if ( $id <= 0 || null === $label || RecordStatus::Active->value !== (string) ( $row['status'] ?? '' ) ) {
				continue;
			}
			$options[] = [
				'priority' => (int) ( $row['display_priority'] ?? 100 ),
				'option'   => [
					'id'          => $id,
					'label'       => $label,
					'description' => self::text( $row['public_description'] ?? null ),
				],
			];
		}
		usort( $options, static fn ( array $a, array $b ): int => [ $a['priority'], $a['option']['id'] ] <=> [ $b['priority'], $b['option']['id'] ] );

		$items = array_map( static fn ( array $o ): array => $o['option'], array_slice( $options, ( $page - 1 ) * $per_page, $per_page ) );

		return new ApiCollectionPage( $items, count( $options ), $page, $per_page );
	}

	private static function text( mixed $value ): ?string {
		$value = is_string( $value ) ? trim( wp_strip_all_tags( $value ) ) : '';

		return '' === $value ? null : $value;
	}
}
