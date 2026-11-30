<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleDraft;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleForm;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleScope;
use CetechDeliveryEngine\Tests\Support\PromiseRules\InMemoryPromiseRulesCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PromiseRuleFormTest extends TestCase {

	private const ZONE = 'Africa/Accra';

	/** A complete post. The figures are test inputs typed by a hypothetical staff member. */
	public static function valid_post(): array {
		return [
			'rule_name'     => 'Test rule',
			'rule_scope'    => 'delivery_option',
			'rule_option'   => '4',
			'working_day'   => [ 'mon' => '1', 'tue' => '1', 'fri' => '1' ],
			'cutoff'        => [ 'mon' => '15:00', 'tue' => '', 'fri' => '12:30' ],
			'closure_first' => [ '2026-12-25', '', '2026-12-31' ],
			'closure_last'  => [ '2026-12-26', '', '' ],
			'closure_note'  => [ 'Test closure', '', '' ],
			'day_unit'      => 'working_days',
			'lead_default_min' => '2',
			'lead_default_max' => '4',
			'lead_area'     => [ '21', 'any' ],
			'lead_profile'  => [ 'in_store', 'any' ],
			'lead_min'      => [ '0', '' ],
			'lead_max'      => [ '1', '' ],
			'from_date'     => '2026-12-01',
			'from_time'     => '09:00',
			'until_date'    => '',
			'until_time'    => '',
			'change_note'   => 'Test change',
		];
	}

	private function validate( array $post ): array {
		return PromiseRuleForm::from_post( $post, self::ZONE )->validate( new InMemoryPromiseRulesCatalog() );
	}

	public function test_a_complete_form_builds_the_exact_rule_staff_entered(): void {
		$result = $this->validate( self::valid_post() );
		self::assertSame( [], $result['errors'] );
		$rule = $result['rule'];
		self::assertInstanceOf( PromiseRuleDraft::class, $rule );
		self::assertSame( 'Test rule', $rule->name );
		self::assertTrue( $rule->scope->equals( PromiseRuleScope::delivery_option( 4 ) ) );
		self::assertSame( [ 'mon', 'tue', 'fri' ], $rule->working_days );
		self::assertSame( [ 'mon' => '15:00', 'fri' => '12:30' ], $rule->cutoffs );
		self::assertCount( 2, $rule->closures );
		self::assertSame( [ '2026-12-25', '2026-12-26', 'Test closure' ], [ $rule->closures[0]->first_day, $rule->closures[0]->last_day, $rule->closures[0]->note ] );
		self::assertSame( [ '2026-12-31', '2026-12-31' ], [ $rule->closures[1]->first_day, $rule->closures[1]->last_day ], 'A blank last day is a one-day closure.' );
		self::assertSame( 'working_days', $rule->day_unit );
		self::assertSame( [ null, null, 2, 4 ], [ $rule->default_lead_time->delivery_area_id, $rule->default_lead_time->fulfilment_profile, $rule->default_lead_time->min_days, $rule->default_lead_time->max_days ] );
		self::assertCount( 1, $rule->lead_time_variants, 'The blank second variant row is ignored.' );
		self::assertSame( [ 21, 'in_store', 0, 1 ], [ $rule->lead_time_variants[0]->delivery_area_id, $rule->lead_time_variants[0]->fulfilment_profile, $rule->lead_time_variants[0]->min_days, $rule->lead_time_variants[0]->max_days ] );
		self::assertSame( '2026-12-01 09:00', $rule->effective_from );
		self::assertNull( $rule->effective_until );
		self::assertSame( self::ZONE, $rule->timezone );
		self::assertSame( '2026-12-01T09:00:00+00:00', $rule->effective_from_at()->format( 'c' ) );
	}

	public function test_an_empty_form_fills_in_nothing_and_asks_for_every_required_fact(): void {
		$result = $this->validate( [] );
		self::assertNull( $result['rule'] );
		self::assertSame(
			[ 'promise-rules-name', 'promise-rules-scope-site', 'promise-rules-day-mon', 'promise-rules-unit', 'promise-rules-lead-default-min', 'promise-rules-lead-default-max', 'promise-rules-from-date', 'promise-rules-from-time' ],
			array_keys( $result['errors'] ),
			'Errors are keyed by field id in page order.'
		);
	}

	#[DataProvider( 'bad_cutoffs' )]
	public function test_cutoff_must_be_a_24_hour_time( string $cutoff ): void {
		$post                  = self::valid_post();
		$post['cutoff']['mon'] = $cutoff;
		$result                = $this->validate( $post );
		self::assertNull( $result['rule'] );
		self::assertSame( [ 'promise-rules-cutoff-mon' ], array_keys( $result['errors'] ) );
		self::assertStringContainsString( 'Monday cut-off as hours and minutes in 24-hour time', $result['errors']['promise-rules-cutoff-mon'] );
	}

	public static function bad_cutoffs(): array {
		return [ 'hour 24' => [ '24:00' ], 'single digit hour' => [ '9:00' ], 'minute 60' => [ '09:60' ], 'seconds' => [ '09:00:00' ], 'words' => [ 'noon' ], 'am/pm' => [ '3pm' ] ];
	}

	public function test_a_cutoff_on_a_day_that_is_not_a_working_day_is_refused_not_dropped(): void {
		$post                  = self::valid_post();
		$post['cutoff']['wed'] = '10:00';
		$result                = $this->validate( $post );
		self::assertNull( $result['rule'] );
		self::assertStringContainsString( 'Wednesday is not a working day', $result['errors']['promise-rules-cutoff-wed'] );
	}

	#[DataProvider( 'bad_lead_times' )]
	public function test_lead_time_days_are_whole_numbers_with_minimum_at_most_maximum( string $min, string $max, string $field, string $message ): void {
		$post             = self::valid_post();
		$post['lead_min'] = [ $min ];
		$post['lead_max'] = [ $max ];
		$post['lead_area'] = [ '22' ];
		$post['lead_profile'] = [ 'any' ];
		$result = $this->validate( $post );
		self::assertNull( $result['rule'] );
		self::assertArrayHasKey( $field, $result['errors'] );
		self::assertStringContainsString( $message, $result['errors'][ $field ] );
	}

	public static function bad_lead_times(): array {
		return [
			'minimum above maximum' => [ '5', '3', 'promise-rules-lead-max-0', 'cannot be less than the minimum' ],
			'decimal'               => [ '1.5', '3', 'promise-rules-lead-min-0', 'whole number of days from 0 to 730' ],
			'negative'              => [ '-1', '3', 'promise-rules-lead-min-0', 'whole number of days' ],
			'leading zero'          => [ '02', '3', 'promise-rules-lead-min-0', 'whole number of days' ],
			'too many days'         => [ '1', '731', 'promise-rules-lead-max-0', 'from 0 to 730' ],
			'missing maximum'       => [ '1', '', 'promise-rules-lead-max-0', 'Enter the maximum' ],
		];
	}

	public function test_equal_minimum_and_maximum_and_zero_days_are_allowed(): void {
		$post                     = self::valid_post();
		$post['lead_default_min'] = '0';
		$post['lead_default_max'] = '0';
		$post['lead_min']         = [ '3', '' ];
		$post['lead_max']         = [ '3', '' ];
		self::assertSame( [], $this->validate( $post )['errors'] );
	}

	#[DataProvider( 'bad_default_lead_times' )]
	public function test_the_default_lead_time_is_required_and_ordered( string $min, string $max, string $field, string $message ): void {
		$post                     = self::valid_post();
		$post['lead_default_min'] = $min;
		$post['lead_default_max'] = $max;
		$result                   = $this->validate( $post );
		self::assertNull( $result['rule'] );
		self::assertStringContainsString( $message, $result['errors'][ $field ] );
	}

	public static function bad_default_lead_times(): array {
		return [
			'minimum above maximum' => [ '5', '3', 'promise-rules-lead-default-max', 'default maximum cannot be less than the default minimum' ],
			'missing minimum'       => [ '', '3', 'promise-rules-lead-default-min', 'Enter the default minimum' ],
			'missing maximum'       => [ '1', '', 'promise-rules-lead-default-max', 'Enter the default maximum' ],
			'too many days'         => [ '1', '731', 'promise-rules-lead-default-max', 'from 0 to 730' ],
		];
	}

	public function test_a_rule_with_only_the_default_lead_time_is_complete(): void {
		$post                 = self::valid_post();
		$post['lead_area']    = [ 'any' ];
		$post['lead_profile'] = [ 'any' ];
		$post['lead_min']     = [ '' ];
		$post['lead_max']     = [ '' ];
		$rule                 = $this->validate( $post )['rule'];
		self::assertSame( [], $rule->lead_time_variants );
	}

	public function test_a_variant_must_name_an_area_or_a_profile(): void {
		$post                 = self::valid_post();
		$post['lead_area']    = [ 'any' ];
		$post['lead_profile'] = [ 'any' ];
		$post['lead_min']     = [ '1' ];
		$post['lead_max']     = [ '2' ];
		$result               = $this->validate( $post );
		self::assertStringContainsString( 'The default lead time already covers everything else', $result['errors']['promise-rules-lead-area-0'] );
	}

	public function test_area_only_and_profile_only_variants_are_distinct(): void {
		$post                 = self::valid_post();
		$post['lead_area']    = [ '21', 'any', '21' ];
		$post['lead_profile'] = [ 'any', 'in_store', 'in_store' ];
		$post['lead_min']     = [ '1', '2', '3' ];
		$post['lead_max']     = [ '2', '3', '4' ];
		$rule                 = $this->validate( $post )['rule'];
		self::assertSame( [ '21|*', '*|in_store', '21|in_store' ], array_map( static fn ( $variant ): string => $variant->match_key(), $rule->lead_time_variants ) );
	}

	public function test_two_rows_for_the_same_area_and_profile_are_refused(): void {
		$post                 = self::valid_post();
		$post['lead_area']    = [ '21', '21' ];
		$post['lead_profile'] = [ 'in_store', 'in_store' ];
		$post['lead_min']     = [ '1', '2' ];
		$post['lead_max']     = [ '2', '3' ];
		$result               = $this->validate( $post );
		self::assertStringContainsString( 'Another variant already covers this Delivery Area and fulfilment profile', $result['errors']['promise-rules-lead-area-1'] );
	}

	public function test_unknown_area_profile_and_option_are_refused(): void {
		$post                 = self::valid_post();
		$post['rule_option']  = '99';
		$post['lead_area']    = [ '77' ];
		$post['lead_profile'] = [ 'in_store' ];
		$post['lead_min']     = [ '1' ];
		$post['lead_max']     = [ '2' ];
		$result               = $this->validate( $post );
		self::assertArrayHasKey( 'promise-rules-option', $result['errors'] );
		self::assertArrayHasKey( 'promise-rules-lead-area-0', $result['errors'] );

		$post                 = self::valid_post();
		$post['lead_profile'] = [ 'international_fulfilment', 'any' ];
		self::assertArrayHasKey( 'promise-rules-lead-profile-0', $this->validate( $post )['errors'] );
	}

	#[DataProvider( 'bad_closures' )]
	public function test_holiday_dates_must_be_real_and_ordered( array $first, array $last, string $field, string $message ): void {
		$post                  = self::valid_post();
		$post['closure_first'] = $first;
		$post['closure_last']  = $last;
		$post['closure_note']  = array_fill( 0, count( $first ), '' );
		$result                = $this->validate( $post );
		self::assertNull( $result['rule'] );
		self::assertArrayHasKey( $field, $result['errors'] );
		self::assertStringContainsString( $message, $result['errors'][ $field ] );
	}

	public static function bad_closures(): array {
		return [
			'not a real day'      => [ [ '2026-02-30' ], [ '' ], 'promise-rules-closure-first-0', 'real date' ],
			'wrong format'        => [ [ '25/12/2026' ], [ '' ], 'promise-rules-closure-first-0', 'real date' ],
			'bad last day'        => [ [ '2026-12-24' ], [ '2026-13-01' ], 'promise-rules-closure-last-0', 'last closed day as a real date' ],
			'last before first'   => [ [ '2026-12-26' ], [ '2026-12-24' ], 'promise-rules-closure-last-0', 'cannot be before the first closed day' ],
			'overlap'             => [ [ '2026-12-24', '2026-12-25' ], [ '2026-12-26', '' ], 'promise-rules-closure-first-1', 'overlaps another closure' ],
			'only a last day'     => [ [ '' ], [ '2026-12-26' ], 'promise-rules-closure-first-0', 'real date' ],
			'more than 366 days'  => [ [ '2026-01-01' ], [ '2027-01-02' ], 'promise-rules-closure-last-0', 'at most 366 days' ],
		];
	}

	public function test_closures_are_kept_in_date_order(): void {
		$post                  = self::valid_post();
		$post['closure_first'] = [ '2027-01-05', '2026-12-25' ];
		$post['closure_last']  = [ '', '' ];
		$post['closure_note']  = [ '', '' ];
		$rule                  = $this->validate( $post )['rule'];
		self::assertSame( [ '2026-12-25', '2027-01-05' ], array_map( static fn ( $closure ): string => $closure->first_day, $rule->closures ) );
	}

	#[DataProvider( 'bad_effective_dates' )]
	public function test_effective_dates_are_complete_and_ordered( array $values, string $field, string $message ): void {
		$result = $this->validate( $values + self::valid_post() );
		self::assertNull( $result['rule'] );
		self::assertArrayHasKey( $field, $result['errors'] );
		self::assertStringContainsString( $message, $result['errors'][ $field ] );
	}

	public static function bad_effective_dates(): array {
		return [
			'end equals start'   => [ [ 'until_date' => '2026-12-01', 'until_time' => '09:00' ], 'promise-rules-until-date', 'end must be after the start' ],
			'end before start'   => [ [ 'until_date' => '2026-11-30', 'until_time' => '23:59' ], 'promise-rules-until-date', 'end must be after the start' ],
			'end date only'      => [ [ 'until_date' => '2026-12-31', 'until_time' => '' ], 'promise-rules-until-time', 'time this version ends' ],
			'end time only'      => [ [ 'until_date' => '', 'until_time' => '18:00' ], 'promise-rules-until-date', 'date this version ends' ],
			'start not a date'   => [ [ 'from_date' => '2026-12-32' ], 'promise-rules-from-date', 'date this version starts' ],
			'start time missing' => [ [ 'from_time' => '' ], 'promise-rules-from-time', 'time this version starts' ],
		];
	}

	public function test_an_ordered_end_is_kept(): void {
		$rule = $this->validate( [ 'until_date' => '2027-01-31', 'until_time' => '18:00' ] + self::valid_post() )['rule'];
		self::assertSame( '2027-01-31 18:00', $rule->effective_until );
	}

	public function test_wrong_shaped_transport_is_read_as_empty_and_never_becomes_a_figure(): void {
		$post                = self::valid_post();
		$post['rule_name']   = [ 'Test rule' ];
		$post['from_time']   = 900;
		$post['working_day'] = 'mon';
		$post['lead_default_min'] = [ '2' ];
		$errors              = $this->validate( $post )['errors'];
		self::assertArrayHasKey( 'promise-rules-name', $errors );
		self::assertArrayHasKey( 'promise-rules-from-time', $errors );
		self::assertArrayHasKey( 'promise-rules-day-mon', $errors );
		self::assertArrayHasKey( 'promise-rules-lead-default-min', $errors );
	}

	public function test_apply_to_needs_at_least_one_offered_delivery_option(): void {
		$catalog = new InMemoryPromiseRulesCatalog();
		self::assertSame( [ 'promise-rules-setup' ], array_keys( PromiseRuleForm::from_post( [], self::ZONE )->validate_setup( $catalog )['errors'] ) );
		self::assertSame( [ 'promise-rules-setup' ], array_keys( PromiseRuleForm::from_post( [ 'setup_option' => [ '4', '55' ] ], self::ZONE )->validate_setup( $catalog )['errors'] ), 'An option the screen did not offer is refused.' );
		self::assertSame( [ 'promise-rules-setup' ], array_keys( PromiseRuleForm::from_post( [ 'setup_option' => 'all' ], self::ZONE )->validate_setup( $catalog )['errors'] ) );
		self::assertSame( [ 4, 9 ], PromiseRuleForm::from_post( [ 'setup_option' => [ '9', '4', '9' ] ], self::ZONE )->validate_setup( $catalog )['ids'] );
	}

	public function test_names_and_notes_refuse_markup(): void {
		$post              = self::valid_post();
		$post['rule_name'] = '<b>Test</b>';
		self::assertArrayHasKey( 'promise-rules-name', $this->validate( $post )['errors'] );
		$post                 = self::valid_post();
		$post['closure_note'] = [ str_repeat( 'n', 201 ), '', '' ];
		self::assertArrayHasKey( 'promise-rules-closure-note-0', $this->validate( $post )['errors'] );
	}

	public function test_too_many_rows_are_refused_rather_than_silently_cut(): void {
		$post             = self::valid_post();
		$post['lead_area'] = array_fill( 0, PromiseRuleForm::MAX_ROWS + 1, '21' );
		$post['lead_min']  = array_fill( 0, PromiseRuleForm::MAX_ROWS + 1, '1' );
		$post['lead_max']  = array_fill( 0, PromiseRuleForm::MAX_ROWS + 1, '2' );
		self::assertStringContainsString( 'at most 60 lead-time variants', $this->validate( $post )['errors']['promise-rules-lead-area-0'] );
	}

	public function test_a_saved_rule_round_trips_through_the_form_unchanged(): void {
		$rule = $this->validate( [ 'until_date' => '2027-01-31', 'until_time' => '18:00' ] + self::valid_post() )['rule'];
		$form = PromiseRuleForm::from_rule( $rule, 'rev-1', 'v-1' );
		self::assertSame( 'rev-1', $form->value( 'revision' ) );
		self::assertSame( 'v-1', $form->value( 'base_key' ) );
		self::assertSame( '', $form->closure_rows()[1]['last'], 'A one-day closure shows a blank last day again.' );
		$again = $form->validate( new InMemoryPromiseRulesCatalog() )['rule'];
		self::assertEquals( $rule, $again );
	}

	public function test_preview_needs_a_time_and_an_option_and_accepts_unknown_area_and_profile(): void {
		$catalog = new InMemoryPromiseRulesCatalog();
		$errors  = PromiseRuleForm::from_post( [], self::ZONE )->validate_preview( $catalog )['errors'];
		self::assertSame( [ 'promise-rules-preview-date', 'promise-rules-preview-time', 'promise-rules-preview-option' ], array_keys( $errors ) );

		$query = PromiseRuleForm::from_post( [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '4', 'preview_area' => 'unknown', 'preview_profile' => 'unknown' ], self::ZONE )->validate_preview( $catalog )['query'];
		self::assertSame( [ '2026-12-02 16:30', 4, null, null ], [ $query->placed_at, $query->delivery_option_id, $query->delivery_area_id, $query->fulfilment_profile ] );

		$query = PromiseRuleForm::from_post( [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '9', 'preview_area' => '22', 'preview_profile' => 'in_warehouse' ], self::ZONE )->validate_preview( $catalog )['query'];
		self::assertSame( [ 22, 'in_warehouse' ], [ $query->delivery_area_id, $query->fulfilment_profile ] );

		$errors = PromiseRuleForm::from_post( [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '4', 'preview_area' => '5', 'preview_profile' => 'boat' ], self::ZONE )->validate_preview( $catalog )['errors'];
		self::assertSame( [ 'promise-rules-preview-area', 'promise-rules-preview-profile' ], array_keys( $errors ) );
	}

	public function test_publish_and_retire_reasons_are_required_and_bounded(): void {
		self::assertArrayHasKey( 'promise-rules-publish-reason', PromiseRuleForm::from_post( [], self::ZONE )->validate_reason( 'promise-rules-publish-reason' ) );
		self::assertArrayHasKey( 'x', PromiseRuleForm::from_post( [ 'reason' => str_repeat( 'r', 257 ) ], self::ZONE )->validate_reason( 'x' ) );
		self::assertSame( [], PromiseRuleForm::from_post( [ 'reason' => 'Test reason' ], self::ZONE )->validate_reason( 'x' ) );
	}
}
