<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Embeds;

use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Presentation\Embeds\EmbedLocationPolicy;
use CetechDeliveryEngine\Presentation\Embeds\EmbedNames;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationEndpoint;
use CetechDeliveryEngine\Presentation\Embeds\ShoppingDestinationStore;
use CetechDeliveryEngine\Tests\Support\Embeds\EmbedTestKit;
use PHPUnit\Framework\TestCase;

/**
 * DE-CTX-007: the site-wide shopping destination is advisory. It is stored for the shopper
 * (session for guests, user meta when signed in) and seeds new choices; it never changes a line
 * already in the cart.
 */
final class ShoppingDestinationTest extends TestCase {

	private EmbedTestKit $kit;

	protected function setUp(): void {
		$this->kit = new EmbedTestKit();
	}

	protected function tearDown(): void {
		EmbedTestKit::tear_down();
	}

	public function test_saving_the_destination_never_touches_cart_lines(): void {
		$cart                = $this->kit->cart();
		$cart->cart_contents = [
			'line-a' => [
				'product_id' => 101,
				'quantity'   => 1,
				CartDeliverySelectionCapture::CART_SELECTION_KEY => [ 'display_key' => 'in_store:delivery:10', 'matching_location' => [ 'country' => 'GH', 'city' => 'Tema' ] ],
			],
		];
		$session = $this->kit->session();
		$session->set( 'cetech_de_delivery_selection', [ 'line-a' => 'in_store:delivery:10' ] );
		$session->set( 'cetech_de_customer_context', [ 'line-a' => [ 'city' => 'Tema' ] ] );
		$before_cart    = $cart->cart_contents;
		$before_session = $session->data;
		$session->writes = [];

		$result = $this->endpoint()->respond( $this->request( $this->kit->fx->matching_accra()->toArray() + [ 'location_key' => $this->kit->fx->matching_accra()->canonical_location_key ] ) );

		self::assertTrue( $result['ok'] );
		self::assertSame( 'Accra', $result['data']['label'] );
		self::assertSame( $before_cart, $cart->cart_contents, 'cart lines are unchanged' );
		self::assertSame( [], $cart->calls, 'the cart is never called' );
		self::assertSame( [ EmbedNames::DESTINATION_SESSION_KEY, CustomerBrowsingLocationStore::SESSION_KEY ], $session->writes, 'only the destination and the product page default are written' );
		foreach ( [ 'cetech_de_delivery_selection', 'cetech_de_customer_context' ] as $key ) {
			self::assertSame( $before_session[ $key ], $session->data[ $key ], $key );
		}
	}

	public function test_advisory_classes_have_no_cart_dependency(): void {
		$root = dirname( __DIR__, 3 ) . '/src/Presentation/Embeds/';
		foreach ( [ 'ShoppingDestinationStore.php', 'ShoppingDestinationEndpoint.php', 'EmbedLocationPolicy.php' ] as $file ) {
			$source = (string) file_get_contents( $root . $file );
			foreach ( [ '->cart', 'CartDeliverySelection', 'CartCustomerContext', 'cart_contents', 'set_cart_contents' ] as $needle ) {
				self::assertStringNotContainsString( $needle, $source, $file . ' must not reach ' . $needle );
			}
		}
	}

	public function test_seeds_the_product_page_default_for_new_choices(): void {
		self::assertTrue( $this->endpoint()->respond( $this->request( [ 'country' => 'GH', 'state' => 'Greater Accra', 'city' => '' ] ) )['ok'] );

		$browsing = ( new CustomerBrowsingLocationStore() )->get();
		self::assertNotNull( $browsing );
		self::assertSame( 'GH', $browsing->country_identity );
	}

	public function test_guest_destination_lives_in_the_session_and_starts_one_when_needed(): void {
		$session              = $this->kit->session();
		$session->has_session = false;

		$kept = $this->kit->destination_store()->save( $this->kit->fx->matching_greater_accra() );

		self::assertNotNull( $kept );
		self::assertSame( 1, $session->cookies_set );
		self::assertSame( 'GH', $session->data[ ShoppingDestinationStore::SESSION_KEY ]['country'] );
		self::assertSame( [], $GLOBALS['cetech_de_test_user_meta'] );
		self::assertSame( $kept->identity(), $this->kit->destination_store()->get()?->identity() );
	}

	public function test_signed_in_destination_lives_in_user_meta(): void {
		$GLOBALS['cetech_de_test_logged_in'] = true;
		$GLOBALS['cetech_de_test_user_id']   = 7;

		$this->kit->destination_store()->save( $this->kit->fx->matching_accra() );

		$stored = $GLOBALS['cetech_de_test_user_meta'][7][ ShoppingDestinationStore::USER_META_KEY ];
		self::assertSame( 'Accra', $stored['city'] );
		self::assertSame( [ 'country', 'state', 'city', 'postcode', 'canonical_location_key' ], array_keys( $stored ), 'matching-level geography only' );
		self::assertArrayNotHasKey( ShoppingDestinationStore::SESSION_KEY, $this->kit->session()->data );

		// The bootstrap stub reads single meta as the first stored value, as WordPress keeps a list per key.
		$GLOBALS['cetech_de_test_user_meta'][7][ ShoppingDestinationStore::USER_META_KEY ] = [ $stored ];
		self::assertSame( 'Accra', $this->kit->destination_store()->get()?->city );
		unset( $GLOBALS['cetech_de_test_user_id'] );
	}

	public function test_a_typed_city_without_a_valid_place_key_is_not_kept(): void {
		$kept = $this->kit->destination_store()->save( $this->kit->fx->matching_typed_accra_without_key() );

		self::assertNotNull( $kept );
		self::assertSame( '', $kept->city );
		self::assertSame( '', $this->kit->session()->data[ ShoppingDestinationStore::SESSION_KEY ]['city'] );
	}

	public function test_a_destination_is_validated_before_it_is_stored(): void {
		$endpoint = $this->endpoint();
		$refused  = [
			'country not sold to'      => [ 'country' => 'US' ],
			'unknown country'          => [ 'country' => 'ZZ' ],
			'region not listed'        => [ 'country' => 'GH', 'state' => 'Lagos' ],
			'city over the cap'        => [ 'country' => 'GH', 'state' => 'AA', 'city' => str_repeat( 'a', EmbedLocationPolicy::MAX_FIELD_LENGTH + 1 ) ],
			'region over the cap'      => [ 'country' => 'NG', 'state' => str_repeat( 'b', EmbedLocationPolicy::MAX_FIELD_LENGTH + 1 ) ],
			'postcode with markup'     => [ 'country' => 'GH', 'postcode' => '<b>1</b>' ],
			'postcode over the cap'    => [ 'country' => 'GH', 'postcode' => str_repeat( '1', EmbedLocationPolicy::MAX_POSTCODE_LENGTH + 1 ) ],
			'country over the cap'     => [ 'country' => str_repeat( 'G', 500 ) ],
		];

		foreach ( $refused as $case => $fields ) {
			$result = $endpoint->respond( $this->request( $fields ) );
			self::assertFalse( $result['ok'], $case );
			self::assertSame( \CetechDeliveryEngine\Presentation\Embeds\EmbedCopy::destination_save_failed(), $result['data']['message'], $case );
		}
		self::assertSame( [], $this->kit->session()->writes, 'nothing reached the session' );

		self::assertTrue( $endpoint->respond( $this->request( [ 'country' => 'GH', 'state' => 'Greater Accra' ] ) )['ok'], 'a listed region by name' );
		self::assertTrue( $endpoint->respond( $this->request( [ 'country' => 'NG', 'state' => 'Lagos', 'city' => 'Ikeja' ] ) )['ok'], 'no region list for this country' );
	}

	public function test_a_malformed_place_key_is_dropped_and_the_unverified_city_with_it(): void {
		$kept = $this->kit->destination_store()->save(
			\CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 'canonical_location_key' => str_repeat( 'k', 80 ) ] )
		);

		self::assertNotNull( $kept );
		self::assertSame( '', $kept->canonical_location_key );
		self::assertSame( '', $kept->city, 'a city without a valid key is not kept in a country with a location pack' );
		self::assertSame( 'GH', $this->kit->session()->data[ ShoppingDestinationStore::SESSION_KEY ]['country'] );
	}

	public function test_a_stored_destination_that_no_longer_validates_is_ignored(): void {
		$this->kit->session()->data[ ShoppingDestinationStore::SESSION_KEY ] = [ 'country' => 'US', 'state' => '', 'city' => 'Austin', 'postcode' => '', 'canonical_location_key' => '' ];
		self::assertNull( $this->kit->destination_store()->get() );

		$this->kit->session()->data[ ShoppingDestinationStore::SESSION_KEY ] = [ 'country' => 'GH', 'state' => 'AA', 'city' => str_repeat( 'x', 300 ) ];
		self::assertNull( $this->kit->destination_store()->get() );
	}

	public function test_refuses_a_bad_nonce_the_switch_off_and_a_missing_country(): void {
		$endpoint = $this->endpoint();
		$valid    = $this->request( [ 'country' => 'GH' ] );

		self::assertFalse( $endpoint->respond( [ 'nonce' => 'wrong' ] + $valid )['ok'] );
		self::assertFalse( $endpoint->respond( [ 'country' => 'GH' ] )['ok'], 'no nonce' );
		self::assertFalse( $endpoint->respond( $this->request( [ 'country' => '' ] ) )['ok'] );
		self::assertFalse( $this->endpoint( false )->respond( $valid )['ok'] );
		self::assertSame( [], $this->kit->session()->writes );
	}

	public function test_registers_logged_in_and_guest_actions(): void {
		$this->endpoint()->register();

		self::assertArrayHasKey( 'wp_ajax_' . EmbedNames::DESTINATION_ACTION, $GLOBALS['cetech_de_test_actions'] );
		self::assertArrayHasKey( 'wp_ajax_nopriv_' . EmbedNames::DESTINATION_ACTION, $GLOBALS['cetech_de_test_actions'] );
	}

	/** Gate A 2.12: the page HTML never carries the destination; the script reads it here. */
	public function test_read_returns_the_destination_and_the_start_location_and_writes_nothing(): void {
		$session = $this->kit->session();
		$read    = [ 'nonce' => 'test-nonce-' . EmbedNames::CONTEXT_ACTION ];

		$session->has_session = false;
		$empty                = $this->endpoint()->read( $read );
		self::assertTrue( $empty['ok'] );
		self::assertSame( [ 'destination' => null, 'location' => null ], $empty['data'] );
		self::assertSame( 0, $session->cookies_set, 'a read never starts a session' );

		$accra = $this->kit->destination_store()->save( $this->kit->fx->matching_accra() );
		self::assertNotNull( $accra );
		$session->writes = [];
		$cart_before     = $this->kit->cart()->cart_contents;

		$result = $this->endpoint()->read( $read );
		self::assertTrue( $result['ok'] );
		self::assertSame( 'Accra', $result['data']['destination']['label'] );
		self::assertSame( EmbedLocationPolicy::to_storage( $accra ), $result['data']['destination']['location'] );
		self::assertSame( [ 'country', 'state', 'city', 'postcode', 'canonical_location_key' ], array_keys( $result['data']['location'] ), 'matching-level geography only' );
		self::assertSame( 'Accra', $result['data']['location']['city'], 'with no browsing location, new choices start from the destination' );

		$tema = $this->kit->fx->matching_tema();
		( new CustomerBrowsingLocationStore() )->save( $tema );
		$session->writes = [];
		$result          = $this->endpoint()->read( $read );
		self::assertSame( 'Accra', $result['data']['destination']['label'] );
		self::assertSame( $tema->city, $result['data']['location']['city'], 'the shopper\'s own browsing location wins for new choices' );

		self::assertSame( [], $session->writes, 'a read writes nothing' );
		self::assertSame( $cart_before, $this->kit->cart()->cart_contents );
		self::assertSame( [], $this->kit->cart()->calls, 'the cart is never called' );
	}

	public function test_read_refuses_a_bad_nonce_and_the_switch_off(): void {
		$this->kit->destination_store()->save( $this->kit->fx->matching_accra() );

		foreach ( [ [], [ 'nonce' => 'wrong' ], [ 'nonce' => 'test-nonce-' . EmbedNames::DESTINATION_ACTION ] ] as $request ) {
			$result = $this->endpoint()->read( $request );
			self::assertFalse( $result['ok'] );
			self::assertArrayNotHasKey( 'destination', $result['data'] );
		}
		self::assertFalse( $this->endpoint( false )->read( [ 'nonce' => 'test-nonce-' . EmbedNames::CONTEXT_ACTION ] )['ok'] );
	}

	public function test_registers_the_read_for_logged_in_and_guest_shoppers(): void {
		$this->endpoint()->register();

		self::assertArrayHasKey( 'wp_ajax_' . EmbedNames::CONTEXT_ACTION, $GLOBALS['cetech_de_test_actions'] );
		self::assertArrayHasKey( 'wp_ajax_nopriv_' . EmbedNames::CONTEXT_ACTION, $GLOBALS['cetech_de_test_actions'] );
	}

	private function endpoint( bool $enabled = true ): ShoppingDestinationEndpoint {
		$policy = new EmbedLocationPolicy( $this->kit->fx->resolver );

		return new ShoppingDestinationEndpoint(
			static fn (): bool => $enabled,
			new ShoppingDestinationStore( $policy ),
			new CustomerBrowsingLocationStore(),
			$policy
		);
	}

	/**
	 * @param array<string, mixed> $fields
	 *
	 * @return array<string, mixed>
	 */
	private function request( array $fields ): array {
		return [ 'nonce' => 'test-nonce-' . EmbedNames::DESTINATION_ACTION ] + $fields;
	}
}
