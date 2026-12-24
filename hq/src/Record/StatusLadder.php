<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Record;

use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\Input;

/**
 * What a delivery group's events say about where it is now.
 *
 * Every event is kept. The status is the one that happened last, not the one that arrived last, so
 * a late message never moves a delivery backwards. Once a group has ended, a later event does not
 * reopen it: it marks the group for a person to look at.
 */
final class StatusLadder {

	/** Status => step, used only to order two events with the same time. */
	public const STEPS = [
		'packed'               => 1,
		'ready_for_collection' => 2,
		'handed_to_courier'    => 2,
		'out_for_delivery'     => 3,
		'failed_attempt'       => 4,
		'delivered'            => 5,
		'collected'            => 5,
		'returned_to_origin'   => 5,
		'cancelled'            => 5,
	];

	private const ENDED = [ 'delivered', 'collected', 'returned_to_origin', 'cancelled' ];

	private const PICKUP_ONLY = [ 'ready_for_collection', 'collected' ];

	private const EITHER = [ 'packed', 'cancelled' ];

	/** Clocks differ a little between systems; a status from further ahead is a mistake. */
	private const CLOCK_ALLOWANCE = '+5 minutes';

	/**
	 * @param array<string, mixed>       $body
	 * @param list<array<string, mixed>> $groups The record's frozen groups.
	 *
	 * @return array<string, mixed>
	 */
	public static function read( array $body, array $groups, \DateTimeImmutable $now ): array {
		$input  = new Input( $body, [ 'event_id', 'group_id', 'status', 'at', 'source_document', 'courier', 'tracking_url', 'note', 'actual_cost' ] );
		$group  = $input->required_text( 'group_id' );
		$choice = array_column( $groups, 'fulfilment_choice', 'group_id' )[ $group ] ?? throw HqProblem::invalid( 'The record has no group with this group_id.' );
		$status = $input->one_of( 'status', array_keys( self::STEPS ) ) ?? throw HqProblem::invalid( 'status is required.' );
		if ( ! in_array( $status, self::EITHER, true ) && in_array( $status, self::PICKUP_ONLY, true ) !== ( FulfilmentChoice::StorePickup->value === $choice ) ) {
			throw HqProblem::invalid( "A $choice group cannot be $status." );
		}
		$at = $input->moment( 'at' ) ?? throw HqProblem::invalid( 'at is required.' );
		if ( $at > $now->modify( self::CLOCK_ALLOWANCE ) ) {
			throw HqProblem::invalid( 'at is in the future.' );
		}
		$url = $input->text( 'tracking_url', 1000 );
		if ( null !== $url && 1 !== preg_match( '~\Ahttps?://[^\s<>"\']+\z~i', $url ) ) {
			throw HqProblem::invalid( 'tracking_url must be a web address.' );
		}

		return array_filter(
			[
				'event_id'        => $input->required_text( 'event_id' ),
				'group_id'        => $group,
				'status'          => $status,
				'at'              => $at->format( 'Y-m-d\TH:i:s\Z' ),
				'source_document' => $input->text( 'source_document' ),
				'courier'         => $input->text( 'courier' ),
				'tracking_url'    => $url,
				'note'            => $input->text( 'note', 500 ),
				'actual_cost'     => $input->money( 'actual_cost' )?->to_array(),
			],
			static fn ( mixed $value ): bool => null !== $value
		);
	}

	/**
	 * @param list<array<string, mixed>> $events One group's events, in the order they were received.
	 *
	 * @return array{event_id: string, status: string, at: string, needs_attention: bool}|null
	 */
	public static function state( array $events ): ?array {
		usort( $events, static fn ( array $a, array $b ): int => [ $a['at'], self::STEPS[ $a['status'] ] ] <=> [ $b['at'], self::STEPS[ $b['status'] ] ] );
		$current   = null;
		$attention = false;
		foreach ( $events as $event ) {
			if ( null !== $current && in_array( $current['status'], self::ENDED, true ) ) {
				// The same ending reported twice is not news.
				$attention = $attention || $event['status'] !== $current['status'];
				continue;
			}
			$current = $event;
		}

		return null === $current ? null : [
			'event_id'        => $current['event_id'],
			'status'          => $current['status'],
			'at'              => $current['at'],
			'needs_attention' => $attention,
		];
	}
}
