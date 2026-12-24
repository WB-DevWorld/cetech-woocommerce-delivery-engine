<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Quote;

use CetechDeliveryEngine\Domain\Enum\FulfilmentChoice;
use CetechDeliveryHq\Contract\CanonicalJson;
use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Contract\Input;
use CetechDeliveryHq\Contract\MinorMoney;

/**
 * A cart to price. A line's seller never changes a price: it only decides which company books the
 * delivery charge.
 */
final class QuoteRequest {

	public const MAX_LINES = 200;

	private const DESTINATION = [ 'country', 'region', 'town', 'postcode', 'digital_address', 'landmark' ];

	private const LINE = [ 'line_key', 'product_code', 'quantity', 'fulfilment_choice', 'offer_id', 'seller' ];

	/**
	 * @param array{country: string, region: ?string, town: ?string, postcode: ?string} $destination
	 * @param array<string, array{product_code: string, quantity: int, fulfilment_choice: ?string, offer_id: ?string, seller: ?string}> $lines By line key.
	 * @param ?MinorMoney $subtotal What the goods cost, as the shop says. Only free delivery from an order value reads it.
	 */
	private function __construct(
		public readonly string $channel,
		public readonly string $currency,
		public readonly array $destination,
		public readonly array $lines,
		public readonly ?MinorMoney $subtotal = null
	) {
	}

	/**
	 * @param array<string, mixed> $body
	 */
	public static function from_array( array $body ): self {
		$input = new Input( $body, [ 'channel', 'market', 'currency', 'destination', 'payment_method', 'cart_subtotal', 'lines' ] );
		// Read for their form only: no rule uses them yet.
		$input->text( 'market' );
		$input->text( 'payment_method' );
		$currency = $input->currency( 'currency' ) ?? throw HqProblem::invalid( 'currency is required.' );
		$subtotal = $input->money( 'cart_subtotal' );
		if ( null !== $subtotal && $subtotal->currency !== $currency ) {
			throw HqProblem::invalid( 'cart_subtotal must be in the currency of the cart.', 'cart_subtotal' );
		}

		return new self( $input->required_text( 'channel' ), $currency, self::destination( $input ), self::lines( $input ), $subtotal );
	}

	/** The same cart with a seller on every line that named none. */
	public function with_default_seller( ?string $seller ): self {
		$lines = array_map( static fn ( array $line ): array => [ 'seller' => $line['seller'] ?? $seller ] + $line, $this->lines );

		return new self( $this->channel, $this->currency, $this->destination, $lines, $this->subtotal );
	}

	/**
	 * One product at one destination, for the product page.
	 *
	 * @param array<string, string> $query
	 */
	public static function for_product( array $query, string $currency ): self {
		$input    = new Input( $query, [ 'channel', 'product_code', 'quantity', 'currency', 'country', 'region', 'town', 'postcode' ] );
		$quantity = $input->matching( 'quantity', '/\A[1-9][0-9]{0,4}\z/', 'a whole number from 1 to 99999' ) ?? '1';

		return new self(
			$input->required_text( 'channel' ),
			$currency,
			self::place( $input ),
			[ 'product' => [ 'product_code' => $input->required_text( 'product_code' ), 'quantity' => (int) $quantity, 'fulfilment_choice' => null, 'offer_id' => null, 'seller' => null ] ]
		);
	}

	/**
	 * What HQ priced, as one hash. A landmark or digital address guides the rider and never sets a
	 * price, so it is left out: correcting one does not void a quote.
	 */
	public function cart_hash(): string {
		return hash( 'sha256', CanonicalJson::encode( $this->to_array() ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return [
			'channel'       => $this->channel,
			'currency'      => $this->currency,
			'destination'   => $this->destination,
			'cart_subtotal' => $this->subtotal?->to_array(),
			'lines'         => array_map(
				static fn ( int|string $key, array $line ): array => [ 'line_key' => (string) $key ] + $line,
				array_keys( $this->sorted_lines() ),
				$this->sorted_lines()
			),
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function sorted_lines(): array {
		$lines = $this->lines;
		ksort( $lines, SORT_STRING );

		return $lines;
	}

	/**
	 * @return array{country: string, region: ?string, town: ?string, postcode: ?string}
	 */
	private static function destination( Input $input ): array {
		$destination = $input->object( 'destination', self::DESTINATION ) ?? throw HqProblem::invalid( 'destination is required.' );
		$destination->text( 'digital_address' );
		$destination->text( 'landmark', 500 );

		return self::place( $destination );
	}

	/**
	 * @return array{country: string, region: ?string, town: ?string, postcode: ?string}
	 */
	private static function place( Input $input ): array {
		return [
			'country'  => $input->country( 'country' ) ?? throw HqProblem::invalid( 'The destination country is required.' ),
			'region'   => $input->text( 'region' ),
			'town'     => $input->text( 'town' ),
			'postcode' => $input->text( 'postcode' ),
		];
	}

	/**
	 * @return array<string, array{product_code: string, quantity: int, fulfilment_choice: ?string, offer_id: ?string, seller: ?string}>
	 */
	private static function lines( Input $input ): array {
		$lines = [];
		foreach ( $input->objects( 'lines', self::LINE, self::MAX_LINES ) ?? [] as $row ) {
			$key = $row->required_text( 'line_key' );
			if ( isset( $lines[ $key ] ) ) {
				throw HqProblem::invalid( "lines has the same line_key twice: $key." );
			}
			$lines[ $key ] = [
				'product_code'      => $row->required_text( 'product_code' ),
				'quantity'          => $row->whole_number( 'quantity', 1, 99999 ) ?? throw HqProblem::invalid( "Line $key needs a quantity." ),
				'fulfilment_choice' => $row->one_of( 'fulfilment_choice', array_column( FulfilmentChoice::cases(), 'value' ) ),
				'offer_id'          => $row->text( 'offer_id' ),
				'seller'            => $row->text( 'seller' ),
			];
		}
		if ( [] === $lines ) {
			throw HqProblem::invalid( 'lines needs at least one line.' );
		}

		return $lines;
	}
}
