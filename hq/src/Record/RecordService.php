<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Record;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\Input;
use CetechDeliveryHq\Contract\MinorMoney;
use CetechDeliveryHq\Quote\QuoteRequest;
use CetechDeliveryHq\Store\QuoteStore;
use CetechDeliveryHq\Store\RecordStore;

/**
 * Freezes an order's delivery record and answers whether the shop charged what HQ quoted. The
 * record is written once. A mismatch does not stop it: the order exists, and staff need to see it.
 */
final class RecordService {

	public const SNAPSHOT_FORMAT = 'cetech-hq-snapshot/1';

	public const MISMATCHES = [ 'amount_differs', 'currency_differs', 'cart_changed', 'quote_expired', 'not_fully_priced' ];

	/**
	 * @param \Closure(): string $new_id
	 */
	public function __construct(
		private readonly QuoteStore $quotes,
		private readonly RecordStore $records,
		private readonly \Closure $new_id
	) {
	}

	/**
	 * @param array<string, mixed> $body
	 *
	 * @return array{record_id: string, match: bool, mismatches: list<string>, record: array<string, mixed>}
	 */
	public function confirm( string $quote_id, array $body, \DateTimeImmutable $now ): array {
		$input   = new Input( $body, [ 'channel', 'store_order_id', 'charged_total', 'cart_hash', 'cart_subtotal', 'destination', 'lines', 'recipient' ] );
		$channel = $input->required_text( 'channel' );
		$order   = $input->required_text( 'store_order_id' );
		$charged = $input->money( 'charged_total' ) ?? throw HqProblem::invalid( 'charged_total is required.' );
		$hash    = $input->required_text( 'cart_hash' );
		$input->money( 'cart_subtotal' );
		// Checked for its form and then dropped: nothing in this version needs the customer's details.
		$recipient = $input->object( 'recipient', [ 'name', 'phone', 'address_lines' ] );
		$recipient?->text( 'name' );
		$recipient?->text( 'phone' );
		$recipient?->texts( 'address_lines', 10 );

		$entry = $this->quotes->find( $quote_id );
		if ( null === $entry || $entry['channel'] !== $channel ) {
			throw new HqProblem( 'quote_unknown', 'HQ did not make this quote for this channel.' );
		}
		if ( $input->has( 'lines' ) !== $input->has( 'destination' ) ) {
			throw HqProblem::invalid( 'Send lines and destination together, as they were quoted, or neither.' );
		}
		if ( $input->has( 'cart_subtotal' ) && ! $input->has( 'lines' ) ) {
			throw HqProblem::invalid( 'Send cart_subtotal together with lines and destination.', 'cart_subtotal' );
		}
		if ( $input->has( 'lines' ) ) {
			// A subtotal the quote never had did not set its price, so it cannot have changed.
			$quoted   = $entry['request']['cart_subtotal'];
			$subtotal = null === $quoted ? null : ( $body['cart_subtotal'] ?? $quoted );
			$cart     = QuoteRequest::from_array( [ 'channel' => $channel, 'currency' => $entry['quote']['currency'], 'destination' => $body['destination'], 'cart_subtotal' => $subtotal, 'lines' => $body['lines'] ] );
			// The order as it was placed decides, not the hash the shop carried along.
			$hash = hash_equals( $entry['quote']['cart_hash'], $hash ) ? $cart->cart_hash() : $hash;
		}

		$record = $this->records->find_by_order( $channel, $order ) ?? $this->freeze( $entry, $channel, $order, $now );
		if ( $record['quote_id'] !== $quote_id ) {
			throw new HqProblem( 'already_confirmed', 'This order already has a delivery record from another quote.' );
		}
		$mismatches = self::mismatches( $entry['quote'], $charged, $hash, new \DateTimeImmutable( $record['frozen_at'] ) );

		return [
			'record_id'  => $record['record_id'],
			'match'      => [] === $mismatches,
			'mismatches' => $mismatches,
			'record'     => $this->view( $record ),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public function read( string $channel, string $store_order_id ): array {
		return $this->view( $this->records->find_by_order( $channel, $store_order_id ) ?? throw new HqProblem( 'record_unknown', 'This order has no delivery record.' ) );
	}

	/**
	 * @param array<string, mixed> $body
	 *
	 * @return array{result: string, needs_attention: bool}
	 */
	public function add_event( string $record_id, array $body, \DateTimeImmutable $now, ?callable $may_use_channel = null ): array {
		$record = $this->records->find( $record_id );
		if ( null === $record || ( null !== $may_use_channel && ! $may_use_channel( $record['channel'] ) ) ) {
			throw new HqProblem( 'record_unknown', 'HQ has no such delivery record.' );
		}
		$event = StatusLadder::read( $body, $record['snapshot']['groups'], $now );
		if ( ! $this->records->add_event( $record_id, $event ) ) {
			return [ 'result' => 'repeat', 'needs_attention' => false ];
		}
		$state = StatusLadder::state( $this->group_events( $record_id, $event['group_id'] ) );

		return [
			'result'          => $state['event_id'] === $event['event_id'] ? 'applied' : 'kept_in_history',
			'needs_attention' => $state['needs_attention'],
		];
	}

	/**
	 * @param array{channel: string, quote: array<string, mixed>, request: array<string, mixed>} $entry
	 *
	 * @return array<string, mixed>
	 */
	private function freeze( array $entry, string $channel, string $order, \DateTimeImmutable $now ): array {
		$quote  = $entry['quote'];
		$frozen = $now->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		$record = [
			'record_id'       => ( $this->new_id )(),
			'channel'         => $channel,
			'store_order_id'  => $order,
			'quote_id'        => $quote['quote_id'],
			'snapshot_format' => self::SNAPSHOT_FORMAT,
			'frozen_at'       => $frozen,
			'snapshot'        => [
				// These names are the engine's order snapshot names, which the Bridge already reads.
				'package_total_delivery_amount' => $quote['total']['amount'],
				'currency_code'                 => $quote['currency'],
				'quote_status'                  => $quote['status'],
				'snapshotted_at'                => $frozen,
				'rule_set_version'              => $quote['rule_set_version'],
				'matching_location'             => $entry['request']['destination'],
				'cart_subtotal'                 => $entry['request']['cart_subtotal'],
				'lines'                         => $entry['request']['lines'],
				'unpriced_lines'                => $quote['unpriced_lines'],
				'groups'                        => array_map(
					static fn ( array $group ): array => array_filter(
						[
							'group_id'                      => $group['group_id'],
							'line_keys'                     => $group['line_keys'],
							'origin_id'                     => $group['origin_id'] ?? null,
							'charged_by'                    => $group['charged_by'] ?? null,
							'offer_id'                      => $group['offer']['offer_id'],
							'shipping_method_label'         => $group['offer']['label'],
							'fulfilment_choice'             => $group['offer']['fulfilment_choice'],
							'is_pickup'                     => 'store_pickup' === $group['offer']['fulfilment_choice'],
							'pickup_point_id'               => $group['offer']['pickup_point_id'] ?? null,
							'estimate_text'                 => $group['offer']['promise']['text'] ?? null,
							'package_total_delivery_amount' => $group['price']['amount'],
						],
						static fn ( mixed $value ): bool => null !== $value
					),
					$quote['groups']
				),
			],
		];
		if ( $this->records->insert( $record ) ) {
			return $record;
		}

		// Another request got there first, or the quote was already spent on another order.
		return $this->records->find_by_order( $channel, $order )
			?? throw new HqProblem( 'already_confirmed', 'This quote was already used by another order.' );
	}

	/**
	 * @param array<string, mixed> $quote
	 *
	 * @return list<string>
	 */
	private static function mismatches( array $quote, MinorMoney $charged, string $hash, \DateTimeImmutable $at ): array {
		$found = [];
		if ( $charged->currency !== $quote['currency'] ) {
			$found[] = 'currency_differs';
		} elseif ( ! $charged->equals( MinorMoney::exact( $quote['total']['amount'], $quote['currency'] ) ) ) {
			$found[] = 'amount_differs';
		}
		if ( ! hash_equals( $quote['cart_hash'], $hash ) ) {
			$found[] = 'cart_changed';
		}
		if ( $at > new \DateTimeImmutable( $quote['expires_at'] ) ) {
			$found[] = 'quote_expired';
		}
		if ( ! $quote['payable'] ) {
			$found[] = 'not_fully_priced';
		}

		return $found;
	}

	/**
	 * @param array<string, mixed> $record
	 *
	 * @return array<string, mixed>
	 */
	private function view( array $record ): array {
		$record['groups_status'] = [];
		foreach ( $record['snapshot']['groups'] as $group ) {
			$state = StatusLadder::state( $this->group_events( $record['record_id'], $group['group_id'] ) );
			if ( null !== $state ) {
				$record['groups_status'][] = [
					'group_id'        => $group['group_id'],
					'status'          => $state['status'],
					'at'              => $state['at'],
					'needs_attention' => $state['needs_attention'],
				];
			}
		}

		return $record;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function group_events( string $record_id, string $group_id ): array {
		return array_values( array_filter( $this->records->events( $record_id ), static fn ( array $event ): bool => $event['group_id'] === $group_id ) );
	}
}
