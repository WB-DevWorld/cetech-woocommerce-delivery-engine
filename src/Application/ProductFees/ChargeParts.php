<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Application\ProductFees;

/**
 * One delivery charge in its three parts, in the currency of the cart. They add up to the charge exactly.
 *
 * The customer sees one amount. The order carries the parts on its delivery line for the accounts.
 */
final class ChargeParts {

	public const META_DELIVERY = '_cetech_de_part_delivery';

	public const META_IMPORT_DUTY = '_cetech_de_part_import_duty';

	public const META_CUSTOMS_FEE = '_cetech_de_part_customs_fee';

	public const META_KEYS = [ self::META_DELIVERY, self::META_IMPORT_DUTY, self::META_CUSTOMS_FEE ];

	/** Amounts with four decimals, rounded to what the shop can charge. */
	public function __construct( public readonly string $delivery, public readonly string $import_duty, public readonly string $customs_fee ) {
	}

	public function total(): string {
		return number_format( (float) $this->delivery + (float) $this->import_duty + (float) $this->customs_fee, 4, '.', '' );
	}

	public function has_import_charges(): bool {
		return (float) $this->import_duty + (float) $this->customs_fee > 0;
	}

	/** @return array<string, string> */
	public function rate_meta(): array {
		return [ self::META_DELIVERY => $this->delivery, self::META_IMPORT_DUTY => $this->import_duty, self::META_CUSTOMS_FEE => $this->customs_fee ];
	}

	/** The customer must know before paying that nothing more is due at the border. */
	public static function with_note( string $text ): string {
		/* translators: %s: a delivery price, or the name of a delivery */
		return sprintf( __( '%s (import duty included)', 'cetech-woocommerce-delivery-engine' ), $text );
	}
}
