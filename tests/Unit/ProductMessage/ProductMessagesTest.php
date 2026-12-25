<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\ProductMessage;

use CetechDeliveryEngine\Application\ProductMessage\ProductMessageFactsReader;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessages;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageStore;
use CetechDeliveryEngine\Application\ProductMessage\ProductMessageTexts;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessage;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageKind;
use CetechDeliveryEngine\Domain\ProductMessage\ProductMessageWait;
use CetechDeliveryEngine\Integrations\ProductMessages\PageCacheRefresh;
use PHPUnit\Framework\Attributes\DataProvider;

final class ProductMessagesTest extends ProductMessageTestCase {

	/** @param array<string, mixed> $change */
	#[DataProvider( 'impossible' )]
	public function test_an_impossible_message_is_refused( array $change ): void {
		$this->expectException( \InvalidArgumentException::class );
		self::message( 'a', $change );
	}

	/** @return iterable<string, array{array<string, mixed>}> */
	public static function impossible(): iterable {
		yield 'a pre-order that does not say when' => [ [ 'kind' => ProductMessageKind::PreOrder ] ];
		yield 'a notice without words' => [ [ 'text' => '' ] ];
		yield 'an end before the start' => [ [ 'starts_at' => 20, 'ends_at' => 10 ] ];
		yield 'a text that is too long' => [ [ 'text' => str_repeat( 'é', ProductMessage::TEXT_MAX + 1 ) ] ];
		yield 'an unknown place' => [ [ 'places' => [ 'homepage' ] ] ];
	}

	public function test_a_saved_message_comes_back_the_same_and_a_broken_one_is_left_out(): void {
		$message = self::message( 'a', [ 'wait' => ProductMessageWait::available_from( '2027-02-01' ), 'starts_at' => 10, 'ends_at' => 20, 'types' => [ 'in_store' ], 'categories' => [ 5 ], 'stock' => [ 'backorder' ] ] );
		self::save( $message );
		$GLOBALS['cetech_de_test_options'][ ProductMessageStore::OPTION ][] = [ 'id' => 'bbbbbbbb', 'kind' => 'unknown' ];
		$GLOBALS['cetech_de_test_options'][ ProductMessageStore::OPTION ][] = 'broken';

		self::assertEquals( [ 'aaaaaaaa' => $message ], ( new ProductMessageStore() )->all() );
	}

	public function test_a_message_that_someone_else_changed_or_deleted_is_not_overwritten(): void {
		$store = self::save( self::message( 'a' ), self::message( 'a', [ 'version' => 2, 'text' => 'Newer' ] ) );

		self::assertFalse( $store->save( self::message( 'a', [ 'version' => 2, 'text' => 'Stale' ] ) ) );
		self::assertSame( 'Newer', $store->find( 'aaaaaaaa' )?->text );
		self::assertTrue( $store->delete( 'aaaaaaaa' ) );
		self::assertFalse( $store->save( self::message( 'a', [ 'version' => 3 ] ) ) );
		self::assertFalse( $store->delete( 'aaaaaaaa' ) );
	}

	public function test_a_message_shows_only_between_its_start_and_its_end(): void {
		$message = self::message( 'a', [ 'starts_at' => self::NOW, 'ends_at' => self::NOW + 60 ] );
		foreach ( [ -1 => false, 0 => true, 59 => true, 60 => false ] as $after => $shown ) {
			self::assertSame( $shown, $message->is_shown_at( self::NOW + $after, '2027-01-10' ), (string) $after );
		}
		self::assertFalse( self::message( 'a', [ 'active' => false ] )->is_shown_at( self::NOW, '2027-01-10' ) );
	}

	public function test_available_from_a_day_ends_when_that_day_starts_in_the_shops_time_zone(): void {
		$GLOBALS['cetech_de_test_options']['timezone_string'] = 'Asia/Tokyo';
		$message = self::message( 'a', [ 'wait' => ProductMessageWait::available_from( '2027-01-15' ), 'ends_at' => self::NOW + 30 * 86400 ] );

		self::assertSame( gmmktime( 15, 0, 0, 1, 14, 2027 ), ProductMessages::ends_at( $message ) );
		self::assertTrue( $message->is_shown_at( self::NOW, '2027-01-14' ) );
		self::assertFalse( $message->is_shown_at( self::NOW, '2027-01-15' ) );
	}

	public function test_a_message_shows_only_on_products_that_fit_every_condition(): void {
		$GLOBALS['cetech_de_test_ancestors'] = [ 7 => [ 5 ] ];
		$this->types = [ 1 => [ 'in_store' ], 2 => [ 'in_store', 'international_fulfilment' ], 3 => [], 4 => [ 'in_store' ], 5 => [ 'in_store' ] ];
		$messages = $this->messages( self::message( 'a', [ 'types' => [ 'in_store' ], 'categories' => [ 5 ], 'stock' => [ ProductMessage::IN_STOCK ] ] ) );
		$shows    = static fn ( int $id, array $data ): bool => [] !== $messages->for_product( self::product( $id, $data ) );

		self::assertTrue( $shows( 1, [ 'category_ids' => [ 7 ] ] ), 'A subcategory counts.' );
		self::assertFalse( $shows( 2, [ 'category_ids' => [ 5 ] ] ), 'It would be untrue for the way it is also sold.' );
		self::assertFalse( $shows( 3, [ 'category_ids' => [ 5 ] ] ), 'Nothing is known about this product.' );
		self::assertFalse( $shows( 4, [ 'category_ids' => [ 6 ] ] ) );
		self::assertFalse( $shows( 5, [ 'category_ids' => [ 5 ], 'in_stock' => false ] ) );
	}

	public function test_staff_choose_per_product_and_a_variation_follows_its_product_until_it_has_its_own_choice(): void {
		$messages = $this->messages( self::message( 'a' ), self::message( 'b', [ 'automatic' => false ] ) );
		$lines    = static fn ( \WC_Product $product ): array => self::lines( $messages->for_product( $product ) );

		self::assertSame( [ 'Message a' ], $lines( self::product( 1 ) ) );
		self::assertSame( [ 'Message a', 'Message b' ], $lines( self::product( 2, self::chosen( 'add', 'b' ) ) ) );
		self::assertSame( [ 'Message b' ], $lines( self::product( 3, self::chosen( 'only', 'b' ) ) ) );
		self::assertSame( [], $lines( self::product( 4, self::chosen( 'none' ) ) ) );
		self::assertSame( [ 'Message b' ], $lines( self::product( 31, [ 'type' => 'variation', 'parent_id' => 3 ] ) ) );
		self::assertSame( [ 'Message a' ], $lines( self::product( 32, [ 'type' => 'variation', 'parent_id' => 3 ] + self::chosen( 'automatic' ) ) ) );
	}

	public function test_a_translated_product_follows_its_original(): void {
		$messages = $this->messages( self::message( 'a' ), self::message( 'b', [ 'automatic' => false ] ) );
		self::product( 1, self::chosen( 'only', 'b' ) );
		add_filter( StorefrontLanguage::SETTINGS_ID_FILTER, static fn ( int $id ): int => 101 === $id ? 1 : $id );

		self::assertSame( [ 'Message b' ], self::lines( $messages->for_product( self::product( 101 ) ) ) );
	}

	public function test_places_and_the_highest_number(): void {
		$messages = $this->messages( self::message( 'a', [ 'places' => [ ProductMessage::ON_CART ] ] ), ...array_map( static fn ( string $letter ): ProductMessage => self::message( $letter ), [ 'b', 'c', 'd', 'e', 'f' ] ) );

		self::assertSame( [ 'Message b', 'Message c', 'Message d', 'Message e' ], self::lines( $messages->for_product( self::product( 1 ), ProductMessage::ON_PRODUCT ) ) );
		self::assertSame( [ 'Message a', 'Message b', 'Message c', 'Message d' ], self::lines( $messages->for_product( self::product( 1 ), ProductMessage::ON_CART ) ) );
	}

	public function test_the_words(): void {
		self::assertSame( 'Pre-order – Ready in 2 to 3 weeks', self::lines( $this->messages( self::pre_order() )->for_product( self::product( 1 ) ) )[0] );
		self::assertSame( 'Ready in 1 day', ProductMessageTexts::wait( ProductMessageWait::between( 1, 1, 'days' ) ) );
		self::assertSame( 'Ready in 2 weeks', ProductMessageTexts::wait( ProductMessageWait::between( 2, 2, 'weeks' ) ) );
		self::assertSame( 'Available from 15 January 2027', ProductMessageTexts::wait( ProductMessageWait::available_from( '2027-01-15' ) ) );
	}

	public function test_a_list_keeps_availability_types_so_the_next_page_view_does_not_read_them_again(): void {
		$this->types = [ 1 => [ 'in_store' ], 2 => [ 'in_store' ] ];
		$message     = self::message( 'a', [ 'types' => [ 'in_store' ] ] );
		self::save( $message );
		$view = function ( string $place ): int {
			$this->type_reads = 0;
			$reader           = $this->reader();
			$messages         = new ProductMessages( new ProductMessageStore(), $reader, fn (): int => $this->now );
			foreach ( [ 1, 2 ] as $id ) {
				self::assertCount( 1, $messages->for_product( self::product( $id ), $place ) );
			}
			$reader->keep_types();

			return $this->type_reads;
		};

		self::assertSame( 2, $view( ProductMessage::ON_LISTS ) );
		self::assertSame( 0, $view( ProductMessage::ON_LISTS ) );
		self::assertSame( 2, $view( ProductMessage::ON_CART ), 'The cart and the order always ask again.' );
		ProductMessageFactsReader::forget_types();
		self::assertSame( 2, $view( ProductMessage::ON_LISTS ) );
	}

	public function test_page_caches_are_emptied_after_a_change_and_at_the_next_start_or_end(): void {
		$emptied = 0;
		add_action( 'litespeed_purge_all', static function () use ( &$emptied ): void {
			++$emptied;
		} );
		( new PageCacheRefresh( fn (): ProductMessages => new ProductMessages( new ProductMessageStore(), $this->reader(), fn (): int => $this->now ) ) )->register();

		$store = self::save( self::message( 'a', [ 'starts_at' => self::NOW + 100, 'ends_at' => self::NOW + 200 ] ), self::message( 'b', [ 'active' => false, 'ends_at' => self::NOW + 50 ] ) );
		self::assertSame( 2, $emptied );
		self::assertSame( self::NOW + 100, wp_next_scheduled( PageCacheRefresh::HOOK ) );

		$this->now += 100;
		do_action( PageCacheRefresh::HOOK );
		self::assertSame( 3, $emptied );
		self::assertSame( self::NOW + 200, wp_next_scheduled( PageCacheRefresh::HOOK ) );

		self::assertTrue( $store->delete( 'aaaaaaaa' ) );
		self::assertFalse( wp_next_scheduled( PageCacheRefresh::HOOK ) );
	}
}
