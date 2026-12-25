<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\Returns;

use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;

/**
 * What the shop promises about returns. As shipped it promises nothing, and customers then see nothing.
 */
final class ReturnPolicy {

	public const MAX_DAYS = 365;
	public const TEXT_MAX = 2000;

	/** The shop pays when it sent the wrong goods, or damaged or faulty ones. Otherwise the customer pays. */
	public const PAYER_BY_FAULT = 'by_fault';

	public const PAYERS = [ '', self::PAYER_BY_FAULT, 'shop', 'customer' ];

	/**
	 * @param int    $days             Days after the customer received the goods. 0 promises no number of days.
	 * @param bool   $change_of_mind   Whether that also covers goods with nothing wrong with them.
	 * @param string $excluded         Goods that can't come back, as the shop words it.
	 * @param string $text             Anything else customers should read.
	 * @param bool   $refund_all_if_fee_refused Tells staff only: refund everything when a customer refuses the onward price at a station.
	 */
	public function __construct(
		public readonly int $days = 0,
		public readonly bool $change_of_mind = false,
		public readonly string $payer = '',
		public readonly string $excluded = '',
		public readonly string $text = '',
		public readonly bool $refund_all_if_fee_refused = false
	) {
	}

	/** @param array<array-key, mixed> $stored */
	public static function from_array( array $stored ): self {
		$payer = $stored['payer'] ?? '';

		return new self(
			is_numeric( $stored['days'] ?? null ) ? max( 0, min( self::MAX_DAYS, (int) $stored['days'] ) ) : 0,
			! empty( $stored['change_of_mind'] ),
			is_string( $payer ) && in_array( $payer, self::PAYERS, true ) ? $payer : '',
			self::words( $stored['excluded'] ?? '' ),
			self::words( $stored['text'] ?? '' ),
			! empty( $stored['refund_all_if_fee_refused'] )
		);
	}

	/** @return array<string, int|bool|string> */
	public function to_array(): array {
		return get_object_vars( $this );
	}

	/** @return list<string> What the customer reads. Empty when nothing is promised. */
	public function sentences(): array {
		$out = [];
		if ( $this->days > 0 ) {
			$out[] = sprintf(
				$this->change_of_mind
					/* translators: %d: number of days */
					? _n( 'You can return goods within %d day after you receive them.', 'You can return goods within %d days after you receive them.', $this->days, 'cetech-woocommerce-delivery-engine' )
					/* translators: %d: number of days */
					: _n( 'You can return goods that are wrong, damaged or faulty within %d day after you receive them.', 'You can return goods that are wrong, damaged or faulty within %d days after you receive them.', $this->days, 'cetech-woocommerce-delivery-engine' ),
				$this->days
			);
			$out[] = match ( $this->payer ) {
				self::PAYER_BY_FAULT => $this->change_of_mind
					? __( 'We pay for the return when the goods are wrong, damaged or faulty. Otherwise you pay for it.', 'cetech-woocommerce-delivery-engine' )
					: __( 'We pay for the return.', 'cetech-woocommerce-delivery-engine' ),
				'shop'     => __( 'We pay for the return.', 'cetech-woocommerce-delivery-engine' ),
				'customer' => __( 'You pay for the return.', 'cetech-woocommerce-delivery-engine' ),
				default    => '',
			};
		}
		if ( '' !== $this->excluded ) {
			/* translators: %s: the goods, in the shop's own words */
			$out[] = sprintf( __( 'These goods can’t be returned: %s', 'cetech-woocommerce-delivery-engine' ), StorefrontLanguage::return_text( $this->excluded ) );
		}
		$out[] = StorefrontLanguage::return_text( $this->text );

		return array_values( array_filter( $out, static fn ( string $sentence ): bool => '' !== $sentence ) );
	}

	/** A first answer for staff, who may choose another. */
	public function payer_for( ReturnReason $reason ): ReturnPayer {
		if ( $reason->is_undelivered() ) {
			return ReturnPayer::Undecided;
		}
		$fault = in_array( $reason, [ ReturnReason::WrongItem, ReturnReason::Damaged, ReturnReason::Faulty ], true );

		return match ( $this->payer ) {
			'shop'               => ReturnPayer::Shop,
			'customer'           => ReturnPayer::Customer,
			self::PAYER_BY_FAULT => $fault ? ReturnPayer::Shop : ( ReturnReason::ChangedMind === $reason ? ReturnPayer::Customer : ReturnPayer::Undecided ),
			default              => ReturnPayer::Undecided,
		};
	}

	/** The last day on which the customer may ask, or null when no number of days was promised. */
	public function last_day( \DateTimeImmutable $received ): ?\DateTimeImmutable {
		return $this->days > 0 ? $received->modify( '+' . $this->days . ' days' ) : null;
	}

	private static function words( mixed $raw ): string {
		return is_string( $raw ) ? mb_substr( trim( $raw ), 0, self::TEXT_MAX ) : '';
	}
}
