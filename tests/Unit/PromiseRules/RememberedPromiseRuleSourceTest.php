<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRuleSource};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Integrations\PromiseRules\RememberedPromiseRuleSource;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\TestCase;

/** Date rules remembered between requests: faster, and never an old rule. */
final class RememberedPromiseRuleSourceTest extends TestCase {

	/** What the options table would hold. */
	private mixed $kept = false;
	/** @var list<array>|null|\Throwable */
	private mixed $rows = [ [ 'version', 1, 3, 'published' ], [ 'assignment', 1, 2, 'assigned' ] ];
	private int $writes = 0;

	private function rules( int $days = 2 ): PromiseRuleSource {
		return new class( $days ) implements PromiseRuleSource {
			/** @var list<int> How many rules each full read asked for. */
			public array $reads = [];
			public ?\Throwable $fails = null;
			public function __construct( public int $days ) {}
			public function configuration(): ?array { return [ 'binding' => R::binding(), 'registry' => R::registry() ]; }
			public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
				$this->reads[] = count( $keys );
				if ( null !== $this->fails ) { throw $this->fails; }
				return array_map( fn( array $key ): PromiseEffectiveAssignment => PromiseRuleKeys::site_wide() === $key ? R::assigned( $key, R::policy( $key, $this->days, $this->days ), at: $at->sql() ) : R::state( $key, 'absent', $at->sql() ), $keys );
			}
		};
	}

	/** A new object each time, as in a new request. */
	private function ask( PromiseRuleSource $rules, ?array $keys = null, string $at = R::MONDAY_MORNING ): array {
		$source = new RememberedPromiseRuleSource(
			$rules,
			function (): ?array { if ( $this->rows instanceof \Throwable ) { throw $this->rows; } return $this->rows; },
			fn(): mixed => $this->kept,
			function ( array $kept ): void { ++$this->writes; $this->kept = unserialize( serialize( $kept ), [ 'allowed_classes' => false ] ); }
		);
		return $source->capture_all( R::binding(), $keys ?? [ R::offer_key(), PromiseRuleKeys::site_wide() ], RuleTime::parse( $at ) );
	}

	public function test_the_next_request_gets_the_same_rules_without_a_full_read(): void {
		$rules = $this->rules(); $first = $this->ask( $rules ); $second = $this->ask( $rules, at: R::MONDAY_AFTER_CUTOFF );
		self::assertSame( [ 2 ], $rules->reads ); self::assertSame( 1, $this->writes );
		self::assertSame( [ 'absent', 'assigned' ], [ $second[0]->state(), $second[1]->state() ] );
		self::assertSame( $first[1]->policy()->to_private_json(), $second[1]->policy()->to_private_json() );
		self::assertSame( $first[1]->calendars()[0]->to_private_json(), $second[1]->calendars()[0]->to_private_json() );
		self::assertSame( $first[1]->version_uuid(), $second[1]->version_uuid() );
		self::assertSame( $first[1]->assignment()->row(), $second[1]->assignment()->row() );
		self::assertSame( R::MONDAY_AFTER_CUTOFF, $second[1]->captured_at()->sql(), 'The moment is the asked one, not the remembered one.' );
	}

	public function test_any_change_to_a_rule_is_seen_by_the_very_next_request(): void {
		$rules = $this->rules( 2 ); $this->ask( $rules );
		$rules->days = 5; $this->rows[0] = [ 'version', 1, 4, 'retired' ];
		self::assertSame( R::policy( PromiseRuleKeys::site_wide(), 5, 5 )->to_private_json(), $this->ask( $rules )[1]->policy()->to_private_json() );
		self::assertSame( [ 2, 2 ], $rules->reads );
	}

	public function test_a_rule_missing_from_memory_is_read_alone_and_kept_beside_the_others(): void {
		$rules = $this->rules(); $this->ask( $rules, [ PromiseRuleKeys::site_wide() ] );
		$both = $this->ask( $rules );
		self::assertSame( [ 'absent', 'assigned' ], [ $both[0]->state(), $both[1]->state() ], 'In the order of the question.' );
		$this->ask( $rules );
		self::assertSame( [ 1, 1 ], $rules->reads );
	}

	public function test_no_answer_from_the_database_means_a_full_read_and_nothing_kept(): void {
		foreach ( [ null, new \RuntimeException( 'Lost connection' ), array_fill( 0, 2001, [ 'version' ] ) ] as $rows ) {
			$this->rows = $rows; $rules = $this->rules(); $this->ask( $rules ); $this->ask( $rules );
			self::assertSame( [ 2, 2 ], $rules->reads );
		}
		self::assertSame( 0, $this->writes );
	}

	public function test_a_failed_read_is_passed_on_and_not_kept(): void {
		$rules = $this->rules(); $rules->fails = new \RuntimeException( 'unreadable' );
		try { $this->ask( $rules ); self::fail( 'The failure was hidden.' ); } catch ( \RuntimeException $error ) { self::assertSame( 'unreadable', $error->getMessage() ); }
		self::assertSame( 0, $this->writes );
	}

	public function test_damaged_memory_is_read_again(): void {
		$rules = $this->rules(); $this->ask( $rules ); $good = $this->kept; $name = array_key_last( $good['rules'] );
		$worse = $good; $worse['rules'][ $name ]['policy'] = str_replace( '"min":2', '"min":1', $worse['rules'][ $name ]['policy'] );
		$cut = $good; $cut['rules'][ $name ]['calendars'] = [ '{' ];
		$old = $good; $old['format'] = 0;
		foreach ( [ 'text', [], $worse, $cut, $old ] as $damaged ) {
			$this->kept = $damaged; $reads = count( $rules->reads );
			self::assertSame( R::policy( PromiseRuleKeys::site_wide(), 2, 2 )->to_private_json(), $this->ask( $rules )[1]->policy()->to_private_json() );
			self::assertCount( $reads + 1, $rules->reads );
		}
	}
}
