<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\CompanyDays;

use CetechDeliveryEngine\Application\CompanyDays\{CompanyDaysConnection, CompanyDaysReader, CompanyDaysStore, ShopDeliveryDays};
use CetechDeliveryEngine\Application\Holiday\HolidayStore;
use CetechDeliveryEngine\Application\PromiseRules\{PromiseRuleKeys, PromiseRuleWindowCalculator};
use CetechDeliveryEngine\Domain\CompanyDays\CompanyDays;
use CetechDeliveryEngine\Domain\Holiday\Holiday;
use CetechDeliveryEngine\Domain\RuleLifecycle\RuleTime;
use CetechDeliveryEngine\Integrations\PromiseRules\GuidedPromiseRuleMapper;
use CetechDeliveryEngine\Integrations\ServicePromise\NativePromiseRuntimeCapture;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\{PromiseRuleClosure, PromiseRuleDraft, PromiseRuleLeadTime, PromiseRuleScope};
use CetechDeliveryEngine\Tests\Support\PromiseRules\PromiseRulesFixtures as R;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A shop that follows the closed and open days of its company in ERPNext. */
final class CompanyDaysTest extends TestCase {

	private const NOW = 1798300000; // 2026-12-26 15:46:40 UTC.

	/** @var list<array{string, string}> */
	private array $asked = [];

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/Support/delivery-status-wordpress-stubs.php';
		$GLOBALS['cetech_de_test_options'] = [];
	}

	/** @param array<string, mixed> $entry */
	private static function answer( array $entry, array $document = [] ): array {
		return [ 'message' => $document + [ 'version' => 1, 'company' => 'Example Ltd', 'as_of' => '2026-12-26T15:00:00Z', 'shop' => 'example-shop', 'channels' => [ '*' => [ 'closed' => [ [ 'date' => '2027-03-03', 'name' => 'Not for this shop' ] ] ], 'example-shop' => $entry ] ] ];
	}

	/** @param array{code: int, body: string}|array<string, mixed> $answer */
	private function reader( array $answer ): CompanyDaysReader {
		return new CompanyDaysReader(
			new CompanyDaysConnection(),
			new CompanyDaysStore(),
			function ( string $url, string $authorization ) use ( $answer ): array {
				$this->asked[] = [ $url, $authorization ];

				return isset( $answer['code'] ) ? $answer : [ 'code' => 200, 'body' => (string) json_encode( $answer ) ];
			},
			static fn (): int => self::NOW
		);
	}

	private static function connect(): void {
		self::assertTrue( ( new CompanyDaysConnection() )->save( 'https://ERP.example.com/', 'abcdef123456', 'secret654321' ) );
	}

	public function test_the_shops_own_entry_is_read_whole_and_never_joined_with_the_general_one(): void {
		$days = CompanyDays::from_answer( self::answer( [ 'timezone' => 'Africa/Accra', 'closed' => [ [ 'date' => '2027-01-07', 'name' => 'Constitution Day' ], [ 'date' => '2027-01-01', 'name' => "New\nYear" ] ], 'same_day' => [ 'order_by' => '15:00' ] ] ) );
		self::assertSame( [ '2027-01-01' => 'New Year', '2027-01-07' => 'Constitution Day' ], $days?->closed );
		self::assertNull( $days->open, 'A missing list says nothing.' );
		self::assertNull( $days->delivers( '2027-03-03' ) );
		self::assertSame( 'Africa/Accra', $days->timezone );
		self::assertEquals( $days, CompanyDays::from_saved( $days->to_array() ) );
	}

	public function test_a_value_that_cannot_be_read_is_passed_over(): void {
		$days = CompanyDays::from_answer( self::answer( [ 'closed' => [ '2027-01-01', [ 'date' => '2027-02-30' ], 7, [ 'date' => '2027-01-07', 'name' => [] ] ], 'open' => 'none' ] ) );
		self::assertSame( [ '2027-01-01' => '', '2027-01-07' => '' ], $days?->closed );
		self::assertNull( $days->open );
	}

	/** @return iterable<string, array{mixed}> */
	public static function other_answers(): iterable {
		yield 'nothing' => [ null ];
		yield 'a page' => [ 'text' ];
		yield 'an error' => [ [ 'exc_type' => 'PermissionError' ] ];
		yield 'another version' => [ self::answer( [ 'closed' => [] ], [ 'version' => 2 ] ) ];
		yield 'no entry for the shop' => [ self::answer( [ 'closed' => [] ], [ 'shop' => 'other' ] ) ];
		yield 'no time' => [ self::answer( [ 'closed' => [] ], [ 'as_of' => 'yesterday' ] ) ];
	}

	#[DataProvider( 'other_answers' )]
	public function test_anything_else_is_not_a_document( mixed $answer ): void {
		self::assertNull( CompanyDays::from_answer( $answer ) );
	}

	public function test_the_key_is_encrypted_and_belongs_to_this_site_and_address(): void {
		$connection = new CompanyDaysConnection();
		self::assertFalse( $connection->exists() );
		self::connect();
		self::assertStringNotContainsString( 'secret654321', serialize( get_option( CompanyDaysConnection::OPTION ) ) );
		self::assertSame( [ 'url' => 'https://erp.example.com/api/method/cetech_commerce_bridge.company_settings.for_shops.read', 'authorization' => 'token abcdef123456:secret654321' ], $connection->request() );
		self::assertTrue( $connection->save( 'https://erp.example.com', '', '' ), 'Empty keys keep the saved ones.' );
		foreach ( [ [ 'https://other.example.com', '', '' ], [ 'https://erp.example.com/app', 'abcdef123456', 'secret654321' ], [ 'https://erp.example.com', "abc\r\nX: 1", 'secret654321' ], [ 'https://erp.example.com', 'abcdef123456', '' ], [ 'ftp://erp.example.com', 'abcdef123456', 'secret654321' ], [ '', '', '' ] ] as $wrong ) {
			self::assertFalse( $connection->save( ...$wrong ) );
		}
		self::assertSame( 'https://erp.example.com', $connection->address() );

		update_option( CompanyDaysConnection::OPTION, [ 'site' => 'copy' ] + get_option( CompanyDaysConnection::OPTION ) );
		self::assertNull( $connection->request() );
		self::assertSame( CompanyDaysReader::KEY_LOST, $this->reader( [] )->read() );
		self::assertSame( [], $this->asked, 'A copy of the shop does not ask with its key.' );
	}

	public function test_a_reading_that_fails_keeps_the_last_good_days(): void {
		self::assertSame( CompanyDaysReader::NOT_CONNECTED, $this->reader( [] )->read() );
		self::connect();
		$store = new CompanyDaysStore();
		self::assertSame( CompanyDaysReader::OK, $this->reader( self::answer( [ 'closed' => [ '2027-01-01' ], 'open' => [ '2027-01-03' ] ] ) )->read() );
		$good = $store->days();
		foreach ( [ 0 => 'unreachable', 401 => 'key_refused', 403 => 'not_allowed', 404 => 'not_found', 500 => 'unreachable', 301 => 'unreachable' ] as $code => $result ) {
			self::assertSame( $result, $this->reader( [ 'code' => $code, 'body' => '' ] )->read() );
			self::assertSame( $result, $store->result() );
			self::assertEquals( $good, $store->days() );
			self::assertSame( self::NOW, $store->read_at() );
		}
		self::assertSame( CompanyDaysReader::UNREADABLE, $this->reader( [ 'code' => 200, 'body' => '<html>' ] )->read() );
		self::assertSame( CompanyDaysReader::UNREADABLE, $this->reader( self::answer( [ 'closed' => [] ], [ 'as_of' => '2027-06-01T00:00:00Z' ] ) )->read(), 'One from the future would block every later one.' );
		self::assertEquals( $good, $store->days() );
	}

	public function test_older_documents_are_passed_over_and_missing_lists_change_nothing(): void {
		self::connect();
		$store = new CompanyDaysStore();
		$this->reader( self::answer( [ 'closed' => [ '2027-01-01' ], 'open' => [ '2027-01-03' ] ] ) )->read();
		$this->reader( self::answer( [ 'closed' => [] ], [ 'as_of' => '2026-12-26T14:00:00Z' ] ) )->read();
		self::assertFalse( $store->days()?->delivers( '2027-01-01' ) );
		$this->reader( self::answer( [ 'closed' => [] ], [ 'as_of' => '2026-12-26T15:30:00Z' ] ) )->read();
		self::assertNull( $store->days()?->delivers( '2027-01-01' ), 'An empty list means no closed days.' );
		self::assertTrue( $store->days()?->delivers( '2027-01-03' ) );

		$store->accept_any_age();
		$this->reader( self::answer( [ 'closed' => [ '2027-01-09' ] ], [ 'as_of' => '2026-12-01T00:00:00Z' ] ) )->read();
		self::assertFalse( $store->days()?->delivers( '2027-01-09' ), 'Another company can have an older document.' );
	}

	public function test_the_company_is_final_and_the_shop_decides_the_rest(): void {
		$holidays = new HolidayStore();
		$holidays->replace( [ new Holiday( '2027-01-01', 'Closed by both', true, false, [ 7 => true ] ), new Holiday( '2027-01-02', 'Opened by the company', false ), new Holiday( '2027-01-05', 'Only the shop', false, false, [ 7 => true ] ) ], 0 );
		$company = new CompanyDays( '2026-12-26T15:00:00Z', [ '2027-01-01' => '', '2027-01-04' => '' ], [ '2027-01-02' => '' ] );
		$days    = new ShopDeliveryDays( $holidays, static fn (): CompanyDays => $company );
		self::assertSame( [ '2027-01-01', '2027-01-04', '2027-01-05' ], $days->closed() );
		self::assertSame( [ '2027-01-01', '2027-01-04' ], $days->closed( 7 ), 'An area can’t open a day that the company closed.' );
		self::assertSame( [ '2027-01-02' ], $days->open() );

		foreach ( [ new ShopDeliveryDays( $holidays ), new ShopDeliveryDays( $holidays, static fn (): ?CompanyDays => null ) ] as $alone ) {
			self::assertSame( [ '2027-01-02', '2027-01-05' ], $alone->closed(), 'Without a company, or before the first reading, the shop’s list decides alone.' );
			self::assertSame( [], $alone->open() );
		}
	}

	/** @return iterable<string, array{string, string, list<string>, list<string>, 3?: list<PromiseRuleClosure>, 4?: int}> */
	public static function promised(): iterable {
		yield 'Saturday order, Sunday is no delivery day' => [ '2026-12-12 09:00', '2026-12-14', [], [] ];
		yield 'Saturday order, the company delivers on Sunday' => [ '2026-12-12 09:00', '2026-12-13', [], [ '2026-12-13' ] ];
		yield 'a day the rule closes, opened by the company' => [ '2026-12-14 09:00', '2026-12-15', [], [ '2026-12-15' ], [ new PromiseRuleClosure( '2026-12-15', '2026-12-16', '' ) ] ];
		yield 'the rest of the closure stays' => [ '2026-12-15 09:00', '2026-12-17', [], [ '2026-12-15' ], [ new PromiseRuleClosure( '2026-12-15', '2026-12-16', '' ) ] ];
		yield 'closed Monday, open Sunday' => [ '2026-12-13 18:00', '2026-12-15', [ '2026-12-14' ], [ '2026-12-13' ] ];
		yield 'same day on an open Sunday' => [ '2026-12-13 10:00', '2026-12-13', [], [ '2026-12-13' ], [], 0 ];
		yield 'an open day that has passed' => [ '2026-12-14 09:00', '2026-12-15', [], [ '2026-12-13' ] ];
		yield 'a normal day that is also open' => [ '2026-12-14 17:00', '2026-12-16', [], [ '2026-12-15', '2026-12-14' ] ];
	}

	/**
	 * @param list<string>             $closed
	 * @param list<string>             $open
	 * @param list<PromiseRuleClosure> $closures
	 */
	#[DataProvider( 'promised' )]
	public function test_promised_dates_follow_open_and_closed_days( string $at, string $expected, array $closed, array $open, array $closures = [], int $days = 1 ): void {
		$week   = [ 'mon', 'tue', 'wed', 'thu', 'fri', 'sat' ];
		$draft  = new PromiseRuleDraft( 'Next day', PromiseRuleScope::site(), $week, array_fill_keys( $week, '17:00' ), $closures, PromiseRuleDraft::UNIT_DELIVERY_DAYS, new PromiseRuleLeadTime( null, null, $days, $days ), [], '2026-11-01 00:00', null, 'Africa/Accra' );
		$engine = GuidedPromiseRuleMapper::to_engine( $draft, R::SITE_KEY, PromiseRuleKeys::site_wide(), 1 );
		$window = ( new PromiseRuleWindowCalculator( static fn (): array => $closed, static fn (): array => $open ) )->window( R::binding(), $engine['policy'], $engine['calendars'], RuleTime::parse( $at . ':00.000000' ), ( new NativePromiseRuntimeCapture() )->capture(), new \DateTimeZone( 'Africa/Accra' ) );
		self::assertSame( [ 'from' => $expected, 'to' => $expected ], $window );
	}
}
