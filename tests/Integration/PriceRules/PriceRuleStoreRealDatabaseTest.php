<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Integration\PriceRules;

use CetechDeliveryEngine\Domain\RateCard\PriceRules;
use CetechDeliveryEngine\Infrastructure\Persistence\RateCardPriceRuleStore;
use CetechDeliveryEngine\Infrastructure\Persistence\TableNames;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbRateCardRepository;
use CetechDeliveryEngine\Tests\Support\RealMysqliWpdb;
use PHPUnit\Framework\TestCase;

/**
 * Price rules saved, read, kept and removed with their Delivery Charge on a real database.
 *
 * @group price-rules-real-db
 */
final class PriceRuleStoreRealDatabaseTest extends TestCase {

	private const PREFIX = 'prules_';

	private RealMysqliWpdb $wpdb;

	private WpdbRateCardRepository $cards;

	protected function setUp(): void {
		parent::setUp();
		$connection = RealMysqliWpdb::try_connect();
		if ( null === $connection ) {
			self::markTestSkipped( 'BLOCKED BY TEST DEPENDENCY: isolated MySQL/MariaDB is not reachable.' );
		}
		$this->wpdb      = new RealMysqliWpdb( $connection->pdo(), self::PREFIX );
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->drop();
		$cards = TableNames::for( 'rate_cards' );
		$rules = TableNames::for( 'rate_card_rules' );
		foreach (
			[
				"CREATE TABLE {$cards} (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, internal_code varchar(64) NOT NULL UNIQUE, delivery_offer_id bigint unsigned NOT NULL, destination_zone_id bigint unsigned NOT NULL, logistics_profile_id bigint unsigned NULL, supplier_id bigint unsigned NULL, origin_id bigint unsigned NULL, charge_type varchar(32) NOT NULL, base_amount decimal(19,4) NOT NULL, base_currency char(3) NOT NULL, priority int NOT NULL, effective_from datetime NULL, effective_to datetime NULL, status varchar(16) NOT NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL) ENGINE=InnoDB",
				"CREATE TABLE {$rules} (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, rate_card_id bigint unsigned NOT NULL, rule_key varchar(64) NOT NULL, rule_value longtext NULL, created_at datetime NOT NULL, updated_at datetime NOT NULL) ENGINE=InnoDB",
			] as $sql
		) {
			self::assertNotFalse( $this->wpdb->query( $sql ), $this->wpdb->last_error );
		}
		$this->cards = new WpdbRateCardRepository( new RateCardPriceRuleStore() );
	}

	protected function tearDown(): void {
		if ( isset( $this->wpdb ) ) {
			$this->drop();
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_rules_are_saved_and_come_back_on_every_read(): void {
		$rules = PriceRules::from_array( [ 'free_from_amount' => '10000', 'order_by_time' => '15:00', 'weight_steps' => [ [ 'from' => '20', 'amount' => '150' ] ], 'weight_unit' => 'kg' ] )->to_array();
		$id    = $this->cards->save( [ PriceRules::KEY => $rules ] + $this->card( 'same-day' ) );
		$plain = $this->cards->save( $this->card( 'next-day' ) );

		foreach ( [ $this->cards, new WpdbRateCardRepository() ] as $reader ) {
			self::assertSame( $rules, $reader->findById( $id )[ PriceRules::KEY ] );
			self::assertSame( $rules, $reader->findByCode( 'same-day' )[ PriceRules::KEY ] );
			self::assertSame( [ $rules, [] ], array_column( $reader->list(), PriceRules::KEY ) );
			self::assertSame( [ $rules, [] ], array_column( $reader->page_after( 0 ), PriceRules::KEY ), 'the configuration export reads pages' );
			self::assertSame( [ $rules, [] ], array_column( $reader->listActiveForQuoteMatch( 2, 3, 'GHS' ), PriceRules::KEY ) );
			self::assertSame( [], $reader->findById( $plain )[ PriceRules::KEY ] );
		}
	}

	public function test_a_save_that_does_not_mention_rules_keeps_them_and_an_empty_list_clears_them(): void {
		$rules = PriceRules::from_array( [ 'minimum_amount' => '200' ] )->to_array();
		$id    = $this->cards->save( [ PriceRules::KEY => $rules ] + $this->card( 'a' ) );

		$this->cards->save( [ 'id' => $id, 'base_amount' => '90' ] + $this->card( 'a' ) );
		self::assertSame( $rules, $this->cards->findById( $id )[ PriceRules::KEY ] );

		$this->cards->save( [ 'id' => $id, PriceRules::KEY => [] ] + $this->card( 'a' ) );
		self::assertSame( [], $this->cards->findById( $id )[ PriceRules::KEY ] );
		self::assertSame( 0, $this->rule_rows() );
	}

	public function test_a_charge_is_not_saved_without_its_rules(): void {
		$this->wpdb->query( 'DROP TABLE ' . TableNames::for( 'rate_card_rules' ) );

		self::assertSame( 0, $this->cards->save( [ PriceRules::KEY => [ 'minimum_amount' => '200' ] ] + $this->card( 'a' ) ) );
		self::assertSame( 0, $this->cards->count_all() );
	}

	public function test_unreadable_rules_are_marked_and_not_dropped(): void {
		$id = $this->cards->save( [ PriceRules::KEY => [ 'minimum_amount' => '200' ] ] + $this->card( 'a' ) );
		$this->wpdb->query( 'UPDATE ' . TableNames::for( 'rate_card_rules' ) . " SET rule_value = '{broken'" );

		self::assertFalse( ( new WpdbRateCardRepository() )->findById( $id )[ PriceRules::KEY ] );
	}

	public function test_deleting_a_charge_deletes_its_rules(): void {
		$id = $this->cards->save( [ PriceRules::KEY => [ 'minimum_amount' => '200' ] ] + $this->card( 'a' ) );

		self::assertTrue( $this->cards->hardDelete( $id ) );
		self::assertSame( 0, $this->rule_rows() );
	}

	private function rule_rows(): int {
		return (int) $this->wpdb->get_var( 'SELECT COUNT(*) FROM ' . TableNames::for( 'rate_card_rules' ) );
	}

	/** @return array<string, mixed> */
	private function card( string $code ): array {
		return [ 'internal_code' => $code, 'delivery_offer_id' => 2, 'destination_zone_id' => 3, 'charge_type' => 'fixed_per_shipment', 'base_amount' => '80', 'base_currency' => 'GHS', 'status' => 'active' ];
	}

	private function drop(): void {
		foreach ( [ 'rate_cards', 'rate_card_rules' ] as $suffix ) {
			$this->wpdb->query( 'DROP TABLE IF EXISTS ' . TableNames::for( $suffix ) );
		}
	}
}
