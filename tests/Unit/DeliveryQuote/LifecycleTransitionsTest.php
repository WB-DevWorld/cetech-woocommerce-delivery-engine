<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryQuote;

use CetechDeliveryEngine\Domain\DeliveryQuote\DeliveryQuote;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteHeader;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteJson;
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteTerms;
use CetechDeliveryEngine\Tests\Support\DeliveryQuote\QuoteFixtures;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/DeliveryQuote/QuoteFixtures.php';

final class LifecycleTransitionsTest extends TestCase {
	public function test_finite_legacy_profile_can_be_accepted_without_admitting_unknown_providers(): void {
		$context = QuoteFixtures::context(); $facts = QuoteFixtures::terms()->private_facts();
		$facts['groups'][0]['provider'] = [ 'code' => 'legacy_fixed_base_v1', 'version' => 1 ];
		$facts['groups'][0]['promotion']['provider'] = [ 'code' => 'native_no_delivery_promotion_v1', 'version' => 1 ];
		$terms = QuoteTerms::from_array( $facts ); $id = \CetechDeliveryEngine\Domain\DeliveryQuote\QuoteId::generate();
		$header = QuoteHeader::issue( $id, QuoteFixtures::owner(), $context, $terms, QuoteFixtures::time(), [ 'issue' => QuoteFixtures::digest( 'issue' ), 'accept' => QuoteFixtures::digest( 'accept' ), 'invalidate' => QuoteFixtures::digest( 'invalidate' ) ], 'legacy_fixed_base_v1', 1, QuoteFixtures::reference( $id ) );
		$quote = DeliveryQuote::issue( $header, $context, $terms );
		self::assertNull( $quote->reason_at( QuoteFixtures::time(), $context ) );
		self::assertSame( 'accepted', $quote->accept( QuoteFixtures::owner(), QuoteFixtures::reference( $id ), $context, QuoteFixtures::time(), 1, $header->body_digest(), $header->expires_at() )->state() );
		foreach ( [ [ 'code' => 'legacy_fixed_base_v1', 'version' => 2 ], [ 'code' => 'unknown_price_provider', 'version' => 1 ] ] as $provider ) {
			$changed = $facts; $changed['groups'][0]['provider'] = $provider;
			$other_terms = QuoteTerms::from_array( $changed );
			$other_header = QuoteHeader::issue( $id, QuoteFixtures::owner(), $context, $other_terms, QuoteFixtures::time(), $header->namespace_hashes(), 'legacy_fixed_base_v1', 1, QuoteFixtures::reference( $id ) );
			self::assertSame( 'quote_unavailable', DeliveryQuote::issue( $other_header, $context, $other_terms )->reason_at( QuoteFixtures::time(), $context ) );
		}
		$changed = $facts; $changed['groups'][0]['promotion']['provider'] = [ 'code' => 'fixture_none_v1', 'version' => 1 ];
		$other_terms = QuoteTerms::from_array( $changed );
		$other_header = QuoteHeader::issue( $id, QuoteFixtures::owner(), $context, $other_terms, QuoteFixtures::time(), $header->namespace_hashes(), 'legacy_fixed_base_v1', 1, QuoteFixtures::reference( $id ) );
		self::assertSame( 'quote_unavailable', DeliveryQuote::issue( $other_header, $context, $other_terms )->reason_at( QuoteFixtures::time(), $context ) );
	}

	public function test_correct_recomputed_body_digest_cannot_hydrate_incompatible_terms_manifest(): void {
		$quote = QuoteFixtures::issue(); $context = QuoteFixtures::context(); $facts = QuoteFixtures::terms()->private_facts(); $facts['groups'][0]['policy_digest'] = QuoteFixtures::digest( 'different_policy' ); $terms = QuoteTerms::from_array( $facts );
		$header_facts = $quote->header()->private_facts(); $header_facts['body_digest'] = hash( 'sha256', 'cetech-quote-body-v1:' . QuoteJson::encode( [ 'context' => $context->private_facts(), 'terms' => $terms->private_facts() ] ) );
		$this->expectException( \InvalidArgumentException::class ); DeliveryQuote::issue( QuoteHeader::from_array( $header_facts ), $context, $terms );
	}
	public function test_acceptance_has_no_reservation_placement_payment_or_stock_hold_fact(): void {
		$quote = QuoteFixtures::issue(); $accepted = $quote->accept( QuoteFixtures::owner(), QuoteFixtures::reference( $quote->header()->id() ), QuoteFixtures::context(), QuoteFixtures::time(), 1, $quote->header()->body_digest(), $quote->header()->expires_at() );
		self::assertSame( [ 'format_version', 'groups' ], array_keys( $accepted->terms()->private_facts() ) ); self::assertSame( $quote->terms()->to_private_json(), $accepted->terms()->to_private_json() ); self::assertSame( $quote->header()->to_private_json(), $accepted->header()->to_private_json() );
		foreach ( [ 'reserve', 'place', 'pay', 'stock_hold', 'capacity_expiry', 'native_hold_expires_at' ] as $name ) { self::assertFalse( method_exists( DeliveryQuote::class, $name ) ); self::assertArrayNotHasKey( $name, $accepted->header()->private_facts() ); }
	}
	public function test_aggregate_refuses_generic_json_instead_of_exposing_private_members(): void { $this->expectException( \LogicException::class ); json_encode( QuoteFixtures::issue(), JSON_THROW_ON_ERROR ); }
}
