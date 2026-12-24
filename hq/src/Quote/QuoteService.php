<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Quote;

use CetechDeliveryHq\Contract\HqProblem;
use CetechDeliveryHq\Rules\RuleSet;
use CetechDeliveryHq\Store\MasterStore;
use CetechDeliveryHq\Store\QuoteStore;
use CetechDeliveryHq\Store\RuleSetStore;

/** `POST /quotes` and `GET /options`. */
final class QuoteService {

	/**
	 * @param \Closure(): string $new_id
	 */
	public function __construct(
		private readonly RuleSetStore $rule_sets,
		private readonly MasterStore $masters,
		private readonly QuoteStore $quotes,
		private readonly \Closure $new_id
	) {
	}

	/**
	 * @param array<string, mixed> $body
	 *
	 * @return array<string, mixed>
	 */
	public function quote( array $body, \DateTimeImmutable $now ): array {
		$request = QuoteRequest::from_array( $body );
		$rules   = $this->rules();
		$channel = self::open_channel( $rules, $request->channel );
		self::check_currency( $channel, $request->currency );

		$cart    = $request->with_default_seller( $channel['sellers'][0] ?? null );
		$priced  = ( new Pricer( $rules, $this->masters ) )->price( $cart );
		$status  = [] === $priced['unpriced'] ? 'priced' : ( [] === $priced['groups'] ? 'not_deliverable' : 'partly_priced' );
		$quote   = [
			'quote_id'         => ( $this->new_id )(),
			'status'           => $status,
			'payable'          => 'priced' === $status,
			'mode'             => 'live',
			'currency'         => $request->currency,
			'expires_at'       => $now->modify( '+' . $channel['quote_minutes'] . ' minutes' )->format( 'Y-m-d\TH:i:s\Z' ),
			'cart_hash'        => $request->cart_hash(),
			'groups'           => $priced['groups'],
			'total'            => $priced['total']->to_array( $channel['tax_inclusive'] ),
			'unpriced_lines'   => $priced['unpriced'],
			'rule_set_version' => $rules->version,
		];
		$this->quotes->save( $quote['quote_id'], [ 'channel' => $request->channel, 'quote' => $quote, 'request' => $cart->to_array() ] );

		return $quote;
	}

	/**
	 * @param array<string, string> $query
	 *
	 * @return array<string, mixed>
	 */
	public function options( array $query ): array {
		$rules    = $this->rules();
		$channel  = self::open_channel( $rules, (string) ( $query['channel'] ?? '' ) );
		$currency = (string) ( $query['currency'] ?? $channel['currencies'][0] );
		self::check_currency( $channel, $currency );
		$request = QuoteRequest::for_product( $query, $currency );
		$found   = ( new Pricer( $rules, $this->masters ) )->options( $request );
		if ( 'product_unknown' === $found['reason'] ) {
			throw new HqProblem( 'unknown_product', 'HQ has no facts for this product yet.' );
		}
		$answer = [
			'product_code' => $request->lines['product']['product_code'],
			'currency'     => $currency,
			'offers'       => $found['offers'],
		];
		if ( null !== $found['reason'] ) {
			$answer['not_available_reason'] = $found['reason'];
		}

		return $answer;
	}

	/** The rule set, or a refusal: with no published rules HQ cannot answer, and says so. */
	public function rules(): RuleSet {
		return $this->rule_sets->current() ?? throw new HqProblem( 'hq_paused', 'No delivery rules are published.' );
	}

	/**
	 * @return array{enabled: bool, currencies: list<string>, countries: list<string>, quote_minutes: int, tax_inclusive: ?bool, sellers: list<string>, delivery_company: ?string}
	 */
	public static function open_channel( RuleSet $rules, string $code ): array {
		$channel = $rules->channel( $code );
		if ( null === $channel || ! $channel['enabled'] ) {
			throw new HqProblem( 'unknown_channel', 'This channel is not set up in HQ, or is switched off.' );
		}

		return $channel;
	}

	/**
	 * @param array{currencies: list<string>} $channel
	 */
	private static function check_currency( array $channel, string $currency ): void {
		if ( ! in_array( $currency, $channel['currencies'], true ) ) {
			throw HqProblem::invalid( 'This channel does not sell in that currency. HQ never converts a price.' );
		}
	}
}
