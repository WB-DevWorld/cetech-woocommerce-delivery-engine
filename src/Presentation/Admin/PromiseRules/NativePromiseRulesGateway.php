<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Domain\Contracts\RequestContext;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;

/**
 * Today's adapter for the guided screen, over the existing PromiseConfigurationService.
 *
 * - "Apply these rules to" (SETUP) is real: it reads adoption_status() and saves through
 *   configure_adoption(), the existing adoption configuration step that stores the promise site
 *   binding and Delivery Option registry. That save keeps checkout promise adoption off, as it
 *   always has.
 * - The rule operations cannot be done by the service yet (it stores exact technical policy and
 *   calendar versions only), so they answer "not available yet" and change nothing. What is
 *   still needed, per operation, is listed in MISSING and in the lane L2b pull request.
 *
 * Access is real: the promise configuration permission (NativePromiseConfigurationAuthority via
 * the service) plus `manage_delivery_settings`, because site-wide and Delivery Option rules
 * are whole-store settings.
 */
final class NativePromiseRulesGateway implements PromiseRulesScreenGateway {

	/** What each guided operation needs before this adapter can perform it. */
	public const MISSING = [
		self::LIST    => 'A read that lists guided rule versions for the site and each Delivery Option, newest first, with state, effective dates, author, change time and an opaque revision.',
		self::LOAD    => 'A read of one exact guided version as working days, cut-offs, dated closures, day unit, lead times per Delivery Area and fulfilment profile, effective dates and scope.',
		self::SAVE    => 'A create-draft command that maps PromiseRuleDraft onto immutable versions (the L2a rule model) with compare-and-swap on the scope rule revision.',
		self::PUBLISH => 'A publish command that seals and publishes, or schedules for a future start, one exact draft with compare-and-swap, and assigns it to its scope.',
		self::RETIRE  => 'A retire command for one exact version with compare-and-swap.',
		self::LEAD_TIME_VARIANTS => 'The format 2 lead_time_variants value object from lane L2a, so a default lead time plus Delivery Area and fulfilment-profile variants can be saved, loaded and previewed.',
		self::PREVIEW => 'A hypothetical calculation at a chosen order time (not only now) for a Delivery Option, Delivery Area and fulfilment profile, against the published rules and against an unsaved PromiseRuleDraft, returning PromiseDisplay windows and reason codes.',
	];

	private \Closure $customer_dates_on;

	/**
	 * @param callable(): bool $customer_dates_on Reads `enable_promised_dates`.
	 */
	public function __construct(
		private PromiseConfigurationService $service,
		callable $customer_dates_on
	) {
		$this->customer_dates_on = \Closure::fromCallable( $customer_dates_on );
	}

	public function can_access(): bool {
		try {
			return $this->service->can_access()
				&& ! AdminPageAccess::current_user_is_restricted()
				&& current_user_can( PromiseRulesScreen::CAPABILITY );
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function supports( string $operation ): bool {
		return self::SETUP === $operation;
	}

	public function customer_dates_on(): bool {
		try {
			return true === ( $this->customer_dates_on )();
		} catch ( \Throwable ) {
			return false;
		}
	}

	public function list_versions(): PromiseRulesResult {
		return $this->not_yet();
	}

	public function load( string $version_key ): PromiseRulesResult {
		return $this->not_yet();
	}

	public function save_draft( PromiseRuleDraft $rule, string $expected_revision, string $change_note ): PromiseRulesResult {
		return $this->not_yet();
	}

	public function publish( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		return $this->not_yet();
	}

	public function retire( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		return $this->not_yet();
	}

	public function preview( PromiseRuleDraft $rule, PromiseRulePreviewQuery $query ): PromiseRulesResult {
		return $this->not_yet();
	}

	public function setup(): PromiseRulesResult {
		if ( ! $this->can_access() ) {
			return PromiseRulesResult::refused();
		}
		$setup = $this->read_setup();

		return null === $setup ? PromiseRulesResult::unconfirmed() : PromiseRulesResult::accepted( $setup );
	}

	public function save_setup( array $chosen, array $offered, string $expected_revision ): PromiseRulesResult {
		if ( ! $this->can_access() ) {
			return PromiseRulesResult::refused();
		}
		try {
			$status   = $this->service->adoption_status();
			$expected = PromiseRulesSetupRegistry::revision_from_token( $expected_revision );
			if ( true !== ( $status['available'] ?? null ) ) {
				return PromiseRulesResult::unconfirmed();
			}
			if ( null === $expected || $expected !== $status['revision'] ) {
				return PromiseRulesResult::conflict();
			}
			$entries = PromiseRulesSetupRegistry::merge( array_values( (array) ( $status['registry']['entries'] ?? [] ) ), $chosen, $offered );
			if ( [] === $entries ) {
				return PromiseRulesResult::invalid( [ PromiseRuleForm::id( 'setup' ) => __( 'Choose at least one Delivery Option.', 'cetech-woocommerce-delivery-engine' ) ] );
			}
			$site_key = is_string( $status['binding']['site_key'] ?? null ) ? $status['binding']['site_key'] : PromiseRulesSetupRegistry::DEFAULT_SITE_KEY;
			$binding  = $this->service->binding( $site_key );
		} catch ( \Throwable ) {
			return PromiseRulesResult::refused();
		}
		try {
			$saved = $this->service->configure_adoption( $binding, [ 'format' => 1, 'entries' => $entries ], $expected, RequestContext::create()->request_id );
		} catch ( \Throwable ) {
			// A refusal raised after the write is still read back below.
			$saved = false;
		}

		// The store answers only yes or no, and "no" can follow a commit it could not confirm: read it back.
		$after = $this->read_setup();
		if ( null === $after ) {
			return PromiseRulesResult::unconfirmed();
		}
		if ( $after->delivery_option_ids === PromiseRulesSetupRegistry::covered_ids( $entries ) && $after->revision === PromiseRulesSetupRegistry::revision_token( $expected + 1 ) ) {
			return PromiseRulesResult::accepted( $after );
		}
		if ( $after->revision !== PromiseRulesSetupRegistry::revision_token( $expected ) ) {
			return PromiseRulesResult::conflict();
		}

		return $saved ? PromiseRulesResult::unconfirmed() : PromiseRulesResult::refused();
	}

	private function read_setup(): ?PromiseRulesSetup {
		try {
			return PromiseRulesSetupRegistry::from_status( $this->service->adoption_status() );
		} catch ( \Throwable ) {
			return null;
		}
	}

	/** A caller without permission learns nothing, not even what is missing. */
	private function not_yet(): PromiseRulesResult {
		return $this->can_access() ? PromiseRulesResult::unavailable() : PromiseRulesResult::refused();
	}
}
