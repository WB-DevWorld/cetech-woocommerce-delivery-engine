<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Support\PromiseRules;

use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleDraft;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulePreviewQuery;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleScope;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleSnapshot;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesResult;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesSetup;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleVersionSummary;

/** Scriptable in-memory gateway for the promise-rules screen tests. Records every call. */
final class FakePromiseRulesGateway implements PromiseRulesScreenGateway {

	public bool $access   = true;
	public bool $dates_on = false;

	/** @var list<string> */
	public array $supported = [ ...self::OPERATIONS, self::LEAD_TIME_VARIANTS ];

	public ?PromiseRulesSetup $stored_setup = null;

	/** @var list<PromiseRuleVersionSummary> */
	public array $versions = [];

	/** @var array<string, PromiseRuleSnapshot> */
	public array $snapshots = [];

	/** @var array<string, PromiseRulesResult> operation => scripted answer */
	public array $answers = [];

	/** @var list<array{0: string, 1: array<int, mixed>}> */
	public array $calls = [];

	public function can_access(): bool {
		return $this->access;
	}

	public function supports( string $operation ): bool {
		return in_array( $operation, $this->supported, true );
	}

	public function customer_dates_on(): bool {
		return $this->dates_on;
	}

	public function list_versions(): PromiseRulesResult {
		$this->calls[] = [ self::LIST, [] ];

		return $this->answers[ self::LIST ] ?? PromiseRulesResult::accepted( $this->versions );
	}

	public function load( string $version_key ): PromiseRulesResult {
		$this->calls[] = [ self::LOAD, [ $version_key ] ];
		if ( isset( $this->answers[ self::LOAD ] ) ) {
			return $this->answers[ self::LOAD ];
		}

		return isset( $this->snapshots[ $version_key ] ) ? PromiseRulesResult::accepted( $this->snapshots[ $version_key ] ) : PromiseRulesResult::refused();
	}

	public function save_draft( PromiseRuleDraft $rule, string $expected_revision, string $change_note ): PromiseRulesResult {
		$this->calls[] = [ self::SAVE, [ $rule, $expected_revision, $change_note ] ];

		return $this->answers[ self::SAVE ] ?? PromiseRulesResult::accepted( self::summary( 'v-new', 3, PromiseRuleVersionSummary::DRAFT, $rule->name, $rule->scope, $rule->effective_from ) );
	}

	public function publish( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		$this->calls[] = [ self::PUBLISH, [ $version_key, $expected_revision, $reason ] ];

		return $this->answers[ self::PUBLISH ] ?? PromiseRulesResult::unconfirmed();
	}

	public function retire( string $version_key, string $expected_revision, string $reason ): PromiseRulesResult {
		$this->calls[] = [ self::RETIRE, [ $version_key, $expected_revision, $reason ] ];

		return $this->answers[ self::RETIRE ] ?? PromiseRulesResult::unconfirmed();
	}

	public function preview( PromiseRuleDraft $rule, PromiseRulePreviewQuery $query ): PromiseRulesResult {
		$this->calls[] = [ self::PREVIEW, [ $rule, $query ] ];

		return $this->answers[ self::PREVIEW ] ?? PromiseRulesResult::unconfirmed();
	}

	public function setup(): PromiseRulesResult {
		$this->calls[] = [ self::SETUP, [] ];

		return $this->answers[ self::SETUP ] ?? PromiseRulesResult::accepted( $this->stored_setup ?? new PromiseRulesSetup( [], 'setup-0', false, false ) );
	}

	public function save_setup( array $chosen, array $offered, string $expected_revision ): PromiseRulesResult {
		$this->calls[] = [ 'save_setup', [ $chosen, $offered, $expected_revision ] ];

		return $this->answers['save_setup'] ?? PromiseRulesResult::accepted( new PromiseRulesSetup( $chosen, 'setup-1', true, false ) );
	}

	/** @return list<string> */
	public function operations_called(): array {
		return array_map( static fn ( array $call ): string => $call[0], $this->calls );
	}

	public static function summary( string $key, int $version, string $state, string $name = 'Test rule', ?PromiseRuleScope $scope = null, string $from = '2026-12-01 09:00', ?string $until = null, int $author = 7, ?\DateTimeImmutable $changed = null, string $note = '' ): PromiseRuleVersionSummary {
		return new PromiseRuleVersionSummary( $key, $version, $state, $name, $scope ?? PromiseRuleScope::site(), $from, $until, $author, $changed, 'rev-' . $key, $note );
	}
}
