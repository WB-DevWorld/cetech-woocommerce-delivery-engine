<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\SavedPlaces;

use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaceGuard;
use CetechDeliveryEngine\Application\SavedPlaces\SavedPlaces;
use CetechDeliveryEngine\Domain\CustomerContext\CustomerCartContext;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesEndpoint;
use CetechDeliveryEngine\Presentation\SavedPlaces\SavedPlacesPrivacy;
use CetechDeliveryEngine\Tests\Unit\CustomerContext\PerItemContextFixtures;
use PHPUnit\Framework\TestCase;
use WP_Error;

/** The places a customer saves, and what keeps an order from going to the wrong one. */
final class SavedPlacesTest extends TestCase {

	private const AMA = 5;

	private const HOME = [
		'name' => 'Home', 'first_name' => 'Ama', 'last_name' => 'Mensah', 'phone' => '024 000 0001', 'country' => 'GH', 'state' => 'AA',
		'city' => 'Accra', 'area' => 'Osu', 'address_1' => '12 Palm Street', 'address_2' => '',
	];

	private const WORK = [ 'name' => 'Work', 'area' => 'Adenta', 'address_1' => '3 Office Lane' ] + self::HOME;

	private SavedPlaces $places;

	/** @var list<MatchingLocation> */
	private array $moved_to = [];

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/saved-places-user-meta.php';
		require_once dirname( __DIR__, 2 ) . '/Support/Rest/wordpress-rest-stubs.php';
		unset( $GLOBALS['cetech_de_test_saved_places'], $GLOBALS['cetech_de_test_saved_place_number'] );
		$this->places = new SavedPlaces();
		$this->shop( [] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'], $GLOBALS['cetech_de_test_saved_places'], $GLOBALS['cetech_de_test_user_id'] );
	}

	public function test_a_place_is_kept_as_it_was_typed(): void {
		$this->add( [ 'address_1' => "Ama's \"blue\" house \\ gate 2" ] + self::HOME );
		$kept = $this->places->of( self::AMA )[0];

		self::assertSame( [ 'Home', "Ama's \"blue\" house \\ gate 2", 'Osu, Accra', 'Ama' ], [ $kept->name, $kept->address->address_1, $kept->place()->publicLocalityLabel(), $kept->address->recipient->first_name ] );
		self::assertSame( [], $this->places->of( 6 ), 'another customer sees nothing' );
		self::assertSame( [], $this->places->of( 0 ) );
	}

	/** WooCommerce's customer API gives every other field to connected systems. personal-data-erase.php asks the real API. */
	public function test_the_field_is_hidden_from_the_customer_api(): void {
		self::assertStringStartsWith( '_', SavedPlaces::USER_META_KEY );
	}

	public function test_one_name_means_one_door(): void {
		$this->add( self::HOME );

		self::assertSame( [ 'name' ], array_keys( $this->places->save( self::AMA, [ 'name' => ' hOME ' ] + self::WORK )['errors'] ) );
		self::assertSame( [ 'address_1' ], array_keys( $this->places->save( self::AMA, [ 'name' => 'Flat', 'address_1' => '12  palm street' ] + self::HOME )['errors'] ) );
		self::assertCount( 1, $this->places->of( self::AMA ) );
	}

	/** @dataProvider missing */
	public function test_an_address_with_something_missing_is_not_saved( string $field, string $value ): void {
		self::assertSame( [ $field ], array_keys( $this->places->save( self::AMA, [ $field => $value ] + self::HOME )['errors'] ) );
		self::assertSame( [], $this->places->of( self::AMA ) );
	}

	/** @return iterable<string, array{string, string}> */
	public static function missing(): iterable {
		foreach ( [ 'name', 'first_name', 'last_name', 'phone', 'city', 'area', 'address_1', 'country', 'state' ] as $field ) {
			yield $field => [ $field, '' ];
		}
		yield 'a phone number without digits' => [ 'phone', 'ask Kofi' ];
		yield 'a country the shop does not serve' => [ 'country', 'US' ];
		yield 'only markup as a name' => [ 'name', '<>' ];
	}

	public function test_only_one_place_is_the_usual_one_and_a_change_keeps_the_order(): void {
		$home = $this->add( [ 'usual' => '1' ] + self::HOME );
		$work = $this->add( [ 'usual' => '1' ] + self::WORK );
		self::assertSame( [ false, true ], array_map( static fn ( $place ): bool => $place->usual, $this->places->of( self::AMA ) ) );

		$this->places->save( self::AMA, [ 'address_1' => '14 Palm Street' ] + self::HOME, $home );
		self::assertSame( [ $home, $work ], array_map( static fn ( $place ): string => $place->id, $this->places->of( self::AMA ) ) );
		self::assertSame( '14 Palm Street', $this->places->find( self::AMA, $home )?->address->address_1 );
		self::assertNotSame( [], $this->places->save( 6, self::WORK, $home )['errors'], 'an id of another customer changes nothing' );
		self::assertFalse( $this->places->remove( 6, $home ) );
		self::assertTrue( $this->places->remove( self::AMA, $home ) );
		self::assertTrue( $this->places->remove( self::AMA, $work ) );
		self::assertSame( [], $GLOBALS['cetech_de_test_saved_places'][ self::AMA ], 'nothing stays behind' );
	}

	public function test_there_is_an_end_to_the_list(): void {
		for ( $i = 1; $i <= SavedPlaces::MOST; $i++ ) {
			$this->add( [ 'name' => "Place {$i}", 'address_1' => "{$i} Long Road" ] + self::HOME );
		}

		self::assertSame( [ 'name' ], array_keys( $this->places->save( self::AMA, self::WORK )['errors'] ) );
	}

	/** Home's street with a basket for Adenta: WooCommerce sees one town and would take it. */
	public function test_the_street_of_one_place_is_refused_for_a_basket_that_goes_to_another(): void {
		$this->add( self::HOME );
		$this->add( self::WORK );
		$guard  = new SavedPlaceGuard( $this->places );
		$adenta = $this->place( 'Adenta' );

		self::assertStringContainsString( '“Home” in Osu, Accra, but this order goes to Adenta, Accra', $guard->message( self::AMA, '12 palm  STREET', $adenta ) );
		self::assertSame( '', $guard->message( self::AMA, '12 Palm Street', $this->place( 'Osu' ) ) );
		self::assertSame( '', $guard->message( self::AMA, '3 Office Lane', $adenta ) );
		self::assertSame( '', $guard->message( self::AMA, '77 New Road', $adenta ), 'an address that is not saved' );
		self::assertSame( '', $guard->message( self::AMA, '12 Palm Street', null ), 'collected, or several places' );
		self::assertSame( '', $guard->message( 0, '12 Palm Street', $adenta ), 'a guest has no places' );

		$this->add( [ 'name' => 'Aunt', 'area' => 'Adenta' ] + self::HOME );
		self::assertSame( '', $guard->message( self::AMA, '12 Palm Street', $adenta ), 'the customer said that this street is there too' );
	}

	public function test_both_checkouts_are_stopped(): void {
		$this->add( self::HOME );
		$this->shop( [ $this->line( 'Adenta' ) ] );
		$GLOBALS['cetech_de_test_user_id'] = self::AMA;
		$guard  = new SavedPlaceGuard( $this->places );
		$errors = new WP_Error();

		$guard->check_classic( [ 'billing_address_1' => '12 Palm Street', 'shipping_address_1' => '1 Other Road', 'ship_to_different_address' => true ], $errors );
		self::assertSame( [], $errors->get_error_codes() );
		$guard->check_classic( [ 'billing_address_1' => '12 Palm Street', 'shipping_address_1' => '', 'ship_to_different_address' => false ], $errors );
		self::assertSame( [ 'cetech_de_saved_place' ], $errors->get_error_codes() );

		$order = new class() {
			public function get_shipping_address_1(): string {
				return '12 Palm Street';
			}
		};
		$this->expectExceptionMessage( '“Home”' );
		$guard->check_blocks( $order, null );
	}

	public function test_the_list_says_which_places_the_price_is_for(): void {
		$this->add( self::HOME );
		$work = $this->add( self::WORK );
		$this->shop( [ $this->line( 'Osu' ), $this->line( 'Osu' ) ] );
		$data = $this->endpoint()->respond( self::AMA, [ 'do' => 'list' ] )['data'];

		self::assertSame( [ true, false ], array_column( $data['places'], 'fits' ) );
		self::assertSame( [ 'mode' => 'one', 'label' => 'Osu, Accra', 'area' => 'Osu' ], $data['basket'] );

		$this->shop( [ $this->line( 'Osu' ), $this->line( 'Adenta' ) ] );
		self::assertSame( 'several', $this->endpoint()->respond( self::AMA, [ 'do' => 'list' ] )['data']['basket']['mode'] );
		$this->shop( [ PerItemContextFixtures::cartItem( [], CustomerCartContext::pickup( 4 ) ) ] );
		self::assertSame( 'none', $this->endpoint()->respond( self::AMA, [ 'do' => 'list' ] )['data']['basket']['mode'] );
		self::assertFalse( $this->endpoint()->respond( 0, [ 'do' => 'list' ] )['ok'] );
		self::assertFalse( $this->endpoint()->respond( self::AMA, [ 'do' => 'empty' ] )['ok'] );
		self::assertNotSame( '', $work );
	}

	/** Picked on a product: proposed once at checkout, and only while the basket really goes there. */
	public function test_a_picked_place_is_proposed_once(): void {
		$home = $this->add( self::HOME );
		$work = $this->add( self::WORK );
		$this->shop( [ $this->line( 'Osu' ) ] );
		$ask  = fn (): string => $this->endpoint()->respond( self::AMA, [ 'do' => 'list', 'on' => 'checkout' ] )['data']['propose'];

		$this->endpoint()->respond( self::AMA, [ 'do' => 'pick', 'place' => $home ] );
		self::assertSame( [ $home, '' ], [ $ask(), $ask() ] );
		$this->endpoint()->respond( self::AMA, [ 'do' => 'pick', 'place' => $work ] );
		self::assertSame( '', $ask(), 'the basket goes to Osu' );
		self::assertFalse( $this->endpoint()->respond( 6, [ 'do' => 'pick', 'place' => $home ] )['ok'] );
	}

	public function test_the_basket_moves_whole_or_not_at_all(): void {
		$work = $this->add( self::WORK );

		self::assertTrue( $this->endpoint()->respond( self::AMA, [ 'do' => 'move', 'place' => $work ] )['ok'] );
		self::assertSame( 'Adenta', $this->moved_to[0]->area );
		$refused = $this->endpoint( [ 'Blanket', 'Blanket' ] )->respond( self::AMA, [ 'do' => 'move', 'place' => $work ] );
		self::assertFalse( $refused['ok'] );
		self::assertStringContainsString( 'cannot be delivered to Work: Blanket.', $refused['data']['message'] );

		$GLOBALS['cetech_de_test_saved_places'][ self::AMA ][ SavedPlaces::USER_META_KEY ][0]['phone'] = '';
		self::assertFalse( $this->endpoint()->respond( self::AMA, [ 'do' => 'move', 'place' => $work ] )['ok'], 'a place with something missing is not used' );
		self::assertCount( 2, $this->moved_to );
	}

	/** The checkout form has no area; the one chosen on the product goes with the address. */
	public function test_saving_at_checkout_adds_the_area_of_the_basket(): void {
		$this->shop( [ $this->line( 'Osu' ) ] );
		$typed = [ 'do' => 'save', 'area' => '' ] + self::HOME;

		self::assertTrue( $this->endpoint()->respond( self::AMA, $typed )['ok'] );
		self::assertSame( 'Osu', $this->places->of( self::AMA )[0]->place()->area );
		self::assertFalse( $this->endpoint()->respond( self::AMA, [ 'name' => 'Farm', 'city' => 'Kumasi', 'state' => 'AH' ] + $typed )['ok'], 'another town has no area yet' );
	}

	public function test_personal_data_requests_are_answered(): void {
		$this->add( self::HOME );
		$privacy = new SavedPlacesPrivacy( $this->places );

		$row = $privacy->export( 'ama@example.com' );
		self::assertTrue( $row['done'] );
		self::assertContains( '12 Palm Street', array_column( $row['data'][0]['data'], 'value' ) );
		self::assertSame( [], $privacy->export( 'kofi@example.com' )['data'] );
		self::assertFalse( $privacy->erase( 'kofi@example.com' )['items_removed'] );
		self::assertTrue( $privacy->erase( 'ama@example.com' )['items_removed'] );
		self::assertSame( [], $this->places->of( self::AMA ) );
	}

	/** @param array<string, mixed> $raw */
	private function add( array $raw ): string {
		$result = $this->places->save( self::AMA, $raw );
		self::assertSame( [], $result['errors'] );

		return $result['place']?->id ?? '';
	}

	/** @param list<string> $stayed */
	private function endpoint( array $stayed = [] ): SavedPlacesEndpoint {
		return new SavedPlacesEndpoint(
			$this->places,
			null,
			function ( MatchingLocation $place ) use ( $stayed ): array {
				$this->moved_to[] = $place;

				return $stayed;
			}
		);
	}

	private function place( string $area ): MatchingLocation {
		return MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'Accra', 'area' => $area ] );
	}

	/** @return array<string, mixed> */
	private function line( string $area ): array {
		return PerItemContextFixtures::cartItem( [], CustomerCartContext::delivery( 10, $this->place( $area ) ) );
	}

	/** @param list<array<string, mixed>> $lines */
	private function shop( array $lines ): void {
		$GLOBALS['cetech_de_test_wc'] = new class( $lines ) {
			public object $countries;

			public object $cart;

			public object $session;

			/** @param list<array<string, mixed>> $lines */
			public function __construct( array $lines ) {
				$this->countries = new class() {
					/** @return array<string, string> */
					public function get_shipping_countries(): array {
						return [ 'GH' => 'Ghana' ];
					}

					/** @return array<string, string> */
					public function get_states( string $country ): array {
						return 'GH' === $country ? [ 'AA' => 'Greater Accra', 'AH' => 'Ashanti' ] : [];
					}
				};
				$this->cart = new class( $lines ) {
					/** @param list<array<string, mixed>> $lines */
					public function __construct( private array $lines ) {
					}

					/** @return list<array<string, mixed>> */
					public function get_cart(): array {
						return $this->lines;
					}
				};
				$this->session = new class() {
					/** @var array<string, mixed> */
					private array $kept = [];

					public function get( string $key ): mixed {
						return $this->kept[ $key ] ?? null;
					}

					public function set( string $key, mixed $value ): void {
						$this->kept[ $key ] = $value;
					}
				};
			}
		};
	}
}
