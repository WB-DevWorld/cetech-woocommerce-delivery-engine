<?php

declare(strict_types=1);

namespace CetechDeliveryHq\Tests\Support;

use CetechDeliveryHq\Api\Client;
use CetechDeliveryHq\Api\HqApi;
use CetechDeliveryHq\Api\Request;
use CetechDeliveryHq\Api\Response;
use CetechDeliveryHq\Api\Signature;
use CetechDeliveryHq\Master\MasterSets;
use CetechDeliveryHq\Quote\QuoteService;
use CetechDeliveryHq\Record\RecordService;
use CetechDeliveryHq\Rules\RuleSet;
use PHPUnit\Framework\TestCase;

/** A whole HQ in memory, called the way a client calls it. */
abstract class HqTestCase extends TestCase {

	protected const SHOP_KEY = 'shop-key-0123456789abcdef';

	protected const OTHER_KEY = 'other-key-0123456789abcdef';

	protected const BRIDGE_KEY = 'bridge-key-0123456789abcdef';

	protected MemoryStores $stores;

	protected \DateTimeImmutable $now;

	/** @var list<\Throwable> */
	protected array $faults = [];

	private int $ids = 0;

	protected function setUp(): void {
		$this->stores        = new MemoryStores();
		$this->now           = new \DateTimeImmutable( '2027-01-04T09:00:00Z' );
		$this->faults        = [];
		$this->ids           = 0;
		$this->stores->rules = RuleSet::from_array( self::rules() );
		foreach ( [ self::SHOP_KEY => [ 'shop', [ 'test_shop', 'closed_shop' ] ], self::OTHER_KEY => [ 'shop', [ 'other_shop' ] ], self::BRIDGE_KEY => [ 'bridge', [ 'test_shop' ] ] ] as $key => [ $role, $channels ] ) {
			$this->stores->clients[ hash( 'sha256', $key ) ] = new Client( $key, $role, $channels, self::secret( $key ) );
		}
		$this->facts(
			[
				[ 'product_code' => 'T-SMALL', 'delivery_class' => 'small_parcel', 'packed_weight_kg' => 0.5 ],
				[ 'product_code' => 'T-BULKY', 'delivery_class' => 'truck_load', 'packed_weight_kg' => 300 ],
				[ 'product_code' => 'T-NOFACTS', 'delivery_class' => 'small_parcel' ],
			]
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function rules(): array {
		return self::json_file( 'rules.json' );
	}

	/**
	 * @return array<string, mixed>
	 */
	protected static function json_file( string $name ): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/cases/' . $name ), true, 32, JSON_THROW_ON_ERROR );
	}

	/**
	 * @param list<array<string, mixed>> $products
	 */
	protected function facts( array $products ): void {
		( new MasterSets( $this->stores ) )->replace( 'products', [ 'source' => 'test', 'generated_at' => '2027-01-01T00:00:00Z', 'items' => $products ] );
	}

	/**
	 * @param array<string, mixed>  $body
	 * @param array<string, string> $headers Replace the headers a correct client sends.
	 * @param array<string, string> $query
	 */
	protected function call( string $method, string $path, array $body = [], string $key = self::SHOP_KEY, array $headers = [], array $query = [], bool $switched_on = true ): Response {
		$text  = 'GET' === $method ? '' : json_encode( $body, JSON_THROW_ON_ERROR );
		$stamp = $this->now->getTimestamp();
		$api   = new HqApi(
			$switched_on,
			$this->stores,
			new QuoteService( $this->stores, $this->stores, $this->stores, fn (): string => 'q' . ++$this->ids ),
			new RecordService( $this->stores, $this->stores, fn (): string => 'r' . ++$this->ids ),
			new MasterSets( $this->stores ),
			fn (): \DateTimeImmutable => $this->now,
			function ( \Throwable $fault ): void {
				$this->faults[] = $fault;
			}
		);

		return $api->handle(
			new Request(
				$method,
				$path,
				$query,
				$headers + [
					'Authorization'  => 'Bearer ' . $key,
					'X-HQ-Timestamp' => (string) $stamp,
					'X-HQ-Signature' => Signature::make( self::secret( $key ), $stamp, $method, $path, $text ),
				],
				$text
			)
		);
	}

	protected static function secret( string $key ): string {
		return hash( 'sha256', 'signing ' . $key );
	}

	/**
	 * @param array<string, mixed> $changes
	 *
	 * @return array<string, mixed>
	 */
	protected static function cart( array $changes = [] ): array {
		return $changes + self::json_file( '01_one_line_standard.json' )['request']['body'];
	}

	/**
	 * @param array<string, mixed> $changes
	 *
	 * @return array<string, mixed> The quote.
	 */
	protected function quote( array $changes = [] ): array {
		$answer = $this->call( 'POST', '/quotes', self::cart( $changes ) );
		self::assertSame( 200, $answer->status, json_encode( $answer->body ) );

		return $answer->body;
	}

	/**
	 * @param array<string, mixed> $quote
	 * @param array<string, mixed> $changes
	 */
	protected function confirm( array $quote, array $changes = [], string $key = self::SHOP_KEY ): Response {
		return $this->call(
			'POST',
			'/quotes/' . $quote['quote_id'] . '/confirm',
			$changes + [ 'channel' => 'test_shop', 'store_order_id' => '1001', 'charged_total' => [ 'amount' => $quote['total']['amount'], 'currency' => 'XTS' ], 'cart_hash' => $quote['cart_hash'] ],
			$key
		);
	}

	protected static function assertProblem( string $code, Response $answer ): void {
		self::assertSame( $code, $answer->body['code'] ?? null, json_encode( $answer->body ) );
		self::assertSame( $answer->status, $answer->body['status'] );
	}
}
