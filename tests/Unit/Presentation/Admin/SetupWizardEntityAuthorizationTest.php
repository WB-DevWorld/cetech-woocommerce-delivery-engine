<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Admin;

use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\GeoNamesPackImporter;
use CetechDeliveryEngine\Application\Geography\WooCommerceGeographyBootstrap;
use CetechDeliveryEngine\Tests\Support\InMemoryGeographyPackRepository;
use CetechDeliveryEngine\Tests\Support\InMemoryCanonicalLocationRepository;
use CetechDeliveryEngine\Domain\Enum\GeographyPackStatus;
use CetechDeliveryEngine\Application\Configuration\Catalog\CatalogInheritanceClassifier;
use CetechDeliveryEngine\Application\Configuration\Catalog\InMemoryCatalogIndex;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionQuery;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionSnapshotService;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionSnapshotStore;
use CetechDeliveryEngine\Tests\Support\InMemoryNeedsAttentionRefreshScheduler;
use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Application\Configuration\ContextualEntityService;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationResolver;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationValidator;
use CetechDeliveryEngine\Application\Configuration\OperationalReadinessAssessor;
use CetechDeliveryEngine\Application\Configuration\OperationalStateService;
use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultSummary;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Application\Destination\WooCommerceCountryCatalog;
use CetechDeliveryEngine\Application\Shipping\WooCommerceShippingReadiness;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationFieldKey;
use CetechDeliveryEngine\Domain\Configuration\ConfigurationScope;
use CetechDeliveryEngine\Domain\Enum\ConfigurationScopeType;
use CetechDeliveryEngine\Domain\Enum\DeliveryRoute;
use CetechDeliveryEngine\Domain\FulfilmentProfile\FulfilmentProfileRegistry;
use CetechDeliveryEngine\Domain\LogisticsProfile\LogisticsProfileRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\OriginRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\SupplierRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\InMemoryScopedConfigurationRepository;
use CetechDeliveryEngine\Integrations\WCFM\WcfmVendorIsolation;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Presentation\Admin\Validation\DeliveryOfferValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\DestinationRuleValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\DestinationZoneValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\PickupLocationValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\RateCardValidator;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDeliveryOfferRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationRuleRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryDestinationZoneRepository;
use CetechDeliveryEngine\Tests\Unit\Runtime\InMemoryPickupLocationRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Exercises real wizard dispatch and entity writes; no physical WordPress certification. */
final class SetupWizardEntityAuthorizationTest extends TestCase {
	use \CetechDeliveryEngine\Tests\Support\RestoresWordPressFixtureGlobals;

	private SetupWizardPage $page;
	private InMemoryGeographyPackRepository $packs;
	private InMemoryDeliveryOfferRepository $offers;
	private InMemoryDestinationZoneRepository $zones;
	private InMemoryDestinationRuleRepository $rules;
	private InMemoryPickupLocationRepository $pickups;
	private InMemoryScopedConfigurationRepository $scopes;
	private SetupWizardProgress $progress;
	/** @var array<int, array<string, mixed>> */
	private array $rate_rows = [];

	protected function setUp(): void {
		parent::setUp();
		$this->remember_fixture_globals();
		$_POST = [];
		$_GET = [];
		$GLOBALS['cetech_de_test_options'] = [];
		$GLOBALS['cetech_de_test_caps'] = [];
		$GLOBALS['cetech_de_test_is_admin'] = true;
		$GLOBALS['cetech_de_test_logged_in'] = true;
		$GLOBALS['cetech_de_test_user_id'] = 7;
		$GLOBALS['cetech_de_test_transients'] = [];
		$GLOBALS['cetech_de_test_redirects'] = [];
		AdminPageAccess::bind( null );
		FulfilmentProfileRegistry::reset_for_tests();
		WooCommerceCountryCatalog::override_for_tests( [ 'GH' => 'Ghana' ] );
		// Same fallback as existing canonical-address tests; no production bootstrap mutation.
		if ( ! function_exists( 'wc_get_base_location' ) ) {
			eval( 'function wc_get_base_location(): array { return array( "country" => "GH", "state" => "AA" ); }' );
		}
		$this->offers = new InMemoryDeliveryOfferRepository();
		$this->offers->seed( 10, [ 'internal_code' => 'existing', 'public_label' => 'Existing', 'route' => DeliveryRoute::LocalDelivery->value, 'status' => 'active' ] );
		$this->zones = new InMemoryDestinationZoneRepository();
		$this->zones->save( [ 'id' => 20, 'internal_code' => 'existing', 'internal_name' => 'Existing area', 'status' => 'active' ] );
		$this->rules = new InMemoryDestinationRuleRepository();
		$this->pickups = new InMemoryPickupLocationRepository();
		$this->scopes = new InMemoryScopedConfigurationRepository();
		$this->rate_rows = [];
		$rates = $this->createMock( RateCardRepositoryInterface::class );
		$rates->method( 'findByCode' )->willReturn( null );
		$rates->method( 'save' )->willReturnCallback( function ( array $row ): int {
			$id = count( $this->rate_rows ) + 1;
			$row['id'] = $id;
			$this->rate_rows[ $id ] = $row;
			return $id;
		} );
		$entities = new ContextualEntityService(
			$this->offers, $this->zones, $this->rules, $rates, $this->pickups,
			new DeliveryOfferValidator(), new DestinationZoneValidator(), new DestinationRuleValidator(),
			new RateCardValidator(
				$this->offers, $this->zones,
				$this->createMock( LogisticsProfileRepositoryInterface::class ),
				$this->createMock( SupplierRepositoryInterface::class ),
				$this->createMock( OriginRepositoryInterface::class )
			),
			new PickupLocationValidator()
		);
		$settings = new SiteWideDefaultsSettings();
		$this->progress = new SetupWizardProgress( $settings );
		$this->progress->save( [ 'status' => SetupWizardProgress::STATUS_IN_PROGRESS, 'step' => 3, 'draft' => [ 'active_profiles' => [ 'in_warehouse', 'in_store' ], 'primary_profile' => 'in_warehouse' ] ] );
		$catalog = new InMemoryCatalogIndex();
		$resolver = new EffectiveConfigurationResolver( $this->scopes, new EffectiveConfigurationValidator() );
		$classifier = new CatalogInheritanceClassifier( $this->scopes, $catalog, $resolver, $settings );
		$defaults = new SiteWideDefaultsService( $this->scopes, $settings, $classifier, $resolver, $catalog );
		$summaries = new SiteWideDefaultSummary( $this->scopes );
		$flags = new FeatureFlags();
		$runtime = new ClassicCheckoutRuntimeActivation( $flags, $settings );
		$operational = new OperationalStateService( $flags, $settings, $this->progress, $runtime, $summaries );
		$this->page = new SetupWizardPage(
			$this->progress, $defaults, $settings, $summaries, $entities, $this->scopes,
			$this->offers, $this->zones, $rates, $this->pickups,
			new NeedsAttentionQuery( $catalog, new OperationalReadinessAssessor( $resolver ), $operational, $classifier, $this->scopes ),
			new AdminActionHandler( new AdminNoticeService() ), $runtime,
			new WooCommerceShippingReadiness( new Requirements() ), $operational, null, $this->pack_service()
		);
	}

	private function pack_service(): GeographyPackService {
		$this->packs = new InMemoryGeographyPackRepository();
		$locations   = new InMemoryCanonicalLocationRepository();
		$bootstrap   = new WooCommerceGeographyBootstrap( $locations, $locations, $locations );

		return new GeographyPackService( $this->packs, new GeoNamesPackImporter( $locations, $locations, $locations, $this->packs, $bootstrap ), $bootstrap );
	}

	protected function tearDown(): void {
		$_POST = [];
		$_GET = [];
		AdminPageAccess::bind( null );
		FulfilmentProfileRegistry::reset_for_tests();
		WooCommerceCountryCatalog::override_for_tests( null );
		$this->restore_fixture_globals();
		parent::tearDown();
	}

	/** @return array<string, array{string, string}> */
	public static function entity_actions(): array {
		return [
			'option' => [ SetupWizardPage::ACTION_CREATE_OPTION, 'manage_delivery_offers' ],
			'charge' => [ SetupWizardPage::ACTION_CREATE_CHARGE, 'manage_delivery_rate_cards' ],
			'area' => [ SetupWizardPage::ACTION_CREATE_AREA, 'manage_delivery_zones' ],
			'pickup' => [ SetupWizardPage::ACTION_CREATE_PICKUP, Capabilities::PICKUP ],
			'towns' => [ SetupWizardPage::ACTION_LOAD_TOWNS, 'manage_delivery_zones' ],
		];
	}

	/** @dataProvider entity_actions */
	public function test_settings_permission_and_valid_nonce_cannot_create_entity( string $action, string $capability ): void {
		unset( $capability );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		$_POST = $this->post_for( $action );
		$before = $this->snapshot();
		self::assertSame( 'wp_die', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	/** @dataProvider entity_actions */
	public function test_exact_entity_permission_without_settings_cannot_create_entity( string $action, string $capability ): void {
		$GLOBALS['cetech_de_test_caps'] = [ $capability => true ];
		$_POST = $this->post_for( $action );
		$before = $this->snapshot();
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	/** @dataProvider entity_actions */
	public function test_exact_entity_permission_creates_entity_through_wizard( string $action, string $capability ): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, $capability => true ];
		$_POST = $this->post_for( $action );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		switch ( $action ) {
			case SetupWizardPage::ACTION_CREATE_OPTION:
				self::assertSame( 2, $this->offers->count_all() );
				$scope = $this->scopes->findByScopeAndSlice( ConfigurationScopeType::Global, ConfigurationScope::GLOBAL_SCOPE_ID, 'in_warehouse' );
				self::assertNotNull( $scope );
				self::assertSame( [ 11 ], $scope->collections[ ConfigurationFieldKey::DELIVERY_OFFER_IDS ]->members );
				break;
			case SetupWizardPage::ACTION_CREATE_CHARGE:
				self::assertCount( 1, $this->rate_rows );
				self::assertSame( 20, $this->rate_rows[1]['destination_zone_id'] );
				self::assertSame( 1, $this->zones->count_all() );
				break;
			case SetupWizardPage::ACTION_CREATE_AREA:
				self::assertSame( 2, $this->zones->count_all() );
				self::assertSame( 1, $this->rules->count_all() );
				break;
			case SetupWizardPage::ACTION_CREATE_PICKUP:
				self::assertSame( 1, $this->pickups->count_all() );
				self::assertSame( 1, $this->progress->read()['draft']['pickup_location_ids']['in_store'] );
				break;
			case SetupWizardPage::ACTION_LOAD_TOWNS:
				self::assertSame( [ [ 'GH', 'pending' ] ], $this->pack_states() );
				self::assertSame( 'cetech_places', $this->packs->list_all()[0]->provider->value, 'Ghana gets the CETECH list.' );
				break;
		}
	}

	public function test_a_second_click_does_not_start_the_town_list_again(): void {
		$this->allow_setup();
		$_POST = $this->post_for( SetupWizardPage::ACTION_LOAD_TOWNS );
		$this->dispatch();
		$first = $this->packs->list_all()[0]->target_token();
		$this->dispatch();
		self::assertSame( $first, $this->packs->list_all()[0]->target_token() );
	}

	/** @dataProvider town_list_states */
	public function test_areas_step_says_how_the_town_list_is_doing( ?GeographyPackStatus $status, string $expected, bool $button ): void {
		$this->allow_setup();
		if ( null !== $status ) {
			$this->packs->save( [ 'country_code' => 'GH', 'provider' => 'geonames', 'dataset_name' => 'gazetteer', 'dataset_version' => '1', 'status' => $status->value, 'progress' => [ 'imported' => 16250 ] ] );
		}
		$html = $this->areas_html();
		self::assertStringContainsString( $expected, $html );
		self::assertSame( $button, str_contains( $html, SetupWizardPage::ACTION_LOAD_TOWNS ) );
		self::assertStringContainsString( 'Continue', $html );
	}

	/** @return array<string, array{?GeographyPackStatus, string, bool}> */
	public static function town_list_states(): array {
		return [
			'none' => [ null, 'Load the town list for GH', true ],
			'waiting' => [ GeographyPackStatus::Pending, 'is loading in the background', false ],
			'loading' => [ GeographyPackStatus::Importing, 'is loading in the background', false ],
			'ready' => [ GeographyPackStatus::Ready, '16,250 places loaded', false ],
			'failed' => [ GeographyPackStatus::Failed, 'was not loaded', true ],
		];
	}

	public function test_a_failed_list_does_not_hide_the_one_that_works(): void {
		$this->allow_setup();
		foreach ( [ 'geonames' => 'failed', 'cetech_places' => 'ready' ] as $provider => $status ) {
			$this->packs->save( [ 'country_code' => 'GH', 'provider' => $provider, 'dataset_name' => 'gazetteer', 'dataset_version' => '1', 'status' => $status, 'progress' => [ 'imported' => 21000 ] ] );
		}
		self::assertStringContainsString( '21,000 places loaded', $this->areas_html() );
	}

	public function test_town_list_button_needs_the_delivery_area_permission(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		$html = $this->areas_html();
		self::assertStringNotContainsString( SetupWizardPage::ACTION_LOAD_TOWNS, $html );
		self::assertStringContainsString( 'Ask an administrator', $html );
	}

	private function areas_html(): string {
		ob_start();
		try {
			( new \ReflectionMethod( $this->page, 'render_town_list_panel' ) )->invoke( $this->page );
			( new \ReflectionMethod( $this->page, 'render_standalone_footer' ) )->invoke( $this->page, [ 'step' => 3 ], '#' );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	/** @return list<array{string, string}> */
	private function pack_states(): array {
		return array_map( static fn ( $pack ): array => [ $pack->country_code, $pack->status->value ], $this->packs->list_all() );
	}

	/** @dataProvider entity_actions */
	public function test_missing_wrong_or_other_action_nonce_cannot_create_entity( string $action, string $capability ): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, $capability => true ];
		foreach ( [ null, 'wrong', 'test-nonce-' . SetupWizardPage::ACTION_SAVE_STEP ] as $nonce ) {
			$_POST = $this->post_for( $action );
			if ( null === $nonce ) {
				unset( $_POST['cetech_de_nonce'] );
			} else {
				$_POST['cetech_de_nonce'] = $nonce;
			}
			$before = $this->snapshot();
			self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
			self::assertSame( $before, $this->snapshot() );
		}
	}

	/** @dataProvider entity_actions */
	public function test_non_admin_request_cannot_create_entity( string $action, string $capability ): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, $capability => true ];
		$GLOBALS['cetech_de_test_is_admin'] = false;
		$_POST = $this->post_for( $action );
		$before = $this->snapshot();
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	public function test_zone_permission_does_not_authorize_pickup_creation(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, 'manage_delivery_zones' => true ];
		$_POST = $this->post_for( SetupWizardPage::ACTION_CREATE_PICKUP );
		$before = $this->snapshot();
		self::assertSame( 'wp_die', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	/** @dataProvider entity_actions */
	public function test_restricted_vendor_with_entity_permissions_cannot_create_entity( string $action, string $capability ): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, $capability => true ];
		AdminPageAccess::bind( new WcfmVendorIsolation( static fn ( ?int $user_id ): bool => true, static fn (): bool => true ) );
		$_POST = $this->post_for( $action );
		$before = $this->snapshot();
		self::assertSame( 'wp_die', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	public function test_charge_cannot_implicitly_create_default_area_without_zone_permission(): void {
		$this->zones->hardDelete( 20 );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, 'manage_delivery_rate_cards' => true ];
		$_POST = $this->post_for( SetupWizardPage::ACTION_CREATE_CHARGE );
		$_POST['charge_area_id'] = 0;
		$before = $this->snapshot();
		self::assertSame( 'wp_die', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	public function test_charge_can_implicitly_create_default_area_with_zone_permission(): void {
		$this->zones->hardDelete( 20 );
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, 'manage_delivery_rate_cards' => true, 'manage_delivery_zones' => true ];
		$_POST = $this->post_for( SetupWizardPage::ACTION_CREATE_CHARGE );
		$_POST['charge_area_id'] = 0;
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		self::assertSame( 1, $this->zones->count_all() );
		self::assertSame( 1, $this->rules->count_all() );
		self::assertCount( 1, $this->rate_rows );
		self::assertSame( 1, $this->rate_rows[1]['destination_zone_id'] );
	}

	public function test_charge_can_use_existing_default_area_without_zone_permission(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, 'manage_delivery_rate_cards' => true ];
		$_POST = $this->post_for( SetupWizardPage::ACTION_CREATE_CHARGE );
		$_POST['charge_area_id'] = 0;
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		self::assertCount( 1, $this->rate_rows );
		self::assertSame( 20, $this->rate_rows[1]['destination_zone_id'] );
		self::assertSame( 1, $this->zones->count_all() );
		self::assertSame( 0, $this->rules->count_all() );
	}

	public function test_revoked_pickup_permission_denies_later_request(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true, Capabilities::PICKUP => true ];
		$_POST = $this->post_for( SetupWizardPage::ACTION_CREATE_PICKUP );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
		self::assertSame( 1, $this->pickups->count_all() );
		unset( $GLOBALS['cetech_de_test_caps'][ Capabilities::PICKUP ] );
		$_POST['pickup_name'] = 'Second Pickup';
		$before = $this->snapshot();
		self::assertSame( 'wp_die', $this->dispatch() );
		self::assertSame( $before, $this->snapshot() );
	}

	public function test_settings_only_save_later_keeps_both_existing_nonce_paths(): void {
		$GLOBALS['cetech_de_test_caps'] = [ 'manage_delivery_settings' => true ];
		foreach ( [ false, true ] as $alternate_nonce ) {
			$_POST = [
				'cetech_de_action' => SetupWizardPage::ACTION_SAVE_LATER,
				'cetech_de_nonce' => 'test-nonce-' . SetupWizardPage::ACTION_SAVE_LATER,
				'setup_step' => $alternate_nonce ? 5 : 4,
			];
			if ( $alternate_nonce ) {
				unset( $_POST['cetech_de_nonce'] );
				$_POST['cetech_de_save_later'] = 1;
				$_POST['cetech_de_save_later_nonce'] = 'test-nonce-' . SetupWizardPage::ACTION_SAVE_LATER;
			}
			$before = $this->snapshot();
			self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
			self::assertSame( $alternate_nonce ? 5 : 4, $this->progress->read()['step'] );
			$after = $this->snapshot();
			unset( $before['progress'], $after['progress'] );
			self::assertSame( $before, $after );
		}
	}

	/** @return array<string, mixed> */
	private function post_for( string $action ): array {
		return [
			'cetech_de_action' => $action, 'cetech_de_nonce' => 'test-nonce-' . $action,
			'setup_step' => 3, 'profile_index' => 0, 'profile_key' => 'in_store',
			'option_name' => 'New option', 'option_route' => DeliveryRoute::LocalDelivery->value, 'option_active' => 1,
			'charge_name' => 'New charge', 'charge_style' => 'flat', 'charge_amount' => '10', 'charge_option_id' => 10, 'charge_area_id' => 20,
			'area_name' => 'New area', 'area_city' => '',
			'pickup_name' => 'New Pickup', 'pickup_address' => '10 Main Street', 'pickup_city' => 'Accra',
		];
	}

	/** What the shop owner ticked and typed in the In Store form, before pressing "Create ...". */
	private const UNSAVED_FORM = [
		'defaults_form' => '1', 'default_customer_choice' => 'delivery', 'available_methods' => [ 'delivery' ],
		'delivery_option_ids' => [ '10' ], 'estimated_delivery' => '1–3 business days', 'pickup_location_id' => '0',
	];

	private function allow_setup(): void {
		$GLOBALS['cetech_de_test_caps'] = [
			'manage_delivery_settings' => true, 'manage_delivery_offers' => true, 'manage_delivery_rate_cards' => true,
			'manage_delivery_zones' => true, Capabilities::PICKUP => true,
		];
	}

	private function defaults_html( int $profile_index ): string {
		$_GET = [ 'step' => '3', 'profile_index' => (string) $profile_index ];
		ob_start();
		try {
			( new \ReflectionMethod( $this->page, 'render_step_defaults' ) )->invoke( $this->page, $this->progress->read(), $profile_index );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}

	private function flash(): ?string {
		return json_encode( $GLOBALS['cetech_de_test_transients'], JSON_UNESCAPED_UNICODE ) ?: null;
	}

	/** @param array<string, mixed> $form */
	private function save_in_store( array $form ): void {
		$_POST = $form + [
			'cetech_de_action' => SetupWizardPage::ACTION_SAVE_STEP, 'cetech_de_nonce' => 'test-nonce-' . SetupWizardPage::ACTION_SAVE_STEP,
			'setup_step' => 3, 'profile_index' => 1, 'profile_key' => 'in_store',
		];
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );
	}

	public function test_adding_a_pickup_location_keeps_delivery_and_unsaved_choices(): void {
		$this->allow_setup();
		$_POST = [ 'profile_index' => 1 ] + self::UNSAVED_FORM + $this->post_for( SetupWizardPage::ACTION_CREATE_PICKUP );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );

		$html = $this->defaults_html( 1 );
		self::assertMatchesRegularExpression( '/value="delivery"[^>]*checked/', $html );
		self::assertMatchesRegularExpression( '/value="store_pickup"[^>]*checked/', $html );
		self::assertMatchesRegularExpression( '/name="delivery_option_ids\[\]" value="10"[^>]*checked/', $html );
		self::assertStringContainsString( 'value="1–3 business days"', $html );
		self::assertMatchesRegularExpression( '/<option value="1"[^>]*selected/', $html );
	}

	public function test_adding_a_pickup_location_without_the_script_leaves_delivery_ticked(): void {
		$this->allow_setup();
		$_POST = [ 'profile_index' => 1 ] + $this->post_for( SetupWizardPage::ACTION_CREATE_PICKUP );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );

		$html = $this->defaults_html( 1 );
		self::assertMatchesRegularExpression( '/value="delivery"[^>]*checked/', $html );
		self::assertMatchesRegularExpression( '/value="store_pickup"[^>]*checked/', $html );
	}

	public function test_a_new_delivery_option_is_selected_after_a_refused_save(): void {
		$this->allow_setup();
		$this->save_in_store( [ 'delivery_option_ids' => [], 'estimated_delivery' => '2 days' ] + self::UNSAVED_FORM );
		self::assertStringContainsString( 'Select at least one Delivery Option', (string) $this->flash() );

		$_POST = [ 'profile_index' => 1 ] + $this->post_for( SetupWizardPage::ACTION_CREATE_OPTION );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );

		$html = $this->defaults_html( 1 );
		self::assertMatchesRegularExpression( '/name="delivery_option_ids\[\]" value="11"[^>]*checked/', $html );
		self::assertStringContainsString( 'value="2 days"', $html );
	}

	public function test_delivery_options_without_delivery_are_refused_not_dropped(): void {
		$this->allow_setup();
		$this->pickups->save( [ 'id' => 0, 'internal_code' => 'shop', 'location_name' => 'Shop', 'status' => 'active' ] );
		$this->save_in_store( [ 'available_methods' => [ 'store_pickup' ], 'pickup_location_id' => '1' ] + self::UNSAVED_FORM );

		self::assertStringContainsString( 'Delivery is not ticked', (string) $this->flash() );
		self::assertSame( [ 10 ], $this->progress->read()['draft']['profile_forms']['in_store']['delivery_option_ids'] );
	}

	public function test_pickup_only_saves_without_a_delivery_estimate(): void {
		$this->allow_setup();
		$this->pickups->save( [ 'id' => 0, 'internal_code' => 'shop', 'location_name' => 'Shop', 'status' => 'active' ] );
		$this->save_in_store( [ 'available_methods' => [ 'store_pickup' ], 'delivery_option_ids' => [], 'estimated_delivery' => '', 'pickup_location_id' => '1' ] + self::UNSAVED_FORM );

		self::assertStringContainsString( 'Site-wide default saved', (string) $this->flash() );
		self::assertSame( [], $this->progress->read()['draft']['profile_forms'] );
		self::assertDoesNotMatchRegularExpression( '/value="delivery"[^>]*checked/', explode( 'Default customer choice', $this->defaults_html( 1 ) )[0] );
	}

	public function test_a_missing_estimate_is_explained_in_plain_words(): void {
		$this->allow_setup();
		$this->save_in_store( [ 'estimated_delivery' => '' ] + self::UNSAVED_FORM );

		self::assertStringContainsString( 'Enter an estimated delivery', (string) $this->flash() );
		self::assertStringNotContainsString( 'Override', (string) $this->flash() );
	}

	public function test_an_unknown_charge_method_is_refused(): void {
		$this->allow_setup();
		$_POST = [ 'charge_style' => 'advanced' ] + $this->post_for( SetupWizardPage::ACTION_CREATE_CHARGE );
		self::assertSame( 'cetech_de_test_redirect', $this->dispatch() );

		self::assertSame( [], $this->rate_rows );
		self::assertStringNotContainsString( 'value="advanced"', $this->defaults_html( 0 ) );
	}

	/** @return array<string, mixed> */
	private function snapshot(): array {
		return [
			'offers' => $this->offers->list(), 'zones' => $this->zones->list(), 'rules' => $this->rules->list(),
			'pickups' => $this->pickups->list(), 'rates' => $this->rate_rows, 'packs' => $this->pack_states(),
			'scope_writes' => $this->scopes->getWriteCalls(),
			'progress' => get_option( SetupWizardProgress::OPTION_NAME, [] ),
		];
	}

	private function dispatch(): string {
		try {
			$this->page->handle_actions();
		} catch ( RuntimeException $exception ) {
			if ( in_array( $exception->getMessage(), [ 'wp_die', 'cetech_de_test_redirect' ], true ) ) {
				return $exception->getMessage();
			}
			throw $exception;
		}
		self::fail( 'Expected the wizard action to deny or redirect.' );
	}

	/**
	 * M2.5: the finish step reads the site-wide snapshot; the wizard's catalog
	 * query is replaced by an uninitialized object, so any scan would throw.
	 */
	public function test_finish_step_reads_the_attention_snapshot_without_scanning(): void {
		$scheduler = new InMemoryNeedsAttentionRefreshScheduler();
		$service   = new NeedsAttentionSnapshotService(
			new NeedsAttentionSnapshotStore(),
			( new \ReflectionClass( NeedsAttentionQuery::class ) )->newInstanceWithoutConstructor(),
			$scheduler,
			'1.0.0-m2.5'
		);
		$wizard = $this->wizard_with_snapshot( $service );

		self::assertStringContainsString( 'Items needing attention:</strong> Updating… <span class="description">(Product checks are running in the background.)</span>', $this->finish_html( $wizard ) );
		self::assertCount( 1, $scheduler->scheduled );

		$service->record_complete_scan( 2, 5, $service->generation() );
		$html = $this->finish_html( $wizard );
		self::assertStringContainsString( 'Items needing attention:</strong> 2 <span class="description">(Products last checked ', $html );
	}

	private function wizard_with_snapshot( NeedsAttentionSnapshotService $service ): SetupWizardPage {
		$reflection = new \ReflectionClass( SetupWizardPage::class );
		$wizard     = $reflection->newInstanceWithoutConstructor();
		foreach ( $reflection->getProperties() as $property ) {
			if ( $property->isStatic() ) {
				continue;
			}
			$value = match ( $property->getName() ) {
				'attention_snapshot' => $service,
				'needs_attention'    => ( new \ReflectionClass( NeedsAttentionQuery::class ) )->newInstanceWithoutConstructor(),
				default              => $property->getValue( $this->page ),
			};
			$property->setValue( $wizard, $value );
		}

		return $wizard;
	}

	private function finish_html( SetupWizardPage $wizard ): string {
		$method = new \ReflectionMethod( $wizard, 'render_step_finish' );

		ob_start();
		try {
			$method->invoke( $wizard, $this->progress->read() );
			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
