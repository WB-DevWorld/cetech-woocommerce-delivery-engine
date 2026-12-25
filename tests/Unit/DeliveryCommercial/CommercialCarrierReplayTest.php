<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\DeliveryCommercial;

use CetechDeliveryEngine\Domain\DeliveryPromotion\{DeliveryPromotionPlan, FixedDeliveryPromotion};
use CetechDeliveryEngine\Domain\DeliveryQuote\QuoteTerms;
use CetechDeliveryEngine\Tests\Support\DeliveryQuote\QuoteFixtures;
use CetechDeliveryEngine\Tests\Support\ServicePromise\Handoff\PromiseHandoffFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/DeliveryQuote/QuoteFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/ServicePromise/Handoff/PromiseHandoffFixture.php';

/** Historical structural replay only: no provider, live policy, native charge or freshness proof. */
final class CommercialCarrierReplayTest extends TestCase {
	public function test_every_representable_generic_promotion_refusal_retains_its_exact_historical_reason(): void {
		$terms = QuoteFixtures::terms(); $rule = self::rule(); $key = self::key( $terms );
		foreach ( [ 'component_unavailable', 'promotion_unavailable', 'promotion_already_applied', 'money_unit_mismatch', 'discount_exceeds_list', 'evidence_unavailable', 'evidence_invalid', 'eligibility_unavailable', 'ineligible', 'budget_unavailable', 'budget_exhausted' ] as $reason ) {
			$refused = DeliveryPromotionPlan::refused( $terms, $key, $rule, $reason );
			$restored = DeliveryPromotionPlan::from_json( $terms, $rule, $refused->to_private_json() );
			self::assertSame( $refused->digest(), $restored->digest() );
			self::assertFalse( $restored->planned() ); self::assertNull( $restored->preview_money() );
		}
	}

	public function test_declared_negative_promotion_evidence_stays_negative_on_replay(): void {
		$terms = QuoteFixtures::terms(); $rule = self::rule(); $evidence = self::promotion_evidence( $terms, $rule );
		$evidence['budget'] = [ 'state' => 'exhausted', 'evidence_digest' => hash( 'sha256', 'exhausted frozen budget' ) ];
		$plan = DeliveryPromotionPlan::from_evidence( $terms, self::key( $terms ), $rule, 'frozen_promotion_provider', 2, $evidence );
		$restored = DeliveryPromotionPlan::from_json( $terms, $rule, $plan->to_private_json() );
		self::assertSame( $plan->to_private_json(), $restored->to_private_json() );
		self::assertSame( 'budget_exhausted', $restored->reason_code() ); self::assertNull( $restored->preview_money() );
	}

	#[DataProvider( 'invalid_plans' )]
	public function test_altered_plan_output_or_binding_cannot_gain_planning_authority( string $edit ): void {
		$terms = QuoteFixtures::terms(); $rule = self::rule(); $data = self::plan( $terms, $rule )->private_facts();
		switch ( $edit ) {
			case 'money': $data['money']['final']['amount'] = '1.00'; break;
			case 'funding': $data['funding_source']['code'] = 'different_funder'; break;
			case 'reason': $data['reason_code'] = 'budget_exhausted'; break;
			case 'terms': $data['terms_digest'] = hash( 'sha256', 'foreign terms' ); break;
			case 'component': $data['component_key'] = hash( 'sha256', 'foreign component' ); break;
			case 'rule': $data['rule']['version'] = 3; break;
			case 'budget': $data['evidence']['budget']['state'] = 'exhausted'; break;
			case 'missing_evidence': $data['evidence'] = null; break;
			case 'extra': $data['native_charge_admitted'] = true; break;
		}
		$this->expectException( \InvalidArgumentException::class ); DeliveryPromotionPlan::from_array( $terms, $rule, $data );
	}
	public static function invalid_plans(): array { return array_map( static fn( string $edit ): array => [ $edit ], [ 'money', 'funding', 'reason', 'terms', 'component', 'rule', 'budget', 'missing_evidence', 'extra' ] ); }

	public function test_foreign_frozen_rule_is_not_used_to_reprice_a_saved_plan(): void {
		$terms = QuoteFixtures::terms(); $plan = self::plan( $terms, self::rule() );
		$data = self::rule()->private_facts(); $data['discount']['amount'] = '4.00';
		$this->expectException( \InvalidArgumentException::class );
		DeliveryPromotionPlan::from_json( $terms, FixedDeliveryPromotion::from_array( $data ), $plan->to_private_json() );
	}

	private static function key( QuoteTerms $terms ): string { return $terms->private_facts()['groups'][0]['component_key']; }
	private static function rule(): FixedDeliveryPromotion {
		return FixedDeliveryPromotion::from_array( [ 'format_version' => 1, 'code' => 'frozen_fixed_discount', 'version' => 4, 'discount' => [ 'amount' => '3.00', 'currency' => 'GHS', 'precision' => 2 ], 'funding_source' => [ 'code' => 'frozen_private_funder', 'version' => 7 ] ] );
	}
	private static function promotion_evidence( QuoteTerms $terms, FixedDeliveryPromotion $rule ): array {
		return [ 'format_version' => 1, 'provider' => [ 'code' => 'frozen_promotion_provider', 'version' => 2 ], 'terms_digest' => $terms->digest(), 'component_key' => self::key( $terms ), 'rule_digest' => $rule->digest(), 'eligibility' => [ 'state' => 'eligible', 'evidence_digest' => hash( 'sha256', 'frozen eligible' ) ], 'budget' => [ 'state' => 'available', 'evidence_digest' => hash( 'sha256', 'frozen available' ) ] ];
	}
	private static function plan( QuoteTerms $terms, FixedDeliveryPromotion $rule ): DeliveryPromotionPlan {
		return DeliveryPromotionPlan::from_evidence( $terms, self::key( $terms ), $rule, 'frozen_promotion_provider', 2, self::promotion_evidence( $terms, $rule ) );
	}
}
