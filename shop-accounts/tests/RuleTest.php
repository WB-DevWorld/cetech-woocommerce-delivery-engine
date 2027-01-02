<?php

declare(strict_types=1);

namespace CetechShopAccounts\Tests;

use CetechShopAccounts\Rule;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/src/Rule.php';

final class RuleTest extends TestCase {

	private const DAY = 86400;

	public function test_an_account_goes_through_its_life(): void {
		$last = strtotime( '2025-01-10 12:00:00 UTC' );
		$due  = Rule::due( $last, 24, 'months' );
		self::assertSame( '2027-01-10', gmdate( 'Y-m-d', $due ) );

		self::assertSame( 'keep', Rule::action( $last, $due, [], $due - 31 * self::DAY ) );
		$warned = $due - 30 * self::DAY;
		self::assertSame( 'warn', Rule::action( $last, $due, [], $warned ) );
		$warning = [ 'last_used' => $last, 'delete_on' => Rule::deletion_day( $due, $warned ) ];
		self::assertSame( 'wait', Rule::action( $last, $due, $warning, $due - 1 ) );
		self::assertSame( 'delete', Rule::action( $last, $due, $warning, $due ) );
	}

	public function test_an_account_long_overdue_still_gets_the_full_warning(): void {
		$last = strtotime( '2020-01-01 UTC' );
		$due  = Rule::due( $last, 24, 'months' );
		$now  = strtotime( '2027-01-02 UTC' );
		self::assertSame( 'warn', Rule::action( $last, $due, [], $now ) );
		$warning = [ 'last_used' => $last, 'delete_on' => Rule::deletion_day( $due, $now ) ];
		self::assertSame( 'wait', Rule::action( $last, $due, $warning, $now + 29 * self::DAY ) );
		self::assertSame( 'delete', Rule::action( $last, $due, $warning, $now + 30 * self::DAY ) );
	}

	public function test_a_warning_about_an_earlier_visit_does_not_count(): void {
		$last    = strtotime( '2025-01-10 UTC' );
		$due     = Rule::due( $last, 24, 'months' );
		$warning = [ 'last_used' => $last - self::DAY, 'delete_on' => $due - 90 * self::DAY ];
		self::assertSame( 'warn', Rule::action( $last, $due, $warning, $due + self::DAY ) );
	}

	public function test_a_longer_period_set_after_the_warning_wins(): void {
		$last    = strtotime( '2025-01-10 UTC' );
		$due     = Rule::due( $last, 24, 'months' );
		$warning = [ 'last_used' => $last, 'delete_on' => $due ];
		self::assertSame( 'keep', Rule::action( $last, Rule::due( $last, 36, 'months' ), $warning, $due + self::DAY ) );
	}

	public function test_an_account_without_a_recorded_visit_is_kept(): void {
		self::assertSame( 'keep', Rule::action( 0, Rule::due( 0, 24, 'months' ), [], strtotime( '2027-01-02 UTC' ) ) );
	}
}
