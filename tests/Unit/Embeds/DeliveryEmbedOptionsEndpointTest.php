<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Embeds\DeliveryEmbedOptionsEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\EmbedLocationPolicy;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * DE-EMBED-002: several components on one page share one request. One destination, up to
 * MAX_BATCH_ITEMS distinct product contexts, each answered by the product page's own payload.
 */
final class DeliveryEmbedOptionsEndpointTest extends TestCase {

	private EmbedTestKit $kit;

	/** @var list<array{0: int, 1: int, 2: ?string, 3: int}> */
	private array $calls = [];

	protected function setUp(): void {
		$this->kit   = new EmbedTestKit();
		$this->calls = [];
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
	}

	public function test_one_request_answers_every_distinct_product_context(): void {
		$GLOBALS['cetech_de_test_wc_products'][202] = EmbedTestKit::product( [ 'id' => 202, 'type' => 'simple' ], 'publish' );
		$items  = [
			[ 'product_id' => 101, 'variation_id' => 0, 'quantity' => 1 ],
			[ 'product_id' => '101', 'variation_id' => '0', 'quantity' => '1' ],
			[ 'product_id' => 101, 'variation_id' => 0, 'quantity' => 3 ],
			[ 'product_id' => 202 ],
		];
		$result = $this->endpoint()->respond( $this->request( $items, [ 'country' => 'GH', 'state' => 'Greater Accra' ] ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( [ '101:0:1', '101:0:3', '202:0:1' ], array_keys( $result['data']['items'] ) );
		self::assertSame( [ [ 101, 0, 'GH', 1 ], [ 101, 0, 'GH', 3 ], [ 202, 0, 'GH', 1 ] ], $this->calls, 'one build per distinct context' );
		self::assertSame( 'ok', $result['data']['items']['202:0:1']['status'] );
	}

	public function test_without_a_location_the_payload_is_built_for_no_location(): void {
		$result = $this->endpoint()->respond( $this->request( [ [ 'product_id' => 101 ] ], [] ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( [ [ 101, 0, null, 1 ] ], $this->calls );
		self::assertSame( [], $this->kit->session()->writes );
	}

	public function test_a_location_becomes_the_product_page_default_like_the_product_page_endpoint(): void {
		$accra = $this->kit->fx->matching_accra();
		$this->endpoint()->respond( $this->request( [ [ 'product_id' => 101 ] ], [ 'country' => 'GH', 'state' => $accra->state, 'city' => 'Accra', 'location_key' => $accra->canonical_location_key ] ) );
		self::assertSame( 'Accra', ( new CustomerBrowsingLocationStore() )->get()?->city );

		$this->kit->session()->data = [];
		$this->endpoint()->respond( $this->request( [ [ 'product_id' => 101 ] ], [ 'country' => 'GH', 'city' => 'Accra' ] ) );
		self::assertArrayNotHasKey( CustomerBrowsingLocationStore::SESSION_KEY, $this->kit->session()->data, 'an unverified typed city is not remembered' );
	}

	public function test_items_are_validated_and_capped(): void {
		$many = [];
		for ( $i = 1; $i <= 25; $i++ ) {
			$many[] = [ 'product_id' => $i ];
		}

		self::assertCount( EmbedNames::MAX_BATCH_ITEMS, DeliveryEmbedOptionsEndpoint::parse_items( (string) json_encode( $many ) ) );
		self::assertSame( [], DeliveryEmbedOptionsEndpoint::parse_items( 'not json' ) );
		self::assertSame( [], DeliveryEmbedOptionsEndpoint::parse_items( (string) json_encode( [ [ 'product_id' => -1 ], [ 'product_id' => 'abc' ], 'x', [ 'product_id' => 0 ] ] ) ) );
		self::assertSame( [ '5:0:1' => [ 5, 0, 1 ] ], DeliveryEmbedOptionsEndpoint::parse_items( (string) json_encode( [ [ 'product_id' => 5, 'quantity' => 0, 'variation_id' => '-2' ] ] ) ) );
		self::assertSame( [ '5:0:9999' => [ 5, 0, 9999 ] ], DeliveryEmbedOptionsEndpoint::parse_items( (string) json_encode( [ [ 'product_id' => 5, 'quantity' => 100000 ] ] ) ) );
	}

	public function test_refuses_a_bad_nonce_and_the_switch_off(): void {
		$request = $this->request( [ [ 'product_id' => 101 ] ], [ 'country' => 'GH' ] );

		self::assertFalse( $this->endpoint()->respond( [ 'nonce' => 'nope' ] + $request )['ok'] );
		self::assertFalse( $this->endpoint( false )->respond( $request )['ok'] );
		self::assertSame( [], $this->calls );
		self::assertSame( [], $this->kit->session()->writes );
	}

	public function test_only_published_reachable_purchasable_products_are_answered(): void {
		$products = &$GLOBALS['cetech_de_test_wc_products'];
		$products[301] = EmbedTestKit::product( [ 'id' => 301, 'type' => 'simple' ], 'draft' );
		$products[302] = EmbedTestKit::product( [ 'id' => 302, 'type' => 'simple' ], 'private' );
		$products[303] = EmbedTestKit::product( [ 'id' => 303, 'type' => 'simple' ], 'publish', '', '', false );
		$products[400] = EmbedTestKit::product( [ 'id' => 400, 'type' => 'variable' ], 'publish' );
		$products[401] = EmbedTestKit::product( [ 'id' => 401, 'type' => 'variation', 'parent_id' => 400 ], 'publish' );
		$products[402] = EmbedTestKit::product( [ 'id' => 402, 'type' => 'variation', 'parent_id' => 500 ], 'publish' );
		$products[403] = EmbedTestKit::product( [ 'id' => 403, 'type' => 'variation', 'parent_id' => 400 ], 'private' );

		$items  = [
			[ 'product_id' => 101 ],
			[ 'product_id' => 301 ],
			[ 'product_id' => 302 ],
			[ 'product_id' => 303 ],
			[ 'product_id' => 999 ],
			[ 'product_id' => 400, 'variation_id' => 401 ],
			[ 'product_id' => 400, 'variation_id' => 402 ],
			[ 'product_id' => 400, 'variation_id' => 403 ],
			[ 'product_id' => 400, 'variation_id' => 101 ],
		];
		$result = $this->endpoint()->respond( $this->request( $items, [ 'country' => 'GH' ] ) );

		self::assertSame( [ [ 101, 0, 'GH', 1 ], [ 400, 401, 'GH', 1 ] ], $this->calls, 'only reachable, purchasable products are resolved' );
		foreach ( [ '301:0:1', '302:0:1', '303:0:1', '999:0:1', '400:402:1', '400:403:1', '400:101:1' ] as $key ) {
			self::assertSame( 'unavailable', $result['data']['items'][ $key ]['status'], $key );
			self::assertSame( [], $result['data']['items'][ $key ]['options'], $key );
		}
		self::assertSame( 'ok', $result['data']['items']['101:0:1']['status'] );
	}

	public function test_each_ip_is_throttled_per_product_context(): void {
		$ten = [];
		for ( $i = 1; $i <= 10; $i++ ) {
			$ten[] = [ 'product_id' => 101, 'quantity' => $i ];
		}
		$endpoint = $this->endpoint();

		// The budget starts again with every clock minute, so do not begin at the end of one.
		if ( time() % 60 > 50 ) { sleep( 61 - time() % 60 ); }
		for ( $round = 1; $round <= EmbedNames::OPTIONS_RATE_LIMIT / 10; $round++ ) {
			self::assertTrue( $endpoint->respond( $this->request( $ten, [] ), '203.0.113.7' )['ok'], 'round ' . $round );
		}
		$refused = $endpoint->respond( $this->request( [ [ 'product_id' => 101 ] ], [] ), '203.0.113.7' );

		self::assertFalse( $refused['ok'] );
		self::assertSame( 429, $refused['status'] );
		self::assertCount( EmbedNames::OPTIONS_RATE_LIMIT, $this->calls, 'the refused request resolved nothing' );
		self::assertTrue( $endpoint->respond( $this->request( [ [ 'product_id' => 101 ] ], [] ), '198.51.100.2' )['ok'], 'another IP has its own budget' );
		self::assertSame( 'cetech_de_embed_rl_', EmbedNames::OPTIONS_RATE_PREFIX );
	}

	public function test_registers_logged_in_and_guest_actions(): void {
		$this->endpoint()->register();

		self::assertArrayHasKey( 'wp_ajax_' . EmbedNames::OPTIONS_ACTION, $GLOBALS['cetech_de_test_actions'] );
		self::assertArrayHasKey( 'wp_ajax_nopriv_' . EmbedNames::OPTIONS_ACTION, $GLOBALS['cetech_de_test_actions'] );
	}

	private function endpoint( bool $enabled = true ): DeliveryEmbedOptionsEndpoint {
		return new DeliveryEmbedOptionsEndpoint(
			static fn (): bool => $enabled,
			function ( int $product_id, int $variation_id, ?MatchingLocation $location, int $quantity ): array {
				$this->calls[] = [ $product_id, $variation_id, $location?->country_identity, $quantity ];

				return [ 'status' => 'ok', 'options' => [], 'product' => $product_id ];
			},
			new CustomerBrowsingLocationStore(),
			new EmbedLocationPolicy( $this->kit->fx->resolver )
		);
	}

	/**
	 * @param list<mixed>          $items
	 * @param array<string, mixed> $location
	 *
	 * @return array<string, mixed>
	 */
	private function request( array $items, array $location ): array {
		return [
			'nonce' => 'test-nonce-' . EmbedNames::OPTIONS_ACTION,
			'items' => (string) json_encode( $items ),
		] + $location;
	}
}
