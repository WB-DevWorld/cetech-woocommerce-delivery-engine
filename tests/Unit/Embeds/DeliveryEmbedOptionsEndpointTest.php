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
