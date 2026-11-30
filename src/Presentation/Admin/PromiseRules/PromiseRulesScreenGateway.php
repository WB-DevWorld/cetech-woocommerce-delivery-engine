<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

/**
 * The screen-side port for the staff promise-rules screen (M3, `DE-PROMISE-*`).
 *
 * The screen reads and saves rules only through this port. An implementation stores rules only
 * through the promise configuration services (immutable versions, publish and assign, revision
 * compare-and-swap) and must:
 *
 * - check the current user's promise configuration permission on every call, before and after
 *   any storage work, and return `refused` rather than disclose anything when it fails;
 * - never invent a figure: a rule is exactly the PromiseRuleDraft it was given;
 * - return `conflict` (with the newer version when it may be disclosed) when the expected
 *   revision is not the rule's current revision;
 * - return `unavailable` for an operation it cannot perform yet, changing nothing;
 * - never throw to the screen.
 *
 * Today's adapter over PromiseConfigurationService is NativePromiseRulesGateway. Lane L2a's rule
 * model can replace it by binding this interface in the service container.
 */
interface PromiseRulesScreenGateway {

	public const LIST    = 'list';
	public const LOAD    = 'load';
	public const SAVE    = 'save';
	public const PUBLISH = 'publish';
	public const RETIRE  = 'retire';
	public const PREVIEW = 'preview';
	public const SETUP   = 'setup';

	public const OPERATIONS = [ self::LIST, self::LOAD, self::SAVE, self::PUBLISH, self::RETIRE, self::PREVIEW, self::SETUP ];

	/**
	 * Not an operation: whether save, load and preview accept lead-time variants per Delivery Area
	 * and fulfilment profile (lane L2a's format 2 `lead_time_variants`). Without it a rule with
	 * variants is refused by the screen before it reaches the gateway.
	 */
	public const LEAD_TIME_VARIANTS = 'lead_time_variants';

	/** Whether the current user may use the guided screen at all. */
	public function can_access(): bool;

	/** Whether `operation` (one of OPERATIONS, or LEAD_TIME_VARIANTS) can be performed on this site today. */
	public function supports( string $operation ): bool;

	/** Whether customers see promised dates (`enable_promised_dates`). */
	public function customer_dates_on(): bool;

	/** accepted(list<PromiseRuleVersionSummary>), newest first, every scope. */
	public function list_versions(): PromiseRulesResult;

	/** accepted(PromiseRuleSnapshot) for one exact saved version. */
	public function load( string $version_key ): PromiseRulesResult;

	/**
	 * Save `rule` as a new draft version of the rule for its scope.
	 *
	 * @param string $expected_revision The revision of that scope's rule when the editor opened it,
	 *                                  or '' when the editor started a rule the scope did not have.
	 * @return PromiseRulesResult accepted(PromiseRuleVersionSummary) for the new draft.
	 */
	public function save_draft( PromiseRuleDraft $rule, string $expected_revision, string $change_note ): PromiseRulesResult;

	/**
	 * Publish a reviewed draft. It is published now when its start has passed, otherwise scheduled
	 * for its start.
	 *
	 * @return PromiseRulesResult accepted(PromiseRuleVersionSummary) with the new state.
	 */
	public function publish( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult;

	/** Retire a draft, scheduled or published version. accepted(PromiseRuleVersionSummary). */
	public function retire( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult;

	/**
	 * Test one order time against the published rules (before) and `rule` (after) with the same
	 * calculator as checkout. accepted(PromiseRulePreview). Never saves or reserves anything.
	 */
	public function preview( PromiseRuleDraft $rule, PromiseRulePreviewQuery $query ): PromiseRulesResult;

	/** accepted(PromiseRulesSetup): which Delivery Options promise rules apply to. */
	public function setup(): PromiseRulesResult;

	/**
	 * Save which Delivery Options promise rules apply to (the promise site binding and Delivery
	 * Option registry). Options not in `$offered` keep their stored entries unchanged.
	 *
	 * @param list<int> $chosen  Ticked Delivery Options (at least one, all offered).
	 * @param list<int> $offered Delivery Options the screen showed.
	 * @return PromiseRulesResult accepted(PromiseRulesSetup) as stored afterwards.
	 */
	public function save_setup( array $chosen, array $offered, string $expected_revision ): PromiseRulesResult;
}
