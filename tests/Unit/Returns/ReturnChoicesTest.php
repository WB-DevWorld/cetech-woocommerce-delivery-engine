<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Returns;

use CetechDeliveryEngine\Application\Returns\ReturnChoices;
use CetechDeliveryEngine\Application\Returns\ReturnPolicy;
use CetechDeliveryEngine\Application\Returns\ReturnRefused;
use CetechDeliveryEngine\Domain\Returns\ReturnMethod;
use CetechDeliveryEngine\Domain\Returns\ReturnPayer;
use CetechDeliveryEngine\Domain\Returns\ReturnReason;
use CetechDeliveryEngine\Presentation\Frontend\CustomerReturnsRenderer;

final class ReturnChoicesTest extends ReturnTestCase {

	/** @return array{key: string, kind: string, words: string, customer_words: string, offered: bool} */
	private static function row( string $key, string $words = '', string $kind = '', string $customer_words = '', bool $offered = true ): array {
		return [ 'key' => $key, 'kind' => $kind, 'words' => $words, 'customer_words' => $customer_words, 'offered' => $offered ];
	}

	public function test_as_shipped_every_entry_is_offered_under_its_own_name(): void {
		$choices = new ReturnChoices();
		self::assertSame( ReturnChoices::kinds( ReturnChoices::REASONS ), $choices->offered( ReturnChoices::REASONS ) );
		self::assertSame( ReturnChoices::kinds( ReturnChoices::METHODS ), $choices->offered( ReturnChoices::METHODS ) );
	}

	public function test_entries_are_renamed_hidden_and_added(): void {
		$choices = new ReturnChoices();
		self::assertSame( '', $choices->save( [
			ReturnChoices::REASONS => [ self::row( 'damaged', 'Broken on the way' ), self::row( 'faulty', 'Does not work' ), self::row( 'changed_mind', offered: false ), self::row( '', ' Wrong size ', 'wrong_item' ), self::row( '' ), self::row( 'unknown', 'X' ) ],
			ReturnChoices::METHODS => [ self::row( '', 'Kumasi station', 'customer_sends', 'Bring it to our agent.' ) ],
		] ) );
		$offered = $choices->offered( ReturnChoices::REASONS );
		self::assertSame( [ 'wrong_item', 'damaged', 'faulty', 'delivery_failed', 'delivery_refused', 'fee_refused', 'own_1', 'other' ], array_keys( $offered ) );
		self::assertSame( [ 'Broken on the way', 'Wrong size' ], [ $offered['damaged'], $offered['own_1'] ] );
		self::assertSame( '', $choices->reasons()['faulty']->words, 'The plugin\'s own name stays translated.' );
		self::assertSame( [ ReturnReason::WrongItem, ReturnReason::ChangedMind, ReturnMethod::CustomerSends ], [ $choices->reason_kind( 'own_1' ), $choices->reason_kind( 'changed_mind' ), $choices->method_kind( 'own_1' ) ] );
		self::assertSame( [ 'Bring it to our agent.' ], $choices->texts() );

		// An emptied name brings the plugin's own back. What an entry works like never changes, and a new entry gets a new key.
		$choices->save( [ ReturnChoices::REASONS => [ self::row( 'damaged' ), self::row( 'own_1', 'Wrong size', 'damaged', offered: false ), self::row( '', 'Late', 'other' ) ] ] );
		self::assertSame( [ 'Arrived damaged', 'Late' ], [ $choices->offered( ReturnChoices::REASONS )['damaged'], $choices->offered( ReturnChoices::REASONS )['own_2'] ] );
		self::assertSame( 'wrong_item', $choices->reasons()['own_1']->kind );
	}

	public function test_a_mistake_in_either_list_saves_nothing(): void {
		$choices = new ReturnChoices();
		$choices->save( [ ReturnChoices::REASONS => [ self::row( '', 'Late', 'other' ) ] ] );
		$before = get_option( ReturnChoices::OPTION );
		$good   = [ self::row( 'damaged', 'Broken' ) ];
		$none   = array_map( static fn ( ReturnMethod $method ): array => self::row( $method->value, offered: false ), ReturnMethod::cases() );
		$many   = array_map( static fn ( int $number ): array => self::row( '', 'Way ' . $number, 'customer_brings' ), range( 0, ReturnChoices::OWN_MAX ) );
		self::assertSame( 'name', $choices->save( [ ReturnChoices::REASONS => [ self::row( 'own_1' ) ] ] ) );
		self::assertSame( 'kind', $choices->save( [ ReturnChoices::REASONS => $good, ReturnChoices::METHODS => [ self::row( '', 'Boat', 'boat' ) ] ] ) );
		self::assertSame( 'none_offered', $choices->save( [ ReturnChoices::REASONS => $good, ReturnChoices::METHODS => $none ] ) );
		self::assertSame( 'too_many', $choices->save( [ ReturnChoices::REASONS => $good, ReturnChoices::METHODS => $many ] ) );
		self::assertSame( $before, get_option( ReturnChoices::OPTION ) );
	}

	public function test_a_return_keeps_its_entry_and_follows_what_it_works_like(): void {
		$choices = new ReturnChoices();
		$choices->save( [
			ReturnChoices::REASONS => [ self::row( '', 'Wrong size', 'wrong_item' ) ],
			ReturnChoices::METHODS => [ self::row( '', 'Kumasi station', 'customer_sends', 'Bring it to our <b>agent</b>.' ) ],
		] );
		$shipment = $this->shipment();
		$return   = $this->service->record( $shipment->id, 'own_1', 'own_1', ReturnPayer::Undecided, [ self::DRILL => 1 ], '', '', 9 );
		self::assertSame( [ ReturnReason::WrongItem, 'own_1', ReturnMethod::CustomerSends, 'own_1' ], [ $return->reason, $return->reason_key, $return->method, $return->method_key ] );
		self::assertStringContainsString( 'Wrong size', $this->order_notes()[0] );
		self::assertSame( ReturnPayer::Shop, ( new ReturnPolicy( 7, true, ReturnPolicy::PAYER_BY_FAULT ) )->payer_for( $return->reason ) );
		ob_start();
		( new CustomerReturnsRenderer( $this->returns, $this->policies ) )->render( $GLOBALS['cetech_de_test_wc_orders'][7] );
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Bring it to our &lt;b&gt;agent', $html );
		self::assertStringNotContainsString( 'Kumasi station', $html );

		$choices->save( [ ReturnChoices::REASONS => [ self::row( 'own_1', 'Wrong size', offered: false ) ] ] );
		self::assertSame( 'Wrong size', $choices->reason_name( $return ) );
		$this->assert_refused( ReturnRefused::INCOMPLETE, fn () => $this->service->record( $shipment->id, 'own_1', 'own_1', ReturnPayer::Undecided, [ self::DRILL => 1 ], '', '', 9 ) );
	}

	public function test_a_damaged_or_missing_list_breaks_nothing(): void {
		update_option( ReturnChoices::OPTION, [ 'reasons' => [ 'x', [ 'key' => 'own_1', 'kind' => 'boat' ], [ 'key' => 'own_x', 'kind' => 'other', 'words' => 'X' ], [ 'key' => [], 'kind' => 'other' ] ], 'methods' => 'x' ] );
		$choices = new ReturnChoices();
		self::assertSame( ReturnChoices::kinds( ReturnChoices::REASONS ), $choices->offered( ReturnChoices::REASONS ) );
		self::assertSame( [ ReturnReason::Other, ReturnMethod::Undelivered ], [ $choices->reason_kind( 'own_1' ), $choices->method_kind( 'own_1' ) ] );
	}
}
