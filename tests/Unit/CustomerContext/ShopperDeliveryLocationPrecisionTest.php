<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CustomerContext;

use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Domain\CustomerContext\ShopperLocationPrecision;
use CetechDeliveryEngine\Domain\Enum\CoverageMode;
use CetechDeliveryEngine\Domain\Enum\RecordStatus;
use CetechDeliveryEngine\Presentation\Shared\CustomerStorefrontCopy;
use CetechDeliveryEngine\Tests\Support\ShopperLocationPrecisionFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ShopperDeliveryLocationPrecisionTest extends TestCase {

	/** Frank, 31 December 2026: no price and no promise before region, town and area are given. */
	public function test_shoppers_give_region_town_and_area_before_any_price(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();

		$levels = array_map(
			static fn ( MatchingLocation $place ): ?string => $fx->precision->evaluate( $place )->required_level,
			[
				$fx->matching_country(),
				$fx->matching_greater_accra(),
				$fx->matching_accra(),
				$fx->matching_typed_accra_without_key(),
				$fx->whole( $fx->matching_accra() ),
			]
		);

		self::assertSame( [ ShopperLocationPrecision::LEVEL_REGION, ShopperLocationPrecision::LEVEL_LOCALITY, ShopperLocationPrecision::LEVEL_AREA, ShopperLocationPrecision::LEVEL_AREA, null ], $levels );
		self::assertSame( CustomerStorefrontCopy::enter_area_for_exact_fee(), $fx->precision->evaluate( $fx->matching_accra() )->public_message );
	}

	/** @return iterable<string, array{array<string, string>, bool}> */
	public static function pages(): iterable {
		$posted = [ 'cetech_de_matching_city' => 'Accra' ];
		$asked  = [ 'action' => MatchingLocationOptionsEndpoint::ACTION, 'city' => 'Accra' ];

		yield 'added from a stored page' => [ $posted, true ];
		yield 'added from a page with the field left empty' => [ $posted + [ 'cetech_de_matching_area' => '' ], false ];
		yield 'options for a stored page' => [ $asked, true ];
		yield 'options for a page with the field left empty' => [ $asked + [ 'area' => '' ], false ];
		yield 'a product page being printed' => [ [], false ];
	}

	/**
	 * A stored page from before the area field sells by the rule it was made with. A page that has the field can't skip it.
	 *
	 * @param array<string, string> $sent
	 */
	#[DataProvider( 'pages' )]
	public function test_only_a_page_without_the_field_is_let_off_the_area( array $sent, bool $sold ): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		[ $post, $request ] = [ $_POST, $_REQUEST ];
		$_POST              = $sent;
		$_REQUEST           = $sent;

		try {
			self::assertSame( $sold, $fx->precision->evaluate( $fx->matching_accra() )->sufficient );
			self::assertFalse( $fx->precision->evaluate( $fx->matching_country() )->sufficient );
		} finally {
			[ $_POST, $_REQUEST ] = [ $post, $request ];
		}
	}

	public function test_a_town_that_is_not_on_the_list_leaves_nobody_stuck(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$typed = MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'New Village', 'area' => 'By the school' ] );

		self::assertTrue( $fx->precision->evaluate( $typed )->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_AREA, $fx->precision->evaluate( MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA', 'city' => 'New Village' ] ) )->required_level );
	}

	public function test_a_country_without_a_town_list_is_not_asked_for_an_area(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();

		self::assertFalse( $fx->precision->area_required( 'FR' ) );
		self::assertTrue( $fx->precision->area_required( 'GH' ) );
	}

	public function test_country_only_coverage_is_sufficient(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_active_zone( 9, 'National' );
		$fx->groups->save_group(
			[
				'zone_id'          => 9,
				'root_location_id' => $fx->geo->ghana->id,
				'coverage_mode'    => CoverageMode::EntireArea->value,
				'status'           => RecordStatus::Active->value,
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_country() );

		self::assertTrue( $result->sufficient );
		self::assertNull( $result->required_level );
	}

	public function test_country_with_region_coverage_requires_region(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();

		$result = $fx->precision->evaluate_price( $fx->matching_country() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_REGION, $result->required_level );
		self::assertSame( CustomerStorefrontCopy::select_region_for_exact_fee(), $result->public_message );
		self::assertSame(
			[
				'sufficient'     => false,
				'required_level' => ShopperLocationPrecision::LEVEL_REGION,
				'reason'         => ShopperLocationPrecision::REASON_NARROWER_COVERAGE,
				'message_key'    => ShopperLocationPrecision::MESSAGE_KEY_REGION,
			],
			$result->toArray()
		);
	}

	public function test_region_without_narrower_coverage_is_sufficient(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertTrue( $result->sufficient );
		self::assertNull( $result->required_level );
	}

	public function test_selected_descendants_nested_member_requires_locality(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_LOCALITY, $result->required_level );
		self::assertSame( ShopperLocationPrecision::REASON_SELECTED_DESCENDANT, $result->reason );
		self::assertSame( CustomerStorefrontCopy::select_city_town_for_exact_fee(), $result->public_message );
	}

	public function test_canonical_accra_locality_is_sufficient(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_accra() );

		self::assertTrue( $result->sufficient );
		self::assertNull( $result->required_level );
	}

	public function test_non_accra_canonical_locality_under_same_region_is_sufficient(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_tema() );

		self::assertTrue( $result->sufficient );
		self::assertNull( $result->required_level );
	}

	/** Checkout reads a town typed in full as the town itself, and the product page shows the same price. */
	public function test_typed_accra_counts_as_accra_as_at_the_checkout(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_typed_accra_without_key() );

		self::assertTrue( $result->sufficient );
		self::assertNull( $result->required_level );
	}

	public function test_inactive_nested_zone_is_ignored(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_active_zone( 1, 'Accra', RecordStatus::Inactive->value );
		$fx->groups->save_group(
			[
				'zone_id'          => 1,
				'root_location_id' => $fx->geo->greater_accra->id,
				'coverage_mode'    => CoverageMode::SelectedDescendants->value,
				'status'           => RecordStatus::Active->value,
				'members'          => [
					[ 'location_id' => $fx->geo->accra->id, 'membership' => 'include' ],
				],
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertTrue( $result->sufficient );
	}

	public function test_inactive_coverage_group_is_ignored(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_active_zone( 1, 'Accra' );
		$fx->groups->save_group(
			[
				'zone_id'          => 1,
				'root_location_id' => $fx->geo->greater_accra->id,
				'coverage_mode'    => CoverageMode::SelectedDescendants->value,
				'status'           => RecordStatus::Inactive->value,
				'members'          => [
					[ 'location_id' => $fx->geo->accra->id, 'membership' => 'include' ],
				],
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertTrue( $result->sufficient );
	}

	public function test_review_required_group_is_ignored(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_active_zone( 1, 'Accra' );
		$fx->groups->save_group(
			[
				'zone_id'          => 1,
				'root_location_id' => $fx->geo->greater_accra->id,
				'coverage_mode'    => CoverageMode::SelectedDescendants->value,
				'status'           => RecordStatus::Active->value,
				'review_required'  => 1,
				'members'          => [
					[ 'location_id' => $fx->geo->accra->id, 'membership' => 'include' ],
				],
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertTrue( $result->sufficient );
	}

	public function test_entire_except_exclusion_fails_closed_for_broad_region(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_active_zone( 4, 'Greater Accra except Accra' );
		$fx->groups->save_group(
			[
				'zone_id'          => 4,
				'root_location_id' => $fx->geo->greater_accra->id,
				'coverage_mode'    => CoverageMode::EntireExcept->value,
				'status'           => RecordStatus::Active->value,
				'members'          => [
					[ 'location_id' => $fx->geo->accra->id, 'membership' => 'exclude' ],
				],
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_LOCALITY, $result->required_level );
		self::assertSame( ShopperLocationPrecision::REASON_ENTIRE_EXCEPT, $result->reason );
	}

	public function test_no_usable_pack_preserves_legacy_sufficiency(): void {
		$fx = new ShopperLocationPrecisionFixture();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertTrue( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::REASON_LEGACY_NO_PACK, $result->reason );
	}

	/** Without this, every shopper in Accra was offered the option for "Ghana except Greater Accra", and refused at checkout. */
	public function test_without_a_pack_a_country_alone_still_asks_for_the_region_when_areas_differ_by_region(): void {
		$fx = new ShopperLocationPrecisionFixture();
		self::assertTrue( $fx->precision->evaluate_price( $fx->matching_country() )->sufficient );

		$fx->add_active_zone( 4, 'Ghana except Greater Accra' );
		$fx->groups->save_group(
			[
				'zone_id'          => 4,
				'root_location_id' => $fx->geo->ghana->id,
				'coverage_mode'    => CoverageMode::EntireExcept->value,
				'status'           => RecordStatus::Active->value,
				'members'          => [
					[ 'location_id' => $fx->geo->greater_accra->id, 'membership' => 'exclude' ],
				],
			]
		);

		$result = $fx->precision->evaluate_price( $fx->matching_country() );
		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_REGION, $result->required_level );
		self::assertTrue( $fx->precision->evaluate_price( $fx->matching_greater_accra() )->sufficient );
	}

	public function test_does_not_walk_geography_tables(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();
		$fx->add_accra_selected_descendants();
		$fx->geo->locations->list_by_country_calls              = 0;
		$fx->geo->locations->search_localities_calls            = 0;
		$fx->geo->locations->count_descendants_calls            = 0;
		$fx->geo->locations->list_children_calls                = 0;
		$fx->geo->locations->find_unique_exact_descendant_calls = 0;

		$fx->precision->evaluate_price( $fx->matching_greater_accra() );
		$fx->precision->evaluate_price( $fx->matching_accra() );
		$fx->precision->evaluate_price( $fx->matching_country() );

		self::assertSame( 0, $fx->geo->locations->list_by_country_calls );
		self::assertSame( 0, $fx->geo->locations->search_localities_calls );
		self::assertSame( 0, $fx->geo->locations->count_descendants_calls );
		self::assertSame( 0, $fx->geo->locations->list_children_calls );
		self::assertSame( 0, $fx->geo->locations->find_unique_exact_descendant_calls );
	}

	public function test_missing_matching_location_is_sufficient_placeholder(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();

		self::assertTrue( $fx->precision->evaluate_price( null )->sufficient );
		self::assertTrue( $fx->precision->evaluate_price( MatchingLocation::fromInput( [] ) )->sufficient );
	}

	public function test_country_selected_descendant_locality_with_adm1_requires_region(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_country_root_selected_locality( $fx->geo->accra );

		$result = $fx->precision->evaluate_price( $fx->matching_country() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_REGION, $result->required_level );
		self::assertSame( ShopperLocationPrecision::REASON_SELECTED_DESCENDANT, $result->reason );
	}

	public function test_country_direct_locality_requires_locality(): void {
		$fx      = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$harbour = $fx->seed_direct_country_locality();
		$fx->add_country_root_selected_locality( $harbour, 12 );

		$result = $fx->precision->evaluate_price( $fx->matching_country() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_LOCALITY, $result->required_level );
	}

	public function test_country_descendant_administrative_root_requires_region(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_greater_accra_entire_area();

		$result = $fx->precision->evaluate_price( $fx->matching_country() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_REGION, $result->required_level );
	}

	public function test_region_nested_locality_requires_locality(): void {
		$fx = ( new ShopperLocationPrecisionFixture() )->with_usable_gh_pack();
		$fx->add_accra_selected_descendants();

		$result = $fx->precision->evaluate_price( $fx->matching_greater_accra() );

		self::assertFalse( $result->sufficient );
		self::assertSame( ShopperLocationPrecision::LEVEL_LOCALITY, $result->required_level );
	}
}
