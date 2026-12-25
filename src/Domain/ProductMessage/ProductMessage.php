<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Domain\ProductMessage;

/**
 * One short message that customers see with a product, such as "Pre-order".
 *
 * It says something about the product and decides nothing: not the price, the stock, the delivery
 * options or the shipment. The id never changes. The version goes up with every change, so an order
 * can say which wording it was placed with.
 */
final readonly class ProductMessage {

	public const TEXT_MAX = 60;

	public const ON_PRODUCT = 'product';
	public const ON_LISTS   = 'lists';
	public const ON_CART    = 'cart';
	public const ON_ORDER   = 'order';
	public const PLACES     = [ self::ON_PRODUCT, self::ON_LISTS, self::ON_CART, self::ON_ORDER ];

	public const IN_STOCK     = 'in_stock';
	public const BACKORDER    = 'backorder';
	public const OUT_OF_STOCK = 'out_of_stock';
	public const STOCK        = [ self::IN_STOCK, self::BACKORDER, self::OUT_OF_STOCK ];

	/**
	 * @param string       $text       Empty: the standard words of the kind.
	 * @param int|null     $starts_at  Unix time. Null: at once.
	 * @param int|null     $ends_at    Unix time from which it is no longer shown. Null: no end.
	 * @param list<string> $places     Where customers see it.
	 * @param bool         $automatic  Shown on every product that fits the conditions. Otherwise only where staff choose it.
	 * @param list<string> $types      Availability types. Empty: every type.
	 * @param list<int>    $categories Product categories, subcategories included. Empty: every category.
	 * @param list<string> $stock      Stock states. Empty: every state.
	 */
	public function __construct(
		public string $id,
		public int $version,
		public ProductMessageKind $kind,
		public string $text,
		public ?ProductMessageWait $wait,
		public bool $active,
		public ?int $starts_at,
		public ?int $ends_at,
		public array $places,
		public bool $automatic,
		public array $types,
		public array $categories,
		public array $stock
	) {
		if ( 1 !== preg_match( '/\A[a-z0-9]{8}\z/D', $id ) || $version < 1 || mb_strlen( $text ) > self::TEXT_MAX
			|| ( null !== $starts_at && null !== $ends_at && $ends_at <= $starts_at )
			|| ( null === $wait && $kind->needs_wait() )
			|| ( '' === $text && ! $kind->needs_wait() )
			|| [] !== array_diff( $places, self::PLACES ) || [] !== array_diff( $stock, self::STOCK ) ) {
			throw new \InvalidArgumentException( 'Invalid product message.' );
		}
	}

	/** @param string $today The shop's calendar day, as 2027-01-15. */
	public function is_shown_at( int $now, string $today ): bool {
		return $this->active
			&& ( null === $this->starts_at || $now >= $this->starts_at )
			&& ( null === $this->ends_at || $now < $this->ends_at )
			// "Available from 15 January" is no longer true on 15 January.
			&& ( null === $this->wait?->available_from || $today < $this->wait->available_from );
	}

	public function fits( ProductMessageFacts $facts ): bool {
		if ( ! $this->automatic ) {
			return false;
		}
		if ( [] !== $this->categories && [] === array_intersect( $this->categories, $facts->categories() ) ) {
			return false;
		}
		if ( [] !== $this->stock && ! in_array( $facts->stock(), $this->stock, true ) ) {
			return false;
		}
		if ( [] === $this->types ) {
			return true;
		}
		$types = $facts->types();

		// A product can be sold in more than one way. The message must be true for each of them.
		return [] !== $types && [] === array_diff( $types, $this->types );
	}

	public function is_shown_on( string $place ): bool {
		return in_array( $place, $this->places, true );
	}

	/** @return array<string, mixed> */
	public function to_array(): array {
		return [
			'id'         => $this->id,
			'version'    => $this->version,
			'kind'       => $this->kind->value,
			'text'       => $this->text,
			'wait'       => $this->wait?->to_array(),
			'active'     => $this->active,
			'starts_at'  => $this->starts_at,
			'ends_at'    => $this->ends_at,
			'places'     => $this->places,
			'automatic'  => $this->automatic,
			'types'      => $this->types,
			'categories' => $this->categories,
			'stock'      => $this->stock,
		];
	}

	/** Null when the saved data can't be used. One broken message must not take a shop page down. */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) ) {
			return null;
		}
		$list = static fn ( string $key ): array => array_values( array_filter( is_array( $data[ $key ] ?? null ) ? $data[ $key ] : [], 'is_scalar' ) );
		$time = static fn ( string $key ): ?int => is_int( $data[ $key ] ?? null ) ? $data[ $key ] : null;
		try {
			return new self(
				(string) ( $data['id'] ?? '' ),
				(int) ( $data['version'] ?? 0 ),
				ProductMessageKind::from( (string) ( $data['kind'] ?? '' ) ),
				(string) ( $data['text'] ?? '' ),
				ProductMessageWait::from_array( $data['wait'] ?? null ),
				true === ( $data['active'] ?? false ),
				$time( 'starts_at' ),
				$time( 'ends_at' ),
				array_map( 'strval', $list( 'places' ) ),
				true === ( $data['automatic'] ?? false ),
				array_map( 'strval', $list( 'types' ) ),
				array_map( 'intval', $list( 'categories' ) ),
				array_map( 'strval', $list( 'stock' ) )
			);
		} catch ( \Throwable ) {
			return null;
		}
	}
}
