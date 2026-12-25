<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\FeeAfterOrder;

use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrder;
use CetechDeliveryEngine\Application\FeeAfterOrder\FeeAfterOrderSettings;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Bootstrap\Module\FeeAfterOrderModule;
use CetechDeliveryEngine\Domain\FeeAfterOrder\DeclineRule;
use PHPUnit\Framework\TestCase;

final class FeeAfterOrderSettingsTest extends TestCase {

	protected function tearDown(): void {
		FeeAfterOrder::install( null );
		unset( $GLOBALS['cetech_de_test_options'][ FeeAfterOrderSettings::OPTION ] );
	}

	public function test_it_is_off_until_someone_turns_it_on_and_picks_an_option(): void {
		self::assertFalse( ( new FeatureFlags() )->defaults()[ FeeAfterOrderModule::SWITCH ] );
		self::assertFalse( FeeAfterOrder::active() );
		self::assertFalse( FeeAfterOrder::covers( 5, [ 'country' => 'GH', 'city' => 'Tamale' ] ) );
		self::assertFalse( FeeAfterOrderSettings::from_input( [] )->covers( 5, [ 'country' => 'GH', 'city' => 'Tamale' ], 'GH' ) );
	}

	public function test_it_covers_only_chosen_options_in_chosen_countries_with_a_region_or_town(): void {
		$settings = new FeeAfterOrderSettings( [ 5 ] );

		self::assertTrue( $settings->covers( 5, [ 'country' => 'gh', 'city' => 'Tamale' ], 'GH' ) );
		self::assertTrue( $settings->covers( 5, [ 'country' => 'GH', 'state' => 'NP' ], 'GH' ) );
		self::assertFalse( $settings->covers( 6, [ 'country' => 'GH', 'city' => 'Tamale' ], 'GH' ) );
		self::assertFalse( $settings->covers( 5, [ 'country' => 'TG', 'city' => 'Lomé' ], 'GH' ) );
		self::assertFalse( $settings->covers( 5, [ 'country' => 'GH', 'city' => ' ' ], 'GH' ) );
		self::assertFalse( ( new FeeAfterOrderSettings( [ 5 ], [ 'TG' ] ) )->covers( 5, [ 'country' => 'GH', 'city' => 'Tamale' ], 'GH' ) );
	}

	public function test_bad_input_falls_back_to_the_safe_choice(): void {
		$settings = FeeAfterOrderSettings::from_input( [ 'offer_ids' => [ '5', 5, -1, 'x', [] ], 'countries' => [ 'gh', 'GHA', 3 ], 'valid_days' => '900', 'decline_rule' => 'pay_double' ] );

		self::assertSame( [ 5 ], $settings->offer_ids );
		self::assertSame( [ 'GH' ], $settings->countries );
		self::assertSame( FeeAfterOrderSettings::MAX_VALID_DAYS, $settings->valid_days );
		self::assertSame( DeclineRule::Contact, $settings->decline_rule );
	}

	public function test_a_refund_is_promised_only_when_the_shop_chose_that_rule(): void {
		self::assertStringContainsString( 'give back', DeclineRule::FullRefund->customer_text() );
		self::assertStringNotContainsString( 'give back', DeclineRule::Contact->customer_text() . DeclineRule::CollectOnly->customer_text() );
		self::assertFalse( DeclineRule::CollectOnly->allows_declining() );
	}
}
