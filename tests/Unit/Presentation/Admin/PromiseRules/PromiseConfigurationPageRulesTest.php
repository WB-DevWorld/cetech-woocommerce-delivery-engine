<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin\PromiseRules;

use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateRangeFormatter;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Bootstrap\ServiceContainer;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Integrations\ServicePromise\Configuration\NativePromiseConfigurationAuthority;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\PromiseConfigurationPage;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\NativePromiseRulesGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRuleForm;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulePreviewQuery;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesAssets;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesCatalog;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesResult;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreen;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenFactory;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\PromiseRulesScreenGateway;
use CetechDeliveryEngine\Presentation\Admin\PromiseRules\RepositoryPromiseRulesCatalog;
use CetechDeliveryEngine\Tests\Support\PromiseRules\FakePromiseRulesGateway;
use CetechDeliveryEngine\Tests\Support\PromiseRules\InMemoryPromiseRulesCatalog;
use CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 5 ) . '/tests/stubs/wordpress-frontend-stubs.php';
require_once dirname( __DIR__, 5 ) . '/tests/stubs/woocommerce-product-stub.php';

/**
 * The guided screen sits on the existing Delivery promises page without changing the technical
 * editor, its actions or its nonces, and with `enable_promised_dates` off it only states that
 * customer dates are off.
 */
final class PromiseConfigurationPageRulesTest extends TestCase {

	use RestoresWordPressFixtureGlobals;

	private const ADVANCED_VERBS = [ 'create', 'inspect', 'preview', 'assignment_inspect', 'assignment' ];

	private mixed $previous_blog;
	private ?string $method = null;

	protected function setUp(): void {
		$this->remember_fixture_globals();
		$this->previous_blog                = $GLOBALS['blog_id'] ?? null;
		$this->method                       = $_SERVER['REQUEST_METHOD'] ?? null;
		$GLOBALS['blog_id']                 = 1;
		$GLOBALS['cetech_de_test_is_admin'] = true;
		$GLOBALS['cetech_de_test_user_id']  = 7;
		$GLOBALS['cetech_de_test_caps']     = [ 'manage_delivery_settings' => true, 'manage_site_wide_defaults' => true, 'manage_product_delivery_rules' => true ];
		$_POST                              = [];
		AdminPageAccess::bind( null );
	}

	protected function tearDown(): void {
		AdminPageAccess::bind( null );
		if ( null === $this->method ) {
			unset( $_SERVER['REQUEST_METHOD'] );
		} else {
			$_SERVER['REQUEST_METHOD'] = $this->method;
		}
		$this->restore_fixture_globals();
		if ( null === $this->previous_blog ) {
			unset( $GLOBALS['blog_id'] );
		} else {
			$GLOBALS['blog_id'] = $this->previous_blog;
		}
	}

	private function service(): PromiseConfigurationService {
		$factory = $this->createMock( OperationConnectionFactory::class );

		return new PromiseConfigurationService( $factory, new NativePromiseConfigurationAuthority(), new PromiseQuotePlacementActivation( $factory, static fn (): bool => false ) );
	}

	private function actions(): AdminActionHandler {
		return new AdminActionHandler( new AdminNoticeService() );
	}

	private function screen( PromiseRulesScreenGateway $gateway ): PromiseRulesScreen {
		$clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable( '2026-11-28 12:00:00', new \DateTimeZone( 'UTC' ) );

		return new PromiseRulesScreen( $gateway, new InMemoryPromiseRulesCatalog(), $this->actions(), new \DateTimeZone( 'UTC' ), new PromiseDateRangeFormatter( $clock ), $clock );
	}

	private function render( PromiseConfigurationPage $page ): string {
		ob_start();
		$page->render();

		return (string) ob_get_clean();
	}

	public function test_switch_off_keeps_the_technical_editor_exactly_and_states_customer_dates_off(): void {
		$service = $this->service();
		$page    = new PromiseConfigurationPage( $service, $this->actions(), null, $this->screen( new NativePromiseRulesGateway( $service, static fn (): bool => false ) ) );
		$html    = $this->render( $page );

		self::assertStringContainsString( '<strong>Customer dates off</strong>', $html );
		self::assertStringContainsString( 'Not available yet:', $html );
		foreach ( self::ADVANCED_VERBS as $verb ) {
			self::assertSame( 1, substr_count( $html, 'name="cetech_de_action" value="cetech_de_promise_' . $verb . '"' ), 'One ' . $verb . ' form, as the HTTP qualification expects.' );
			self::assertSame( 1, substr_count( $html, 'value="test-nonce-cetech_de_promise_' . $verb . '"' ) );
		}
		preg_match_all( '/name="cetech_de_action" value="([^"]+)"/', $html, $actions );
		$guided = array_values( array_filter( $actions[1], static fn ( string $action ): bool => ! in_array( substr( $action, strlen( PromiseConfigurationPage::ACTION_PREFIX ) ), PromiseConfigurationPage::VERBS, true ) ) );
		self::assertSame( [ PromiseRulesScreen::ACTION ], array_values( array_unique( $guided ) ), 'Guided forms use only their own action.' );
		self::assertFalse( in_array( 'rules', PromiseConfigurationPage::VERBS, true ) );
		self::assertLessThan( strpos( $html, 'id="cetech-de-promise-technical"' ), strpos( $html, 'id="cetech-de-promise-rules"' ), 'The guided screen comes first.' );
		self::assertStringContainsString( '<details class="cetech-de-advanced cetech-de-promise-technical" id="cetech-de-promise-technical"><summary>', $html, 'The technical editor starts closed.' );
	}

	public function test_a_guided_post_goes_to_the_screen_and_never_to_the_technical_handler(): void {
		$gateway = new FakePromiseRulesGateway();
		$page    = new PromiseConfigurationPage( $this->service(), $this->actions(), null, $this->screen( $gateway ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST   = PromiseRuleFormTest::valid_post() + [ 'cetech_de_action' => PromiseRulesScreen::ACTION, 'cetech_de_nonce' => 'test-nonce-' . PromiseRulesScreen::ACTION, 'rules_step' => 'save' ];
		$page->handle_actions();
		self::assertSame( [ PromiseRulesScreenGateway::SAVE ], $gateway->operations_called() );
		$html = $this->render( $page );
		self::assertStringContainsString( 'Draft saved as version 3.', $html );
		self::assertStringNotContainsString( 'id="cetech-de-promise-technical" open', $html, 'The technical editor reported nothing.' );
	}

	public function test_a_technical_post_still_runs_the_technical_handler_and_opens_its_section(): void {
		$gateway = new FakePromiseRulesGateway();
		$page    = new PromiseConfigurationPage( $this->service(), $this->actions(), null, $this->screen( $gateway ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST   = [ 'cetech_de_action' => 'cetech_de_promise_inspect', 'cetech_de_nonce' => 'test-nonce-cetech_de_promise_inspect', 'site_key' => 'site-1', 'kind' => 'policy', 'logical_id' => 'policy-1', 'domain_version' => '1', 'scope_kind' => 'global', 'scope_id' => '0' ];
		$page->handle_actions();
		self::assertSame( [], $gateway->calls );
		$html = $this->render( $page );
		self::assertStringContainsString( 'id="cetech-de-promise-technical" open', $html );
		self::assertStringContainsString( 'The request could not be confirmed.', $html );
	}

	public function test_staff_without_whole_store_permission_keep_only_the_technical_editor(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_product_delivery_rules' => true ];
		$service                        = $this->service();
		$page                           = new PromiseConfigurationPage( $service, $this->actions(), null, $this->screen( new NativePromiseRulesGateway( $service, static fn (): bool => false ) ) );
		$html                           = $this->render( $page );
		self::assertStringNotContainsString( 'id="cetech-de-promise-rules"', $html );
		self::assertStringNotContainsString( PromiseRulesScreen::ACTION, $html );
		self::assertStringContainsString( 'value="cetech_de_promise_create"', $html );
	}

	public function test_native_gateway_does_setup_only_and_refuses_without_permission(): void {
		$dates   = true;
		$gateway = new NativePromiseRulesGateway( $this->service(), static function () use ( &$dates ): bool {
			return $dates;
		} );
		self::assertTrue( $gateway->can_access() );
		self::assertTrue( $gateway->customer_dates_on() );
		$dates = false;
		self::assertFalse( $gateway->customer_dates_on() );
		self::assertTrue( $gateway->supports( PromiseRulesScreenGateway::SETUP ), 'Choosing where rules apply works through configure_adoption() today.' );
		foreach ( [ ...array_diff( PromiseRulesScreenGateway::OPERATIONS, [ PromiseRulesScreenGateway::SETUP ] ), PromiseRulesScreenGateway::LEAD_TIME_VARIANTS ] as $operation ) {
			self::assertFalse( $gateway->supports( $operation ), $operation );
			self::assertArrayHasKey( $operation, NativePromiseRulesGateway::MISSING );
		}
		$rule  = PromiseRuleForm::from_post( PromiseRuleFormTest::valid_post(), 'UTC' )->validate( new InMemoryPromiseRulesCatalog() )['rule'];
		$query = new PromiseRulePreviewQuery( '2026-12-02 16:30', 4, null, null, 'UTC' );
		$all   = static fn (): array => [ $gateway->list_versions(), $gateway->load( 'v-1' ), $gateway->save_draft( $rule, '', '' ), $gateway->publish( 'v-1', 'r-1', 'Test reason' ), $gateway->retire( 'v-1', 'r-1', 'Test reason' ), $gateway->preview( $rule, $query ) ];
		foreach ( $all() as $result ) {
			self::assertSame( PromiseRulesResult::UNAVAILABLE, $result->state );
		}
		// The test store cannot be read (no database), so the setup is unconfirmed, never invented.
		self::assertSame( PromiseRulesResult::UNCONFIRMED, $gateway->setup()->state );
		self::assertSame( PromiseRulesResult::UNCONFIRMED, $gateway->save_setup( [ 4 ], [ 4, 9 ], 'setup-0' )->state );

		$GLOBALS['cetech_de_test_caps']['manage_delivery_settings'] = false;
		self::assertFalse( $gateway->can_access() );
		foreach ( [ ...$all(), $gateway->setup(), $gateway->save_setup( [ 4 ], [ 4, 9 ], 'setup-0' ) ] as $result ) {
			self::assertSame( PromiseRulesResult::REFUSED, $result->state, 'Without permission nothing, not even what is missing, is disclosed.' );
		}

		$throwing = new NativePromiseRulesGateway( $this->service(), static function (): bool {
			throw new \RuntimeException( 'flags unreadable' );
		} );
		self::assertFalse( $throwing->customer_dates_on() );
	}

	public function test_factory_uses_a_bound_gateway_and_catalog_else_the_native_adapter(): void {
		$container = new ServiceContainer();
		$gateway   = new FakePromiseRulesGateway();
		$container->singleton( PromiseRulesScreenGateway::class, static fn (): PromiseRulesScreenGateway => $gateway );
		$container->singleton( PromiseRulesCatalog::class, static fn (): PromiseRulesCatalog => new InMemoryPromiseRulesCatalog() );
		ob_start();
		PromiseRulesScreenFactory::create( $this->service(), $this->actions(), $container )->render();
		$html = (string) ob_get_clean();
		self::assertStringNotContainsString( 'Not available yet:', $html );
		self::assertSame( [ PromiseRulesScreenGateway::SETUP, PromiseRulesScreenGateway::LIST ], $gateway->operations_called() );
		self::assertStringContainsString( '<option value="4">Standard Delivery</option>', $html );

		$offers = $this->createMock( DeliveryOfferRepositoryInterface::class );
		$offers->method( 'list' )->willReturn( [ [ 'id' => 3, 'public_label' => 'Test option', 'route' => 'local_delivery' ] ] );
		$zones = $this->createMock( DestinationZoneRepositoryInterface::class );
		$zones->method( 'list' )->willReturn( [] );
		$plain = new ServiceContainer();
		$plain->singleton( DeliveryOfferRepositoryInterface::class, static fn () => $offers );
		$plain->singleton( DestinationZoneRepositoryInterface::class, static fn () => $zones );
		ob_start();
		PromiseRulesScreenFactory::create( $this->service(), $this->actions(), $plain )->render();
		$html = (string) ob_get_clean();
		self::assertStringContainsString( 'Not available yet:', $html );
		self::assertStringContainsString( '<option value="3">Test option</option>', $html );
	}

	public function test_repository_catalog_lists_active_delivery_options_and_areas_only(): void {
		$offers = $this->createMock( DeliveryOfferRepositoryInterface::class );
		$offers->expects( self::once() )->method( 'list' )->with( [ 'status' => 'active', 'limit' => 200 ] )->willReturn(
			[
				[ 'id' => 1, 'public_label' => 'Test delivery', 'route' => 'local_delivery' ],
				[ 'id' => 2, 'public_label' => 'Test pickup', 'route' => 'store_pickup' ],
				[ 'id' => 3, 'public_label' => '', 'internal_name' => 'Test sea', 'route' => 'sea' ],
				[ 'id' => 0, 'public_label' => 'No id', 'route' => 'air' ],
				'not a row',
			]
		);
		$zones = $this->createMock( DestinationZoneRepositoryInterface::class );
		$zones->method( 'list' )->willThrowException( new \RuntimeException( 'database unavailable' ) );
		$catalog = new RepositoryPromiseRulesCatalog( $offers, $zones );
		self::assertSame( [ 1 => 'Test delivery', 3 => 'Test sea' ], $catalog->delivery_options() );
		self::assertSame( [ 1 => 'Test delivery', 3 => 'Test sea' ], $catalog->delivery_options(), 'Read once per request.' );
		self::assertSame( [], $catalog->delivery_areas(), 'A failed read offers no choices rather than failing the page.' );
		self::assertSame( [ 'in_store', 'in_warehouse', 'international_fulfilment' ], array_keys( $catalog->fulfilment_profiles() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_assets_load_only_on_the_delivery_promises_page(): void {
		define( 'CETECH_DE_URL', 'https://example.test/wp-content/plugins/cetech/' );
		$GLOBALS['cetech_de_test_enqueued_styles']  = [];
		$GLOBALS['cetech_de_test_enqueued_scripts'] = [];
		$_GET['page']                               = 'cetech-de-settings';
		PromiseRulesAssets::enqueue_for_hook( 'delivery-engine_page_cetech-de-settings' );
		self::assertSame( [], $GLOBALS['cetech_de_test_enqueued_styles'] );
		$_GET['page'] = PromiseConfigurationPage::SLUG;
		PromiseRulesAssets::enqueue_for_hook( 'delivery-engine_page_' . PromiseConfigurationPage::SLUG );
		self::assertSame( [ PromiseRulesAssets::HANDLE ], $GLOBALS['cetech_de_test_enqueued_styles'] );
		self::assertSame( [ PromiseRulesAssets::HANDLE ], $GLOBALS['cetech_de_test_enqueued_scripts'] );
		self::assertFileExists( dirname( __DIR__, 5 ) . '/assets/admin/promise-rules.css' );
		self::assertFileExists( dirname( __DIR__, 5 ) . '/assets/admin/promise-rules.js' );
	}
}
