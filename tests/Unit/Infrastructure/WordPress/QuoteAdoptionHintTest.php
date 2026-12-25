<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Infrastructure\WordPress;

require_once __DIR__ . '/../../../Support/DeliveryQuote/QuoteActivationFixtures.php';

use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\DeliveryQuote\QuotePlacementActivation;
use CetechDeliveryEngine\Application\Operation\OperationReadiness;
use CetechDeliveryEngine\Domain\Operation\OperationSession;
use CetechDeliveryEngine\Infrastructure\WordPress\QuoteAdoptionHint;
use CetechDeliveryEngine\Tests\Support\DeliveryQuote\QuoteActivationFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QuoteAdoptionHintTest extends TestCase {

	private mixed $wpdb = null;

	protected function setUp(): void {
		$this->wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	/** @return iterable<string, array{0: string|null, 1: string, 2: bool}> */
	public static function rows(): iterable {
		yield 'never adopted' => [ null, '', false ];
		yield 'switched off' => [ '{"enabled":false,"format":1,"revision":2}', '', false ];
		yield 'switched on' => [ '{"enabled":true,"format":1,"revision":1}', '', true ];
		yield 'unreadable is left to the full check' => [ '{"enabled"', '', true ];
		yield 'unknown shape is left to the full check' => [ '{"format":999}', '', true ];
		yield 'a failed read is left to the full check' => [ null, 'Lost connection', true ];
	}

	#[DataProvider( 'rows' )]
	public function test_only_a_certain_no_is_answered_here( ?string $value, string $error, bool $expected ): void {
		$db   = $this->database( null === $value ? [] : [ [ 'option_name' => QuotePlacementActivation::OPTION, 'option_value' => $value ] ], $error );
		$hint = new QuoteAdoptionHint( [ QuotePlacementActivation::OPTION, PromiseQuotePlacementActivation::OPTION ] );

		self::assertSame( $expected, $hint->may_be_active( QuotePlacementActivation::OPTION ) );
		self::assertSame( '' !== $error, $hint->may_be_active( PromiseQuotePlacementActivation::OPTION ) );
		self::assertSame( 1, $db->reads, 'Both rows are read once.' );
	}

	public function test_no_database_and_a_foreign_option_are_left_to_the_full_check(): void {
		$GLOBALS['wpdb'] = null;
		self::assertTrue( ( new QuoteAdoptionHint( [ 'a' ] ) )->may_be_active( 'a' ) );
		$this->database( [], '' );
		self::assertTrue( ( new QuoteAdoptionHint( [ 'a' ] ) )->may_be_active( 'b' ) );
	}

	public function test_a_shop_that_never_adopted_quotes_opens_no_connection_until_it_changes_that(): void {
		$factory    = new QuoteActivationFactory();
		$activation = $this->activation( $factory, false );

		self::assertFalse( $activation->active() );
		self::assertFalse( $activation->requested() );
		self::assertSame( 0, $factory->opens );

		// The answer was read before the change, so it must not outlive it.
		self::assertTrue( $activation->change( true, 0 ) );
		self::assertTrue( $activation->active() );
		self::assertTrue( $activation->requested() );
	}

	public function test_a_possible_yes_still_takes_the_full_check(): void {
		$factory    = new QuoteActivationFactory();
		$activation = $this->activation( $factory, true );

		self::assertFalse( $activation->active() );
		self::assertSame( 1, $factory->opens );
	}

	private function activation( QuoteActivationFactory $factory, bool $hint ): QuotePlacementActivation {
		$readiness = new class() implements OperationReadiness {
			public function assert_ready( OperationSession $session ): void {
			}
		};

		return new QuotePlacementActivation( $factory, static fn(): bool => true, $readiness, static fn(): bool => $hint );
	}

	/** @param list<array{option_name: string, option_value: string}> $rows */
	private function database( array $rows, string $error ): object {
		return $GLOBALS['wpdb'] = new class( $rows, $error ) {
			public string $options = 'wp_options';
			public int $reads      = 0;

			public function __construct( private array $rows, public string $last_error ) {
			}

			public function prepare( string $sql, mixed ...$args ): string {
				return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
			}

			public function get_results( string $sql, string $output ): array {
				unset( $sql, $output );
				++$this->reads;

				return $this->rows;
			}
		};
	}
}
