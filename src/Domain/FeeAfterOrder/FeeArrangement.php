<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\FeeAfterOrder;

/**
 * The agreement about one order's delivery fee: what was offered, what the customer answered, and
 * who did it when. Each step returns a new copy, or refuses.
 *
 * It decides nothing about money that was already paid. A refund is always a person's decision.
 */
final class FeeArrangement {

	public const FORMAT = 1;

	public const BY_CUSTOMER = 'customer';

	private const MAX_HISTORY = 50;

	/**
	 * @param array{id: int, name: string, address: string}|null                    $pickup
	 * @param list<array{at: int, event: string, by: string, amount: string|null}> $history
	 */
	private function __construct(
		public readonly FeeStatus $status,
		public readonly int $offer_number = 0,
		public readonly ?string $amount = null,
		public readonly string $note = '',
		public readonly ?int $valid_until = null,
		public readonly int $fee_order_id = 0,
		public readonly ?array $pickup = null,
		public readonly array $history = []
	) {
	}

	public static function start( int $now ): self {
		return ( new self( FeeStatus::WaitingForOffer ) )->with( [], $now, 'started', self::BY_CUSTOMER );
	}

	/** Staff name a fee, or a new one. Zero means that this delivery is free after all. */
	public function offer( string $amount, string $note, ?int $valid_until, int $now, string $by ): self {
		$this->only_from( FeeStatus::WaitingForOffer, FeeStatus::Offered, FeeStatus::Declined, FeeStatus::Closed );

		if ( 1 !== preg_match( '/\A(0|[1-9][0-9]{0,9})(\.[0-9]{1,4})?\z/D', $amount ) ) {
			throw new FeeArrangementRefused( FeeArrangementRefused::BAD_AMOUNT );
		}

		return $this->with(
			[
				'status'       => FeeStatus::Offered,
				'offer_number' => $this->offer_number + 1,
				'amount'       => $amount,
				'note'         => $note,
				'valid_until'  => $valid_until,
				'fee_order_id' => 0,
				'pickup'       => null,
			],
			$now,
			'offered',
			$by
		);
	}

	/** The number proves which offer was on the customer's screen, so nobody agrees to a fee they did not see. */
	public function accept( int $offer_number, int $now, string $by ): self {
		$this->only_from( FeeStatus::Offered );

		if ( $offer_number !== $this->offer_number ) {
			throw new FeeArrangementRefused( FeeArrangementRefused::OFFER_CHANGED );
		}

		if ( self::BY_CUSTOMER === $by && $this->has_ended( $now ) ) {
			throw new FeeArrangementRefused( FeeArrangementRefused::OFFER_ENDED );
		}

		return $this->with( [ 'status' => FeeStatus::Accepted ], $now, 'accepted', $by );
	}

	public function with_fee_order( int $fee_order_id ): self {
		$this->only_from( FeeStatus::Accepted );

		return $this->with( [ 'fee_order_id' => $fee_order_id ] );
	}

	public function settle( int $now, string $by ): self {
		$this->only_from( FeeStatus::Accepted );

		return $this->with( [ 'status' => FeeStatus::Settled ], $now, 'settled', $by );
	}

	/** The payment was called off before it was made, so the customer can answer again. */
	public function withdraw_acceptance( int $now, string $by ): self {
		$this->only_from( FeeStatus::Accepted );

		return $this->with( [ 'status' => FeeStatus::Offered, 'fee_order_id' => 0 ], $now, 'acceptance_withdrawn', $by );
	}

	/** @param array{id: int, name: string, address: string} $pickup */
	public function collect( array $pickup, int $now, string $by ): self {
		$this->only_from( FeeStatus::WaitingForOffer, FeeStatus::Offered, FeeStatus::Accepted, FeeStatus::Declined );

		if ( $pickup['id'] <= 0 ) {
			throw new FeeArrangementRefused( FeeArrangementRefused::NO_PLACE );
		}

		return $this->with( [ 'status' => FeeStatus::Collecting, 'pickup' => $pickup, 'fee_order_id' => 0 ], $now, 'collecting', $by );
	}

	public function decline( int $now, string $by ): self {
		$this->only_from( FeeStatus::WaitingForOffer, FeeStatus::Offered, FeeStatus::Accepted );

		return $this->with( [ 'status' => FeeStatus::Declined, 'fee_order_id' => 0 ], $now, 'declined', $by );
	}

	/** The paid fee stays named, so staff can find it when they decide about the money. */
	public function close( int $now, string $by ): self {
		return FeeStatus::Closed === $this->status ? $this : $this->with( [ 'status' => FeeStatus::Closed ], $now, 'closed', $by );
	}

	/** The note may name the customer. What was agreed stays, as the price in the order does. */
	public function without_note(): self {
		return $this->with( [ 'note' => '' ] );
	}

	public function has_ended( int $now ): bool {
		return FeeStatus::Offered === $this->status && null !== $this->valid_until && $now > $this->valid_until;
	}

	public function is_free(): bool {
		return null !== $this->amount && 0.0 === (float) $this->amount;
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return [
			'format'       => self::FORMAT,
			'status'       => $this->status->value,
			'offer_number' => $this->offer_number,
			'amount'       => $this->amount,
			'note'         => $this->note,
			'valid_until'  => $this->valid_until,
			'fee_order_id' => $this->fee_order_id,
			'pickup'       => $this->pickup,
			'history'      => $this->history,
		];
	}

	/** Null when this is not something the plugin wrote. */
	public static function from_array( mixed $data ): ?self {
		$status = is_array( $data ) && self::FORMAT === ( $data['format'] ?? null ) ? FeeStatus::tryFrom( (string) ( $data['status'] ?? '' ) ) : null;

		if ( null === $status ) {
			return null;
		}

		$pickup  = is_array( $data['pickup'] ?? null ) ? $data['pickup'] : null;
		$history = [];

		foreach ( is_array( $data['history'] ?? null ) ? $data['history'] : [] as $entry ) {
			if ( is_array( $entry ) ) {
				$history[] = [
					'at'     => (int) ( $entry['at'] ?? 0 ),
					'event'  => (string) ( $entry['event'] ?? '' ),
					'by'     => (string) ( $entry['by'] ?? '' ),
					'amount' => isset( $entry['amount'] ) ? (string) $entry['amount'] : null,
				];
			}
		}

		return new self(
			$status,
			max( 0, (int) ( $data['offer_number'] ?? 0 ) ),
			isset( $data['amount'] ) ? (string) $data['amount'] : null,
			(string) ( $data['note'] ?? '' ),
			isset( $data['valid_until'] ) ? (int) $data['valid_until'] : null,
			max( 0, (int) ( $data['fee_order_id'] ?? 0 ) ),
			null === $pickup ? null : [ 'id' => (int) ( $pickup['id'] ?? 0 ), 'name' => (string) ( $pickup['name'] ?? '' ), 'address' => (string) ( $pickup['address'] ?? '' ) ],
			$history
		);
	}

	private function only_from( FeeStatus ...$allowed ): void {
		if ( ! in_array( $this->status, $allowed, true ) ) {
			throw new FeeArrangementRefused( FeeArrangementRefused::WRONG_STEP );
		}
	}

	/** @param array<string, mixed> $changes */
	private function with( array $changes, int $now = 0, string $event = '', string $by = '' ): self {
		$next    = array_merge( get_object_vars( $this ), $changes );
		$history = $this->history;

		if ( '' !== $event ) {
			$history[] = [ 'at' => $now, 'event' => $event, 'by' => $by, 'amount' => $next['amount'] ];
		}

		return new self( $next['status'], $next['offer_number'], $next['amount'], $next['note'], $next['valid_until'], $next['fee_order_id'], $next['pickup'], array_slice( $history, -self::MAX_HISTORY ) );
	}
}
