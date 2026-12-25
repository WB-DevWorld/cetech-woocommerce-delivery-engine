<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\PromiseDates\PaymentDateOptions;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDisplay;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminFormHelper;
use CetechDeliveryEngine\Presentation\Admin\Holidays\HolidaysPage;
use CetechDeliveryEngine\Presentation\Admin\PromiseConfigurationPage;

/**
 * The guided staff screen for delivery promise rules (M3, `DE-PROMISE-003/004/007/008/009`).
 *
 * Working days, cut-off times, dated holidays and closures, lead time per Delivery Area and
 * fulfilment profile, effective dates and scope, a preview that tests one order time, and the
 * version list. Every change goes draft → review → publish through PromiseRulesScreenGateway;
 * the screen reports success only after the gateway accepts it, keeps entered values when a
 * change is refused, and never fills in a figure.
 */
final class PromiseRulesScreen {

	public const ACTION     = 'cetech_de_promise_rules';
	public const CAPABILITY = 'manage_delivery_settings';

	private const STEPS = [ 'check', 'save', 'preview', 'add_closure', 'add_lead_time', 'open', 'review', 'publish', 'retire', 'rebase', 'setup', 'payment' ];

	private ?PromiseRuleForm $form = null;

	/** @var array<string, string> field id => message */
	private array $errors = [];

	/** @var array{type: string, text: string}|null */
	private ?array $notice = null;

	private bool $conflict = false;
	private ?PromiseRuleVersionSummary $latest = null;
	private ?PromiseRulePreview $preview = null;
	private ?PromiseRulePreviewQuery $preview_query = null;
	private ?PromiseRuleSnapshot $review = null;

	/** @var list<int>|null The attempted "Apply these rules to" choice, kept when it was not saved. */
	private ?array $setup_choice = null;
	private int $extra_closures   = 0;
	private int $extra_lead_times = 0;

	private \DateTimeZone $zone;
	private PromiseRulesWording $wording;
	private PromiseDateRangeFormatter $formatter;

	/** @var \Closure(): \DateTimeImmutable */
	private \Closure $clock;

	/**
	 * @param (callable(): \DateTimeImmutable)|null $clock Only for tests; defaults to the current time.
	 */
	public function __construct(
		private PromiseRulesScreenGateway $gateway,
		private PromiseRulesCatalog $catalog,
		private AdminActionHandler $actions,
		?\DateTimeZone $zone = null,
		?PromiseDateRangeFormatter $formatter = null,
		?callable $clock = null,
		private readonly ?PaymentDateOptions $payment_dates = null
	) {
		$this->zone      = $zone ?? self::site_zone();
		$this->wording   = new PromiseRulesWording( $this->zone, $catalog );
		$this->clock     = null === $clock ? static fn (): \DateTimeImmutable => new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) : \Closure::fromCallable( $clock );
		$this->formatter = $formatter ?? new PromiseDateRangeFormatter( $this->clock );
	}

	public static function handles_action(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_action().
		return self::ACTION === ( $_POST['cetech_de_action'] ?? null );
	}

	public function can_access(): bool {
		try {
			return $this->gateway->can_access();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** Called on admin_init. A nonce and the promise configuration capability gate every POST. */
	public function handle_action(): void {
		if ( ! self::handles_action() || 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}
		if ( ! $this->actions->verify_post( self::ACTION, self::ACTION, self::CAPABILITY, PromiseConfigurationPage::SLUG ) ) {
			return;
		}
		if ( ! $this->can_access() ) {
			$this->notice( 'error', __( 'You do not have permission to change delivery promise rules. Nothing was changed.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$this->form = PromiseRuleForm::from_post( $_POST, $this->zone->getName() );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
		$step = is_string( $_POST['rules_step'] ?? null ) ? $_POST['rules_step'] : '';
		if ( ! in_array( $step, self::STEPS, true ) ) {
			$this->notice( 'info', __( 'Nothing was saved. Choose Check entries, Save draft or Preview this date.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}

		try {
			match ( $step ) {
				'check'         => $this->check(),
				'save'          => $this->save(),
				'preview'       => $this->run_preview(),
				'add_closure'   => $this->add_row( 'closure' ),
				'add_lead_time' => $this->add_row( 'lead_time' ),
				'open'          => $this->open( false ),
				'review'        => $this->open( true ),
				'publish'       => $this->publish(),
				'retire'        => $this->retire(),
				'rebase'        => $this->rebase(),
				'setup'         => $this->save_setup(),
				'payment'       => $this->save_payment_dates(),
			};
		} catch ( \Throwable ) {
			$this->notice( 'error', __( 'The request could not be completed. Nothing is reported as saved; check the version list before trying again.', 'cetech-woocommerce-delivery-engine' ) );
		}
	}

	public function render(): void {
		if ( ! $this->can_access() ) {
			return;
		}
		$form      = $this->form ?? PromiseRuleForm::blank( $this->zone->getName() );
		$dates_on  = $this->customer_dates_on();
		$available = $this->supports( PromiseRulesScreenGateway::SAVE );

		echo '<div class="cetech-de-promise-rules" id="cetech-de-promise-rules">';
		echo '<p class="cetech-de-promise-rules-state"><strong>' . esc_html( $this->wording->customer_dates_label( $dates_on ) ) . '</strong> · ';
		echo esc_html(
			$dates_on
				? __( 'Customers see the dates these rules produce. When no published rule applies, they see the Delivery Option\'s own estimate.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Customers see each Delivery Option\'s own estimate. Rules can still be prepared, tested and published; customers see their dates only after customer dates are turned on.', 'cetech-woocommerce-delivery-engine' )
		);
		echo '</p>';

		if ( ! $available ) {
			echo '<div class="notice notice-warning inline cetech-de-promise-rules-unavailable"><p><strong>' . esc_html__( 'Not available yet:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ';
			echo esc_html__( 'this site cannot save guided rules yet. You can choose where rules apply, and enter and check a rule, but saving, testing a date and publishing stay off until the promise rules service is ready. The technical editor below is unchanged.', 'cetech-woocommerce-delivery-engine' ) . '</p></div>';
		}

		$this->render_notice();
		$this->render_error_summary();
		$this->render_setup( $dates_on );
		$this->render_payment_dates();
		$this->render_conflict();
		$this->render_review( $form, $dates_on );
		$this->render_versions( $dates_on );
		$this->render_editor( $form, $dates_on );
		echo '</div>';
	}

	public static function site_zone(): \DateTimeZone {
		if ( function_exists( 'wp_timezone' ) ) {
			$zone = wp_timezone();
			if ( $zone instanceof \DateTimeZone ) {
				return $zone;
			}
		}
		$name = function_exists( 'get_option' ) ? get_option( 'timezone_string' ) : '';
		try {
			return new \DateTimeZone( is_string( $name ) && '' !== $name ? $name : 'UTC' );
		} catch ( \Exception ) {
			return new \DateTimeZone( 'UTC' );
		}
	}

	// ---------------------------------------------------------------- steps

	private function check(): void {
		$result       = $this->form()->validate( $this->catalog );
		$this->errors = $result['errors'];
		if ( [] === $this->errors ) {
			$this->notice( 'info', __( 'Entries checked: this rule is complete. Nothing was saved.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->refused_entries();
	}

	private function save(): void {
		$result       = $this->form()->validate( $this->catalog );
		$this->errors = $result['errors'];
		$rule         = $result['rule'];
		if ( null === $rule ) {
			$this->refused_entries();

			return;
		}
		if ( ! $this->supports( PromiseRulesScreenGateway::SAVE ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::SAVE ) );

			return;
		}

		if ( ! $this->variants_allowed( $rule, __( 'Nothing was saved. Lead-time variants per Delivery Area or fulfilment profile are not available yet on this site.', 'cetech-woocommerce-delivery-engine' ) ) ) {
			return;
		}

		$outcome = $this->gateway->save_draft( $rule, $this->token_or_empty( 'revision' ), $this->form()->value( 'change_note' ) );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRuleVersionSummary ) {
			$summary      = $outcome->value;
			$this->review = new PromiseRuleSnapshot( $summary, $rule );
			$this->form   = $this->form()->with_value( 'revision', $summary->revision )->with_value( 'base_key', $summary->key )->with_value( 'change_note', '' );
			/* translators: %d: version number. */
			$this->notice( 'success', sprintf( __( 'Draft saved as version %d. Customers see no change until a version is reviewed and published.', 'cetech-woocommerce-delivery-engine' ), $summary->version ) );

			return;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::SAVE );
	}

	private function run_preview(): void {
		$rule_result    = $this->form()->validate( $this->catalog );
		$preview_result = $this->form()->validate_preview( $this->catalog );
		$this->errors   = $rule_result['errors'] + $preview_result['errors'];
		if ( null === $rule_result['rule'] || null === $preview_result['query'] ) {
			$this->refused_entries( __( 'The date was not tested. Correct the entries marked below, then preview again. Nothing was saved.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		if ( ! $this->supports( PromiseRulesScreenGateway::PREVIEW ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::PREVIEW ) );

			return;
		}

		if ( ! $this->variants_allowed( $rule_result['rule'], __( 'The date was not tested. Lead-time variants per Delivery Area or fulfilment profile are not available yet on this site.', 'cetech-woocommerce-delivery-engine' ) ) ) {
			return;
		}

		$outcome = $this->gateway->preview( $rule_result['rule'], $preview_result['query'] );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRulePreview ) {
			$this->preview       = $outcome->value;
			$this->preview_query = $preview_result['query'];
			$this->notice( 'info', __( 'Preview only. Nothing was saved or reserved.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::PREVIEW );
	}

	private function add_row( string $group ): void {
		if ( 'closure' === $group ) {
			++$this->extra_closures;
			$this->notice( 'info', __( 'An empty closure row was added at the end of Holidays and closures. Nothing was saved.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		++$this->extra_lead_times;
		$this->notice( 'info', __( 'An empty lead-time row was added at the end of Lead times. Nothing was saved.', 'cetech-woocommerce-delivery-engine' ) );
	}

	private function open( bool $for_review ): void {
		$key = $this->form()->value( 'version_key' );
		if ( ! PromiseRuleVersionSummary::is_token( $key ) ) {
			$this->notice( 'error', __( 'That version could not be identified. Choose it again from the version list.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$snapshot = $this->load( $key );
		if ( null === $snapshot ) {
			return;
		}
		$this->form = PromiseRuleForm::from_rule( $snapshot->rule, $snapshot->summary->revision, $snapshot->summary->key );
		if ( ! $for_review ) {
			/* translators: %1$d: version number. */
			$this->notice( 'info', sprintf( __( 'Version %1$d is open in the editor. Saving creates a new draft; version %1$d itself does not change.', 'cetech-woocommerce-delivery-engine' ), $snapshot->summary->version ) );

			return;
		}
		if ( ! $snapshot->summary->is_draft() ) {
			/* translators: 1: version number, 2: version state such as Published. */
			$this->notice( 'warning', sprintf( __( 'Only a draft can be published. Version %1$d is %2$s.', 'cetech-woocommerce-delivery-engine' ), $snapshot->summary->version, $this->wording->state_label( $snapshot->summary->state ) ) );

			return;
		}
		$this->review = $snapshot;
		/* translators: %d: version number. */
		$this->notice( 'info', sprintf( __( 'Review version %d below. It is published only when you choose Publish.', 'cetech-woocommerce-delivery-engine' ), $snapshot->summary->version ) );
	}

	private function publish(): void {
		$key = $this->form()->value( 'version_key' );
		if ( ! PromiseRuleVersionSummary::is_token( $key ) || ! PromiseRuleVersionSummary::is_token( $this->form()->value( 'revision' ) ) ) {
			$this->notice( 'error', __( 'That version could not be identified. Open it again from the version list.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->errors = $this->form()->validate_reason( PromiseRuleForm::id( 'publish-reason' ) );
		if ( [] !== $this->errors ) {
			$snapshot = $this->supports( PromiseRulesScreenGateway::LOAD ) ? $this->load( $key ) : null;
			if ( null !== $snapshot && $snapshot->summary->revision !== $this->form()->value( 'revision' ) ) {
				// Re-showing the review with the newer revision would skip the compare-and-swap.
				$this->errors   = [];
				$this->conflict = true;
				$this->latest   = $snapshot->summary;
				$this->notice( 'warning', self::conflict_message() );

				return;
			}
			if ( null !== $snapshot && $snapshot->summary->is_draft() ) {
				$this->review = $snapshot;
				$this->form   = PromiseRuleForm::from_rule( $snapshot->rule, $snapshot->summary->revision, $snapshot->summary->key )->with_value( 'reason', $this->form()->value( 'reason' ) );
			}
			$this->refused_entries( __( 'Nothing was published. Enter a reason, then publish again.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		if ( ! $this->supports( PromiseRulesScreenGateway::PUBLISH ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::PUBLISH ) );

			return;
		}

		$outcome = $this->gateway->publish( $key, $this->form()->value( 'revision' ), $this->form()->value( 'reason' ) );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRuleVersionSummary && $outcome->value->is_live() ) {
			$summary = $outcome->value;
			/* translators: %d: version number. */
			$text    = sprintf( __( 'Version %d is published.', 'cetech-woocommerce-delivery-engine' ), $summary->version );
			if ( ! $this->customer_dates_on() ) {
				$text .= ' ' . __( 'Customer dates are off, so customers keep seeing each Delivery Option\'s own estimate until they are turned on.', 'cetech-woocommerce-delivery-engine' );
			}
			$this->form = PromiseRuleForm::blank( $this->zone->getName() );
			$this->notice( 'success', $text );

			return;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::PUBLISH );
	}

	private function retire(): void {
		$key = $this->form()->value( 'version_key' );
		if ( ! PromiseRuleVersionSummary::is_token( $key ) || ! PromiseRuleVersionSummary::is_token( $this->form()->value( 'revision' ) ) ) {
			$this->notice( 'error', __( 'That version could not be identified. Choose it again from the version list.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->errors = $this->form()->validate_reason( self::retire_reason_id( $key ) );
		if ( [] !== $this->errors ) {
			$this->refused_entries( __( 'Nothing was retired. Enter a reason beside the version, then retire it again.', 'cetech-woocommerce-delivery-engine' ) );
			$this->form = PromiseRuleForm::blank( $this->zone->getName() )->with_value( 'reason', $this->form()->value( 'reason' ) );

			return;
		}
		if ( ! $this->supports( PromiseRulesScreenGateway::RETIRE ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::RETIRE ) );

			return;
		}

		$outcome = $this->gateway->retire( $key, $this->form()->value( 'revision' ), $this->form()->value( 'reason' ) );
		$this->form = PromiseRuleForm::blank( $this->zone->getName() );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRuleVersionSummary && PromiseRuleVersionSummary::RETIRED === $outcome->value->state ) {
			/* translators: %d: version number. */
			$this->notice( 'success', sprintf( __( 'Version %d is retired. It no longer applies to any order.', 'cetech-woocommerce-delivery-engine' ), $outcome->value->version ) );

			return;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::RETIRE );
	}

	private function save_setup(): void {
		$result       = $this->form()->validate_setup( $this->catalog );
		$this->errors = $result['errors'];
		$chosen       = $result['ids'];
		if ( null === $chosen ) {
			$this->refused_entries( __( 'Nothing was saved. Choose at least one Delivery Option from the list, then save again.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->setup_choice = $chosen;
		if ( ! $this->supports( PromiseRulesScreenGateway::SETUP ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::SETUP ) );

			return;
		}

		$offered = array_map( 'intval', array_keys( $this->catalog->delivery_options() ) );
		$outcome = $this->gateway->save_setup( $chosen, $offered, $this->form()->value( 'setup_revision' ) );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRulesSetup ) {
			$this->setup_choice = null;
			/* translators: %s: comma-separated Delivery Option names. */
			$text = sprintf( __( 'Saved. Promise rules now apply to: %s.', 'cetech-woocommerce-delivery-engine' ), implode( ', ', $this->option_labels( $outcome->value->delivery_option_ids ) ) );
			if ( ! $this->customer_dates_on() ) {
				$text .= ' ' . __( 'Customer dates are off, so customers keep seeing each Delivery Option\'s own estimate until they are turned on.', 'cetech-woocommerce-delivery-engine' );
			}
			$this->notice( 'success', $text );

			return;
		}
		if ( PromiseRulesResult::CONFLICT === $outcome->state ) {
			$this->notice( 'warning', self::conflict_message() . ' ' . __( 'The latest saved choice is described above the list; your ticks are kept and were not saved.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::SETUP );
	}

	private function save_payment_dates(): void {
		if ( null === $this->payment_dates ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_action().
		$typed  = is_array( $_POST['payment_option'] ?? null ) ? array_map( 'absint', $_POST['payment_option'] ) : [];
		$chosen = array_values( array_intersect( $typed, array_map( 'intval', array_keys( $this->catalog->delivery_options() ) ) ) );
		if ( ! $this->payment_dates->save( $chosen ) ) {
			$this->notice( 'error', __( 'The choice could not be saved. Try again.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->notice(
			'success',
			[] === $chosen
				? __( 'Saved. All dates count from when the order is placed.', 'cetech-woocommerce-delivery-engine' )
				/* translators: %s: comma-separated Delivery Option names. */
				: sprintf( __( 'Saved. The date counts from the payment for: %s.', 'cetech-woocommerce-delivery-engine' ), implode( ', ', $this->option_labels( $chosen ) ) )
		);
	}

	private function variants_allowed( PromiseRuleDraft $rule, string $message ): bool {
		if ( [] === $rule->lead_time_variants || $this->supports( PromiseRulesScreenGateway::LEAD_TIME_VARIANTS ) ) {
			return true;
		}
		$this->errors[ PromiseRuleForm::id( 'lead-area-0' ) ] = __( 'Variants cannot be saved or tested on this site yet. Remove the variant rows to use the default lead time only.', 'cetech-woocommerce-delivery-engine' );
		$this->notice( 'warning', $message );

		return false;
	}

	/**
	 * @param list<int> $ids
	 * @return list<string>
	 */
	private function option_labels( array $ids ): array {
		return array_map( fn ( int $id ): string => $this->wording->option_label( $id ), $ids );
	}

	private function rebase(): void {
		$key      = $this->form()->value( 'latest_key' );
		$revision = $this->form()->value( 'latest_revision' );
		if ( ! PromiseRuleVersionSummary::is_token( $key ) || ! PromiseRuleVersionSummary::is_token( $revision ) ) {
			$this->notice( 'error', __( 'The latest version could not be identified. Open it from the version list.', 'cetech-woocommerce-delivery-engine' ) );

			return;
		}
		$this->form = $this->form()->with_value( 'revision', $revision )->with_value( 'base_key', $key )->with_value( 'latest_key', '' )->with_value( 'latest_revision', '' );
		$this->notice( 'info', __( 'Your entries are kept. Saving now creates a new draft after the latest version, so check that your entries still say what you mean.', 'cetech-woocommerce-delivery-engine' ) );
	}

	private function load( string $key ): ?PromiseRuleSnapshot {
		if ( ! $this->supports( PromiseRulesScreenGateway::LOAD ) ) {
			$this->notice( 'warning', $this->unavailable_text( PromiseRulesScreenGateway::LOAD ) );

			return null;
		}
		$outcome = $this->gateway->load( $key );
		if ( $outcome->is_accepted() && $outcome->value instanceof PromiseRuleSnapshot ) {
			return $outcome->value;
		}
		$this->report( $outcome, PromiseRulesScreenGateway::LOAD );

		return null;
	}

	private function report( PromiseRulesResult $outcome, string $operation ): void {
		switch ( $outcome->state ) {
			case PromiseRulesResult::INVALID:
				$this->errors += $outcome->field_errors;
				$this->refused_entries( __( 'The rules service did not accept these entries. Nothing was saved. Correct the entries marked below.', 'cetech-woocommerce-delivery-engine' ) );
				break;
			case PromiseRulesResult::CONFLICT:
				$this->conflict = true;
				$this->latest   = $outcome->latest;
				$this->notice( 'warning', self::conflict_message() );
				break;
			case PromiseRulesResult::REFUSED:
				$this->notice( 'error', in_array( $operation, [ PromiseRulesScreenGateway::LOAD, PromiseRulesScreenGateway::PREVIEW, PromiseRulesScreenGateway::LIST ], true )
					? __( 'This could not be shown. Check that you can still manage delivery promises, then try again.', 'cetech-woocommerce-delivery-engine' )
					: __( 'The change was refused and nothing was saved. Check that you can still manage delivery promises, then try again.', 'cetech-woocommerce-delivery-engine' ) );
				break;
			case PromiseRulesResult::UNAVAILABLE:
				$this->notice( 'warning', $this->unavailable_text( $operation ) );
				break;
			default:
				$this->notice( 'warning', __( 'The rules service did not confirm the result. Check the version list before trying again, and do not repeat the change until you have.', 'cetech-woocommerce-delivery-engine' ) );
		}
	}

	public static function conflict_message(): string {
		return __( 'This configuration changed after you opened it. Review the latest version before applying your changes.', 'cetech-woocommerce-delivery-engine' );
	}

	public static function retire_reason_id( string $version_key ): string {
		return PromiseRuleForm::id( 'retire-reason-' . substr( hash( 'sha256', $version_key ), 0, 12 ) );
	}

	private function unavailable_text( string $operation ): string {
		return match ( $operation ) {
			PromiseRulesScreenGateway::LIST    => __( 'The version list is not available yet on this site.', 'cetech-woocommerce-delivery-engine' ),
			PromiseRulesScreenGateway::LOAD    => __( 'Opening saved versions is not available yet on this site. Nothing changed.', 'cetech-woocommerce-delivery-engine' ),
			PromiseRulesScreenGateway::SAVE    => __( 'Saving guided rules is not available yet on this site. Nothing was saved; your entries are kept below.', 'cetech-woocommerce-delivery-engine' ),
			PromiseRulesScreenGateway::PUBLISH => __( 'Publishing from this screen is not available yet on this site. Nothing changed.', 'cetech-woocommerce-delivery-engine' ),
			PromiseRulesScreenGateway::RETIRE  => __( 'Retiring from this screen is not available yet on this site. Nothing changed.', 'cetech-woocommerce-delivery-engine' ),
			PromiseRulesScreenGateway::SETUP   => __( 'Choosing where rules apply is not available yet on this site. Nothing changed.', 'cetech-woocommerce-delivery-engine' ),
			default                            => __( 'Testing a date is not available yet on this site. Nothing was saved; your entries are kept below.', 'cetech-woocommerce-delivery-engine' ),
		};
	}

	private function refused_entries( ?string $text = null ): void {
		$this->notice( 'error', $text ?? __( 'Some entries need attention. Nothing was saved. Each problem is listed below and marked beside its field.', 'cetech-woocommerce-delivery-engine' ) );
	}

	// ---------------------------------------------------------------- rendering

	private function render_notice(): void {
		if ( null === $this->notice ) {
			return;
		}
		$role = in_array( $this->notice['type'], [ 'error', 'warning' ], true ) ? 'alert' : 'status';
		echo '<div class="notice notice-' . esc_attr( $this->notice['type'] ) . ' inline cetech-de-promise-rules-notice"><p role="' . esc_attr( $role ) . '">' . esc_html( $this->notice['text'] ) . '</p></div>';
	}

	private function render_error_summary(): void {
		if ( [] === $this->errors ) {
			return;
		}
		echo '<div class="cetech-de-promise-rules-summary" id="promise-rules-error-summary" tabindex="-1" aria-labelledby="promise-rules-error-summary-title">';
		echo '<h2 id="promise-rules-error-summary-title">' . esc_html(
			sprintf(
				/* translators: %d: number of problems. */
				_n( 'There is %d problem to fix', 'There are %d problems to fix', count( $this->errors ), 'cetech-woocommerce-delivery-engine' ),
				count( $this->errors )
			)
		) . '</h2><ul>';
		foreach ( $this->errors as $id => $message ) {
			echo str_starts_with( $id, PromiseRuleForm::ID_PREFIX )
				? '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( $message ) . '</a></li>'
				: '<li>' . esc_html( $message ) . '</li>';
		}
		echo '</ul></div>';
	}

	/** Step one: which Delivery Options promise rules apply to. Until it is saved, no rule can be read. */
	private function render_setup( bool $dates_on ): void {
		echo '<section class="cetech-de-promise-rules-setup" aria-labelledby="promise-rules-setup-title">';
		echo '<h2 id="promise-rules-setup-title">' . esc_html__( 'Apply these rules to', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		if ( ! $this->supports( PromiseRulesScreenGateway::SETUP ) ) {
			echo '<p>' . esc_html( $this->unavailable_text( PromiseRulesScreenGateway::SETUP ) ) . '</p></section>';

			return;
		}
		$outcome = $this->safe( fn (): PromiseRulesResult => $this->gateway->setup() );
		if ( ! $outcome->is_accepted() || ! $outcome->value instanceof PromiseRulesSetup ) {
			echo '<p>' . esc_html__( 'The list of Delivery Options that use promise rules could not be read. Nothing was changed. Reload the page to try again.', 'cetech-woocommerce-delivery-engine' ) . '</p></section>';

			return;
		}
		$setup   = $outcome->value;
		$options = $this->catalog->delivery_options();
		$covered = array_values( array_filter( $setup->delivery_option_ids, static fn ( int $id ): bool => isset( $options[ $id ] ) ) );

		echo '<p class="cetech-de-promise-rules-state-line">' . esc_html(
			[] === $covered
				? __( 'Rules do not apply to any Delivery Option yet, so no rule can be used and customers keep each Delivery Option\'s own estimate. Tick the Delivery Options below and save to start.', 'cetech-woocommerce-delivery-engine' )
				/* translators: %s: comma-separated Delivery Option names. */
				: sprintf( __( 'Rules apply to: %s.', 'cetech-woocommerce-delivery-engine' ), implode( ', ', $this->option_labels( $covered ) ) )
		) . '</p>';
		if ( $setup->checkout_adoption_on ) {
			echo '<p><strong>' . esc_html__( 'Note:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html__( 'delivery promises are in use at checkout now. Saving this list turns them off, until support turns them on again in the technical editor below.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		if ( [] === $options ) {
			echo '<p>' . esc_html__( 'There is no active Delivery Option for delivery yet. Create one under Delivery Options first.', 'cetech-woocommerce-delivery-engine' ) . '</p></section>';

			return;
		}

		$id      = PromiseRuleForm::id( 'setup' );
		$help    = $id . '-help';
		$error   = $this->errors[ $id ] ?? null;
		$chosen  = $this->setup_choice;
		echo '<form method="post" action="" class="cetech-de-promise-rules-action" novalidate>';
		AdminFormHelper::nonce_field( self::ACTION );
		$this->hidden( 'cetech_de_action', self::ACTION );
		$this->hidden( 'rules_step', 'setup' );
		$this->hidden( 'setup_revision', $setup->revision );
		echo '<fieldset class="cetech-de-promise-rules-group' . ( null !== $error ? ' has-error' : '' ) . '" id="' . esc_attr( $id ) . '" aria-describedby="' . esc_attr( $help . ( null !== $error ? ' ' . $id . '-error' : '' ) ) . '">';
		echo '<legend>' . esc_html__( 'Delivery Options that use promise rules', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $help ) . '">' . esc_html(
			$dates_on
				? __( 'Customers see promised dates only for the Delivery Options ticked here. Unticking one stops its rules being used; its saved versions are kept. Pickup keeps its own ready-for-pickup wording.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Customers see promised dates only for the Delivery Options ticked here, and only once customer dates are turned on. Unticking one stops its rules being used; its saved versions are kept. Pickup keeps its own ready-for-pickup wording.', 'cetech-woocommerce-delivery-engine' )
		) . '</p>';
		$this->error_text( $id );
		foreach ( $options as $option_id => $label ) {
			$checked = null === $chosen ? $setup->covers( (int) $option_id ) : in_array( (int) $option_id, $chosen, true );
			$this->checkbox( PromiseRuleForm::id( 'setup-option-' . $option_id ), 'setup_option[]', $label, $checked, (string) $option_id );
		}
		echo '</fieldset>';
		echo '<p class="cetech-de-promise-rules-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Save where these rules apply', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</form></section>';
	}

	private function render_payment_dates(): void {
		$options = null === $this->payment_dates ? [] : $this->catalog->delivery_options();
		if ( [] === $options ) {
			return;
		}
		$id = PromiseRuleForm::id( 'payment' );
		echo '<section class="cetech-de-promise-rules-setup" aria-labelledby="promise-rules-payment-title">';
		echo '<h2 id="promise-rules-payment-title">' . esc_html__( 'Count from the payment', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<form method="post" action="" class="cetech-de-promise-rules-action" novalidate>';
		AdminFormHelper::nonce_field( self::ACTION );
		$this->hidden( 'cetech_de_action', self::ACTION );
		$this->hidden( 'rules_step', 'payment' );
		echo '<fieldset class="cetech-de-promise-rules-group" id="' . esc_attr( $id ) . '" aria-describedby="' . esc_attr( $id . '-help' ) . '">';
		echo '<legend>' . esc_html__( 'Delivery Options whose date counts from the payment', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'If the payment is confirmed after the cut-off, the order gets a later date, and the customer is told by an order note and its email. A payment you confirm by hand counts from when you confirm it. Cash on delivery keeps the date of the order, and so does an order that already has a shipment.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		foreach ( $options as $option_id => $label ) {
			$this->checkbox( PromiseRuleForm::id( 'payment-option-' . $option_id ), 'payment_option[]', $label, $this->payment_dates->includes( (int) $option_id ), (string) $option_id );
		}
		echo '</fieldset>';
		echo '<p class="cetech-de-promise-rules-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Save when the date starts', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</form></section>';
	}

	private function render_conflict(): void {
		if ( ! $this->conflict ) {
			return;
		}
		echo '<section class="cetech-de-promise-rules-conflict" aria-labelledby="promise-rules-conflict-title">';
		echo '<h2 id="promise-rules-conflict-title">' . esc_html__( 'Someone else changed this rule', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		echo '<p>' . esc_html( self::conflict_message() ) . '</p>';
		if ( null !== $this->latest ) {
			/* translators: 1: version number, 2: rule name. */
			echo '<p><strong>' . esc_html( sprintf( __( 'Latest: version %1$d, %2$s', 'cetech-woocommerce-delivery-engine' ), $this->latest->version, $this->latest->name ) ) . '</strong><br />';
			echo esc_html( $this->wording->state_line( $this->latest, $this->customer_dates_on() ) ) . '<br />';
			echo esc_html( $this->wording->effective_text( $this->latest->effective_from, $this->latest->effective_until ) ) . '<br />';
			echo esc_html( $this->wording->saved_text( $this->latest ) ) . '</p>';
			echo '<p>' . esc_html__( 'Your attempted change is kept in the editor below and was not saved. Open the latest version from the version list to compare, or keep your entries and save them as a new draft after the latest version.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
			echo '<p><button type="submit" class="button" form="cetech-de-promise-rules-form" name="rules_step" value="rebase">' . esc_html__( 'I have reviewed the latest version: keep my entries', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		} else {
			echo '<p>' . esc_html__( 'Your attempted change is kept in the editor below and was not saved. Reload this page to see the latest version list.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</section>';
	}

	private function render_review( PromiseRuleForm $form, bool $dates_on ): void {
		if ( null === $this->review ) {
			return;
		}
		$summary = $this->review->summary;
		$rule    = $this->review->rule;
		echo '<section class="cetech-de-promise-rules-review" aria-labelledby="promise-rules-review-title">';
		/* translators: %d: version number. */
		echo '<h2 id="promise-rules-review-title">' . esc_html( sprintf( __( 'Review version %d before publishing', 'cetech-woocommerce-delivery-engine' ), $summary->version ) ) . '</h2>';
		echo '<p class="cetech-de-promise-rules-state-line">' . esc_html( $this->wording->state_line( $summary, $dates_on ) ) . '</p>';
		$this->render_rule_summary( $rule );

		$starts_later = $rule->effective_from_at() > ( $this->clock )();
		echo '<p>' . esc_html(
			$starts_later
				? __( 'Its start is in the future. A rule version takes effect when you publish it. Future start dates are not available yet, so edit this version with a start that has passed before you publish it.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Its start has passed, so publishing makes it apply straight away to new orders.', 'cetech-woocommerce-delivery-engine' )
		) . ' ';
		echo esc_html(
			$dates_on
				? __( 'Customers see its dates as soon as it applies.', 'cetech-woocommerce-delivery-engine' )
				: __( 'Customer dates are off, so customers keep seeing each Delivery Option\'s own estimate until they are turned on.', 'cetech-woocommerce-delivery-engine' )
		) . '</p>';
		echo '<p>' . esc_html__( 'To test a date with this version first, use Test a date at the end of the editor below: the editor now holds this version.', 'cetech-woocommerce-delivery-engine' ) . '</p>';

		$this->action_form_start( 'publish', $summary );
		$this->input( PromiseRuleForm::id( 'publish-reason' ), 'reason', __( 'Reason for publishing', 'cetech-woocommerce-delivery-engine' ), [] !== $this->errors ? $form->value( 'reason' ) : '', 'text', __( 'Kept with the version history. Customers never see it.', 'cetech-woocommerce-delivery-engine' ), [ 'maxlength' => (string) PromiseRuleForm::REASON_LENGTH ] );
		echo '<p class="cetech-de-promise-rules-actions"><button type="submit" class="button button-primary">' . esc_html(
			/* translators: %d: version number. */
			sprintf( __( 'Publish version %d', 'cetech-woocommerce-delivery-engine' ), $summary->version )
		) . '</button></p></form>';
		echo '</section>';
	}

	private function render_rule_summary( PromiseRuleDraft $rule ): void {
		echo '<dl class="cetech-de-promise-rules-facts">';
		$this->fact( __( 'Name', 'cetech-woocommerce-delivery-engine' ), [ $rule->name ] );
		$this->fact( __( 'Applies to', 'cetech-woocommerce-delivery-engine' ), [ $this->wording->scope_label( $rule->scope ) ] );
		$this->fact( __( 'Working days and cut-off times', 'cetech-woocommerce-delivery-engine' ), $this->wording->working_days_lines( $rule ) );
		$closures = $this->wording->closure_lines( $rule );
		$this->fact( __( 'Holidays and closures', 'cetech-woocommerce-delivery-engine' ), [] === $closures ? [ __( 'None', 'cetech-woocommerce-delivery-engine' ) ] : $closures );
		$this->fact( __( 'Lead times', 'cetech-woocommerce-delivery-engine' ), $this->wording->lead_time_lines( $rule ) );
		$this->fact( __( 'When it applies', 'cetech-woocommerce-delivery-engine' ), [ $this->wording->effective_text( $rule->effective_from, $rule->effective_until ) ] );
		echo '</dl>';
	}

	/** @param list<string> $lines */
	private function fact( string $term, array $lines ): void {
		echo '<dt>' . esc_html( $term ) . '</dt>';
		foreach ( $lines as $line ) {
			echo '<dd>' . esc_html( $line ) . '</dd>';
		}
	}

	private function render_versions( bool $dates_on ): void {
		echo '<section class="cetech-de-promise-rules-versions" aria-labelledby="promise-rules-versions-title">';
		echo '<h2 id="promise-rules-versions-title">' . esc_html__( 'Rule versions', 'cetech-woocommerce-delivery-engine' ) . '</h2>';
		if ( ! $this->supports( PromiseRulesScreenGateway::LIST ) ) {
			echo '<p>' . esc_html( $this->unavailable_text( PromiseRulesScreenGateway::LIST ) ) . '</p></section>';

			return;
		}
		$outcome = $this->safe( fn (): PromiseRulesResult => $this->gateway->list_versions() );
		if ( ! $outcome->is_accepted() || ! is_array( $outcome->value ) ) {
			echo '<p>' . esc_html(
				PromiseRulesResult::UNAVAILABLE === $outcome->state
					? $this->unavailable_text( PromiseRulesScreenGateway::LIST )
					: __( 'The version list could not be read. Nothing was changed. Reload the page to try again.', 'cetech-woocommerce-delivery-engine' )
			) . '</p></section>';

			return;
		}
		$versions = array_values( array_filter( $outcome->value, static fn ( mixed $row ): bool => $row instanceof PromiseRuleVersionSummary ) );
		if ( [] === $versions ) {
			echo '<p>' . esc_html__( 'No rule versions yet. Every rule starts empty: enter working days, closures, cut-off times and lead times in the editor below, then save a draft.', 'cetech-woocommerce-delivery-engine' ) . '</p></section>';

			return;
		}

		$headers = [
			__( 'Version', 'cetech-woocommerce-delivery-engine' ),
			__( 'State', 'cetech-woocommerce-delivery-engine' ),
			__( 'When it applies', 'cetech-woocommerce-delivery-engine' ),
			__( 'Saved', 'cetech-woocommerce-delivery-engine' ),
			__( 'Actions', 'cetech-woocommerce-delivery-engine' ),
		];
		echo '<table class="widefat striped cetech-de-promise-rules-table" role="table" aria-labelledby="promise-rules-versions-title"><thead role="rowgroup"><tr role="row">';
		foreach ( $headers as $header ) {
			echo '<th scope="col" role="columnheader">' . esc_html( $header ) . '</th>';
		}
		echo '</tr></thead><tbody role="rowgroup">';
		foreach ( $versions as $summary ) {
			echo '<tr role="row">';
			/* translators: 1: version number, 2: rule name. */
			echo '<th scope="row" role="rowheader">' . esc_html( sprintf( __( 'Version %1$d: %2$s', 'cetech-woocommerce-delivery-engine' ), $summary->version, $summary->name ) ) . '</th>';
			$this->cell( $headers[1], $this->wording->state_line( $summary, $dates_on ) );
			$this->cell( $headers[2], $this->wording->effective_text( $summary->effective_from, $summary->effective_until ) );
			$this->cell( $headers[3], $this->wording->saved_text( $summary ) . ( '' === $summary->change_note ? '' : ' · ' . $summary->change_note ) );
			echo '<td role="cell"><span class="cetech-de-promise-rules-cell-label" aria-hidden="true">' . esc_html( $headers[4] ) . '</span>';
			$this->version_actions( $summary );
			echo '</td></tr>';
		}
		echo '</tbody></table></section>';
	}

	private function cell( string $label, string $text ): void {
		echo '<td role="cell"><span class="cetech-de-promise-rules-cell-label" aria-hidden="true">' . esc_html( $label ) . '</span>' . esc_html( $text ) . '</td>';
	}

	private function version_actions( PromiseRuleVersionSummary $summary ): void {
		if ( $this->supports( PromiseRulesScreenGateway::LOAD ) ) {
			$this->action_form_start( 'open', $summary );
			/* translators: %d: version number. */
			echo '<button type="submit" class="button">' . esc_html( sprintf( __( 'Edit as a new draft from version %d', 'cetech-woocommerce-delivery-engine' ), $summary->version ) ) . '</button></form>';
			if ( $summary->is_draft() && $this->supports( PromiseRulesScreenGateway::PUBLISH ) ) {
				$this->action_form_start( 'review', $summary );
				/* translators: %d: version number. */
				echo '<button type="submit" class="button button-primary">' . esc_html( sprintf( __( 'Review and publish version %d', 'cetech-woocommerce-delivery-engine' ), $summary->version ) ) . '</button></form>';
			}
		}
		if ( PromiseRuleVersionSummary::RETIRED !== $summary->state && $this->supports( PromiseRulesScreenGateway::RETIRE ) ) {
			$id      = self::retire_reason_id( $summary->key );
			$posted  = isset( $this->errors[ $id ] ) && null !== $this->form ? $this->form->value( 'reason' ) : '';
			$this->action_form_start( 'retire', $summary );
			/* translators: %d: version number. */
			$this->input( $id, 'reason', sprintf( __( 'Reason for retiring version %d', 'cetech-woocommerce-delivery-engine' ), $summary->version ), $posted, 'text', __( 'A retired version no longer applies to any order. Kept with the version history.', 'cetech-woocommerce-delivery-engine' ), [ 'maxlength' => (string) PromiseRuleForm::REASON_LENGTH ] );
			/* translators: %d: version number. */
			echo '<button type="submit" class="button">' . esc_html( sprintf( __( 'Retire version %d', 'cetech-woocommerce-delivery-engine' ), $summary->version ) ) . '</button></form>';
		}
	}

	private function action_form_start( string $step, PromiseRuleVersionSummary $summary ): void {
		echo '<form method="post" action="" class="cetech-de-promise-rules-action" novalidate>';
		AdminFormHelper::nonce_field( self::ACTION );
		$this->hidden( 'cetech_de_action', self::ACTION );
		$this->hidden( 'rules_step', $step );
		$this->hidden( 'version_key', $summary->key );
		$this->hidden( 'revision', $summary->revision );
	}

	private function render_editor( PromiseRuleForm $form, bool $dates_on ): void {
		$options  = $this->catalog->delivery_options();
		$areas    = $this->catalog->delivery_areas();
		$profiles = $this->catalog->fulfilment_profiles();
		$zone_id  = PromiseRuleForm::id( 'zone' );

		echo '<form method="post" action="" class="cetech-de-promise-rules-form" id="cetech-de-promise-rules-form" novalidate aria-labelledby="promise-rules-editor-title">';
		AdminFormHelper::nonce_field( self::ACTION );
		$this->hidden( 'cetech_de_action', self::ACTION );
		$this->hidden( 'revision', $form->value( 'revision' ) );
		$this->hidden( 'base_key', $form->value( 'base_key' ) );
		if ( $this->conflict && null !== $this->latest ) {
			$this->hidden( 'latest_key', $this->latest->key );
			$this->hidden( 'latest_revision', $this->latest->revision );
		}

		echo '<h2 id="promise-rules-editor-title">' . esc_html( '' === $form->value( 'base_key' ) ? __( 'Rule editor', 'cetech-woocommerce-delivery-engine' ) : __( 'Rule editor: a new draft based on a saved version', 'cetech-woocommerce-delivery-engine' ) ) . '</h2>';
		echo '<p class="description" id="' . esc_attr( $zone_id ) . '">' . esc_html( $this->wording->zone_text() ) . '</p>';

		// 1. Name and scope.
		echo '<fieldset class="cetech-de-promise-rules-group"><legend>' . esc_html__( '1. Name and where it applies', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		$this->input( PromiseRuleForm::id( 'name' ), 'rule_name', __( 'Rule name', 'cetech-woocommerce-delivery-engine' ), $form->value( 'rule_name' ), 'text', __( 'For staff only; customers never see it. Name test rules clearly as test rules.', 'cetech-woocommerce-delivery-engine' ), [ 'maxlength' => (string) PromiseRuleForm::NAME_LENGTH ] );
		$scope_error = $this->errors[ PromiseRuleForm::id( 'scope-site' ) ] ?? null;
		echo '<fieldset class="cetech-de-promise-rules-choice"' . ( null !== $scope_error ? ' aria-describedby="' . esc_attr( PromiseRuleForm::id( 'scope-site' ) ) . '-error"' : '' ) . '><legend>' . esc_html__( 'Applies to', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		$this->error_text( PromiseRuleForm::id( 'scope-site' ) );
		$this->radio( PromiseRuleForm::id( 'scope-site' ), 'rule_scope', PromiseRuleScope::SITE, $form->value( 'rule_scope' ), __( 'The whole site: every Delivery Option that has no rule of its own', 'cetech-woocommerce-delivery-engine' ) );
		$this->radio( PromiseRuleForm::id( 'scope-option' ), 'rule_scope', PromiseRuleScope::DELIVERY_OPTION, $form->value( 'rule_scope' ), __( 'One Delivery Option: replaces the whole-site rule for orders that use it', 'cetech-woocommerce-delivery-engine' ) );
		echo '</fieldset>';
		$this->select( PromiseRuleForm::id( 'option' ), 'rule_option', __( 'Delivery Option', 'cetech-woocommerce-delivery-engine' ), [ '' => __( 'Choose a Delivery Option', 'cetech-woocommerce-delivery-engine' ) ] + self::string_keys( $options ), $form->value( 'rule_option' ), [] === $options ? __( 'There is no active Delivery Option for delivery yet. Create one under Delivery Options first.', 'cetech-woocommerce-delivery-engine' ) : __( 'Only used when the rule applies to one Delivery Option. Pickup keeps its own ready-for-pickup wording.', 'cetech-woocommerce-delivery-engine' ) );
		echo '</fieldset>';

		// 2. Working days and cut-off times.
		$days_help = PromiseRuleForm::id( 'days-help' );
		echo '<fieldset class="cetech-de-promise-rules-group" aria-describedby="' . esc_attr( $days_help ) . '"><legend>' . esc_html__( '2. Working days and cut-off times', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $days_help ) . '">' . esc_html__( 'Tick each day orders are prepared and dispatched. The cut-off is the latest time an order can be placed and still count on that day; later orders count from the next working day. Leave a cut-off blank to count every order placed that day. If you count “Every day, delivered on a working day” below, the cut-off also counts on the other days.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		foreach ( PromiseRuleDraft::WEEKDAYS as $day ) {
			$label = PromiseRuleForm::day_label( $day );
			echo '<div class="cetech-de-promise-rules-day">';
			/* translators: %s: weekday name. */
			$this->checkbox( PromiseRuleForm::id( 'day-' . $day ), 'working_day[' . $day . ']', sprintf( __( '%s is a working day', 'cetech-woocommerce-delivery-engine' ), $label ), $form->is_working_day( $day ) );
			/* translators: %s: weekday name. */
			$this->input( PromiseRuleForm::id( 'cutoff-' . $day ), 'cutoff[' . $day . ']', sprintf( __( '%s cut-off time (24-hour, optional)', 'cetech-woocommerce-delivery-engine' ), $label ), $form->cutoff( $day ), 'time', '', [ 'step' => '60' ], [ $zone_id ] );
			echo '</div>';
		}
		echo '</fieldset>';

		// 3. Holidays and closures.
		$closure_help = PromiseRuleForm::id( 'closures-help' );
		echo '<fieldset class="cetech-de-promise-rules-group" aria-describedby="' . esc_attr( $closure_help ) . '"><legend>' . esc_html__( '3. Holidays and closures', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $closure_help ) . '">' . esc_html__( 'Each entry is one or more whole days with no preparation or dispatch. They are not working days, even when their weekday is. Leave the last day blank for a one-day closure. No dates are filled in for you.', 'cetech-woocommerce-delivery-engine' ) . ' ' . esc_html__( 'Public holidays go in the shop’s holiday list, which counts for every rule. Use this only for days that close this rule alone.', 'cetech-woocommerce-delivery-engine' ) . ' <a href="' . esc_url( HolidaysPage::url() ) . '">' . esc_html__( 'Open the holiday list', 'cetech-woocommerce-delivery-engine' ) . '</a></p>';
		echo '<div class="cetech-de-promise-rules-rows" id="promise-rules-closures" data-promise-rules-rows="closure" data-max="' . esc_attr( (string) PromiseRuleForm::MAX_ROWS ) . '">';
		foreach ( $form->closure_rows( $this->extra_closures ) as $index => $row ) {
			echo '<fieldset class="cetech-de-promise-rules-row" data-promise-rules-row="closure">';
			/* translators: %d: row number. */
			echo '<legend>' . esc_html( sprintf( __( 'Closure %d', 'cetech-woocommerce-delivery-engine' ), $index + 1 ) ) . '</legend>';
			$this->input( PromiseRuleForm::id( 'closure-first-' . $index ), 'closure_first[]', __( 'First closed day', 'cetech-woocommerce-delivery-engine' ), $row['first'], 'date' );
			$this->input( PromiseRuleForm::id( 'closure-last-' . $index ), 'closure_last[]', __( 'Last closed day (optional)', 'cetech-woocommerce-delivery-engine' ), $row['last'], 'date' );
			$this->input( PromiseRuleForm::id( 'closure-note-' . $index ), 'closure_note[]', __( 'Note for staff (optional)', 'cetech-woocommerce-delivery-engine' ), $row['note'], 'text', '', [ 'maxlength' => (string) PromiseRuleForm::NOTE_LENGTH ] );
			echo '</fieldset>';
		}
		echo '</div>';
		echo '<p><button type="submit" class="button" name="rules_step" value="add_closure" data-promise-rules-add="closure" aria-controls="promise-rules-closures">' . esc_html__( 'Add another closure', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</fieldset>';

		// 4. Lead times.
		$lead_help = PromiseRuleForm::id( 'lead-help' );
		echo '<fieldset class="cetech-de-promise-rules-group" aria-describedby="' . esc_attr( $lead_help ) . '"><legend>' . esc_html__( '4. Lead times', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $lead_help ) . '">' . esc_html__( 'Unit: days. The customer\'s window starts the minimum number of days after the day the order counts, and ends the maximum number of days after it.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		$this->select(
			PromiseRuleForm::id( 'unit' ),
			'day_unit',
			__( 'Count lead time in', 'cetech-woocommerce-delivery-engine' ),
			[
				''                                    => __( 'Choose how days are counted', 'cetech-woocommerce-delivery-engine' ),
				PromiseRuleDraft::UNIT_WORKING_DAYS   => __( 'Working days: skips non-working days and closures', 'cetech-woocommerce-delivery-engine' ),
				PromiseRuleDraft::UNIT_DELIVERY_DAYS  => __( 'Every day, delivered on a working day: an order on Sunday can arrive on Monday', 'cetech-woocommerce-delivery-engine' ),
				PromiseRuleDraft::UNIT_CALENDAR_DAYS  => __( 'Calendar days: every day counts, also for the delivery', 'cetech-woocommerce-delivery-engine' ),
			],
			$form->value( 'day_unit' )
		);
		$number = [ 'min' => '0', 'max' => (string) PromiseRuleForm::MAX_LEAD_DAYS, 'step' => '1', 'inputmode' => 'numeric' ];
		echo '<fieldset class="cetech-de-promise-rules-choice"><legend>' . esc_html__( 'Default lead time: any Delivery Area and fulfilment profile', 'cetech-woocommerce-delivery-engine' ) . '</legend><div class="cetech-de-promise-rules-pair">';
		$this->input( PromiseRuleForm::id( 'lead-default-min' ), 'lead_default_min', __( 'Default minimum days', 'cetech-woocommerce-delivery-engine' ), $form->value( 'lead_default_min' ), 'number', '', $number, [ $lead_help ] );
		$this->input( PromiseRuleForm::id( 'lead-default-max' ), 'lead_default_max', __( 'Default maximum days', 'cetech-woocommerce-delivery-engine' ), $form->value( 'lead_default_max' ), 'number', '', $number, [ $lead_help ] );
		echo '</div></fieldset>';

		$variants_help = PromiseRuleForm::id( 'variants-help' );
		echo '<h3 id="promise-rules-variants-title">' . esc_html__( 'Lead time by Delivery Area or fulfilment profile (optional)', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		echo '<p class="description" id="' . esc_attr( $variants_help ) . '">' . esc_html__( 'A variant replaces the default for orders to one Delivery Area, for one fulfilment profile, or both. The most specific variant wins: area and profile, then area only, then profile only, then the default.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		if ( ! $this->supports( PromiseRulesScreenGateway::LEAD_TIME_VARIANTS ) ) {
			echo '<p class="cetech-de-promise-rules-not-yet"><strong>' . esc_html__( 'Not available yet:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html__( 'this site cannot save or test variants yet. A rule with variant rows is not sent until it can; the default lead time works on its own.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '<div class="cetech-de-promise-rules-rows" id="promise-rules-lead-times" data-promise-rules-rows="lead_time" data-max="' . esc_attr( (string) PromiseRuleForm::MAX_ROWS ) . '">';
		$area_choices    = [ PromiseRuleForm::ANY => __( 'Any Delivery Area', 'cetech-woocommerce-delivery-engine' ) ] + self::string_keys( $areas );
		$profile_choices = [ PromiseRuleForm::ANY => __( 'Any fulfilment profile', 'cetech-woocommerce-delivery-engine' ) ] + $profiles;
		foreach ( $form->lead_time_rows( $this->extra_lead_times ) as $index => $row ) {
			echo '<fieldset class="cetech-de-promise-rules-row" data-promise-rules-row="lead_time">';
			/* translators: %d: row number. */
			echo '<legend>' . esc_html( sprintf( __( 'Variant %d', 'cetech-woocommerce-delivery-engine' ), $index + 1 ) ) . '</legend>';
			$this->select( PromiseRuleForm::id( 'lead-area-' . $index ), 'lead_area[]', __( 'Delivery Area', 'cetech-woocommerce-delivery-engine' ), $area_choices, $row['area'] );
			$this->select( PromiseRuleForm::id( 'lead-profile-' . $index ), 'lead_profile[]', __( 'Fulfilment profile', 'cetech-woocommerce-delivery-engine' ), $profile_choices, $row['profile'] );
			$this->input( PromiseRuleForm::id( 'lead-min-' . $index ), 'lead_min[]', __( 'Minimum days', 'cetech-woocommerce-delivery-engine' ), $row['min'], 'number', '', $number, [ $lead_help ] );
			$this->input( PromiseRuleForm::id( 'lead-max-' . $index ), 'lead_max[]', __( 'Maximum days', 'cetech-woocommerce-delivery-engine' ), $row['max'], 'number', '', $number, [ $lead_help ] );
			echo '</fieldset>';
		}
		echo '</div>';
		echo '<p><button type="submit" class="button" name="rules_step" value="add_lead_time" data-promise-rules-add="lead_time" aria-controls="promise-rules-lead-times">' . esc_html__( 'Add another variant', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		echo '</fieldset>';

		// 5. Effective dates.
		$when_help = PromiseRuleForm::id( 'when-help' );
		echo '<fieldset class="cetech-de-promise-rules-group" aria-describedby="' . esc_attr( $when_help ) . '"><legend>' . esc_html__( '5. When this version applies', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $when_help ) . '">' . esc_html__( 'Orders placed from the start apply this version. A rule version takes effect when you publish it. Future start dates are not available yet. Leave both end fields blank for no end.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<div class="cetech-de-promise-rules-pair">';
		$this->input( PromiseRuleForm::id( 'from-date' ), 'from_date', __( 'Starts on', 'cetech-woocommerce-delivery-engine' ), $form->value( 'from_date' ), 'date', '', [], [ $when_help ] );
		$this->input( PromiseRuleForm::id( 'from-time' ), 'from_time', __( 'Starts at (24-hour)', 'cetech-woocommerce-delivery-engine' ), $form->value( 'from_time' ), 'time', '', [ 'step' => '60' ], [ $zone_id ] );
		echo '</div><div class="cetech-de-promise-rules-pair">';
		$this->input( PromiseRuleForm::id( 'until-date' ), 'until_date', __( 'Ends on (optional)', 'cetech-woocommerce-delivery-engine' ), $form->value( 'until_date' ), 'date', '', [], [ $when_help ] );
		$this->input( PromiseRuleForm::id( 'until-time' ), 'until_time', __( 'Ends at (24-hour, optional)', 'cetech-woocommerce-delivery-engine' ), $form->value( 'until_time' ), 'time', '', [ 'step' => '60' ], [ $zone_id ] );
		echo '</div></fieldset>';

		// 6. Change note.
		echo '<fieldset class="cetech-de-promise-rules-group"><legend>' . esc_html__( '6. Change note', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		$this->input( PromiseRuleForm::id( 'change-note' ), 'change_note', __( 'What changed (optional)', 'cetech-woocommerce-delivery-engine' ), $form->value( 'change_note' ), 'text', __( 'Kept with the version history. Customers never see it.', 'cetech-woocommerce-delivery-engine' ), [ 'maxlength' => (string) PromiseRuleForm::REASON_LENGTH ] );
		echo '</fieldset>';

		echo '<p class="description">' . esc_html__( 'Save draft keeps this rule as a draft version. Nothing changes for customers until a draft is reviewed and published.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<p class="cetech-de-promise-rules-actions"><button type="submit" class="button" name="rules_step" value="check">' . esc_html__( 'Check entries', 'cetech-woocommerce-delivery-engine' ) . '</button> ';
		echo '<button type="submit" class="button button-primary" name="rules_step" value="save">' . esc_html__( 'Save draft', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';

		// Test a date.
		$preview_help = PromiseRuleForm::id( 'preview-help' );
		echo '<fieldset class="cetech-de-promise-rules-group cetech-de-promise-rules-test" aria-describedby="' . esc_attr( $preview_help ) . '"><legend>' . esc_html__( 'Test a date', 'cetech-woocommerce-delivery-engine' ) . '</legend>';
		echo '<p class="description" id="' . esc_attr( $preview_help ) . '">' . esc_html__( 'See what a customer would be shown for one order: with the rules published now, and with the rule above. Nothing is saved or reserved.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		echo '<div class="cetech-de-promise-rules-pair">';
		$this->input( PromiseRuleForm::id( 'preview-date' ), 'preview_date', __( 'Order placed on', 'cetech-woocommerce-delivery-engine' ), $form->value( 'preview_date' ), 'date' );
		$this->input( PromiseRuleForm::id( 'preview-time' ), 'preview_time', __( 'Order placed at (24-hour)', 'cetech-woocommerce-delivery-engine' ), $form->value( 'preview_time' ), 'time', '', [ 'step' => '60' ], [ $zone_id ] );
		echo '</div>';
		$this->select( PromiseRuleForm::id( 'preview-option' ), 'preview_option', __( 'Delivery Option of the order', 'cetech-woocommerce-delivery-engine' ), [ '' => __( 'Choose a Delivery Option', 'cetech-woocommerce-delivery-engine' ) ] + self::string_keys( $options ), $form->value( 'preview_option' ) );
		$this->select( PromiseRuleForm::id( 'preview-area' ), 'preview_area', __( 'Delivery Area of the order', 'cetech-woocommerce-delivery-engine' ), [ PromiseRuleForm::UNKNOWN => __( 'Not known', 'cetech-woocommerce-delivery-engine' ) ] + self::string_keys( $areas ), $form->value( 'preview_area' ) );
		$this->select( PromiseRuleForm::id( 'preview-profile' ), 'preview_profile', __( 'Fulfilment profile of the product', 'cetech-woocommerce-delivery-engine' ), [ PromiseRuleForm::UNKNOWN => __( 'Not known', 'cetech-woocommerce-delivery-engine' ) ] + $profiles, $form->value( 'preview_profile' ) );
		echo '<p class="cetech-de-promise-rules-actions"><button type="submit" class="button" name="rules_step" value="preview">' . esc_html__( 'Preview this date', 'cetech-woocommerce-delivery-engine' ) . '</button></p>';
		$this->render_preview( $dates_on );
		echo '</fieldset>';

		echo '</form>';
	}

	private function render_preview( bool $dates_on ): void {
		if ( null === $this->preview || null === $this->preview_query ) {
			return;
		}
		$query = $this->preview_query;
		$facts = [ $this->wording->option_label( $query->delivery_option_id ) ];
		$facts[] = null === $query->delivery_area_id ? __( 'Delivery Area not known', 'cetech-woocommerce-delivery-engine' ) : $this->wording->area_label( $query->delivery_area_id );
		$facts[] = null === $query->fulfilment_profile ? __( 'fulfilment profile not known', 'cetech-woocommerce-delivery-engine' ) : $this->wording->profile_label( $query->fulfilment_profile );

		echo '<div class="cetech-de-promise-rules-preview" role="status" aria-labelledby="promise-rules-preview-title">';
		echo '<h3 id="promise-rules-preview-title">' . esc_html__( 'Preview result', 'cetech-woocommerce-delivery-engine' ) . '</h3>';
		/* translators: 1: order date and time, 2: Delivery Option, Delivery Area and fulfilment profile. */
		echo '<p>' . esc_html( sprintf( __( 'If an order is placed on %1$s for %2$s, the customer sees:', 'cetech-woocommerce-delivery-engine' ), $this->wording->local( $query->placed_at ), implode( ', ', $facts ) ) ) . '</p>';
		echo '<dl class="cetech-de-promise-rules-facts">';
		$this->fact( __( 'With the rules published now', 'cetech-woocommerce-delivery-engine' ), [ $this->window_text( $this->preview->before ) ] );
		$this->fact( __( 'With the rule in the editor', 'cetech-woocommerce-delivery-engine' ), [ $this->window_text( $this->preview->after ) ] );
		echo '</dl>';
		echo '<p><strong>' . esc_html(
			$this->preview->changes_customer_text()
				? __( 'This rule changes what the customer sees for this order.', 'cetech-woocommerce-delivery-engine' )
				: __( 'This rule does not change what the customer sees for this order.', 'cetech-woocommerce-delivery-engine' )
		) . '</strong></p>';
		$notes = array_map( fn ( string $code ): string => $this->note_text( $code ), $this->preview->notes );
		if ( [] !== $notes ) {
			echo '<p>' . esc_html__( 'Why:', 'cetech-woocommerce-delivery-engine' ) . '</p><ul>';
			foreach ( $notes as $note ) {
				echo '<li>' . esc_html( $note ) . '</li>';
			}
			echo '</ul>';
		}
		if ( ! $dates_on ) {
			echo '<p>' . esc_html__( 'Customer dates are off: until they are turned on, customers see each Delivery Option\'s own estimate whatever these rules say.', 'cetech-woocommerce-delivery-engine' ) . '</p>';
		}
		echo '</div>';
	}

	private function window_text( ?PromiseDisplay $window ): string {
		if ( null === $window ) {
			return __( 'No rule applies, so the customer sees the Delivery Option\'s own estimate.', 'cetech-woocommerce-delivery-engine' );
		}
		try {
			return $this->formatter->format( $window );
		} catch ( \Throwable ) {
			return __( 'The window could not be shown. Nothing was saved.', 'cetech-woocommerce-delivery-engine' );
		}
	}

	private function note_text( string $code ): string {
		return match ( $code ) {
			'after_cutoff'          => __( 'The order is after that day\'s cut-off, so it counts from the next working day.', 'cetech-woocommerce-delivery-engine' ),
			'after_cutoff_any_day'  => __( 'The order is after the cut-off, so it counts from the next day.', 'cetech-woocommerce-delivery-engine' ),
			'non_working_day'       => __( 'The order is on a day that is not a working day, so it counts from the next working day.', 'cetech-woocommerce-delivery-engine' ),
			'closure'               => __( 'A holiday or closure falls in the window, so those days are skipped.', 'cetech-woocommerce-delivery-engine' ),
			'not_effective'         => __( 'The rule does not apply at the order time: check when this version applies.', 'cetech-woocommerce-delivery-engine' ),
			'other_scope'           => __( 'The rule applies to a different Delivery Option from the one in the test order.', 'cetech-woocommerce-delivery-engine' ),
			'no_matching_lead_time' => __( 'No lead time covers this Delivery Area and fulfilment profile.', 'cetech-woocommerce-delivery-engine' ),
			default                 => '',
		};
	}

	// ---------------------------------------------------------------- field helpers

	/**
	 * @param array<string, string> $attributes
	 * @param list<string>          $described_by Extra ids that describe the field.
	 */
	private function input( string $id, string $name, string $label, string $value, string $type = 'text', string $help = '', array $attributes = [], array $described_by = [] ): void {
		$error = $this->errors[ $id ] ?? null;
		echo '<div class="cetech-de-promise-rules-field' . ( null !== $error ? ' has-error' : '' ) . '">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p>';
			$described_by[] = $id . '-help';
		}
		$this->error_text( $id );
		if ( null !== $error ) {
			$described_by[] = $id . '-error';
		}
		echo '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';
		foreach ( $attributes as $attribute => $attribute_value ) {
			echo ' ' . esc_attr( $attribute ) . '="' . esc_attr( $attribute_value ) . '"';
		}
		echo $this->described( $described_by, null !== $error ) . ' /></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in described().
	}

	/**
	 * @param array<string, string> $choices value => label
	 */
	private function select( string $id, string $name, string $label, array $choices, string $value, string $help = '' ): void {
		$error        = $this->errors[ $id ] ?? null;
		$described_by = [];
		echo '<div class="cetech-de-promise-rules-field' . ( null !== $error ? ' has-error' : '' ) . '">';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p>';
			$described_by[] = $id . '-help';
		}
		$this->error_text( $id );
		if ( null !== $error ) {
			$described_by[] = $id . '-error';
		}
		echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $this->described( $described_by, null !== $error ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in described().
		foreach ( $choices as $code => $text ) {
			echo '<option value="' . esc_attr( (string) $code ) . '"' . ( (string) $code === $value ? ' selected="selected"' : '' ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></div>';
	}

	private function checkbox( string $id, string $name, string $label, bool $checked, string $value = '1' ): void {
		$error = $this->errors[ $id ] ?? null;
		echo '<div class="cetech-de-promise-rules-check' . ( null !== $error ? ' has-error' : '' ) . '">';
		$this->error_text( $id );
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( $checked ? ' checked="checked"' : '' ) . $this->described( null !== $error ? [ $id . '-error' ] : [], null !== $error ) . ' />'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in described().
		echo ' <label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></div>';
	}

	private function radio( string $id, string $name, string $value, string $current, string $label ): void {
		echo '<div class="cetech-de-promise-rules-check"><input type="radio" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( $value === $current ? ' checked="checked"' : '' ) . ' /> ';
		echo '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></div>';
	}

	private function error_text( string $id ): void {
		if ( ! isset( $this->errors[ $id ] ) ) {
			return;
		}
		echo '<p class="cetech-de-promise-rules-error" id="' . esc_attr( $id ) . '-error"><strong>' . esc_html__( 'Error:', 'cetech-woocommerce-delivery-engine' ) . '</strong> ' . esc_html( $this->errors[ $id ] ) . '</p>';
	}

	/** @param list<string> $ids */
	private function described( array $ids, bool $invalid ): string {
		$out = [] === $ids ? '' : ' aria-describedby="' . esc_attr( implode( ' ', $ids ) ) . '"';

		return $out . ( $invalid ? ' aria-invalid="true"' : '' );
	}

	private function hidden( string $name, string $value ): void {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
	}

	/**
	 * @param array<int|string, string> $choices
	 * @return array<string, string>
	 */
	private static function string_keys( array $choices ): array {
		$out = [];
		foreach ( $choices as $key => $label ) {
			$out[ (string) $key ] = $label;
		}

		return $out;
	}

	// ---------------------------------------------------------------- gateway guards

	private function supports( string $operation ): bool {
		try {
			return $this->gateway->supports( $operation );
		} catch ( \Throwable ) {
			return false;
		}
	}

	private function customer_dates_on(): bool {
		try {
			return $this->gateway->customer_dates_on();
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** @param callable(): PromiseRulesResult $call */
	private function safe( callable $call ): PromiseRulesResult {
		try {
			return $call();
		} catch ( \Throwable ) {
			return PromiseRulesResult::unconfirmed();
		}
	}

	private function token_or_empty( string $key ): string {
		$value = $this->form()->value( $key );

		return PromiseRuleVersionSummary::is_token( $value ) ? $value : '';
	}

	private function form(): PromiseRuleForm {
		return $this->form ??= PromiseRuleForm::blank( $this->zone->getName() );
	}

	private function notice( string $type, string $text ): void {
		$this->notice = [ 'type' => $type, 'text' => $text ];
	}
}
