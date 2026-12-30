<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\PromiseRules;

use CetechDeliveryEngine\Application\PromiseRules\{DateRulesClockCheck, PromiseRuleKeys, PromiseRuleSource};
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Domain\ServicePromise\Persistence\{PromiseEffectiveAssignment, PromiseSiteBinding};
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\DateRulesClockNotice;
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\TestCase;

/** Staff are told when published rules give customers no dates because the time zone data changed. */
final class DateRulesClockCheckTest extends TestCase {

	private const GLOBAL_KEYS = [ 'cetech_de_test_caps', 'pagenow' ];
	private array $saved = [];

	protected function setUp(): void {
		foreach ( self::GLOBAL_KEYS as $key ) { $this->saved[ $key ] = $GLOBALS[ $key ] ?? null; }
		AdminPageAccess::bind( null );
	}

	protected function tearDown(): void {
		unset( $_GET['page'] );
		foreach ( $this->saved as $key => $value ) { if ( null === $value ) { unset( $GLOBALS[ $key ] ); } else { $GLOBALS[ $key ] = $value; } }
	}

	private function notice( PromiseRuleSource $source, string $page, bool $may_repair = true, string $pagenow = 'admin.php' ): string {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => $may_repair, 'manage_options' => false ]; $GLOBALS['pagenow'] = $pagenow; $_GET['page'] = $page;
		ob_start(); ( new DateRulesClockNotice( new DateRulesClockCheck( $source, static fn(): array => [ R::OFFER ], static fn(): string => 'another' ) ) )->render();

		return (string) ob_get_clean();
	}

	/** @param array<string, PromiseEffectiveAssignment> $by_scope */
	private function source( array $by_scope, bool $configured = true, bool $broken = false ): PromiseRuleSource {
		return new class( $by_scope, $configured, $broken ) implements PromiseRuleSource {
			public function __construct( private array $by_scope, private bool $configured, private bool $broken ) {}
			public function configuration(): ?array { return $this->configured ? [ 'binding' => R::binding(), 'registry' => R::registry() ] : null; }
			public function capture_all( PromiseSiteBinding $binding, array $keys, RuleTime $at ): array {
				if ( $this->broken ) { throw new \RuntimeException( 'PRIVATE' ); }
				return array_map( fn( array $key ): PromiseEffectiveAssignment => $this->by_scope[ PromiseRuleKeys::site_wide() === $key ? 'site-wide' : 'offer' ] ?? R::state( $key, 'absent' ), $keys );
			}
		};
	}

	private function rules(): array {
		return [ 'offer' => R::assigned( R::offer_key(), R::policy( R::offer_key(), 1, 1 ) ), 'site-wide' => R::assigned( PromiseRuleKeys::site_wide(), R::policy( PromiseRuleKeys::site_wide(), 2, 4 ) ) ];
	}

	private function outdated( PromiseRuleSource $source, string $installed, array $in_use = [ R::OFFER ] ): int {
		return ( new DateRulesClockCheck( $source, static fn(): array => $in_use, static fn(): string => $installed ) )->outdated( new \DateTimeImmutable( '2026-11-30 10:00:00 UTC' ) );
	}

	public function test_rules_made_with_this_websites_data_need_nothing(): void {
		self::assertSame( 0, $this->outdated( $this->source( $this->rules() ), timezone_version_get() ) );
		self::assertSame( 0, $this->outdated( $this->source( [] ), 'another' ), 'No published rule.' );
		self::assertSame( 0, $this->outdated( $this->source( $this->rules(), false ), 'another' ), 'Dates were never set up.' );
	}

	public function test_every_rule_in_use_made_with_other_data_is_counted_once(): void {
		self::assertSame( 2, $this->outdated( $this->source( $this->rules() ), 'another' ) );
		self::assertSame( 1, $this->outdated( $this->source( $this->rules() ), 'another', [] ), 'A rule of an option that is switched off is not needed.' );
	}

	public function test_who_can_repair_it_sees_it_on_the_dashboard_and_our_pages_only(): void {
		$source = $this->source( $this->rules() );
		foreach ( [ [ '', 'index.php' ], [ 'cetech-de-promises', 'admin.php' ], [ 'cetech-delivery-engine-needs-attention', 'admin.php' ] ] as [ $page, $pagenow ] ) {
			$html = $this->notice( $source, $page, true, $pagenow );
			self::assertStringContainsString( 'Delivery dates are missing in your shop.', $html ); self::assertStringContainsString( '2 published date rules', $html ); self::assertStringContainsString( 'page=cetech-de-promises', $html );
		}
		self::assertSame( '', $this->notice( $source, '', true, 'plugins.php' ) );
		self::assertSame( '', $this->notice( $source, 'cetech-de-promises', false ) );
	}

	public function test_an_unreadable_store_adds_no_message_and_no_private_text(): void {
		self::assertSame( '', $this->notice( $this->source( [], true, true ), 'cetech-de-promises' ) );
	}
}
