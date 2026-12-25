<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleDraft;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleForm;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulePreview;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulePreviewQuery;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleScope;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleSnapshot;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesResult;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreen;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleVersionSummary;
use CetechDeliveryEngine\Tests\Support\PromiseRules\FakePromiseRulesGateway;
use CetechDeliveryEngine\Tests\Support\PromiseRules\InMemoryPromiseRulesCatalog;
use CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 5 ) . '/tests/stubs/wordpress-frontend-stubs.php';

final class PromiseRulesScreenTest extends TestCase {

	use RestoresWordPressFixtureGlobals;

	private const ZONE = 'Africa/Accra';

	private FakePromiseRulesGateway $gateway;
	private ?string $method = null;

	protected function setUp(): void {
		$this->remember_fixture_globals();
		$this->method                         = $_SERVER['REQUEST_METHOD'] ?? null;
		$GLOBALS['cetech_de_test_is_admin']   = true;
		$GLOBALS['cetech_de_test_user_id']    = 7;
		$GLOBALS['cetech_de_test_caps']       = [ 'manage_delivery_settings' => true ];
		$GLOBALS['cetech_de_test_users']      = [ 7 => (object) [ 'display_name' => 'Test Staff' ] ];
		$GLOBALS['cetech_de_test_redirects']  = [];
		$_POST                                = [];
		$this->gateway                        = new FakePromiseRulesGateway();
		AdminPageAccess::bind( null );
	}

	protected function tearDown(): void {
		if ( null === $this->method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->method;
		}
		$this->restore_fixture_globals();
	}

	private function screen(): PromiseRulesScreen {
		$clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-28 12:00:00', new \DateTimeZone( 'UTC' ) );

		return new PromiseRulesScreen( $this->gateway, new InMemoryPromiseRulesCatalog(), new AdminActionHandler( new AdminNoticeService() ), new \DateTimeZone( self::ZONE ), new PromiseDateRangeFormatter( $clock ), $clock );
	}

	private function post( array $fields, string $step ): PromiseRulesScreen {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = $fields + [ 'cetech_de_action' => PromiseRulesScreen::ACTION, 'cetech_de_nonce' => 'test-nonce-' . PromiseRulesScreen::ACTION, 'rules_step' => $step ];
		$screen                    = $this->screen();
		$screen->handle_action();

		return $screen;
	}

	private function html( PromiseRulesScreen $screen ): string {
		ob_start();
		$screen->render();

		return (string) ob_get_clean();
	}

	private static function rule(): PromiseRuleDraft {
		return PromiseRuleForm::from_post( PromiseRuleFormTest::valid_post(), self::ZONE )->validate( new InMemoryPromiseRulesCatalog() )['rule'];
	}

	// ------------------------------------------------------------ rendering

	public function test_empty_screen_ships_with_no_figures_and_states_customer_dates_in_text(): void {
		$html = $this->html( $this->screen() );

		self::assertStringContainsString( '<strong>Customer dates off</strong>', $html );
		self::assertStringContainsString( 'No rule versions yet. Every rule starts empty', $html );
		self::assertDoesNotMatchRegularExpression( '/<input type="(?:number|time|date)"[^>]* value="[^"]+"/', $html, 'No number, time or date field is pre-filled.' );
		self::assertStringNotContainsString( 'placeholder=', $html, 'No example figures are shown in fields.' );
		self::assertStringNotContainsString( 'checked="checked"', $html, 'No working day, scope or other choice is preselected.' );
		self::assertMatchesRegularExpression( '/<select id="promise-rules-unit"[^>]*><option value="" selected="selected">/', $html );
		self::assertStringContainsString( '<option value="any" selected="selected">Any Delivery Area</option>', $html );
		self::assertStringContainsString( 'Times are in the site time zone, Africa/Accra', $html );
		self::assertStringContainsString( 'name="cetech_de_nonce" value="test-nonce-cetech_de_promise_rules"', $html );
		self::assertStringNotContainsString( 'Not available yet', $html );
	}

	public function test_every_field_has_a_label_tied_to_it_and_a_unit_or_effect(): void {
		$html = $this->html( $this->screen() );
		preg_match_all( '/<(?:input|select) (?:type="(?!hidden)[a-z]+" )?id="([^"]+)"/', $html, $fields );
		self::assertNotEmpty( $fields[1] );
		foreach ( $fields[1] as $id ) {
			self::assertStringContainsString( '<label for="' . $id . '">', $html, 'Field ' . $id . ' has a label.' );
		}
		self::assertSame( count( $fields[1] ), count( array_unique( $fields[1] ) ), 'Field ids are unique.' );
		self::assertStringContainsString( 'Unit: days.', $html );
		self::assertStringContainsString( 'later orders count from the next working day', $html );
		self::assertStringContainsString( 'Monday cut-off time (24-hour, optional)', $html );
		self::assertMatchesRegularExpression( '/id="promise-rules-cutoff-mon"[^>]*aria-describedby="promise-rules-zone"/', $html );
	}

	public function test_versions_render_with_state_in_text_who_and_when_and_exact_actions(): void {
		$changed                 = new \DateTimeImmutable( '2026-11-27 14:05:00', new \DateTimeZone( 'UTC' ) );
		$this->gateway->versions = [
			FakePromiseRulesGateway::summary( 'v-3', 3, PromiseRuleVersionSummary::DRAFT, 'Test rule', PromiseRuleScope::delivery_option( 4 ), '2026-12-01 09:00', null, 7, $changed, 'Test change' ),
			FakePromiseRulesGateway::summary( 'v-2', 2, PromiseRuleVersionSummary::SCHEDULED, 'Test rule', PromiseRuleScope::delivery_option( 4 ), '2026-12-05 08:30', '2027-01-31 18:00', 7, null ),
			FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::PUBLISHED, 'Test site rule', PromiseRuleScope::site(), '2026-11-01 00:00', null, 0, $changed ),
			FakePromiseRulesGateway::summary( 'v-0', 4, PromiseRuleVersionSummary::RETIRED, 'Old test rule', PromiseRuleScope::delivery_option( 55 ) ),
		];
		$html = $this->html( $this->screen() );

		self::assertStringContainsString( 'Version 3: Test rule', $html );
		self::assertStringContainsString( 'Draft · Applies to: Standard Delivery · Customer dates off', $html );
		self::assertStringContainsString( 'Scheduled for Sat 5 Dec 2026, 08:30 · Applies to: Standard Delivery · Customer dates off', $html );
		self::assertStringContainsString( 'Published · Applies to: Whole site (every Delivery Option without its own rule) · Customer dates off', $html );
		self::assertStringContainsString( 'Retired · Applies to: Delivery Option 55 (not active)', $html );
		self::assertStringContainsString( 'From Tue 1 Dec 2026, 09:00, with no end date', $html );
		self::assertStringContainsString( 'From Sat 5 Dec 2026, 08:30 until Sun 31 Jan 2027, 18:00', $html );
		self::assertStringContainsString( 'Saved by Test Staff on Fri 27 Nov 2026, 14:05 · Test change', $html );
		self::assertStringContainsString( 'Saved by Test Staff (time not recorded)', $html );
		self::assertStringContainsString( 'Saved by an unknown user on', $html );

		self::assertSame( 1, substr_count( $html, 'Review and publish version' ), 'Only a draft can be reviewed for publishing.' );
		self::assertSame( 3, substr_count( $html, '>Retire version' ), 'A retired version cannot be retired again.' );
		self::assertStringContainsString( '<input type="hidden" name="version_key" value="v-3" /><input type="hidden" name="revision" value="rev-v-3" />', $html );
		self::assertStringContainsString( '<label for="' . PromiseRulesScreen::retire_reason_id( 'v-1' ) . '">Reason for retiring version 1</label>', $html );
	}

	public function test_customer_dates_on_is_stated_in_text(): void {
		$this->gateway->dates_on = true;
		$this->gateway->versions = [ FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::PUBLISHED ) ];
		$html                    = $this->html( $this->screen() );
		self::assertStringContainsString( '<strong>Customer dates on</strong>', $html );
		self::assertStringContainsString( 'Published · Applies to: Whole site (every Delivery Option without its own rule) · Customer dates on', $html );
	}

	public function test_a_gateway_that_cannot_do_anything_yet_says_so_and_is_never_called(): void {
		$this->gateway->supported = [];
		$html                     = $this->html( $this->screen() );
		self::assertStringContainsString( 'Not available yet:', $html );
		self::assertStringContainsString( 'The version list is not available yet on this site.', $html );

		$screen = $this->post( PromiseRuleFormTest::valid_post(), 'save' );
		$html   = $this->html( $screen );
		self::assertStringContainsString( 'Saving guided rules is not available yet on this site. Nothing was saved; your entries are kept below.', $html );
		self::assertStringContainsString( 'value="Test rule"', $html, 'Entered values are kept.' );
		self::assertStringContainsString( 'name="lead_default_min" value="2"', $html );
		self::assertStringNotContainsString( 'Draft saved', $html );

		$screen = $this->post( PromiseRuleFormTest::valid_post() + [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '4' ], 'preview' );
		self::assertStringContainsString( 'Testing a date is not available yet', $this->html( $screen ) );
		self::assertSame( [], array_diff( $this->gateway->operations_called(), [] ), 'No unsupported operation reaches the gateway.' );
		self::assertSame( [], $this->gateway->calls );
	}

	// ------------------------------------------------------------ validation and saving

	public function test_validation_errors_are_summarised_with_links_and_shown_beside_fields_keeping_values(): void {
		$post                  = PromiseRuleFormTest::valid_post();
		$post['cutoff']['mon'] = '25:00';
		$post['lead_default_min'] = '5';
		$post['lead_default_max'] = '3';
		$html                  = $this->html( $this->post( $post, 'save' ) );

		self::assertSame( [ PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $this->gateway->operations_called(), 'An invalid rule is never sent; only the setup and version list are read.' );
		self::assertStringContainsString( 'id="promise-rules-error-summary" tabindex="-1"', $html );
		self::assertStringContainsString( 'There are 2 problems to fix', $html );
		self::assertStringContainsString( '<a href="#promise-rules-cutoff-mon">', $html );
		self::assertStringContainsString( '<a href="#promise-rules-lead-default-max">', $html );
		self::assertMatchesRegularExpression( '/<p class="cetech-de-promise-rules-error" id="promise-rules-cutoff-mon-error"><strong>Error:<\/strong> Enter the Monday cut-off/', $html );
		self::assertMatchesRegularExpression( '/id="promise-rules-cutoff-mon" name="cutoff\[mon\]" value="25:00"[^>]*aria-describedby="promise-rules-zone promise-rules-cutoff-mon-error" aria-invalid="true"/', $html );
		self::assertStringContainsString( 'name="working_day[mon]" value="1" checked="checked"', $html );
		self::assertStringContainsString( 'value="Test closure"', $html );
		self::assertStringNotContainsString( 'Draft saved', $html );
		self::assertStringContainsString( 'Some entries need attention. Nothing was saved.', $html );
	}

	public function test_check_entries_validates_without_saving(): void {
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'check' ) );
		self::assertStringContainsString( 'Entries checked: this rule is complete. Nothing was saved.', $html );
		self::assertSame( [ PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $this->gateway->operations_called() );
	}

	public function test_success_is_shown_only_after_the_gateway_accepts_and_the_draft_goes_to_review(): void {
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post() + [ 'revision' => 'rev-v-2' ], 'save' ) );

		self::assertSame( [ PromiseRulesScreenGateway::SAVE, PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $this->gateway->operations_called() );
		[ $rule, $revision, $note ] = $this->gateway->calls[0][1];
		self::assertEquals( self::rule(), $rule );
		self::assertSame( 'rev-v-2', $revision );
		self::assertSame( 'Test change', $note );
		self::assertStringContainsString( 'Draft saved as version 3. Customers see no change until a version is reviewed and published.', $html );
		self::assertStringContainsString( 'Review version 3 before publishing', $html );
		self::assertStringContainsString( 'Monday: cut-off 15:00', $html );
		self::assertStringContainsString( 'Tuesday: no cut-off, every order that day counts', $html );
		self::assertStringContainsString( 'Fri 25 Dec 2026 to Sat 26 Dec 2026 (Test closure)', $html );
		self::assertStringContainsString( 'Default, for any Delivery Area and fulfilment profile: 2 to 4 working days', $html );
		self::assertStringContainsString( 'Area North, In store: 0 to 1 working days', $html );
		self::assertStringContainsString( 'Its start is in the future. A rule version takes effect when you publish it. Future start dates are not available yet', $html );
		self::assertStringNotContainsString( 'schedul', strtolower( $html ) );
		self::assertStringContainsString( '>Publish version 3</button>', $html );
		self::assertStringContainsString( 'name="rules_step" value="publish" /><input type="hidden" name="version_key" value="v-new" /><input type="hidden" name="revision" value="rev-v-new" />', $html );
	}

	public function test_a_new_rule_sends_an_empty_expected_revision(): void {
		$this->post( PromiseRuleFormTest::valid_post() + [ 'revision' => '<forged>' ], 'save' );
		self::assertSame( '', $this->gateway->calls[0][1][1] );
	}

	/**
	 * @return iterable<string, array{0: PromiseRulesResult, 1: string}>
	 */
	public static function refused_saves(): iterable {
		yield 'refused' => [ PromiseRulesResult::refused(), 'The change was refused and nothing was saved.' ];
		yield 'unconfirmed' => [ PromiseRulesResult::unconfirmed(), 'did not confirm the result' ];
		yield 'unavailable' => [ PromiseRulesResult::unavailable(), 'Saving guided rules is not available yet' ];
		yield 'accepted without a version' => [ PromiseRulesResult::accepted( null ), 'did not confirm the result' ];
		yield 'server field error' => [ PromiseRulesResult::invalid( [ 'promise-rules-from-date' => 'Test server reason.' ] ), 'did not accept these entries' ];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'refused_saves' )]
	public function test_a_save_the_server_does_not_accept_never_shows_success_and_keeps_entries( PromiseRulesResult $answer, string $message ): void {
		$this->gateway->answers[ PromiseRulesScreenGateway::SAVE ] = $answer;
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'save' ) );
		self::assertStringContainsString( $message, $html );
		self::assertStringNotContainsString( 'Draft saved', $html );
		self::assertStringNotContainsString( 'Review version', $html );
		self::assertStringContainsString( 'value="Test rule"', $html );
		if ( PromiseRulesResult::INVALID === $answer->state ) {
			self::assertStringContainsString( '<a href="#promise-rules-from-date">Test server reason.</a>', $html );
		}
	}

	public function test_a_concurrent_change_shows_the_exact_message_keeps_the_edit_and_offers_the_latest(): void {
		$latest = FakePromiseRulesGateway::summary( 'v-4', 4, PromiseRuleVersionSummary::DRAFT, 'Test rule by someone else', PromiseRuleScope::delivery_option( 4 ) );
		$this->gateway->answers[ PromiseRulesScreenGateway::SAVE ] = PromiseRulesResult::conflict( $latest );
		$post        = PromiseRuleFormTest::valid_post();
		$post['rule_name'] = 'Test rule edited';
		$html        = $this->html( $this->post( $post + [ 'revision' => 'rev-v-2', 'base_key' => 'v-2' ], 'save' ) );

		self::assertStringContainsString( 'This configuration changed after you opened it. Review the latest version before applying your changes.', $html );
		self::assertSame( 'This configuration changed after you opened it. Review the latest version before applying your changes.', PromiseRulesScreen::conflict_message() );
		self::assertStringContainsString( 'Latest: version 4, Test rule by someone else', $html );
		self::assertStringContainsString( 'value="Test rule edited"', $html, 'The attempted edit is kept.' );
		self::assertStringContainsString( '<input type="hidden" name="revision" value="rev-v-2" />', $html, 'The stale revision is kept until staff review the latest.' );
		self::assertStringContainsString( '<input type="hidden" name="latest_key" value="v-4" /><input type="hidden" name="latest_revision" value="rev-v-4" />', $html );
		self::assertStringContainsString( 'form="cetech-de-promise-rules-form" name="rules_step" value="rebase"', $html );
		self::assertStringNotContainsString( 'Draft saved', $html );

		$html = $this->html( $this->post( $post + [ 'revision' => 'rev-v-2', 'latest_key' => 'v-4', 'latest_revision' => 'rev-v-4' ], 'rebase' ) );
		self::assertStringContainsString( 'Your entries are kept. Saving now creates a new draft after the latest version', $html );
		self::assertStringContainsString( '<input type="hidden" name="revision" value="rev-v-4" /><input type="hidden" name="base_key" value="v-4" />', $html );
		self::assertStringContainsString( 'value="Test rule edited"', $html );
	}

	public function test_add_row_without_script_keeps_entries_and_adds_an_empty_row(): void {
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'add_closure' ) );
		self::assertSame( 3, substr_count( $html, 'data-promise-rules-row="closure"' ) );
		self::assertStringContainsString( 'id="promise-rules-closure-first-2" name="closure_first[]" value=""', $html );
		self::assertStringContainsString( 'Closure 3', $html );
		self::assertSame( [ PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $this->gateway->operations_called() );
	}

	// ------------------------------------------------------------ preview

	public function test_preview_compares_before_and_after_in_the_customer_wording(): void {
		$this->gateway->answers[ PromiseRulesScreenGateway::PREVIEW ] = PromiseRulesResult::accepted(
			new PromiseRulePreview(
				PromiseDisplay::window( '2026-12-03', '2026-12-08', self::ZONE, 'test-rule:1' ),
				PromiseDisplay::window( '2026-12-04', '2026-12-08', self::ZONE, 'test-rule:draft' ),
				[ 'after_cutoff', 'closure', 'not-a-code' ]
			)
		);
		$post = PromiseRuleFormTest::valid_post() + [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '4', 'preview_area' => '21', 'preview_profile' => 'in_store' ];
		$html = $this->html( $this->post( $post, 'preview' ) );

		self::assertSame( PromiseRulesScreenGateway::PREVIEW, $this->gateway->calls[0][0] );
		$query = $this->gateway->calls[0][1][1];
		self::assertInstanceOf( PromiseRulePreviewQuery::class, $query );
		self::assertSame( [ '2026-12-02 16:30', 4, 21, 'in_store', self::ZONE ], [ $query->placed_at, $query->delivery_option_id, $query->delivery_area_id, $query->fulfilment_profile, $query->timezone ] );
		self::assertStringContainsString( 'If an order is placed on Wed 2 Dec 2026, 16:30 for Standard Delivery, Area North, In store, the customer sees:', $html );
		self::assertStringContainsString( '<dt>With the rules published now</dt><dd>Delivery between Thu 3 Dec and Tue 8 Dec</dd>', $html );
		self::assertStringContainsString( '<dt>With the rule in the editor</dt><dd>Delivery between Fri 4 Dec and Tue 8 Dec</dd>', $html );
		self::assertStringContainsString( 'This rule changes what the customer sees for this order.', $html );
		self::assertStringContainsString( 'after that day&#039;s cut-off', $html );
		self::assertStringContainsString( 'A holiday or closure falls in the window', $html );
		self::assertStringContainsString( 'Customer dates are off: until they are turned on', $html );
		self::assertStringContainsString( 'Preview only. Nothing was saved or reserved.', $html );
		self::assertNotContains( PromiseRulesScreenGateway::SAVE, $this->gateway->operations_called() );
	}

	public function test_preview_without_a_rule_falls_back_to_the_m2_duration_wording(): void {
		$this->gateway->dates_on = true;
		$this->gateway->answers[ PromiseRulesScreenGateway::PREVIEW ] = PromiseRulesResult::accepted(
			new PromiseRulePreview( null, PromiseDisplay::window( '2026-12-04', '2026-12-04', self::ZONE, 'test-rule:draft' ), [ 'other_scope' ] )
		);
		$post = PromiseRuleFormTest::valid_post() + [ 'preview_date' => '2026-12-02', 'preview_time' => '09:00', 'preview_option' => '9', 'preview_area' => 'unknown', 'preview_profile' => 'unknown' ];
		$html = $this->html( $this->post( $post, 'preview' ) );
		self::assertStringContainsString( 'for Express Delivery, Delivery Area not known, fulfilment profile not known', $html );
		self::assertStringContainsString( '<dd>No rule applies, so the customer sees the Delivery Option&#039;s own estimate.</dd>', $html );
		self::assertStringContainsString( '<dd>Delivery on Fri 4 Dec</dd>', $html );
		self::assertStringNotContainsString( 'Customer dates are off: until', $html );

		$this->gateway->answers[ PromiseRulesScreenGateway::PREVIEW ] = PromiseRulesResult::accepted( new PromiseRulePreview( null, null ) );
		$html = $this->html( $this->post( $post, 'preview' ) );
		self::assertStringContainsString( 'This rule does not change what the customer sees for this order.', $html );
	}

	public function test_preview_needs_a_complete_rule_and_test_order(): void {
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'preview' ) );
		self::assertStringContainsString( 'The date was not tested.', $html );
		self::assertStringContainsString( '<a href="#promise-rules-preview-option">', $html );
		self::assertNotContains( PromiseRulesScreenGateway::PREVIEW, $this->gateway->operations_called() );
	}

	// ------------------------------------------------------------ review, publish, retire

	public function test_review_opens_a_draft_and_publish_needs_a_reason(): void {
		$summary                          = FakePromiseRulesGateway::summary( 'v-3', 3, PromiseRuleVersionSummary::DRAFT, 'Test rule', PromiseRuleScope::delivery_option( 4 ), '2026-11-20 09:00' );
		$this->gateway->snapshots['v-3']  = new PromiseRuleSnapshot( $summary, new PromiseRuleDraft( 'Test rule', PromiseRuleScope::delivery_option( 4 ), [ 'mon' ], [], [], 'calendar_days', new \CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleLeadTime( null, null, 1, 2 ), [], '2026-11-20 09:00', null, self::ZONE ) );
		$html                             = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3' ], 'review' ) );
		self::assertStringContainsString( 'Review version 3 before publishing', $html );
		self::assertStringContainsString( 'Its start has passed, so publishing makes it apply straight away', $html );
		self::assertStringContainsString( '>Publish version 3</button>', $html );
		self::assertStringContainsString( 'Default, for any Delivery Area and fulfilment profile: 1 to 2 calendar days', $html );
		self::assertStringContainsString( 'value="Test rule"', $html, 'The editor holds the reviewed version for a date test.' );

		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3', 'reason' => '' ], 'publish' ) );
		self::assertNotContains( PromiseRulesScreenGateway::PUBLISH, $this->gateway->operations_called() );
		self::assertStringContainsString( 'Nothing was published. Enter a reason, then publish again.', $html );
		self::assertStringContainsString( '<a href="#promise-rules-publish-reason">', $html );
		self::assertStringContainsString( 'Review version 3 before publishing', $html, 'The review stays open.' );

		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-opened-earlier', 'reason' => '' ], 'publish' ) );
		self::assertStringContainsString( PromiseRulesScreen::conflict_message(), $html, 'A changed draft is not re-offered under its newer revision.' );
		self::assertStringNotContainsString( 'before publishing', $html );
		self::assertNotContains( PromiseRulesScreenGateway::PUBLISH, $this->gateway->operations_called() );
	}

	public function test_review_refuses_a_version_that_is_not_a_draft(): void {
		$summary                         = FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::PUBLISHED );
		$this->gateway->snapshots['v-1'] = new PromiseRuleSnapshot( $summary, self::rule() );
		$html                            = $this->html( $this->post( [ 'version_key' => 'v-1' ], 'review' ) );
		self::assertStringContainsString( 'Only a draft can be published. Version 1 is Published.', $html );
		self::assertStringNotContainsString( 'before publishing', $html );
	}

	public function test_open_loads_a_saved_version_into_the_editor_as_a_new_draft_base(): void {
		$summary                         = FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::PUBLISHED );
		$this->gateway->snapshots['v-1'] = new PromiseRuleSnapshot( $summary, self::rule() );
		$html                            = $this->html( $this->post( [ 'version_key' => 'v-1' ], 'open' ) );
		self::assertStringContainsString( 'Version 1 is open in the editor. Saving creates a new draft; version 1 itself does not change.', $html );
		self::assertStringContainsString( '<input type="hidden" name="revision" value="rev-v-1" /><input type="hidden" name="base_key" value="v-1" />', $html );
		self::assertStringContainsString( 'name="cutoff[fri]" value="12:30"', $html );
	}

	public function test_publish_reports_scheduled_or_published_only_after_acceptance(): void {
		$scheduled = FakePromiseRulesGateway::summary( 'v-3', 3, PromiseRuleVersionSummary::SCHEDULED, 'Test rule', null, '2026-12-01 09:00' );
		$this->gateway->answers[ PromiseRulesScreenGateway::PUBLISH ] = PromiseRulesResult::accepted( $scheduled );
		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3', 'reason' => 'Test reason' ], 'publish' ) );
		self::assertSame( [ 'v-3', 'rev-v-3', 'Test reason' ], $this->gateway->calls[0][1] );
		self::assertStringContainsString( 'Version 3 is published. Customer dates are off', $html );

		$this->gateway->dates_on = true;
		$this->gateway->answers[ PromiseRulesScreenGateway::PUBLISH ] = PromiseRulesResult::accepted( FakePromiseRulesGateway::summary( 'v-3', 3, PromiseRuleVersionSummary::PUBLISHED ) );
		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3', 'reason' => 'Test reason' ], 'publish' ) );
		self::assertStringContainsString( 'Version 3 is published.', $html );
		self::assertStringNotContainsString( 'Customer dates are off, so', $html );

		$this->gateway->answers[ PromiseRulesScreenGateway::PUBLISH ] = PromiseRulesResult::accepted( FakePromiseRulesGateway::summary( 'v-3', 3, PromiseRuleVersionSummary::DRAFT ) );
		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3', 'reason' => 'Test reason' ], 'publish' ) );
		self::assertStringNotContainsString( 'is published', $html, 'A draft that stayed a draft is not reported as published.' );
		self::assertStringContainsString( 'did not confirm the result', $html );

		$this->gateway->answers[ PromiseRulesScreenGateway::PUBLISH ] = PromiseRulesResult::conflict();
		$html = $this->html( $this->post( [ 'version_key' => 'v-3', 'revision' => 'rev-v-3', 'reason' => 'Test reason' ], 'publish' ) );
		self::assertStringContainsString( PromiseRulesScreen::conflict_message(), $html );
		self::assertStringContainsString( 'Reload this page to see the latest version list.', $html );
	}

	public function test_retire_needs_a_reason_beside_the_version_and_reports_only_acceptance(): void {
		$this->gateway->versions = [ FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::PUBLISHED ) ];
		$html = $this->html( $this->post( [ 'version_key' => 'v-1', 'revision' => 'rev-v-1', 'reason' => '' ], 'retire' ) );
		$id   = PromiseRulesScreen::retire_reason_id( 'v-1' );
		self::assertStringContainsString( '<a href="#' . $id . '">', $html );
		self::assertMatchesRegularExpression( '/id="' . preg_quote( $id, '/' ) . '" name="reason" value=""[^>]*aria-invalid="true"/', $html );
		self::assertNotContains( PromiseRulesScreenGateway::RETIRE, $this->gateway->operations_called() );

		$this->gateway->answers[ PromiseRulesScreenGateway::RETIRE ] = PromiseRulesResult::accepted( FakePromiseRulesGateway::summary( 'v-1', 1, PromiseRuleVersionSummary::RETIRED ) );
		$html = $this->html( $this->post( [ 'version_key' => 'v-1', 'revision' => 'rev-v-1', 'reason' => 'Test reason' ], 'retire' ) );
		self::assertStringContainsString( 'Version 1 is retired. It no longer applies to any order.', $html );

		$this->gateway->answers[ PromiseRulesScreenGateway::RETIRE ] = PromiseRulesResult::refused();
		$html = $this->html( $this->post( [ 'version_key' => 'v-1', 'revision' => 'rev-v-1', 'reason' => 'Test reason' ], 'retire' ) );
		self::assertStringNotContainsString( 'is retired', $html );
		self::assertStringContainsString( 'The change was refused and nothing was saved.', $html );
	}

	// ------------------------------------------------------------ capability and nonce

	public function test_a_post_without_the_capability_is_refused_before_the_gateway(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_product_delivery_rules' => true ];
		try {
			$this->post( PromiseRuleFormTest::valid_post(), 'save' );
			self::fail( 'Expected a refusal redirect.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		self::assertSame( [], $this->gateway->calls );
		self::assertCount( 1, $GLOBALS['cetech_de_test_redirects'] );
	}

	public function test_a_post_with_a_bad_nonce_is_refused_before_the_gateway(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = PromiseRuleFormTest::valid_post() + [ 'cetech_de_action' => PromiseRulesScreen::ACTION, 'cetech_de_nonce' => 'forged', 'rules_step' => 'save' ];
		try {
			$this->screen()->handle_action();
			self::fail( 'Expected a refusal redirect.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		self::assertSame( [], $this->gateway->calls );

		$_POST['cetech_de_nonce'] = 'test-nonce-cetech_de_promise_create';
		try {
			$this->screen()->handle_action();
			self::fail( 'A nonce for another action is refused.' );
		} catch ( \RuntimeException $redirect ) {
			self::assertSame( 'cetech_de_test_redirect', $redirect->getMessage() );
		}
		self::assertSame( [], $this->gateway->calls );
	}

	public function test_a_get_request_or_another_action_does_nothing(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST                     = PromiseRuleFormTest::valid_post() + [ 'cetech_de_action' => PromiseRulesScreen::ACTION, 'cetech_de_nonce' => 'test-nonce-' . PromiseRulesScreen::ACTION, 'rules_step' => 'save' ];
		$screen                    = $this->screen();
		$screen->handle_action();
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST['cetech_de_action'] = 'cetech_de_promise_create';
		self::assertFalse( PromiseRulesScreen::handles_action() );
		$screen->handle_action();
		self::assertSame( [], $this->gateway->calls );
	}

	public function test_without_promise_permission_the_gateway_is_not_called_and_nothing_renders(): void {
		$this->gateway->access = false;
		$html                  = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'save' ) );
		self::assertSame( '', $html );
		self::assertSame( [], $this->gateway->calls );
	}

	public function test_restricted_vendor_is_refused_even_with_the_capability(): void {
		AdminPageAccess::bind( new \CetechDeliveryEngine\Integrations\WCFM\WcfmVendorIsolation( static fn (): bool => true, static fn (): bool => true ) );
		try {
			try {
				$this->post( PromiseRuleFormTest::valid_post(), 'save' );
				self::fail( 'Expected a refusal.' );
			} catch ( \RuntimeException $refusal ) {
				self::assertContains( $refusal->getMessage(), [ 'wp_die', 'cetech_de_test_redirect' ] );
			}
			self::assertSame( [], $this->gateway->calls );
		} finally {
			AdminPageAccess::bind( null );
		}
	}

	public function test_an_unknown_step_saves_nothing(): void {
		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'publish_everything' ) );
		self::assertStringContainsString( 'Nothing was saved.', $html );
		self::assertSame( [ PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $this->gateway->operations_called() );
	}

	// ------------------------------------------------------------ apply these rules to (site binding and registry)

	public function test_setup_step_says_in_plain_words_that_no_rule_applies_until_options_are_chosen(): void {
		$html = $this->html( $this->screen() );
		self::assertStringContainsString( '<h2 id="promise-rules-setup-title">Apply these rules to</h2>', $html );
		self::assertStringContainsString( 'Rules do not apply to any Delivery Option yet, so no rule can be used', $html );
		self::assertStringContainsString( 'name="setup_option[]" value="4" /> <label for="promise-rules-setup-option-4">Standard Delivery</label>', $html );
		self::assertStringContainsString( '<input type="hidden" name="setup_revision" value="setup-0" />', $html );
		self::assertLessThan( strpos( $html, 'id="promise-rules-versions-title"' ), strpos( $html, 'id="promise-rules-setup-title"' ), 'The setup step comes first.' );
	}

	public function test_setup_step_shows_the_stored_choice_and_the_checkout_adoption_note(): void {
		$this->gateway->stored_setup = new \CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesSetup( [ 4, 77 ], 'setup-5', true, true );
		$html                        = $this->html( $this->screen() );
		self::assertStringContainsString( 'Rules apply to: Standard Delivery.', $html, 'An entry for an option not offered here is not named.' );
		self::assertStringContainsString( 'name="setup_option[]" value="4" checked="checked"', $html );
		self::assertStringContainsString( 'name="setup_option[]" value="9" /', $html );
		self::assertStringContainsString( 'delivery promises are in use at checkout now. Saving this list turns them off', $html );
	}

	public function test_saving_the_setup_sends_the_choice_and_reports_only_what_was_stored(): void {
		$html = $this->html( $this->post( [ 'setup_option' => [ '9', '4' ], 'setup_revision' => 'setup-0' ], 'setup' ) );
		self::assertSame( [ 'save_setup', [ [ 4, 9 ], [ 4, 9 ], 'setup-0' ] ], $this->gateway->calls[0] );
		self::assertStringContainsString( 'Saved. Promise rules now apply to: Standard Delivery, Express Delivery. Customer dates are off', $html );
	}

	public function test_saving_the_setup_with_nothing_ticked_is_refused_before_the_gateway(): void {
		$html = $this->html( $this->post( [ 'setup_revision' => 'setup-0' ], 'setup' ) );
		self::assertNotContains( 'save_setup', $this->gateway->operations_called() );
		self::assertStringContainsString( '<a href="#promise-rules-setup">Choose at least one Delivery Option.', $html );
		self::assertMatchesRegularExpression( '/<fieldset class="cetech-de-promise-rules-group has-error" id="promise-rules-setup" aria-describedby="promise-rules-setup-help promise-rules-setup-error">/', $html );
	}

	public function test_a_setup_conflict_keeps_the_ticks_and_says_the_configuration_changed(): void {
		$this->gateway->stored_setup          = new \CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesSetup( [ 9 ], 'setup-2', true, false );
		$this->gateway->answers['save_setup'] = PromiseRulesResult::conflict();
		$html                                 = $this->html( $this->post( [ 'setup_option' => [ '4' ], 'setup_revision' => 'setup-1' ], 'setup' ) );
		self::assertStringContainsString( PromiseRulesScreen::conflict_message(), $html );
		self::assertStringContainsString( 'Rules apply to: Express Delivery.', $html, 'The latest saved choice is shown in text.' );
		self::assertStringContainsString( 'name="setup_option[]" value="4" checked="checked"', $html, 'The attempted ticks are kept.' );
		self::assertStringContainsString( 'name="setup_option[]" value="9" /', $html );
		self::assertStringNotContainsString( 'Saved. Promise rules now apply', $html );

		$this->gateway->answers['save_setup'] = PromiseRulesResult::refused();
		$html = $this->html( $this->post( [ 'setup_option' => [ '4' ], 'setup_revision' => 'setup-2' ], 'setup' ) );
		self::assertStringContainsString( 'The change was refused and nothing was saved.', $html );
	}

	public function test_an_unreadable_setup_changes_nothing_and_says_so(): void {
		$this->gateway->answers[ PromiseRulesScreenGateway::SETUP ] = PromiseRulesResult::unconfirmed();
		$html = $this->html( $this->screen() );
		self::assertStringContainsString( 'could not be read. Nothing was changed.', $html );
		self::assertStringNotContainsString( 'name="setup_option[]"', $html );
	}

	// ------------------------------------------------------------ lead-time variants behind the port

	public function test_a_rule_with_variants_is_not_sent_while_variants_are_not_available(): void {
		$this->gateway->supported = PromiseRulesScreenGateway::OPERATIONS;
		$html                     = $this->html( $this->post( PromiseRuleFormTest::valid_post(), 'save' ) );
		self::assertNotContains( PromiseRulesScreenGateway::SAVE, $this->gateway->operations_called() );
		self::assertStringContainsString( 'Nothing was saved. Lead-time variants per Delivery Area or fulfilment profile are not available yet on this site.', $html );
		self::assertStringContainsString( '<a href="#promise-rules-lead-area-0">Variants cannot be saved or tested on this site yet.', $html );
		self::assertStringContainsString( 'this site cannot save or test variants yet.', $html );

		$html = $this->html( $this->post( PromiseRuleFormTest::valid_post() + [ 'preview_date' => '2026-12-02', 'preview_time' => '16:30', 'preview_option' => '4' ], 'preview' ) );
		self::assertNotContains( PromiseRulesScreenGateway::PREVIEW, $this->gateway->operations_called() );
		self::assertStringContainsString( 'The date was not tested.', $html );

		$post                 = PromiseRuleFormTest::valid_post();
		$post['lead_area']    = [ 'any' ];
		$post['lead_profile'] = [ 'any' ];
		$post['lead_min']     = [ '' ];
		$post['lead_max']     = [ '' ];
		$html                 = $this->html( $this->post( $post, 'save' ) );
		self::assertContains( PromiseRulesScreenGateway::SAVE, $this->gateway->operations_called(), 'The default lead time alone is sent.' );
		self::assertStringContainsString( 'Draft saved as version 3.', $html );
	}
}
