<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Bootstrap;

use CetechDeliveryEngine\Application\EmergencyControl\EmergencyCheckoutAdmissionService;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyCheckoutQuoteValidator;
use CetechDeliveryEngine\Application\DeliveryQuote\CartQuoteReviewService;
use CetechDeliveryEngine\Application\DeliveryQuote\CartQuoteService;
use CetechDeliveryEngine\Application\DeliveryQuote\NativeCartQuoteEnvironment;
use CetechDeliveryEngine\Application\DeliveryQuote\NativeCartQuoteSessionStore;
use CetechDeliveryEngine\Application\DeliveryQuote\QuotePreparationGate;
use CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotReader;
use CetechDeliveryEngine\Application\Order\DeliveryQuoteSnapshotEnvelope;
use CetechDeliveryEngine\Application\Order\RequiredPromiseSnapshotReadiness;
use CetechDeliveryEngine\Application\Shipment\ShipmentOriginalPromiseReferenceReader;
use CetechDeliveryEngine\Infrastructure\Persistence\PromiseStorageReadiness;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyControlService;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnershipClassifier;
use CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnershipLatch;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyCheckoutHooks;
use CetechDeliveryEngine\Integrations\EmergencyControl\EmergencyControlRuntime;
use CetechDeliveryEngine\Presentation\Admin\EmergencyControlSettings;
use CetechDeliveryEngine\Presentation\Admin\FullDeleteSettings;
use CetechDeliveryEngine\Application\DeliveryQuote\QuotePlacementActivation;
use CetechDeliveryEngine\Application\DeliveryQuote\PromiseQuotePlacementActivation;
use CetechDeliveryEngine\Application\DeliveryQuote\QuotePlacementCompositeGuard;
use CetechDeliveryEngine\Application\DeliveryQuote\QuoteCartPlacementEvidenceReader;
use CetechDeliveryEngine\Application\DeliveryQuote\QuoteSavedOrderPlacementEvidenceReader;
use CetechDeliveryEngine\Application\Order\QuoteNativeOrderStager;
use CetechDeliveryEngine\Integrations\DeliveryQuote\QuoteReviewRuntime;
use CetechDeliveryEngine\Integrations\DeliveryQuote\QuotePlacementRuntime;
use CetechDeliveryEngine\Integrations\DeliveryQuote\QuoteRateReferenceRuntime;
use CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory;
use CetechDeliveryEngine\Presentation\Admin\QuotePlacementSettings;
use CetechDeliveryEngine\Integrations\ServicePromise\Configuration\NativePromiseConfigurationAuthority;
use CetechDeliveryEngine\Integrations\ServicePromise\Presentation\NativePromisePdpRuntime;
use CetechDeliveryEngine\Integrations\ServicePromise\Shipment\NativeShipmentPromiseRuntime;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseConfigurationService;
use CetechDeliveryEngine\Application\ServicePromise\Configuration\PromiseShipmentConfigurationService;
use CetechDeliveryEngine\Presentation\Admin\PromiseConfigurationPage;
use CetechDeliveryEngine\Presentation\Frontend\PromiseShipmentSummaryRenderer;


use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionCapture;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionReconciler;
use CetechDeliveryEngine\Application\Cart\CartDeliverySelectionRevalidator;
use CetechDeliveryEngine\Application\Cart\CartDeliveryReselectionService;
use CetechDeliveryEngine\Application\Cart\CartCustomerContextMutationService;
use CetechDeliveryEngine\Application\Cart\CartCustomerContextEditorService;
use CetechDeliveryEngine\Application\Checkout\CheckoutDeliverySelectionValidator;
use CetechDeliveryEngine\Application\Checkout\ChosenPlacePrefill;
use CetechDeliveryEngine\Application\Checkout\DeliveryPriceConfirmation;
use CetechDeliveryEngine\Application\Checkout\PriceRuleNotices;
use CetechDeliveryEngine\Application\Checkout\CheckoutAddressCanonicalizer;
use CetechDeliveryEngine\Application\Checkout\CheckoutAddressFollower;
use CetechDeliveryEngine\Application\Checkout\CheckoutAddressPolicy;
use CetechDeliveryEngine\Application\CustomerContext\ApplyCustomerContextToEligibleLinesService;
use CetechDeliveryEngine\Application\CustomerContext\CustomerBrowsingLocationStore;
use CetechDeliveryEngine\Application\Cart\CartLineDeliveryPriceResolver;
use CetechDeliveryEngine\Application\CustomerContext\DeliveryChoiceForPlace;
use CetechDeliveryEngine\Application\CustomerContext\LocationAwareDeliveryOptions;
use CetechDeliveryEngine\Application\CustomerContext\LocationOfferQuoteProbe;
use CetechDeliveryEngine\Application\CustomerContext\MatchingLocationOptionsEndpoint;
use CetechDeliveryEngine\Application\CustomerContext\ProductPageDeliveryPriceQuote;
use CetechDeliveryEngine\Application\CustomerContext\ProductPageQuoteContext;
use CetechDeliveryEngine\Application\CustomerContext\ShopperDeliveryLocationPrecision;
use CetechDeliveryEngine\Application\ProductRule\ProductDeliveryRuleResolver;
use CetechDeliveryEngine\Application\PromiseRules\FrozenShipmentEstimate;
use CetechDeliveryEngine\Application\PromiseRules\SameDayArrival;
use CetechDeliveryEngine\Application\Selector\ProductDeliveryOptionsBuilder;
use CetechDeliveryEngine\Application\Selector\ProductDeliverySelectionValidator;
use CetechDeliveryEngine\Application\Calculator\AdminRateCardTester;
use CetechDeliveryEngine\Application\Destination\CheckoutRegionMap;
use CetechDeliveryEngine\Application\Destination\KnownTowns;
use CetechDeliveryEngine\Application\Destination\DestinationZoneMatcher;
use CetechDeliveryEngine\Application\Destination\PackageDestinationZoneResolver;
use CetechDeliveryEngine\Application\Destination\RegionCodeLabelMatcher;
use CetechDeliveryEngine\Application\Destination\ServedPlaces;
use CetechDeliveryEngine\Application\Destination\WooCommerceStateCatalogInterface;
use CetechDeliveryEngine\Application\Coverage\CoverageConfigurationValidator;
use CetechDeliveryEngine\Application\Coverage\CoverageGroupMatcher;
use CetechDeliveryEngine\Application\Geography\AdminGeographyEndpoint;
use CetechDeliveryEngine\Application\Geography\CanonicalLocationResolver;
use CetechDeliveryEngine\Application\Geography\CountryIdentityKickoff;
use CetechDeliveryEngine\Application\Geography\CountryIdentityReconciler;
use CetechDeliveryEngine\Application\Geography\GeoNamesGazetteerParser;
use CetechDeliveryEngine\Application\Geography\GeoNamesPackImporter;
use CetechDeliveryEngine\Application\Geography\GeographyPackService;
use CetechDeliveryEngine\Application\Geography\LocalPlaceNames;
use CetechDeliveryEngine\Application\Geography\GeographyPostcodeRelevance;
use CetechDeliveryEngine\Application\Geography\LegacyDestinationCoverageMigrator;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeKickoff;
use CetechDeliveryEngine\Application\Geography\Schema6CoverageUpgradeService;
use CetechDeliveryEngine\Application\Geography\StorefrontGeographyEndpoint;
use CetechDeliveryEngine\Application\Geography\WooCommerceGeographyBootstrap;
use CetechDeliveryEngine\Domain\Coverage\CoverageGroupRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\CanonicalLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\GeographyPackRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\LocationAliasRepositoryInterface;
use CetechDeliveryEngine\Domain\Geography\ProviderMappingRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbCanonicalLocationRepository;
use CetechDeliveryEngine\Infrastructure\WordPress\WpCronNeedsAttentionRefreshScheduler;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbCoverageGroupRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbGeographyPackRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbLocationAliasRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbLocationUseReader;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbStaffPlaceNameStore;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbProviderMappingRepository;
use CetechDeliveryEngine\Infrastructure\WooCommerce\Destination\WooCommerceStateCatalog;
use CetechDeliveryEngine\Application\RateQuote\PriceRuleCartState;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteEngine;
use CetechDeliveryEngine\Application\RateQuote\RateQuoteRequest;
use CetechDeliveryEngine\Application\Order\CustomerOrderDeliverySummaryBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotBuilder;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotGate;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotIntegrity;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotPersister;
use CetechDeliveryEngine\Application\Order\OrderDeliverySnapshotReader;
use CetechDeliveryEngine\Application\Shipping\ClosedTodayOptions;
use CetechDeliveryEngine\Application\Shipping\DefaultCartLineShippingAssessor;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingIntegration;
use CetechDeliveryEngine\Application\Shipping\SelectedOfferShippingRateCalculator;
use CetechDeliveryEngine\Application\Shipping\ShippingPackageBuilder;
use CetechDeliveryEngine\Application\Shipping\ShippingRateCalculationGate;
use CetechDeliveryEngine\Application\Shipping\WooCommerceShippingReadiness;
use CetechDeliveryEngine\Application\Configuration\Admin\EntityLabelResolver;
use CetechDeliveryEngine\Application\Configuration\Admin\LegacyCategoryConfigurationInspector;
use CetechDeliveryEngine\Application\Configuration\Admin\ProductVariationScopeGuard;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationAdminService;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationAuthorization;
use CetechDeliveryEngine\Application\Configuration\Admin\ScopedConfigurationSubmissionParser;
use CetechDeliveryEngine\Application\Configuration\ConfigurationFingerprintBuilder;
use CetechDeliveryEngine\Application\Configuration\Catalog\CatalogIndexInterface;
use CetechDeliveryEngine\Application\Configuration\Catalog\CatalogInheritanceClassifier;
use CetechDeliveryEngine\Application\Configuration\Catalog\CatalogScanScopedConfigurationRepository;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionCountQuery;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionInvalidation;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionQuery;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionRefreshSchedulerInterface;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionSnapshotService;
use CetechDeliveryEngine\Application\Configuration\Catalog\NeedsAttentionSnapshotStore;
use CetechDeliveryEngine\Application\Configuration\Catalog\ProductExceptionsQuery;
use CetechDeliveryEngine\Application\Configuration\ClassicCheckoutRuntimeActivation;
use CetechDeliveryEngine\Application\Configuration\OperationalReadinessAssessor;
use CetechDeliveryEngine\Application\Configuration\OperationalStateService;
use CetechDeliveryEngine\Application\Configuration\Catalog\WooCommerceCatalogIndex;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationResolver;
use CetechDeliveryEngine\Application\Configuration\EffectiveConfigurationValidator;
use CetechDeliveryEngine\Application\Configuration\FulfilmentConstraintServiceInterface;
use CetechDeliveryEngine\Application\Configuration\HardFulfilmentConstraintService;
use CetechDeliveryEngine\Application\Configuration\LegacyConfigurationMigrator;
use CetechDeliveryEngine\Application\Configuration\ContextualEntityService;
use CetechDeliveryEngine\Application\Configuration\SetupWizardProgress;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultSummary;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsPolicyInterface;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsService;
use CetechDeliveryEngine\Application\Configuration\SiteWideDefaultsSettings;
use CetechDeliveryEngine\Application\Diagnostics\ConfigurationHealthChecker;
use CetechDeliveryEngine\Application\Runtime\EcrProductDeliveryConfigurationSource;
use CetechDeliveryEngine\Application\Runtime\EcrToRuntimeConfigurationAdapter;
use CetechDeliveryEngine\Application\Runtime\LegacyCategoryRuntimeCompatibilityGuard;
use CetechDeliveryEngine\Application\Runtime\LegacyCategoryRuntimeCompatibilityGuardInterface;
use CetechDeliveryEngine\Application\Runtime\LegacyProductDeliveryConfigurationSource;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Application\Runtime\ProductTypeInspectorInterface;
use CetechDeliveryEngine\Application\Runtime\RuntimeConfigurationSource;
use CetechDeliveryEngine\Application\Runtime\WooCommerceProductTypeInspector;
use CetechDeliveryEngine\Domain\Configuration\LegacyProductRuleMigrationMapper;
use CetechDeliveryEngine\Domain\Configuration\ScopedConfigurationRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbScopedConfigurationRepository;
use CetechDeliveryEngine\Bootstrap\Module\PickupScheduleModule;
use CetechDeliveryEngine\Core\AdminNoticeManager;
use CetechDeliveryEngine\Core\Capabilities\Capabilities;
use CetechDeliveryEngine\Core\Capabilities\RoleAccessService;
use CetechDeliveryEngine\Presentation\Admin\AdministratorAccessRecovery;
use CetechDeliveryEngine\Core\FeaturesCompatibility;
use CetechDeliveryEngine\Infrastructure\WordPress\PageReadReuseWindow;
use CetechDeliveryEngine\Infrastructure\WordPress\QuoteAdoptionHint;
use CetechDeliveryEngine\Core\Health\HealthCheckRegistry;
use CetechDeliveryEngine\Core\Requirements;
use CetechDeliveryEngine\Core\Versioning\MigrationDiscovery;
use CetechDeliveryEngine\Core\Versioning\MigrationRunner;
use CetechDeliveryEngine\Domain\Audit\AuditLogRepositoryInterface;
use CetechDeliveryEngine\Domain\DeliveryOffer\DeliveryOfferRepositoryInterface;
use CetechDeliveryEngine\Domain\LogisticsProfile\LogisticsProfileRepositoryInterface;
use CetechDeliveryEngine\Domain\Pickup\PickupLocationRepositoryInterface;
use CetechDeliveryEngine\Domain\ProductRule\ProductDeliveryRuleRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\OriginRepositoryInterface;
use CetechDeliveryEngine\Domain\Supplier\SupplierRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardRepositoryInterface;
use CetechDeliveryEngine\Domain\Shipment\ShipmentRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationZoneRepositoryInterface;
use CetechDeliveryEngine\Domain\Zone\DestinationRuleRepositoryInterface;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbAuditLogRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDeliveryOfferRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDestinationRuleRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDestinationZoneRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbLogisticsProfileRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbOriginRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbPickupLocationRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbProductDeliveryRuleRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\UnmeasuredProducts;
use CetechDeliveryEngine\Infrastructure\Persistence\RateCardPriceRuleStore;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbRateCardRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbDeliveryWorkReader;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbShipmentRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbSupplierRepository;
use CetechDeliveryEngine\Integrations\Blocks\BlocksAddToCartBridge;
use CetechDeliveryEngine\Integrations\Blocks\BlocksCartContextCommandHandler;
use CetechDeliveryEngine\Integrations\Blocks\BlocksCheckoutAdapter;
use CetechDeliveryEngine\Integrations\Blocks\BlocksCheckoutValidation;
use CetechDeliveryEngine\Integrations\Blocks\BlocksStoreApiExtension;
use CetechDeliveryEngine\Integrations\Blocks\BlocksUsageDetector;
use CetechDeliveryEngine\Integrations\Registry\IntegrationRegistry;
use CetechDeliveryEngine\Integrations\Status\IntegrationStatusCatalog;
use CetechDeliveryEngine\Integrations\WCFM\WcfmVendorIsolation;
use CetechDeliveryEngine\Presentation\Admin\AdminPageAccess;
use CetechDeliveryEngine\Application\Bulk\BulkJobEngine;
use CetechDeliveryEngine\Application\Bulk\BulkJobWorker;
use CetechDeliveryEngine\Application\Bulk\BulkQueueHealth;
use CetechDeliveryEngine\Application\Bulk\BulkStaleJobQuery;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogScopeMutator;
use CetechDeliveryEngine\Application\Bulk\Catalog\CatalogTargetQueryInterface;
use CetechDeliveryEngine\Application\Bulk\Catalog\WooCommerceCatalogTargetQuery;
use CetechDeliveryEngine\Application\Bulk\ImportExport\CatalogCsvExportService;
use CetechDeliveryEngine\Application\Bulk\ImportExport\CatalogCsvMapper;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationExporter;
use CetechDeliveryEngine\Application\Bulk\Portability\ConfigurationImporter;
use CetechDeliveryEngine\Application\Bulk\Portability\EntityCodeResolver;
use CetechDeliveryEngine\Application\Bulk\Queue\ActionSchedulerQueue;
use CetechDeliveryEngine\Application\Bulk\Queue\BackgroundQueueInterface;
use CetechDeliveryEngine\Domain\Bulk\BulkJobRepositoryInterface;
use CetechDeliveryEngine\Domain\RateCard\RateCardBulkMutator;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbBulkJobRepository;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbNearbyPlaces;
use CetechDeliveryEngine\Infrastructure\Persistence\WpdbTownRegions;
use CetechDeliveryEngine\Application\Cart\BasketPlace;
use CetechDeliveryEngine\Application\Order\OrderAreaLine;
use CetechDeliveryEngine\Presentation\Admin\BulkCatalogAdminChoices;
use CetechDeliveryEngine\Presentation\Admin\BulkJobProgressEndpoint;
use CetechDeliveryEngine\Presentation\Admin\BulkToolsPage;
use CetechDeliveryEngine\Presentation\Cli\BulkJobCliCommand;
use CetechDeliveryEngine\Presentation\Admin\AdminRecordDependencyChecker;
use CetechDeliveryEngine\Presentation\Admin\AdminActionHandler;
use CetechDeliveryEngine\Presentation\Admin\AdminMenu;
use CetechDeliveryEngine\Presentation\Admin\AdminNoticeService;
use CetechDeliveryEngine\Presentation\Admin\AdminUxAssets;
use CetechDeliveryEngine\Presentation\Admin\OverviewPage;
use CetechDeliveryEngine\Presentation\Admin\ProductDeliveryPanel;
use CetechDeliveryEngine\Presentation\Admin\Holidays\HolidaysPage;
use CetechDeliveryEngine\Presentation\Admin\SetupWizardPage;
use CetechDeliveryEngine\Presentation\Admin\ConfigurationAuditLogger;
use CetechDeliveryEngine\Presentation\Admin\DeliveryOffersPage;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsHomePage;
use CetechDeliveryEngine\Presentation\Admin\NeedsAttentionPage;
use CetechDeliveryEngine\Presentation\Admin\ProductExceptionsPage;
use CetechDeliveryEngine\Presentation\Admin\TodaysDeliveriesPage;
use CetechDeliveryEngine\Presentation\Admin\ShipmentsPage;
use CetechDeliveryEngine\Presentation\Admin\DestinationZoneTestMatcher;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkEntrances;
use CetechDeliveryEngine\Presentation\Admin\DeliveryWorkPage;
use CetechDeliveryEngine\Presentation\Admin\DestinationZonesPage;
use CetechDeliveryEngine\Presentation\Admin\LocationPacksPage;
use CetechDeliveryEngine\Presentation\Admin\EffectiveConfigurationPreviewPage;
use CetechDeliveryEngine\Presentation\Admin\PreviewVariationsEndpoint;
use CetechDeliveryEngine\Presentation\Admin\LogisticsProfilesPage;
use CetechDeliveryEngine\Presentation\Admin\Pickup\PickupScheduleSection;
use CetechDeliveryEngine\Presentation\Admin\PickupLocationsPage;
use CetechDeliveryEngine\Presentation\Admin\OrderDeliverySnapshotAdminDisplay;
use CetechDeliveryEngine\Presentation\Admin\OrderShippingItemPresentationGuard;
use CetechDeliveryEngine\Presentation\Admin\ProductDeliveryRulesPage;
use CetechDeliveryEngine\Presentation\Admin\ProductTargetResolver;
use CetechDeliveryEngine\Presentation\Admin\RateCardsPage;
use CetechDeliveryEngine\Presentation\Admin\ScopedConfigurationAdminAssets;
use CetechDeliveryEngine\Presentation\Admin\ScopedConfigurationPage;
use CetechDeliveryEngine\Presentation\Admin\SuppliersOriginsPage;
use CetechDeliveryEngine\Presentation\Rest\WooCommerceOrderPrivateFields;
use CetechDeliveryEngine\Presentation\Admin\DeliverySettingsPage;
use CetechDeliveryEngine\Presentation\Admin\SystemStatusPage;
use CetechDeliveryEngine\Presentation\Email\CustomerOrderDeliveryEmailSummaryRenderer;
use CetechDeliveryEngine\Presentation\Email\Status\ShipmentStatusEmails;
use CetechDeliveryEngine\Presentation\Frontend\CartFulfilmentPackagePresentation;
use CetechDeliveryEngine\Presentation\Frontend\CustomerOrderDeliverySummaryRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CustomerShipmentRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CartDeliveryReselectionRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CartCustomerContextEditorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\CheckoutDeliveryPlanRenderer;
use CetechDeliveryEngine\Presentation\Frontend\ProductDeliverySelectorRenderer;
use CetechDeliveryEngine\Presentation\Frontend\ProductListButton;
use CetechDeliveryEngine\Presentation\Frontend\PromiseDates\PromiseCartLineScope;
use CetechDeliveryEngine\Presentation\Frontend\ShopperPageCacheGuard;
use CetechDeliveryEngine\Presentation\Frontend\VariableDeliverySelectorAssets;
use CetechDeliveryEngine\Application\Selector\VariationDeliveryOptionsEndpoint;
use CetechDeliveryEngine\Application\Shipment\CashOnDeliveryGateways;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentEvaluator;
use CetechDeliveryEngine\Application\Shipment\DeliveredOrderCompletionSubscriber;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentStore;
use CetechDeliveryEngine\Application\Shipment\CodAwaitingShipmentSubscriber;
use CetechDeliveryEngine\Application\Shipment\DeliveryWorkQuery;
use CetechDeliveryEngine\Application\Shipment\ManualShipmentCreationPreviewFactory;
use CetechDeliveryEngine\Application\Shipment\ShipmentActivityCursor;
use CetechDeliveryEngine\Application\Shipment\CustomerShipmentQuery;
use CetechDeliveryEngine\Application\Shipment\HistoricalOrderShipmentContextFactory;
use CetechDeliveryEngine\Application\Shipment\HistoricalShipmentPlanner;
use CetechDeliveryEngine\Application\Shipment\OrderShipmentOperationsSubscriber;
use CetechDeliveryEngine\Application\Shipment\PaidOrderShipmentSubscriber;
use CetechDeliveryEngine\Application\Shipment\ShipmentRefundInspector;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationFailureStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentCreationIssueQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentEtaService;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentOperationsIssueStore;
use CetechDeliveryEngine\Application\Shipment\ShipmentService;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusEmailContent;
use CetechDeliveryEngine\Application\Shipment\ShipmentStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentTrackingService;
use CetechDeliveryEngine\Application\PromiseDates\FrozenOrderPromiseReader;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateProvider;
use CetechDeliveryEngine\Application\PromiseDates\PromiseDateSurfaces;
use CetechDeliveryEngine\Application\Shipment\DayDeliveriesQuery;
use CetechDeliveryEngine\Application\Shipment\ShipmentBulkStatusService;
use CetechDeliveryEngine\Application\Shipment\ShipmentWorkspaceQuery;
use CetechDeliveryEngine\Application\Runtime\VariationRelationshipInspectorInterface;
use CetechDeliveryEngine\Application\Runtime\WooCommerceVariationRelationshipInspector;
use CetechDeliveryEngine\Presentation\Admin\Validation\DeliveryOfferValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\DestinationRuleValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\DestinationZoneValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\LogisticsProfileValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\OriginValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\PickupLocationValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\ProductDeliveryRuleValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\RateCardValidator;
use CetechDeliveryEngine\Presentation\Admin\Validation\SupplierValidator;
use CetechDeliveryEngine\Support\AdminNotice;
use CetechDeliveryEngine\Support\Logger;

/**
 * Main plugin bootstrap.
 */
final class Plugin {

	private static ?self $instance = null;

	private bool $booted = false;

	private ServiceContainer $container;

	/** @var list<Module\PluginModule>|null */
	private ?array $modules = null;

	private function __construct() {
		$this->container = new ServiceContainer();
	}

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		FeaturesCompatibility::register_hpos_declaration( CETECH_DE_FILE );

		$requirements = new Requirements();
		$notices      = new AdminNoticeManager();

		if ( ! $requirements->is_php_version_supported() ) {
			$notices->register(
				new AdminNotice(
					'error',
					static fn (): string => $requirements->php_version_notice_message(),
					'cetech-de-php-version',
					false
				)
			);
			$notices->boot();

			return;
		}

		BootOptions::prime();
		( new PageReadReuseWindow() )->register();
		$this->register_services();
		// Trusted server composition only, before any service or owned unit opens.
		if ( function_exists( 'do_action' ) ) { do_action( 'cetech_de_services_registered', $this->container ); }
		$this->container->get( AdminNoticeManager::class )->boot();

		/** @var MigrationRunner $migration_runner */
		$migration_runner = $this->container->get( MigrationRunner::class );
		$migration_runner->run();
		// Woo-dependent coverage conversion waits for init after Action Scheduler (priority 1).
		$this->container->get( Schema6CoverageUpgradeKickoff::class )->register();
		$this->container->get( CountryIdentityKickoff::class )->register();
		$cleanup_site = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;
		( new DataLifecycleScheduler( new \CetechDeliveryEngine\Application\DataLifecycle\DataLifecycleCleanupService(
			\CetechDeliveryEngine\Domain\DataLifecycle\DataLifecycleRegistry::standard( ... ),
			new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory(),
			static fn ( int $site ): bool => $site === $cleanup_site && ( ! function_exists( 'get_current_blog_id' ) || get_current_blog_id() === $cleanup_site )
		) ) )->register();

		// Capability matrix must self-heal when an active plugin folder is replaced
		// without reactivation (activation hooks do not run in that path).
		$this->container->get( Capabilities::class )->ensure_current();
		$wcfm_isolation = $this->container->get( WcfmVendorIsolation::class );
		$wcfm_isolation->harden_vendor_role_capabilities();
		AdminPageAccess::bind( $wcfm_isolation );

		if ( is_admin() ) {
			$this->container->get( AdminMenu::class )->register();
			$this->container->get( AdministratorAccessRecovery::class )->register();
			$this->container->get( ProductDeliveryPanel::class )->register();
			$this->container->get( PreviewVariationsEndpoint::class )->register();
			$this->container->get( BulkJobProgressEndpoint::class )->register();
			$this->container->get( AdminGeographyEndpoint::class )->register();
		}

		$this->container->get( BulkJobCliCommand::class )->register();
		add_action(
			ActionSchedulerQueue::HOOK,
			function ( $job_id ): void {
				$this->container->get( BulkJobWorker::class )->tick( (int) $job_id );
			}
		);
		add_action(
			GeographyPackService::HOOK,
			function ( $pack_id = 0, $source_path = '', $generation_token = '' ): void {
				$path  = is_array( $pack_id ) ? (string) ( $pack_id['source_path'] ?? '' ) : (string) $source_path;
				$id    = is_array( $pack_id ) ? (int) ( $pack_id['pack_id'] ?? 0 ) : (int) $pack_id;
				$token = is_array( $pack_id ) ? (string) ( $pack_id['generation_token'] ?? '' ) : (string) $generation_token;
				$this->container->get( GeographyPackService::class )->tick( $id, $path, 200, $token );
			},
			10,
			3
		);
		add_action(
			GeographyPackService::DOWNLOAD_HOOK,
			function ( $pack_id = 0, $country_code = '', $generation_token = '' ): void {
				$id      = is_array( $pack_id ) ? (int) ( $pack_id['pack_id'] ?? 0 ) : (int) $pack_id;
				$country = is_array( $pack_id ) ? (string) ( $pack_id['country_code'] ?? '' ) : (string) $country_code;
				$token   = is_array( $pack_id ) ? (string) ( $pack_id['generation_token'] ?? '' ) : (string) $generation_token;
				$this->container->get( GeographyPackService::class )->download_tick( $id, $country, $token );
			},
			10,
			3
		);
		$this->container->get( GeographyPackService::class )->register_liveness();
		add_action(
			Schema6CoverageUpgradeService::HOOK,
			function (): void {
				$this->container->get( Schema6CoverageUpgradeService::class )->continue_pass();
			}
		);
		add_action(
			NeedsAttentionRefreshSchedulerInterface::HOOK,
			function (): void {
				$this->container->get( NeedsAttentionSnapshotService::class )->run_refresh();
			}
		);
		( new NeedsAttentionInvalidation( $this->container->get( NeedsAttentionSnapshotService::class ) ) )->register();

		if ( ! $requirements->is_woocommerce_active() ) {
			$this->container->get( AdminNoticeManager::class )->register(
				new AdminNotice(
					'error',
					static fn (): string => $requirements->woocommerce_missing_notice_message(),
					'cetech-de-woocommerce-missing',
					false
				)
			);

			return;
		}

		/** @var IntegrationRegistry $integrations */
		$integrations = $this->container->get( IntegrationRegistry::class );
		$integrations->detect();

		$this->container->get( EmergencyCheckoutHooks::class )->register();
		$this->container->get( QuotePlacementRuntime::class )->register();
		$this->container->get( QuoteReviewRuntime::class )->register();
		$this->container->get( QuoteRateReferenceRuntime::class )->register();
		$this->container->get( OrderDeliverySnapshotPersister::class )->set_quote_ownership_guard( [ $this->container->get( QuotePlacementRuntime::class ), 'owns_order' ] );

		( new ShopperPageCacheGuard() )->register();
		$this->container->get( ProductDeliverySelectorRenderer::class )->register();
		$this->container->get( VariableDeliverySelectorAssets::class )->register();
		$this->container->get( VariationDeliveryOptionsEndpoint::class )->register();
		$this->container->get( CartDeliverySelectionCapture::class )->register();
		( new ProductListButton( $this->container->get( CartDeliverySelectionCapture::class ), $this->container->get( SiteWideDefaultsPolicyInterface::class ), $this->container->get( FeatureFlags::class ) ) )->register();
		$this->container->get( CartDeliverySelectionReconciler::class )->register();
		$this->container->get( CartDeliverySelectionRevalidator::class )->register();
		$this->container->get( CartDeliveryReselectionService::class )->register();
		$this->container->get( CartDeliveryReselectionRenderer::class )->register();
		$this->container->get( CartCustomerContextEditorService::class )->register();
		$this->container->get( CartCustomerContextEditorRenderer::class )->register();
		$this->container->get( MatchingLocationOptionsEndpoint::class )->register();
		$this->container->get( StorefrontGeographyEndpoint::class )->register();
		$this->container->get( CheckoutDeliverySelectionValidator::class )->register();
		$this->container->get( DeliveryPriceConfirmation::class )->register();
		$this->container->get( PriceRuleNotices::class )->register();
		// Built on first use, so a request that shows no delivery copy builds nothing.
		PromiseDateSurfaces::install_closed_today( fn ( array $cart_item, ?int $option = null ): bool => ( new ClosedTodayOptions( $this->container->get( SelectedOfferShippingRateCalculator::class ), $this->container->get( PriceRuleCartState::class ) ) )->includes( $cart_item, $option ) );
		( new PromiseCartLineScope() )->register();
		$this->container->get( CheckoutAddressPolicy::class )->register();
		$this->container->get( CheckoutAddressFollower::class )->register();
		$this->container->get( ChosenPlacePrefill::class )->register();
		\CetechDeliveryEngine\Presentation\Frontend\MatchingLocationFieldRenderer::leave_out_regions(
			fn ( string $country ): array => [] !== KnownTowns::former_regions( $country ) && $this->container->get( CanonicalLocationResolver::class )->country_has_usable_pack( $country ) ? KnownTowns::former_regions( $country ) : []
		);
		if ( $this->container->get( CartDeliverySelectionCapture::class )->is_capture_enabled() ) {
			$this->container->get( BasketPlace::class )->register();
			( new OrderAreaLine() )->register();
		}
		$this->container->get( CheckoutDeliveryPlanRenderer::class )->register();
		$this->container->get( ShippingPackageBuilder::class )->register();
		$this->container->get( CartFulfilmentPackagePresentation::class )->register();
		$this->container->get( SelectedOfferShippingIntegration::class )->register();
		$this->container->get( OrderDeliverySnapshotPersister::class )->register();
		$this->container->get( NativeShipmentPromiseRuntime::class )->register();
		$this->container->get( PaidOrderShipmentSubscriber::class )->register();
		$this->container->get( CodAwaitingShipmentSubscriber::class )->register();
		$this->container->get( OrderShipmentOperationsSubscriber::class )->register();
		$this->container->get( DeliveredOrderCompletionSubscriber::class )->register();
		$this->container->get( OrderShippingItemPresentationGuard::class )->register();
		( new WooCommerceOrderPrivateFields() )->register();
		$this->container->get( CustomerOrderDeliverySummaryRenderer::class )->register();
		$this->container->get( CustomerShipmentRenderer::class )->register();
		$this->container->get( PromiseShipmentSummaryRenderer::class )->register();
		$this->container->get( CustomerOrderDeliveryEmailSummaryRenderer::class )->register();
		$this->container->get( ShipmentStatusEmails::class )->register();

		if ( is_admin() ) {
			$this->container->get( OrderDeliverySnapshotAdminDisplay::class )->register();
			$this->container->get( DeliveryWorkEntrances::class )->register();
		}

		// M3–M8 lane modules add their hooks after the core runtime; each stays behind its own switch.
		Module\PluginModules::boot_all( $this->container, $this->modules() );

		$this->maybe_show_activation_notice();
	}

	public function container(): ServiceContainer {
		return $this->container;
	}

	/** Review and native placement share one complete, explicit store adoption. */
	private function register_quote_review_services(): void {
		$this->container->singleton( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class, static fn() => new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory() );
		$this->container->singleton( NativePromisePdpRuntime::class,
			static fn( ServiceContainer $c ) => new NativePromisePdpRuntime(
				$c->get( OperationConnectionFactory::class ), $c->get( PromiseQuotePlacementActivation::class ),
				$c->get( CustomerBrowsingLocationStore::class ), $c->get( ShopperDeliveryLocationPrecision::class )
			) );
		$this->container->singleton( PromiseQuoteComposition::class, static fn( ServiceContainer $c ) => new PromiseQuoteComposition( $c->get( OperationConnectionFactory::class ), $c->get( PromiseQuotePlacementActivation::class ) ) );
		$this->container->singleton( NativeCartQuoteEnvironment::class, static fn( ServiceContainer $c ) => $c->get( PromiseQuoteComposition::class )->environment() );
		$this->container->singleton( NativeCartQuoteSessionStore::class, static fn( ServiceContainer $c ) => new NativeCartQuoteSessionStore( $c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class ), [ $c->get( NativeCartQuoteEnvironment::class ), 'authorize' ] ) );
		$this->container->singleton( CartQuoteReviewService::class, static function ( ServiceContainer $c ): CartQuoteReviewService {
			$factory = $c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class );
			$environment = $c->get( NativeCartQuoteEnvironment::class );
			$authorize = [ $environment, 'authorize' ];
			return new CartQuoteService( $environment, new QuotePreparationGate( $factory, $authorize ), $c->get( NativeCartQuoteSessionStore::class ), $factory );
		} );
		$this->container->singleton( DeliveryQuoteSnapshotReader::class, static fn(): DeliveryQuoteSnapshotReader => new DeliveryQuoteSnapshotReader() );
		$this->container->singleton( QuoteAdoptionHint::class, static fn(): QuoteAdoptionHint => new QuoteAdoptionHint( [ QuotePlacementActivation::OPTION, PromiseQuotePlacementActivation::OPTION ] ) );
		$this->container->singleton( QuotePlacementActivation::class, static fn( ServiceContainer $c ) => new QuotePlacementActivation(
			$c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class ), static function () use ( $c ): bool {
				return $c->get( ClassicCheckoutRuntimeActivation::class )->is_active() && $c->get( FeatureFlags::class )->is_enabled( 'enable_blocks_adapter' )
					&& $c->get( WooCommerceShippingReadiness::class )->is_ready() && ( new \CetechDeliveryEngine\Infrastructure\Persistence\DeliveryQuoteReadiness() )->get_status()['ready'];
			},
			hint: static fn(): bool => $c->get( QuoteAdoptionHint::class )->may_be_active( QuotePlacementActivation::OPTION )
		) );
		$this->container->singleton( PromiseQuotePlacementActivation::class, static fn( ServiceContainer $c ) => new PromiseQuotePlacementActivation(
			$c->get( OperationConnectionFactory::class ),
			static fn(): bool => $c->get( QuotePlacementActivation::class )->active()
				&& RequiredPromiseSnapshotReadiness::supports( '3', 2, DeliveryQuoteSnapshotEnvelope::PROMISE_PROFILE, 1 )
				&& ( new PromiseStorageReadiness() )->get_status()['ready'],
			authorize: static fn( \CetechDeliveryEngine\Domain\Contracts\OperationIdentity $actor, \CetechDeliveryEngine\Domain\ServicePromise\Persistence\PromiseSiteBinding $binding, int $revision ): bool => $actor->site_id === $binding->site_id()
				&& $actor->site_id === ( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1 )
				&& 'service_promise.settings' === $actor->authority && 'user:' . get_current_user_id() === $actor->principal
				&& 'service_promise.adoption' === $actor->operation && 1 === $actor->operation_version
				&& 'promise-adoption:' . $binding->site_key() === $actor->target_key && $revision >= 0
				&& is_admin() && ! AdminPageAccess::current_user_is_restricted() && current_user_can( 'manage_delivery_settings' ),
			hint: static fn(): bool => $c->get( QuoteAdoptionHint::class )->may_be_active( PromiseQuotePlacementActivation::OPTION )
		) );
		$this->container->singleton( QuoteCartPlacementEvidenceReader::class, static fn( ServiceContainer $c ) => new QuoteCartPlacementEvidenceReader( $c->get( NativeCartQuoteEnvironment::class ), $c->get( NativeCartQuoteSessionStore::class ), $c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class ) ) );
		$this->container->singleton( QuoteNativeOrderStager::class, static fn( ServiceContainer $c ) => new QuoteNativeOrderStager( $c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class ) ) );
		$this->container->bind( QuoteSavedOrderPlacementEvidenceReader::class, static fn( ServiceContainer $c ) => new QuoteSavedOrderPlacementEvidenceReader( $c->get( OperationConnectionFactory::class ), $c->get( QuoteNativeOrderStager::class ), [ $c->get( QuotePlacementRuntime::class ), 'authorize_saved_order' ], promise_capture: $c->get( PromiseQuoteComposition::class )->capture_service() ) );
		$this->container->bind( ShipmentOriginalPromiseReferenceReader::class, static fn( ServiceContainer $c ) => new ShipmentOriginalPromiseReferenceReader( $c->get( QuoteSavedOrderPlacementEvidenceReader::class ) ) );
		$this->container->singleton( QuotePlacementRuntime::class, static fn( ServiceContainer $c ) => new QuotePlacementRuntime(
			$c->get( \CetechDeliveryEngine\Domain\Operation\OperationConnectionFactory::class ), $c->get( QuoteCartPlacementEvidenceReader::class ), $c->get( QuoteNativeOrderStager::class ), $c->get( EmergencyCheckoutQuoteValidator::class ),
			static fn(): bool => $c->get( QuotePlacementActivation::class )->requested() || $c->get( PromiseQuotePlacementActivation::class )->requested(),
			static function () use ( $c ): bool { $cart = function_exists( 'WC' ) ? WC()->cart : null; return \CetechDeliveryEngine\Application\EmergencyControl\EmergencyOwnership::Unmanaged !== $c->get( EmergencyOwnershipClassifier::class )->cart( $cart instanceof \WC_Cart ? $cart->get_cart() : [] ); },
			static fn( \WC_Order $order, \CetechDeliveryEngine\Domain\Contracts\RequestContext $request ) => $c->get( QuoteSavedOrderPlacementEvidenceReader::class )->read( $order, $request ),
			static function ( \CetechDeliveryEngine\Application\DeliveryQuote\QuotePlacementSavedEvidenceGuard $guard, \CetechDeliveryEngine\Application\DeliveryQuote\QuotePlacementEvidence $evidence ) use ( $c ) {
				$guard = new QuotePlacementCompositeGuard( $guard, $c->get( QuotePlacementActivation::class )->fence() );
				return 2 === $evidence->header()->format_version() && PromiseQuotePlacementActivation::PROFILE === $evidence->header()->profile()
					? new QuotePlacementCompositeGuard( $guard, $c->get( PromiseQuotePlacementActivation::class )->fence() ) : $guard;
			},
			null, null, static fn( \WC_Order $order, string $route ) => $c->get( EmergencyControlRuntime::class )->final_order_decision( $order, $route )
		) );
		$this->container->singleton( QuoteReviewRuntime::class, static fn( ServiceContainer $c ) => new QuoteReviewRuntime( $c->get( CartQuoteReviewService::class ), true, new \CetechDeliveryEngine\Presentation\Frontend\QuoteReviewRenderer(), [ $c->get( QuotePlacementActivation::class ), 'active' ] ) );
		$this->container->singleton( QuoteRateReferenceRuntime::class, static function ( ServiceContainer $c ): QuoteRateReferenceRuntime {
			$environment = $c->get( NativeCartQuoteEnvironment::class );
			$runtime = new QuoteRateReferenceRuntime( $environment, $c->get( NativeCartQuoteSessionStore::class ), true, [ $c->get( QuotePlacementActivation::class ), 'active' ] );
			$environment->set_rate_projection( $runtime );
			return $runtime;
		} );
		$this->container->singleton( QuotePlacementSettings::class, static fn( ServiceContainer $c ) => new QuotePlacementSettings( $c->get( QuotePlacementActivation::class ), $c->get( AdminActionHandler::class ) ) );
	}

	/** The shared guards remain registered independently of all old module flags. */
	private function register_emergency_control_services(): void {
		$this->container->singleton( EmergencyControlService::class,
			static fn(): EmergencyControlService => new EmergencyControlService(
				new \CetechDeliveryEngine\Infrastructure\WordPress\OperationConnectionFactory(),
				static fn( int $site, int $actor ): bool => $site === ( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1 )
					&& $actor === get_current_user_id() && is_admin() && ! AdminPageAccess::current_user_is_restricted() && current_user_can( 'manage_delivery_settings' )
			) );
		$this->container->singleton( EmergencyOwnershipLatch::class,
			static fn(): EmergencyOwnershipLatch => new EmergencyOwnershipLatch() );
		$this->container->singleton( EmergencyOwnershipClassifier::class,
			static fn( ServiceContainer $container ): EmergencyOwnershipClassifier => new EmergencyOwnershipClassifier(
				[ new LegacyProductDeliveryConfigurationSource( $container->get( ProductDeliveryRuleResolver::class ) ),
					new EcrProductDeliveryConfigurationSource( $container->get( EffectiveConfigurationResolver::class ), $container->get( EcrToRuntimeConfigurationAdapter::class ), $container->get( VariationRelationshipInspectorInterface::class ) ) ],
				$container->get( VariationRelationshipInspectorInterface::class ), new \CetechDeliveryEngine\Application\EmergencyControl\WpdbEmergencyConfigurationOwnershipProbe(),
				static function () use ( $container ): void { $container->get( EffectiveConfigurationResolver::class )->clearMemoization(); }
			) );
		$this->container->singleton( EmergencyCheckoutQuoteValidator::class,
			static fn( ServiceContainer $container ): EmergencyCheckoutQuoteValidator => new EmergencyCheckoutQuoteValidator(
				$container->get( ProductDeliveryConfigurationSourceInterface::class ), new ProductDeliveryOptionsBuilder( $container->get( DeliveryOfferRepositoryInterface::class ), $container->get( PickupLocationRepositoryInterface::class ) ),
				$container->get( PackageDestinationZoneResolver::class ), $container->get( RateQuoteEngine::class ), $container->get( OrderDeliverySnapshotReader::class ),
				static function () use ( $container ): void {
					$container->get( EffectiveConfigurationResolver::class )->clearMemoization();
					$container->get( DestinationZoneMatcher::class )->clearMemoization();
					$container->get( RateCardPriceRuleStore::class )->clear();
				}
			) );
		$this->container->singleton( EmergencyCheckoutAdmissionService::class,
			static fn( ServiceContainer $container ): EmergencyCheckoutAdmissionService => new EmergencyCheckoutAdmissionService(
				$container->get( EmergencyControlService::class ),
				$container->get( EmergencyOwnershipClassifier::class ),
				$container->get( QuotePlacementRuntime::class ),
				$container->get( EmergencyOwnershipLatch::class ),
				$container->get( QuotePlacementRuntime::class )
			) );
		$this->container->singleton( EmergencyControlRuntime::class,
			static fn( ServiceContainer $container ): EmergencyControlRuntime => new EmergencyControlRuntime(
				$container->get( EmergencyControlService::class ),
				$container->get( EmergencyOwnershipClassifier::class ),
				$container->get( EmergencyOwnershipLatch::class ),
				$container->get( EmergencyCheckoutAdmissionService::class )
			) );
		$this->container->singleton( EmergencyCheckoutHooks::class,
			static fn( ServiceContainer $container ): EmergencyCheckoutHooks => new EmergencyCheckoutHooks(
				$container->get( EmergencyControlRuntime::class )
			) );
		$this->container->singleton( EmergencyControlSettings::class,
			static fn( ServiceContainer $container ): EmergencyControlSettings => new EmergencyControlSettings(
				$container->get( EmergencyControlService::class ), $container->get( AdminActionHandler::class ),
				! ( defined( 'CETECH_DE_EMERGENCY_WRITER_DISABLED' ) && CETECH_DE_EMERGENCY_WRITER_DISABLED )
			) );
	}

	/** Protected P05 admin adapters reuse immutable lifecycle and current C07 truth. */
	private function register_promise_configuration_services(): void {
		$this->container->singleton( NativeShipmentPromiseRuntime::class,
			static fn( ServiceContainer $c ) => new NativeShipmentPromiseRuntime( $c->get( OperationConnectionFactory::class ), $c->get( ShipmentRepositoryInterface::class ), static fn(): bool => $c->get( FeatureFlags::class )->is_enabled( 'enable_shipment_records' ) ) );
		$this->container->singleton( PromiseShipmentSummaryRenderer::class,
			static fn( ServiceContainer $c ) => new PromiseShipmentSummaryRenderer( $c->get( ShipmentRepositoryInterface::class ), [ $c->get( NativeShipmentPromiseRuntime::class ), 'service_for_order' ], static fn(): bool => $c->get( FeatureFlags::class )->is_enabled( 'enable_shipment_records' ) && $c->get( FeatureFlags::class )->is_enabled( CustomerOrderDeliverySummaryBuilder::SUMMARY_FLAG ) ) );
		$this->container->singleton( NativePromiseConfigurationAuthority::class,
			static fn( ServiceContainer $c ) => new NativePromiseConfigurationAuthority(
				static function() use ( $c ): bool {
					$result = $c->get( EmergencyControlService::class )->read( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1 );
					return $result->available && null !== $result->state && $result->state->enabled();
				} ) );
		$this->container->singleton( PromiseConfigurationService::class,
			static fn( ServiceContainer $c ) => new PromiseConfigurationService(
				$c->get( OperationConnectionFactory::class ),
				$c->get( NativePromiseConfigurationAuthority::class ),
				$c->get( PromiseQuotePlacementActivation::class ) ) );
		$this->container->singleton( PromiseConfigurationPage::class,
			static fn( ServiceContainer $c ) => new PromiseConfigurationPage(
				$c->get( PromiseConfigurationService::class ), $c->get( AdminActionHandler::class ),
				new PromiseShipmentConfigurationService( $c->get( ShipmentRepositoryInterface::class ), [ $c->get( NativeShipmentPromiseRuntime::class ), 'service_for_order' ] ) ) );
	}

	private function register_services(): void {
		$this->register_emergency_control_services();
		$this->register_quote_review_services();
		$this->register_promise_configuration_services();
		$this->container->singleton(
			FeatureFlags::class,
			static fn (): FeatureFlags => new FeatureFlags()
		);

		$this->container->singleton(
			Logger::class,
			static fn (): Logger => new Logger()
		);

		$this->container->singleton(
			AdminNoticeManager::class,
			static fn (): AdminNoticeManager => new AdminNoticeManager()
		);

		$this->container->singleton(
			Requirements::class,
			static fn (): Requirements => new Requirements()
		);

		$this->container->singleton(
			Capabilities::class,
			static fn (): Capabilities => new Capabilities()
		);

		$this->container->singleton(
			WcfmVendorIsolation::class,
			static fn (): WcfmVendorIsolation => new WcfmVendorIsolation()
		);

		$this->container->singleton(
			RoleAccessService::class,
			static fn ( ServiceContainer $container ): RoleAccessService => new RoleAccessService(
				$container->get( WcfmVendorIsolation::class )->excluded_admin_role_slugs()
			)
		);

		$this->container->singleton(
			AdministratorAccessRecovery::class,
			static fn ( ServiceContainer $container ): AdministratorAccessRecovery => new AdministratorAccessRecovery(
				$container->get( Capabilities::class )
			)
		);

		$this->container->singleton(
			BlocksUsageDetector::class,
			static fn (): BlocksUsageDetector => new BlocksUsageDetector()
		);

		$this->container->singleton(
			BlocksStoreApiExtension::class,
			static fn ( ServiceContainer $container ): BlocksStoreApiExtension => new BlocksStoreApiExtension(
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( CartDeliverySelectionRevalidator::class ),
				$container->get( ShippingRateCalculationGate::class ),
				$container->get( CheckoutAddressPolicy::class ),
				$container->get( CartLineDeliveryPriceResolver::class ),
				$container->get( CheckoutAddressFollower::class )
			)
		);

		$this->container->singleton(
			CartLineDeliveryPriceResolver::class,
			static fn ( ServiceContainer $container ): CartLineDeliveryPriceResolver => new CartLineDeliveryPriceResolver(
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( LocationAwareDeliveryOptions::class )
			)
		);

		$this->container->singleton(
			BlocksCheckoutValidation::class,
			static fn ( ServiceContainer $container ): BlocksCheckoutValidation => new BlocksCheckoutValidation(
				$container->get( CheckoutDeliverySelectionValidator::class ),
				$container->get( BlocksStoreApiExtension::class ),
				$container->get( ShippingRateCalculationGate::class )
			)
		);

		$this->container->singleton(
			BlocksAddToCartBridge::class,
			static fn ( ServiceContainer $container ): BlocksAddToCartBridge => new BlocksAddToCartBridge(
				$container->get( CartDeliverySelectionCapture::class )
			)
		);

		$this->container->singleton(
			BlocksCheckoutAdapter::class,
			static fn ( ServiceContainer $container ): BlocksCheckoutAdapter => new BlocksCheckoutAdapter(
				$container->get( Requirements::class ),
				$container->get( BlocksStoreApiExtension::class ),
				$container->get( BlocksCheckoutValidation::class ),
				$container->get( BlocksAddToCartBridge::class ),
				$container->get( BlocksUsageDetector::class )
			)
		);

		$this->container->singleton(
			IntegrationRegistry::class,
			static function ( ServiceContainer $container ): IntegrationRegistry {
				$registry = new IntegrationRegistry();
				$registry->register( $container->get( BlocksCheckoutAdapter::class ) );

				return $registry;
			}
		);

		$this->container->singleton(
			IntegrationStatusCatalog::class,
			static fn ( ServiceContainer $container ): IntegrationStatusCatalog => new IntegrationStatusCatalog(
				$container->get( IntegrationRegistry::class ),
				$container->get( BlocksUsageDetector::class ),
				$container->get( BlocksCheckoutAdapter::class )
			)
		);

		$this->container->singleton(
			MigrationRunner::class,
			static function ( ServiceContainer $container ): MigrationRunner {
				$runner = new MigrationRunner( $container->get( Logger::class ) );
				$runner->set_migrations(
					MigrationDiscovery::discover(
						CETECH_DE_PATH . 'database/migrations',
						$container->get( Logger::class )
					)
				);

				return $runner;
			}
		);

		$this->register_repository_bindings();

		$this->container->singleton(
			HealthCheckRegistry::class,
			static fn ( ServiceContainer $container ): HealthCheckRegistry => new HealthCheckRegistry(
				$container->get( Requirements::class ),
				$container->get( FeatureFlags::class ),
				$container->get( IntegrationRegistry::class )
			)
		);

		$this->container->singleton(
			AdminNoticeService::class,
			static fn (): AdminNoticeService => new AdminNoticeService()
		);

		$this->container->singleton(
			AdminActionHandler::class,
			static fn ( ServiceContainer $container ): AdminActionHandler => new AdminActionHandler(
				$container->get( AdminNoticeService::class )
			)
		);

		$this->container->singleton(
			ConfigurationAuditLogger::class,
			static fn ( ServiceContainer $container ): ConfigurationAuditLogger => new ConfigurationAuditLogger(
				$container->get( AuditLogRepositoryInterface::class ),
				$container->get( Logger::class )
			)
		);

		$this->container->singleton(
			AdminRecordDependencyChecker::class,
			static fn ( ServiceContainer $container ): AdminRecordDependencyChecker => new AdminRecordDependencyChecker(
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			LogisticsProfileValidator::class,
			static fn (): LogisticsProfileValidator => new LogisticsProfileValidator()
		);

		$this->container->singleton(
			DeliveryOfferValidator::class,
			static fn (): DeliveryOfferValidator => new DeliveryOfferValidator()
		);

		$this->container->singleton(
			DestinationZoneValidator::class,
			static fn (): DestinationZoneValidator => new DestinationZoneValidator()
		);

		$this->container->singleton(
			DestinationRuleValidator::class,
			static fn (): DestinationRuleValidator => new DestinationRuleValidator()
		);

		$this->container->singleton(
			PickupLocationValidator::class,
			static fn (): PickupLocationValidator => new PickupLocationValidator()
		);

		$this->container->singleton(
			SupplierValidator::class,
			static fn (): SupplierValidator => new SupplierValidator()
		);

		$this->container->singleton(
			OriginValidator::class,
			static fn ( ServiceContainer $container ): OriginValidator => new OriginValidator(
				$container->get( SupplierRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			RateCardValidator::class,
			static fn ( ServiceContainer $container ): RateCardValidator => new RateCardValidator(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			WooCommerceStateCatalogInterface::class,
			static fn (): WooCommerceStateCatalogInterface => new WooCommerceStateCatalog()
		);

		$this->container->singleton(
			RegionCodeLabelMatcher::class,
			static fn ( ServiceContainer $container ): RegionCodeLabelMatcher => new RegionCodeLabelMatcher(
				$container->get( WooCommerceStateCatalogInterface::class )
			)
		);

		$this->container->singleton(
			DestinationZoneMatcher::class,
			static fn ( ServiceContainer $container ): DestinationZoneMatcher => new DestinationZoneMatcher(
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( RegionCodeLabelMatcher::class ),
				$container->get( CoverageGroupMatcher::class ),
				$container->get( CanonicalLocationResolver::class )
			)
		);

		$this->container->singleton(
			PackageDestinationZoneResolver::class,
			static fn ( ServiceContainer $container ): PackageDestinationZoneResolver => new PackageDestinationZoneResolver(
				$container->get( DestinationZoneMatcher::class ),
				$container->get( CheckoutRegionMap::class )
			)
		);

		$this->container->singleton(
			CheckoutRegionMap::class,
			static fn ( ServiceContainer $container ): CheckoutRegionMap => new CheckoutRegionMap(
				$container->get( CanonicalLocationResolver::class ),
				( new WpdbTownRegions() )->of( ... )
			)
		);

		$this->container->singleton(
			DestinationZoneTestMatcher::class,
			static fn ( ServiceContainer $container ): DestinationZoneTestMatcher => new DestinationZoneTestMatcher(
				$container->get( DestinationZoneMatcher::class )
			)
		);

		$this->container->singleton(
			AdminRateCardTester::class,
			static fn ( ServiceContainer $container ): AdminRateCardTester => new AdminRateCardTester(
				$container->get( RateCardRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			RateQuoteEngine::class,
			static fn ( ServiceContainer $container ): RateQuoteEngine => new RateQuoteEngine(
				$container->get( RateCardRepositoryInterface::class ),
				// The dates are looked up only for a charge that is closed on days without delivery.
				static fn ( RateQuoteRequest $request, \DateTimeImmutable $at ): ?bool => $container->has( PromiseDateProvider::class )
					? ( new SameDayArrival( $container->get( PromiseDateProvider::class ) ) )( $request, $at )
					: null
			)
		);

		$this->container->singleton(
			ProductTargetResolver::class,
			static fn ( ServiceContainer $container ): ProductTargetResolver => new ProductTargetResolver(
				$container->get( Requirements::class )
			)
		);

		$this->container->singleton(
			ProductDeliveryRuleResolver::class,
			static fn ( ServiceContainer $container ): ProductDeliveryRuleResolver => new ProductDeliveryRuleResolver(
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( ProductTargetResolver::class )
			)
		);

		$this->container->singleton(
			ProductDeliveryRuleValidator::class,
			static fn ( ServiceContainer $container ): ProductDeliveryRuleValidator => new ProductDeliveryRuleValidator(
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( ProductTargetResolver::class )
			)
		);

		$this->container->singleton(
			ConfigurationHealthChecker::class,
			static fn ( ServiceContainer $container ): ConfigurationHealthChecker => new ConfigurationHealthChecker(
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( ProductTargetResolver::class ),
				$container->get( FeatureFlags::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				new UnmeasuredProducts(),
				$container->get( WooCommerceShippingReadiness::class )
			)
		);

		$this->container->singleton(
			ProductDeliveryOptionsBuilder::class,
			static fn ( ServiceContainer $container ): ProductDeliveryOptionsBuilder => new ProductDeliveryOptionsBuilder(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class )
			)
		);
		$this->container->singleton(
			'promise.public_options_builder',
			static fn( ServiceContainer $container ): ProductDeliveryOptionsBuilder => new ProductDeliveryOptionsBuilder(
				$container->get( DeliveryOfferRepositoryInterface::class ), $container->get( PickupLocationRepositoryInterface::class ),
				[ $container->get( NativePromisePdpRuntime::class ), 'decorate' ]
			)
		);

		$this->container->singleton(
			ProductDeliverySelectionValidator::class,
			static fn ( ServiceContainer $container ): ProductDeliverySelectionValidator => new ProductDeliverySelectionValidator(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ),
				$container->get( ProductDeliveryOptionsBuilder::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CustomerBrowsingLocationStore::class,
			static fn ( ServiceContainer $container ): CustomerBrowsingLocationStore => new CustomerBrowsingLocationStore(
				$container->get( CanonicalLocationResolver::class )
			)
		);

		$this->container->singleton(
			LocationOfferQuoteProbe::class,
			static fn ( ServiceContainer $container ): LocationOfferQuoteProbe => new LocationOfferQuoteProbe(
				$container->get( PackageDestinationZoneResolver::class ),
				$container->get( RateQuoteEngine::class )
			)
		);

		$this->container->singleton(
			ProductPageDeliveryPriceQuote::class,
			static fn ( ServiceContainer $container ): ProductPageDeliveryPriceQuote => new ProductPageDeliveryPriceQuote(
				$container->get( SelectedOfferShippingRateCalculator::class ),
				$container->get( ProductDeliverySelectionValidator::class )
			)
		);

		$this->container->singleton(
			LocationAwareDeliveryOptions::class,
			static fn ( ServiceContainer $container ): LocationAwareDeliveryOptions => new LocationAwareDeliveryOptions(
				$container->get( LocationOfferQuoteProbe::class ),
				$container->get( ProductPageDeliveryPriceQuote::class ),
				$container->get( ShopperDeliveryLocationPrecision::class )
			)
		);

		$this->container->singleton(
			CartDeliverySelectionCapture::class,
			static fn ( ServiceContainer $container ): CartDeliverySelectionCapture => new CartDeliverySelectionCapture(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ),
				$container->get( ProductDeliveryOptionsBuilder::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( CustomerBrowsingLocationStore::class ),
				$container->get( LocationOfferQuoteProbe::class ),
				$container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		// Read-only option presenters have a separate instance; only the base capture registers hooks.
		$this->container->singleton(
			'promise.public_options_assessment',
			static fn( ServiceContainer $container ): CartDeliverySelectionCapture => new CartDeliverySelectionCapture(
				$container->get( FeatureFlags::class ), $container->get( Requirements::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ), $container->get( 'promise.public_options_builder' ),
				$container->get( ProductDeliverySelectionValidator::class ), $container->get( CustomerBrowsingLocationStore::class ),
				$container->get( LocationOfferQuoteProbe::class ), $container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CartDeliverySelectionRevalidator::class,
			static fn ( ServiceContainer $container ): CartDeliverySelectionRevalidator => new CartDeliverySelectionRevalidator(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CartDeliverySelectionReconciler::class,
			static fn ( ServiceContainer $container ): CartDeliverySelectionReconciler => new CartDeliverySelectionReconciler(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CartCustomerContextMutationService::class,
			static fn ( ServiceContainer $container ): CartCustomerContextMutationService => new CartCustomerContextMutationService(
				$container->get( CartDeliverySelectionReconciler::class )
			)
		);

		$this->container->singleton(
			ApplyCustomerContextToEligibleLinesService::class,
			static fn ( ServiceContainer $container ): ApplyCustomerContextToEligibleLinesService => new ApplyCustomerContextToEligibleLinesService(
				$container->get( CartCustomerContextMutationService::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( LocationOfferQuoteProbe::class ),
				$container->get( CheckoutRegionMap::class )
			)
		);

		$this->container->singleton(
			DeliveryChoiceForPlace::class,
			static fn ( ServiceContainer $container ): DeliveryChoiceForPlace => new DeliveryChoiceForPlace(
				static fn ( int $product_id, int $variation_id ): array => $container->get( CartDeliverySelectionCapture::class )->assess_product_selection( $product_id, $variation_id )['options'] ?? [],
				$container->get( LocationAwareDeliveryOptions::class )
			)
		);

		$this->container->singleton(
			CartCustomerContextEditorService::class,
			static fn ( ServiceContainer $container ): CartCustomerContextEditorService => new CartCustomerContextEditorService(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartCustomerContextMutationService::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( ApplyCustomerContextToEligibleLinesService::class ),
				$container->get( EmergencyControlRuntime::class ),
				$container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( DeliveryChoiceForPlace::class )
			)
		);

		$this->container->singleton(
			MatchingLocationOptionsEndpoint::class,
			static fn ( ServiceContainer $container ): MatchingLocationOptionsEndpoint => new MatchingLocationOptionsEndpoint(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( 'promise.public_options_assessment' ),
				$container->get( LocationAwareDeliveryOptions::class ),
				$container->get( CustomerBrowsingLocationStore::class ),
				$container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CartCustomerContextEditorRenderer::class,
			static fn ( ServiceContainer $container ): CartCustomerContextEditorRenderer => new CartCustomerContextEditorRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( CartLineDeliveryPriceResolver::class ),
				$container->get( DeliveryChoiceForPlace::class )
			)
		);

		$this->container->singleton(
			BlocksCartContextCommandHandler::class,
			static fn ( ServiceContainer $container ): BlocksCartContextCommandHandler => new BlocksCartContextCommandHandler(
				$container->get( CartCustomerContextEditorService::class ),
				$container->get( CartCustomerContextMutationService::class ),
				$container->get( ApplyCustomerContextToEligibleLinesService::class ),
				$container->get( CheckoutAddressPolicy::class )
			)
		);

		$this->container->singleton(
			CartDeliveryReselectionService::class,
			static fn ( ServiceContainer $container ): CartDeliveryReselectionService => new CartDeliveryReselectionService(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( CartDeliverySelectionReconciler::class ),
				$container->get( BlocksCartContextCommandHandler::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			CartDeliveryReselectionRenderer::class,
			static fn ( ServiceContainer $container ): CartDeliveryReselectionRenderer => new CartDeliveryReselectionRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartDeliverySelectionCapture::class )
			)
		);

		$this->container->singleton(
			CheckoutDeliverySelectionValidator::class,
			static fn ( ServiceContainer $container ): CheckoutDeliverySelectionValidator => new CheckoutDeliverySelectionValidator(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( CartDeliverySelectionRevalidator::class ),
				$container->get( LocationOfferQuoteProbe::class ),
				$container->get( EmergencyControlRuntime::class ),
				$container->get( CheckoutAddressFollower::class )
			)
		);

		$this->container->singleton(
			CheckoutAddressFollower::class,
			static fn ( ServiceContainer $container ): CheckoutAddressFollower => new CheckoutAddressFollower(
				$container->get( CheckoutAddressPolicy::class ),
				$container->get( ApplyCustomerContextToEligibleLinesService::class ),
				$container->get( CartCustomerContextMutationService::class ),
				$container->get( EmergencyControlRuntime::class )->follow_moved_lines( ... )
			)
		);

		$this->container->singleton(
			DeliveryPriceConfirmation::class,
			static fn ( ServiceContainer $container ): DeliveryPriceConfirmation => new DeliveryPriceConfirmation(
				$container->get( ShippingRateCalculationGate::class ),
				[ $container->get( QuotePlacementActivation::class ), 'requested' ]
			)
		);

		$this->container->singleton(
			CheckoutDeliveryPlanRenderer::class,
			static fn ( ServiceContainer $container ): CheckoutDeliveryPlanRenderer => new CheckoutDeliveryPlanRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CartLineDeliveryPriceResolver::class )
			)
		);

		$this->container->singleton(
			CheckoutAddressCanonicalizer::class,
			static fn ( ServiceContainer $container ): CheckoutAddressCanonicalizer => new CheckoutAddressCanonicalizer(
				$container->get( CanonicalLocationResolver::class ),
				$container->get( WooCommerceStateCatalogInterface::class ),
				$container->get( CheckoutRegionMap::class )
			)
		);

		$this->container->singleton(
			CheckoutAddressPolicy::class,
			static fn ( ServiceContainer $container ): CheckoutAddressPolicy => new CheckoutAddressPolicy(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CheckoutAddressCanonicalizer::class ),
				$container->get( CheckoutRegionMap::class )
			)
		);

		$this->container->singleton(
			ShippingRateCalculationGate::class,
			static fn ( ServiceContainer $container ): ShippingRateCalculationGate => new ShippingRateCalculationGate(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class )
			)
		);

		$this->container->singleton(
			SelectedOfferShippingRateCalculator::class,
			static fn ( ServiceContainer $container ): SelectedOfferShippingRateCalculator => new SelectedOfferShippingRateCalculator(
				$container->get( ShippingRateCalculationGate::class ),
				$container->get( PackageDestinationZoneResolver::class ),
				new DefaultCartLineShippingAssessor(
					$container->get( CartDeliverySelectionCapture::class ),
					$container->get( CartDeliverySelectionRevalidator::class )
				),
				$container->get( RateQuoteEngine::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( Logger::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			ShippingPackageBuilder::class,
			static fn ( ServiceContainer $container ): ShippingPackageBuilder => new ShippingPackageBuilder(
				$container->get( ShippingRateCalculationGate::class ),
				$container->get( CartDeliverySelectionCapture::class ),
				$container->get( EmergencyControlRuntime::class ),
				$container->get( PriceRuleCartState::class )
			)
		);

		$this->container->singleton(
			CartFulfilmentPackagePresentation::class,
			static fn (): CartFulfilmentPackagePresentation => new CartFulfilmentPackagePresentation()
		);

		$this->container->singleton(
			SelectedOfferShippingIntegration::class,
			static fn ( ServiceContainer $container ): SelectedOfferShippingIntegration => new SelectedOfferShippingIntegration(
				$container->get( ShippingRateCalculationGate::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			OrderDeliverySnapshotGate::class,
			static fn ( ServiceContainer $container ): OrderDeliverySnapshotGate => new OrderDeliverySnapshotGate(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ShippingRateCalculationGate::class )
			)
		);

		$this->container->singleton(
			OrderDeliverySnapshotBuilder::class,
			static fn ( ServiceContainer $container ): OrderDeliverySnapshotBuilder => new OrderDeliverySnapshotBuilder(
				$container->get( CartDeliverySelectionRevalidator::class ),
				$container->get( PackageDestinationZoneResolver::class ),
				$container->get( SelectedOfferShippingRateCalculator::class ),
				$container->get( RateQuoteEngine::class ),
				$container->get( DeliveryOfferRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			OrderDeliverySnapshotPersister::class,
			static fn ( ServiceContainer $container ): OrderDeliverySnapshotPersister => new OrderDeliverySnapshotPersister(
				$container->get( OrderDeliverySnapshotGate::class ),
				$container->get( OrderDeliverySnapshotBuilder::class ),
				$container->get( Logger::class )
			)
		);

		$this->container->singleton(
			OrderDeliverySnapshotReader::class,
			static fn (): OrderDeliverySnapshotReader => new OrderDeliverySnapshotReader()
		);

		$this->container->singleton(
			HistoricalShipmentPlanner::class,
			// M3: a group's frozen promise (order meta) becomes the shipment's original estimate.
			// PromiseRulesModule binds FrozenShipmentEstimate; with the switch off its reader is the
			// Null one, so the planner keeps its M2 estimate text.
			static fn ( ServiceContainer $container ): HistoricalShipmentPlanner => new HistoricalShipmentPlanner(
				$container->has( FrozenShipmentEstimate::class ) ? $container->get( FrozenShipmentEstimate::class ) : null
			)
		);

		$this->container->singleton(
			HistoricalOrderShipmentContextFactory::class,
			static fn ( ServiceContainer $container ): HistoricalOrderShipmentContextFactory => new HistoricalOrderShipmentContextFactory(
				$container->get( OrderDeliverySnapshotReader::class ),
				$container->get( FeatureFlags::class )
			)
		);

		$this->container->singleton(
			ShipmentCreationFailureStore::class,
			static fn (): ShipmentCreationFailureStore => new ShipmentCreationFailureStore()
		);

		$this->container->singleton(
			CodAwaitingShipmentStore::class,
			static fn (): CodAwaitingShipmentStore => new CodAwaitingShipmentStore()
		);

		$this->container->singleton(
			CashOnDeliveryGateways::class,
			static fn (): CashOnDeliveryGateways => new CashOnDeliveryGateways()
		);

		$this->container->singleton(
			CodAwaitingShipmentEvaluator::class,
			static fn ( ServiceContainer $container ): CodAwaitingShipmentEvaluator => new CodAwaitingShipmentEvaluator(
				$container->get( FeatureFlags::class ),
				$container->get( HistoricalOrderShipmentContextFactory::class ),
				$container->get( HistoricalShipmentPlanner::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( CodAwaitingShipmentStore::class ),
				$container->get( CashOnDeliveryGateways::class )
			)
		);

		$this->container->singleton(
			ShipmentService::class,
			static fn ( ServiceContainer $container ): ShipmentService => new ShipmentService(
				$container->get( FeatureFlags::class ),
				$container->get( HistoricalOrderShipmentContextFactory::class ),
				$container->get( HistoricalShipmentPlanner::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( ShipmentCreationFailureStore::class ),
				$container->get( AuditLogRepositoryInterface::class ),
				$container->get( Logger::class ),
				$container->get( CodAwaitingShipmentEvaluator::class ),
				$container->get( NativeShipmentPromiseRuntime::class )
			)
		);

		$this->container->singleton(
			ManualShipmentCreationPreviewFactory::class,
			static fn ( ServiceContainer $container ): ManualShipmentCreationPreviewFactory => new ManualShipmentCreationPreviewFactory(
				$container->get( FeatureFlags::class ),
				$container->get( HistoricalOrderShipmentContextFactory::class ),
				$container->get( HistoricalShipmentPlanner::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( CodAwaitingShipmentEvaluator::class )
			)
		);

		$this->container->singleton(
			PaidOrderShipmentSubscriber::class,
			static fn ( ServiceContainer $container ): PaidOrderShipmentSubscriber => new PaidOrderShipmentSubscriber(
				$container->get( ShipmentService::class ),
				$container->get( NativeShipmentPromiseRuntime::class )
			)
		);

		$this->container->singleton(
			CodAwaitingShipmentSubscriber::class,
			static fn ( ServiceContainer $container ): CodAwaitingShipmentSubscriber => new CodAwaitingShipmentSubscriber(
				$container->get( CodAwaitingShipmentEvaluator::class )
			)
		);

		$this->container->singleton(
			ShipmentOperationsIssueStore::class,
			static fn (): ShipmentOperationsIssueStore => new ShipmentOperationsIssueStore()
		);

		$this->container->singleton(
			ShipmentStatusService::class,
			static fn ( ServiceContainer $container ): ShipmentStatusService => new ShipmentStatusService(
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( ShipmentOperationsIssueStore::class )
			)
		);

		$this->container->singleton(
			ShipmentEtaService::class,
			static fn ( ServiceContainer $container ): ShipmentEtaService => new ShipmentEtaService(
				$container->get( ShipmentRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			OrderShipmentOperationsSubscriber::class,
			static fn ( ServiceContainer $container ): OrderShipmentOperationsSubscriber => new OrderShipmentOperationsSubscriber(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( ShipmentStatusService::class ),
				new ShipmentRefundInspector(),
				$container->get( ShipmentOperationsIssueStore::class )
			)
		);

		$this->container->singleton(
			DeliveredOrderCompletionSubscriber::class,
			static fn ( ServiceContainer $container ): DeliveredOrderCompletionSubscriber => new DeliveredOrderCompletionSubscriber(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( CodAwaitingShipmentEvaluator::class ),
				new ShipmentRefundInspector()
			)
		);

		$this->container->singleton(
			ShipmentOperationsIssueQuery::class,
			static fn ( ServiceContainer $container ): ShipmentOperationsIssueQuery => new ShipmentOperationsIssueQuery(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( ShipmentOperationsIssueStore::class )
			)
		);

		$this->container->singleton(
			ShipmentCreationIssueQuery::class,
			static fn ( ServiceContainer $container ): ShipmentCreationIssueQuery => new ShipmentCreationIssueQuery(
				$container->get( ShipmentCreationFailureStore::class )
			)
		);

		$this->container->singleton(
			CodAwaitingShipmentQuery::class,
			static fn ( ServiceContainer $container ): CodAwaitingShipmentQuery => new CodAwaitingShipmentQuery(
				$container->get( CodAwaitingShipmentStore::class ),
				$container->get( CodAwaitingShipmentEvaluator::class )
			)
		);

		$this->container->singleton(
			ShipmentActivityCursor::class,
			static fn ( ServiceContainer $container ): ShipmentActivityCursor => new ShipmentActivityCursor(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ShipmentWorkspaceQuery::class,
			static fn ( ServiceContainer $container ): ShipmentWorkspaceQuery => new ShipmentWorkspaceQuery(
				$container->get( ShipmentRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ShipmentTrackingService::class,
			static fn ( ServiceContainer $container ): ShipmentTrackingService => new ShipmentTrackingService(
				$container->get( ShipmentRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			CustomerShipmentQuery::class,
			static fn ( ServiceContainer $container ): CustomerShipmentQuery => new CustomerShipmentQuery(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			OrderDeliverySnapshotIntegrity::class,
			static fn (): OrderDeliverySnapshotIntegrity => new OrderDeliverySnapshotIntegrity()
		);

		$this->container->singleton(
			OrderDeliverySnapshotAdminDisplay::class,
			static fn ( ServiceContainer $container ): OrderDeliverySnapshotAdminDisplay => new OrderDeliverySnapshotAdminDisplay(
				$container->get( OrderDeliverySnapshotReader::class ),
				$container->get( OrderDeliverySnapshotIntegrity::class )
			)
		);

		$this->container->singleton(
			OrderShippingItemPresentationGuard::class,
			static fn (): OrderShippingItemPresentationGuard => new OrderShippingItemPresentationGuard()
		);

		$this->container->singleton(
			CustomerOrderDeliverySummaryBuilder::class,
			static fn ( ServiceContainer $container ): CustomerOrderDeliverySummaryBuilder => new CustomerOrderDeliverySummaryBuilder(
				$container->get( OrderDeliverySnapshotReader::class ),
				$container->get( OrderDeliverySnapshotIntegrity::class )
			)
		);

		$this->container->singleton(
			CustomerOrderDeliverySummaryRenderer::class,
			static fn ( ServiceContainer $container ): CustomerOrderDeliverySummaryRenderer => new CustomerOrderDeliverySummaryRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CustomerOrderDeliverySummaryBuilder::class ),
				$container->get( CustomerShipmentQuery::class )
			)
		);

		$this->container->singleton(
			CustomerShipmentRenderer::class,
			static fn ( ServiceContainer $container ): CustomerShipmentRenderer => new CustomerShipmentRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CustomerShipmentQuery::class )
			)
		);

		$this->container->singleton(
			CustomerOrderDeliveryEmailSummaryRenderer::class,
			static fn ( ServiceContainer $container ): CustomerOrderDeliveryEmailSummaryRenderer => new CustomerOrderDeliveryEmailSummaryRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( CustomerOrderDeliverySummaryBuilder::class )
			)
		);

		$this->container->singleton(
			ShipmentStatusEmails::class,
			static fn ( ServiceContainer $container ): ShipmentStatusEmails => new ShipmentStatusEmails(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				new ShipmentStatusEmailContent(
					$container->get( ShipmentRepositoryInterface::class ),
					$container->get( CustomerOrderDeliverySummaryBuilder::class ),
					$container->get( CashOnDeliveryGateways::class )
				)
			)
		);

		$this->container->singleton(
			ProductDeliverySelectorRenderer::class,
			static fn ( ServiceContainer $container ): ProductDeliverySelectorRenderer => new ProductDeliverySelectorRenderer(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ),
				$container->get( 'promise.public_options_builder' ),
				$container->get( CustomerBrowsingLocationStore::class ),
				$container->get( LocationAwareDeliveryOptions::class ),
				$container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( EmergencyControlRuntime::class ),
				$container->get( ServedPlaces::class )
			)
		);

		$this->container->singleton(
			VariableDeliverySelectorAssets::class,
			static fn ( ServiceContainer $container ): VariableDeliverySelectorAssets => new VariableDeliverySelectorAssets(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class )
			)
		);

		$this->container->singleton(
			VariationDeliveryOptionsEndpoint::class,
			static fn ( ServiceContainer $container ): VariationDeliveryOptionsEndpoint => new VariationDeliveryOptionsEndpoint(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( ProductDeliveryConfigurationSourceInterface::class ),
				$container->get( 'promise.public_options_builder' ),
				$container->get( VariationRelationshipInspectorInterface::class ),
				$container->get( LocationAwareDeliveryOptions::class ),
				$container->get( ShopperDeliveryLocationPrecision::class ),
				$container->get( EmergencyControlRuntime::class )
			)
		);

		$this->container->singleton(
			LogisticsProfilesPage::class,
			static fn ( ServiceContainer $container ): LogisticsProfilesPage => new LogisticsProfilesPage(
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( LogisticsProfileValidator::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class )
			)
		);

		$this->container->singleton(
			DeliveryOffersPage::class,
			static fn ( ServiceContainer $container ): DeliveryOffersPage => new DeliveryOffersPage(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DeliveryOfferValidator::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class )
			)
		);

		$this->container->singleton(
			DestinationZonesPage::class,
			static fn ( ServiceContainer $container ): DestinationZonesPage => new DestinationZonesPage(
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( DestinationZoneValidator::class ),
				$container->get( DestinationRuleValidator::class ),
				$container->get( DestinationZoneTestMatcher::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( CanonicalLocationResolver::class ),
				$container->get( CoverageConfigurationValidator::class )
			)
		);

		$this->container->singleton(
			LocationPacksPage::class,
			static fn ( ServiceContainer $container ): LocationPacksPage => new LocationPacksPage(
				$container->get( GeographyPackService::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( Schema6CoverageUpgradeService::class ),
				new LocalPlaceNames(
					$container->get( CanonicalLocationRepositoryInterface::class ),
					$container->get( LocationAliasRepositoryInterface::class ),
					new WpdbStaffPlaceNameStore(
						$container->get( LocationAliasRepositoryInterface::class ),
						$container->get( CanonicalLocationRepositoryInterface::class )
					),
					$container->get( GeographyPackService::class )
				),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( CheckoutRegionMap::class )
			)
		);

		$this->container->singleton(
			PickupLocationsPage::class,
			static fn ( ServiceContainer $container ): PickupLocationsPage => new PickupLocationsPage(
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( PickupLocationValidator::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class ),
				$container->has( PickupScheduleSection::class ) ? $container->get( PickupScheduleSection::class ) : null
			)
		);

		$this->container->singleton(
			SuppliersOriginsPage::class,
			static fn ( ServiceContainer $container ): SuppliersOriginsPage => new SuppliersOriginsPage(
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( SupplierValidator::class ),
				$container->get( OriginValidator::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class )
			)
		);

		$this->container->singleton(
			RateCardsPage::class,
			static fn ( ServiceContainer $container ): RateCardsPage => new RateCardsPage(
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( RateCardValidator::class ),
				$container->get( AdminRateCardTester::class ),
				$container->get( RateQuoteEngine::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class )
			)
		);

		$this->container->singleton(
			ProductDeliveryRulesPage::class,
			static fn ( ServiceContainer $container ): ProductDeliveryRulesPage => new ProductDeliveryRulesPage(
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( ProductDeliveryRuleValidator::class ),
				$container->get( ProductDeliveryRuleResolver::class ),
				$container->get( ProductDeliverySelectionValidator::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationAuditLogger::class ),
				$container->get( AdminRecordDependencyChecker::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class ),
				$container->get( CatalogInheritanceClassifier::class )
			)
		);

		$this->container->singleton(
			ScopedConfigurationSubmissionParser::class,
			static fn (): ScopedConfigurationSubmissionParser => new ScopedConfigurationSubmissionParser()
		);

		$this->container->singleton(
			ProductVariationScopeGuard::class,
			static fn ( ServiceContainer $container ): ProductVariationScopeGuard => new ProductVariationScopeGuard(
				$container->get( ProductTargetResolver::class )
			)
		);

		$this->container->singleton(
			EntityLabelResolver::class,
			static fn ( ServiceContainer $container ): EntityLabelResolver => new EntityLabelResolver(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			LegacyCategoryConfigurationInspector::class,
			static fn ( ServiceContainer $container ): LegacyCategoryConfigurationInspector => new LegacyCategoryConfigurationInspector(
				$container->get( ProductDeliveryRuleRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ScopedConfigurationAuthorization::class,
			static fn (): ScopedConfigurationAuthorization => new ScopedConfigurationAuthorization()
		);

		$this->container->singleton(
			ScopedConfigurationAdminService::class,
			static fn ( ServiceContainer $container ): ScopedConfigurationAdminService => new ScopedConfigurationAdminService(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( EffectiveConfigurationResolver::class ),
				$container->get( ScopedConfigurationSubmissionParser::class ),
				$container->get( ProductVariationScopeGuard::class ),
				$container->get( EntityLabelResolver::class ),
				$container->get( LegacyCategoryConfigurationInspector::class ),
				$container->get( ConfigurationAuditLogger::class )
			)
		);

		$this->container->singleton(
			ScopedConfigurationAdminAssets::class,
			static fn (): ScopedConfigurationAdminAssets => new ScopedConfigurationAdminAssets()
		);

		$this->container->singleton(
			ScopedConfigurationPage::class,
			static fn ( ServiceContainer $container ): ScopedConfigurationPage => new ScopedConfigurationPage(
				$container->get( ScopedConfigurationAdminService::class ),
				$container->get( ProductTargetResolver::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ScopedConfigurationAuthorization::class ),
				$container->get( SiteWideDefaultsService::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class )
			)
		);

		$this->container->singleton(
			EffectiveConfigurationPreviewPage::class,
			static fn ( ServiceContainer $container ): EffectiveConfigurationPreviewPage => new EffectiveConfigurationPreviewPage(
				$container->get( ScopedConfigurationAdminService::class ),
				$container->get( ProductTargetResolver::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ScopedConfigurationAuthorization::class ),
				$container->get( OperationalReadinessAssessor::class ),
				$container->get( CatalogIndexInterface::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class ),
				$container->get( OperationalStateService::class )
			)
		);

		$this->container->singleton(
			PreviewVariationsEndpoint::class,
			static fn ( ServiceContainer $container ): PreviewVariationsEndpoint => new PreviewVariationsEndpoint(
				$container->get( CatalogIndexInterface::class ),
				$container->get( ScopedConfigurationAuthorization::class )
			)
		);

		$this->container->singleton(
			DeliverySettingsHomePage::class,
			static fn ( ServiceContainer $container ): DeliverySettingsHomePage => new DeliverySettingsHomePage(
				$container->get( SiteWideDefaultsService::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( SiteWideDefaultSummary::class ),
				$container->get( NeedsAttentionQuery::class ),
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( EntityLabelResolver::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( NeedsAttentionSnapshotService::class )
			)
		);

		$this->container->singleton(
			ProductExceptionsPage::class,
			static fn ( ServiceContainer $container ): ProductExceptionsPage => new ProductExceptionsPage(
				$container->get( ProductExceptionsQuery::class ),
				$container->get( SiteWideDefaultsService::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ProductTargetResolver::class ),
				$container->get( ScopedConfigurationAuthorization::class ),
				$container->get( ScopedConfigurationAdminService::class )
			)
		);

		$this->container->singleton(
			NeedsAttentionPage::class,
			static fn ( ServiceContainer $container ): NeedsAttentionPage => new NeedsAttentionPage(
				$container->get( NeedsAttentionQuery::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( OperationalStateService::class ),
				$container->get( ShipmentCreationIssueQuery::class ),
				$container->get( ShipmentService::class ),
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentOperationsIssueQuery::class ),
				$container->get( NeedsAttentionCountQuery::class ),
				$container->get( CodAwaitingShipmentQuery::class ),
				$container->get( BulkStaleJobQuery::class ),
				$container->get( NeedsAttentionSnapshotService::class )
			)
		);

		$this->container->singleton(
			ShipmentsPage::class,
			static fn ( ServiceContainer $container ): ShipmentsPage => new ShipmentsPage(
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentWorkspaceQuery::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ShipmentTrackingService::class ),
				$container->get( ShipmentStatusService::class ),
				$container->get( ShipmentEtaService::class ),
				$container->get( ShipmentActivityCursor::class ),
				$container->get( ShipmentService::class ),
				$container->get( ManualShipmentCreationPreviewFactory::class ),
				$container->get( DeliveryWorkQuery::class )
			)
		);

		$this->container->singleton(
			DeliveryWorkQuery::class,
			static fn ( ServiceContainer $container ): DeliveryWorkQuery => new DeliveryWorkQuery(
				new WpdbDeliveryWorkReader(),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( ShipmentWorkspaceQuery::class )
			)
		);

		$this->container->singleton(
			DeliveryWorkPage::class,
			static fn ( ServiceContainer $container ): DeliveryWorkPage => new DeliveryWorkPage(
				$container->get( FeatureFlags::class ),
				$container->get( DeliveryWorkQuery::class ),
				$container->get( CodAwaitingShipmentQuery::class ),
				$container->get( ShipmentCreationIssueQuery::class ),
				$container->get( AdminActionHandler::class )
			)
		);

		$this->container->singleton(
			DeliveryWorkEntrances::class,
			static fn ( ServiceContainer $container ): DeliveryWorkEntrances => new DeliveryWorkEntrances(
				$container->get( DeliveryWorkPage::class ),
				$container->get( DeliveryWorkQuery::class ),
				$container->get( ShipmentRepositoryInterface::class ),
				$container->get( CodAwaitingShipmentEvaluator::class )
			)
		);

		$this->container->singleton(
			TodaysDeliveriesPage::class,
			static fn ( ServiceContainer $container ): TodaysDeliveriesPage => new TodaysDeliveriesPage(
				$container->get( FeatureFlags::class ),
				new DayDeliveriesQuery(
					$container->get( ShipmentRepositoryInterface::class ),
					$container->get( ShipmentWorkspaceQuery::class ),
					$container->get( FrozenOrderPromiseReader::class ),
					$container->get( DestinationZoneRepositoryInterface::class )
				),
				new ShipmentBulkStatusService( $container->get( ShipmentRepositoryInterface::class ), $container->get( ShipmentStatusService::class ) ),
				$container->get( CodAwaitingShipmentQuery::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( DeliveryWorkQuery::class )
			)
		);

		$this->container->singleton(
			DeliverySettingsPage::class,
			static fn ( ServiceContainer $container ): DeliverySettingsPage => new DeliverySettingsPage(
				$container->get( FeatureFlags::class ),
				$container->get( Requirements::class ),
				$container->get( RateCardRepositoryInterface::class ),
				new ShippingRateCalculationGate(
					$container->get( FeatureFlags::class ),
					$container->get( Requirements::class )
				),
				$container->get( AdminActionHandler::class ),
				$container->get( SetupWizardProgress::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class ),
				$container->get( WooCommerceShippingReadiness::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( OperationalStateService::class ),
				$container->get( RoleAccessService::class ),
				$container->get( IntegrationStatusCatalog::class ),
				$container->get( EmergencyControlSettings::class ),
				$container->get( QuotePlacementSettings::class ),
				$container->get( CashOnDeliveryGateways::class ),
				full_delete: new FullDeleteSettings( $container->get( AdminActionHandler::class ) )
			)
		);

		$this->container->singleton(
			SystemStatusPage::class,
			static fn ( ServiceContainer $container ): SystemStatusPage => new SystemStatusPage(
				$container->get( Requirements::class ),
				$container->get( FeatureFlags::class ),
				$container->get( IntegrationRegistry::class ),
				$container->get( Capabilities::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( ConfigurationHealthChecker::class ),
				$container->get( BulkQueueHealth::class ),
				$container->get( EmergencyControlService::class )
			)
		);

		$this->container->singleton(
			AdminUxAssets::class,
			static fn (): AdminUxAssets => new AdminUxAssets()
		);

		$this->container->singleton(
			SetupWizardProgress::class,
			static fn ( ServiceContainer $container ): SetupWizardProgress => new SetupWizardProgress(
				$container->get( SiteWideDefaultsSettings::class )
			)
		);

		$this->container->singleton(
			ContextualEntityService::class,
			static fn ( ServiceContainer $container ): ContextualEntityService => new ContextualEntityService(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( DeliveryOfferValidator::class ),
				$container->get( DestinationZoneValidator::class ),
				$container->get( DestinationRuleValidator::class ),
				$container->get( RateCardValidator::class ),
				$container->get( PickupLocationValidator::class )
			)
		);

		$this->container->singleton(
			SetupWizardPage::class,
			static fn ( ServiceContainer $container ): SetupWizardPage => new SetupWizardPage(
				$container->get( SetupWizardProgress::class ),
				$container->get( SiteWideDefaultsService::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( SiteWideDefaultSummary::class ),
				$container->get( ContextualEntityService::class ),
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( NeedsAttentionQuery::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class ),
				$container->get( WooCommerceShippingReadiness::class ),
				$container->get( OperationalStateService::class ),
				$container->get( NeedsAttentionSnapshotService::class ),
				$container->get( GeographyPackService::class ),
				$container->has( HolidaysPage::class ) ? $container->get( HolidaysPage::class ) : null
			)
		);

		$this->container->singleton(
			OverviewPage::class,
			static fn ( ServiceContainer $container ): OverviewPage => new OverviewPage(
				$container->get( SetupWizardPage::class ),
				$container->get( SetupWizardProgress::class ),
				$container->get( SiteWideDefaultsService::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( SiteWideDefaultSummary::class ),
				$container->get( NeedsAttentionCountQuery::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( OperationalStateService::class )
			)
		);

		$this->container->singleton(
			ProductDeliveryPanel::class,
			static fn ( ServiceContainer $container ): ProductDeliveryPanel => new ProductDeliveryPanel(
				$container->get( ScopedConfigurationAdminService::class ),
				$container->get( ProductTargetResolver::class )
			)
		);

		$this->container->singleton(
			BackgroundQueueInterface::class,
			static fn (): BackgroundQueueInterface => new ActionSchedulerQueue()
		);

		$this->container->singleton(
			CatalogTargetQueryInterface::class,
			static fn ( ServiceContainer $container ): CatalogTargetQueryInterface => new WooCommerceCatalogTargetQuery(
				$container->get( EffectiveConfigurationResolver::class ),
				$container->get( OperationalReadinessAssessor::class )
			)
		);

		$this->container->singleton(
			CatalogCsvMapper::class,
			static fn (): CatalogCsvMapper => new CatalogCsvMapper()
		);

		$this->container->singleton(
			CatalogScopeMutator::class,
			static fn ( ServiceContainer $container ): CatalogScopeMutator => new CatalogScopeMutator(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( EffectiveConfigurationValidator::class ),
				$container->get( FulfilmentConstraintServiceInterface::class ),
				$container->get( SiteWideDefaultsPolicyInterface::class ),
				$container->get( EntityCodeResolver::class )
			)
		);

		$this->container->singleton(
			EntityCodeResolver::class,
			static fn ( ServiceContainer $container ): EntityCodeResolver => new EntityCodeResolver(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			RateCardBulkMutator::class,
			static fn ( ServiceContainer $container ): RateCardBulkMutator => new RateCardBulkMutator(
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ConfigurationImporter::class,
			static fn ( ServiceContainer $container ): ConfigurationImporter => new ConfigurationImporter(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				PickupScheduleModule::store_when_ready( $container )
			)
		);

		$this->container->singleton(
			BulkJobWorker::class,
			static fn ( ServiceContainer $container ): BulkJobWorker => new BulkJobWorker(
				$container->get( BulkJobRepositoryInterface::class ),
				$container->get( CatalogTargetQueryInterface::class ),
				$container->get( CatalogScopeMutator::class ),
				$container->get( BackgroundQueueInterface::class ),
				8,
				$container->get( RateCardBulkMutator::class ),
				$container->get( ConfigurationImporter::class ),
				$container->get( CatalogCsvMapper::class )
			)
		);

		$this->container->singleton(
			BulkJobEngine::class,
			static fn ( ServiceContainer $container ): BulkJobEngine => new BulkJobEngine(
				$container->get( BulkJobRepositoryInterface::class ),
				$container->get( BackgroundQueueInterface::class ),
				$container->get( BulkJobWorker::class )
			)
		);

		$this->container->singleton(
			BulkStaleJobQuery::class,
			static fn ( ServiceContainer $container ): BulkStaleJobQuery => new BulkStaleJobQuery(
				$container->get( BulkJobRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			BulkQueueHealth::class,
			static fn ( ServiceContainer $container ): BulkQueueHealth => new BulkQueueHealth(
				$container->get( BackgroundQueueInterface::class ),
				$container->get( BulkJobRepositoryInterface::class ),
				$container->get( BulkStaleJobQuery::class )
			)
		);

		$this->container->singleton(
			ConfigurationExporter::class,
			static fn ( ServiceContainer $container ): ConfigurationExporter => new ConfigurationExporter(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				PickupScheduleModule::store_when_ready( $container )
			)
		);

		$this->container->singleton(
			CatalogCsvExportService::class,
			static function ( ServiceContainer $container ): CatalogCsvExportService {
				// Like the Needs Attention scan, the export walks the whole catalog: it gets its own
				// resolver over a batch-scoped repository view so each page is one presence query per
				// scope type and its memos can be dropped per page without touching checkout.
				$export_scopes   = new CatalogScanScopedConfigurationRepository(
					$container->get( ScopedConfigurationRepositoryInterface::class )
				);
				$export_resolver = new EffectiveConfigurationResolver(
					$export_scopes,
					$container->get( EffectiveConfigurationValidator::class ),
					$container->get( FulfilmentConstraintServiceInterface::class ),
					$container->get( SiteWideDefaultsPolicyInterface::class )
				);

				return new CatalogCsvExportService(
					$container->get( CatalogTargetQueryInterface::class ),
					$export_scopes,
					$export_resolver,
					$container->get( EntityCodeResolver::class )
				);
			}
		);

		$this->container->singleton(
			BulkCatalogAdminChoices::class,
			static fn ( ServiceContainer $container ): BulkCatalogAdminChoices => new BulkCatalogAdminChoices(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( LogisticsProfileRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class ),
				$container->get( SupplierRepositoryInterface::class ),
				$container->get( OriginRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			BulkToolsPage::class,
			static fn ( ServiceContainer $container ): BulkToolsPage => new BulkToolsPage(
				$container->get( BulkJobEngine::class ),
				$container->get( BulkJobRepositoryInterface::class ),
				$container->get( AdminActionHandler::class ),
				$container->get( ConfigurationExporter::class ),
				$container->get( CatalogCsvMapper::class ),
				$container->get( CatalogCsvExportService::class ),
				$container->get( BulkCatalogAdminChoices::class ),
				$container->get( BulkQueueHealth::class )
			)
		);

		$this->container->singleton(
			BulkJobProgressEndpoint::class,
			static fn ( ServiceContainer $container ): BulkJobProgressEndpoint => new BulkJobProgressEndpoint(
				$container->get( BulkJobEngine::class )
			)
		);

		$this->container->singleton(
			BulkJobCliCommand::class,
			static fn ( ServiceContainer $container ): BulkJobCliCommand => new BulkJobCliCommand(
				$container->get( BulkJobEngine::class ),
				$container->get( ConfigurationExporter::class )
			)
		);

		$this->container->singleton(
			AdminMenu::class,
			static fn ( ServiceContainer $container ): AdminMenu => new AdminMenu(
				$container->get( SystemStatusPage::class ),
				$container->get( DeliverySettingsPage::class ),
				$container->get( LogisticsProfilesPage::class ),
				$container->get( DeliveryOffersPage::class ),
				$container->get( DestinationZonesPage::class ),
				$container->get( PickupLocationsPage::class ),
				$container->get( SuppliersOriginsPage::class ),
				$container->get( RateCardsPage::class ),
				$container->get( ProductDeliveryRulesPage::class ),
				$container->get( ScopedConfigurationPage::class ),
				$container->get( EffectiveConfigurationPreviewPage::class ),
				$container->get( DeliverySettingsHomePage::class ),
				$container->get( ProductExceptionsPage::class ),
				$container->get( NeedsAttentionPage::class ),
				$container->get( OverviewPage::class ),
				$container->get( SetupWizardPage::class ),
				$container->get( ScopedConfigurationAdminAssets::class ),
				$container->get( AdminUxAssets::class ),
				$container->get( SetupWizardProgress::class ),
				$container->get( FeatureFlags::class ),
				$container->get( ShipmentsPage::class ),
				$container->get( BulkToolsPage::class ),
				$container->get( NeedsAttentionCountQuery::class ),
				$container->get( ShipmentActivityCursor::class ),
				$container->get( LocationPacksPage::class ),
				$container->get( PromiseConfigurationPage::class ),
				$container->get( TodaysDeliveriesPage::class ),
				$container->get( DeliveryWorkPage::class )
			)
		);

		// M3–M8 lane modules bind their own services last (docs/m3-m8/LANE-PLAN.md §3).
		Module\PluginModules::register_all( $this->container, $this->modules() );
	}

	/**
	 * @return list<Module\PluginModule>
	 */
	private function modules(): array {
		if ( null === $this->modules ) {
			$this->modules = Module\PluginModules::all();
		}

		return $this->modules;
	}

	private function register_repository_bindings(): void {
		$this->container->singleton(
			DeliveryOfferRepositoryInterface::class,
			static fn (): DeliveryOfferRepositoryInterface => new WpdbDeliveryOfferRepository()
		);

		$this->container->singleton(
			DestinationZoneRepositoryInterface::class,
			static fn (): DestinationZoneRepositoryInterface => new WpdbDestinationZoneRepository()
		);

		$this->container->singleton(
			DestinationRuleRepositoryInterface::class,
			static fn (): DestinationRuleRepositoryInterface => new WpdbDestinationRuleRepository()
		);

		$this->container->singleton(
			LogisticsProfileRepositoryInterface::class,
			static fn (): LogisticsProfileRepositoryInterface => new WpdbLogisticsProfileRepository()
		);

		$this->container->singleton(
			SupplierRepositoryInterface::class,
			static fn (): SupplierRepositoryInterface => new WpdbSupplierRepository()
		);

		$this->container->singleton(
			OriginRepositoryInterface::class,
			static fn (): OriginRepositoryInterface => new WpdbOriginRepository()
		);

		$this->container->singleton(
			PickupLocationRepositoryInterface::class,
			static fn (): PickupLocationRepositoryInterface => new WpdbPickupLocationRepository()
		);

		$this->container->singleton(
			RateCardPriceRuleStore::class,
			static fn (): RateCardPriceRuleStore => new RateCardPriceRuleStore()
		);

		$this->container->singleton(
			PriceRuleCartState::class,
			static fn ( ServiceContainer $container ): PriceRuleCartState => new PriceRuleCartState(
				$container->get( RateCardPriceRuleStore::class )
			)
		);

		$this->container->singleton(
			PriceRuleNotices::class,
			static fn ( ServiceContainer $container ): PriceRuleNotices => new PriceRuleNotices(
				$container->get( PriceRuleCartState::class ),
				$container->get( SelectedOfferShippingRateCalculator::class )
			)
		);

		$this->container->singleton(
			RateCardRepositoryInterface::class,
			static fn ( ServiceContainer $container ): RateCardRepositoryInterface => new WpdbRateCardRepository( $container->get( RateCardPriceRuleStore::class ) )
		);

		$this->container->singleton(
			ProductDeliveryRuleRepositoryInterface::class,
			static fn (): ProductDeliveryRuleRepositoryInterface => new WpdbProductDeliveryRuleRepository()
		);

		$this->container->singleton(
			AuditLogRepositoryInterface::class,
			static fn (): AuditLogRepositoryInterface => new WpdbAuditLogRepository()
		);

		$this->container->singleton(
			ShipmentRepositoryInterface::class,
			static fn (): ShipmentRepositoryInterface => new WpdbShipmentRepository()
		);

		$this->container->singleton(
			ScopedConfigurationRepositoryInterface::class,
			static fn (): ScopedConfigurationRepositoryInterface => new WpdbScopedConfigurationRepository()
		);

		$this->container->singleton(
			BulkJobRepositoryInterface::class,
			static fn (): BulkJobRepositoryInterface => new WpdbBulkJobRepository()
		);

		$this->container->singleton(
			CanonicalLocationRepositoryInterface::class,
			static fn (): CanonicalLocationRepositoryInterface => new WpdbCanonicalLocationRepository()
		);

		$this->container->singleton(
			LocationAliasRepositoryInterface::class,
			static fn ( ServiceContainer $container ): LocationAliasRepositoryInterface => new WpdbLocationAliasRepository(
				$container->get( CanonicalLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ProviderMappingRepositoryInterface::class,
			static fn (): ProviderMappingRepositoryInterface => new WpdbProviderMappingRepository()
		);

		$this->container->singleton(
			GeographyPackRepositoryInterface::class,
			static fn (): GeographyPackRepositoryInterface => new WpdbGeographyPackRepository()
		);

		$this->container->singleton(
			CoverageGroupRepositoryInterface::class,
			static fn (): CoverageGroupRepositoryInterface => new WpdbCoverageGroupRepository()
		);

		$this->container->singleton(
			CanonicalLocationResolver::class,
			static fn ( ServiceContainer $container ): CanonicalLocationResolver => new CanonicalLocationResolver(
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( LocationAliasRepositoryInterface::class ),
				$container->get( GeographyPackRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			CoverageConfigurationValidator::class,
			static fn ( ServiceContainer $container ): CoverageConfigurationValidator => new CoverageConfigurationValidator(
				$container->get( CanonicalLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			GeographyPostcodeRelevance::class,
			static fn ( ServiceContainer $container ): GeographyPostcodeRelevance => new GeographyPostcodeRelevance(
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( DestinationZoneRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			CoverageGroupMatcher::class,
			static fn ( ServiceContainer $container ): CoverageGroupMatcher => new CoverageGroupMatcher(
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			ShopperDeliveryLocationPrecision::class,
			static fn ( ServiceContainer $container ): ShopperDeliveryLocationPrecision => new ShopperDeliveryLocationPrecision(
				$container->get( CanonicalLocationResolver::class ),
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			WooCommerceGeographyBootstrap::class,
			static fn ( ServiceContainer $container ): WooCommerceGeographyBootstrap => new WooCommerceGeographyBootstrap(
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( LocationAliasRepositoryInterface::class ),
				$container->get( ProviderMappingRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			GeoNamesGazetteerParser::class,
			static fn (): GeoNamesGazetteerParser => new GeoNamesGazetteerParser()
		);

		$this->container->singleton(
			CountryIdentityReconciler::class,
			static fn ( ServiceContainer $container ): CountryIdentityReconciler => new CountryIdentityReconciler(
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( LocationAliasRepositoryInterface::class ),
				$container->get( ProviderMappingRepositoryInterface::class ),
				$container->get( GeographyPackRepositoryInterface::class ),
				$container->get( WooCommerceGeographyBootstrap::class ),
				$container->get( GeoNamesGazetteerParser::class )
			)
		);

		$this->container->singleton(
			GeoNamesPackImporter::class,
			static fn ( ServiceContainer $container ): GeoNamesPackImporter => new GeoNamesPackImporter(
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( LocationAliasRepositoryInterface::class ),
				$container->get( ProviderMappingRepositoryInterface::class ),
				$container->get( GeographyPackRepositoryInterface::class ),
				$container->get( WooCommerceGeographyBootstrap::class ),
				$container->get( GeoNamesGazetteerParser::class ),
				$container->get( CountryIdentityReconciler::class ),
				new WpdbLocationUseReader()
			)
		);

		$this->container->singleton(
			GeographyPackService::class,
			static fn ( ServiceContainer $container ): GeographyPackService => new GeographyPackService(
				$container->get( GeographyPackRepositoryInterface::class ),
				$container->get( GeoNamesPackImporter::class ),
				$container->get( WooCommerceGeographyBootstrap::class )
			)
		);

		$this->container->singleton(
			StorefrontGeographyEndpoint::class,
			static fn ( ServiceContainer $container ): StorefrontGeographyEndpoint => new StorefrontGeographyEndpoint(
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( CanonicalLocationResolver::class ),
				$container->get( GeographyPackRepositoryInterface::class ),
				$container->get( ProviderMappingRepositoryInterface::class ),
				$container->get( GeographyPostcodeRelevance::class ),
				null,
				$container->get( ServedPlaces::class ),
				( new WpdbNearbyPlaces() )->around( ... ),
				static fn ( string $country ): bool => $container->get( ShopperDeliveryLocationPrecision::class )->area_required( $country )
			)
		);

		$this->container->singleton( BasketPlace::class, static fn ( ServiceContainer $container ): BasketPlace => new BasketPlace( $container->get( CartCustomerContextMutationService::class ), $container->get( ProductDeliverySelectionValidator::class ), $container->get( LocationOfferQuoteProbe::class ) ) );

		$this->container->singleton( ChosenPlacePrefill::class, static fn ( ServiceContainer $container ): ChosenPlacePrefill => new ChosenPlacePrefill( $container->get( CheckoutRegionMap::class ) ) );

		$this->container->singleton(
			ServedPlaces::class,
			static fn ( ServiceContainer $container ): ServedPlaces => new ServedPlaces(
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			AdminGeographyEndpoint::class,
			static fn ( ServiceContainer $container ): AdminGeographyEndpoint => new AdminGeographyEndpoint(
				$container->get( CanonicalLocationResolver::class ),
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( GeographyPackService::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( Schema6CoverageUpgradeService::class )
			)
		);

		$this->container->singleton(
			LegacyDestinationCoverageMigrator::class,
			static fn ( ServiceContainer $container ): LegacyDestinationCoverageMigrator => new LegacyDestinationCoverageMigrator(
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( CoverageGroupRepositoryInterface::class ),
				$container->get( CanonicalLocationRepositoryInterface::class ),
				$container->get( CanonicalLocationResolver::class )
			)
		);

		$this->container->singleton(
			Schema6CoverageUpgradeService::class,
			static fn ( ServiceContainer $container ): Schema6CoverageUpgradeService => new Schema6CoverageUpgradeService(
				$container->get( DestinationZoneRepositoryInterface::class ),
				$container->get( DestinationRuleRepositoryInterface::class ),
				$container->get( WooCommerceGeographyBootstrap::class ),
				$container->get( LegacyDestinationCoverageMigrator::class )
			)
		);

		$this->container->singleton(
			Schema6CoverageUpgradeKickoff::class,
			static fn ( ServiceContainer $container ): Schema6CoverageUpgradeKickoff => new Schema6CoverageUpgradeKickoff(
				$container->get( Schema6CoverageUpgradeService::class )
			)
		);

		$this->container->singleton(
			CountryIdentityKickoff::class,
			static fn ( ServiceContainer $container ): CountryIdentityKickoff => new CountryIdentityKickoff(
				$container->get( CountryIdentityReconciler::class )
			)
		);

		$this->container->singleton(
			EffectiveConfigurationValidator::class,
			static fn (): EffectiveConfigurationValidator => new EffectiveConfigurationValidator()
		);

		$this->container->singleton(
			ConfigurationFingerprintBuilder::class,
			static fn (): ConfigurationFingerprintBuilder => new ConfigurationFingerprintBuilder()
		);

		$this->container->singleton(
			FulfilmentConstraintServiceInterface::class,
			static fn ( ServiceContainer $container ): FulfilmentConstraintServiceInterface => new HardFulfilmentConstraintService(
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( PickupLocationRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			SiteWideDefaultsSettings::class,
			static fn (): SiteWideDefaultsSettings => new SiteWideDefaultsSettings()
		);

		$this->container->singleton(
			SiteWideDefaultsPolicyInterface::class,
			static fn ( ServiceContainer $container ): SiteWideDefaultsPolicyInterface => $container->get( SiteWideDefaultsSettings::class )
		);

		$this->container->singleton(
			CatalogIndexInterface::class,
			static fn (): CatalogIndexInterface => new WooCommerceCatalogIndex()
		);

		$this->container->singleton(
			EffectiveConfigurationResolver::class,
			static fn ( ServiceContainer $container ): EffectiveConfigurationResolver => new EffectiveConfigurationResolver(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( EffectiveConfigurationValidator::class ),
				$container->get( FulfilmentConstraintServiceInterface::class ),
				$container->get( SiteWideDefaultsPolicyInterface::class )
			)
		);

		$this->container->singleton(
			CatalogInheritanceClassifier::class,
			static fn ( ServiceContainer $container ): CatalogInheritanceClassifier => new CatalogInheritanceClassifier(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( CatalogIndexInterface::class ),
				$container->get( EffectiveConfigurationResolver::class ),
				$container->get( SiteWideDefaultsPolicyInterface::class ),
				$container->get( ProductDeliveryRuleRepositoryInterface::class )
			)
		);

		$this->container->singleton(
			OperationalReadinessAssessor::class,
			static fn ( ServiceContainer $container ): OperationalReadinessAssessor => new OperationalReadinessAssessor(
				$container->get( EffectiveConfigurationResolver::class )
			)
		);

		$this->container->singleton(
			ClassicCheckoutRuntimeActivation::class,
			static fn ( ServiceContainer $container ): ClassicCheckoutRuntimeActivation => new ClassicCheckoutRuntimeActivation(
				$container->get( FeatureFlags::class ),
				$container->get( SiteWideDefaultsSettings::class )
			)
		);

		$this->container->singleton(
			WooCommerceShippingReadiness::class,
			static fn ( ServiceContainer $container ): WooCommerceShippingReadiness => new WooCommerceShippingReadiness(
				$container->get( Requirements::class )
			)
		);

		$this->container->singleton(
			NeedsAttentionQuery::class,
			static function ( ServiceContainer $container ): NeedsAttentionQuery {
				// The catalog scan gets its own resolver over a batch-scoped repository view,
				// so its memo can be cleared per batch without touching the checkout resolver.
				$scan_scopes = new CatalogScanScopedConfigurationRepository(
					$container->get( ScopedConfigurationRepositoryInterface::class )
				);
				$scan_resolver = new EffectiveConfigurationResolver(
					$scan_scopes,
					$container->get( EffectiveConfigurationValidator::class ),
					$container->get( FulfilmentConstraintServiceInterface::class ),
					$container->get( SiteWideDefaultsPolicyInterface::class )
				);

				return new NeedsAttentionQuery(
					$container->get( CatalogIndexInterface::class ),
					new OperationalReadinessAssessor( $scan_resolver ),
					$container->get( OperationalStateService::class ),
					$container->get( CatalogInheritanceClassifier::class ),
					$scan_scopes
				);
			}
		);

		$this->container->singleton(
			NeedsAttentionCountQuery::class,
			static fn ( ServiceContainer $container ): NeedsAttentionCountQuery => new NeedsAttentionCountQuery(
				$container->get( NeedsAttentionQuery::class ),
				$container->get( ShipmentCreationIssueQuery::class ),
				$container->get( ShipmentOperationsIssueQuery::class ),
				$container->get( FeatureFlags::class ),
				$container->get( CodAwaitingShipmentQuery::class ),
				$container->get( BulkStaleJobQuery::class ),
				$container->get( NeedsAttentionSnapshotService::class )
			)
		);

		$this->container->singleton(
			NeedsAttentionRefreshSchedulerInterface::class,
			static fn (): NeedsAttentionRefreshSchedulerInterface => new WpCronNeedsAttentionRefreshScheduler()
		);

		$this->container->singleton(
			NeedsAttentionSnapshotService::class,
			static fn ( ServiceContainer $container ): NeedsAttentionSnapshotService => new NeedsAttentionSnapshotService(
				new NeedsAttentionSnapshotStore(),
				$container->get( NeedsAttentionQuery::class ),
				$container->get( NeedsAttentionRefreshSchedulerInterface::class ),
				defined( 'CETECH_DE_VERSION' ) ? (string) CETECH_DE_VERSION : '0'
			)
		);

		$this->container->singleton(
			ProductExceptionsQuery::class,
			static fn ( ServiceContainer $container ): ProductExceptionsQuery => new ProductExceptionsQuery(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( CatalogIndexInterface::class ),
				$container->get( CatalogInheritanceClassifier::class ),
				$container->get( SiteWideDefaultsPolicyInterface::class ),
				$container->get( OperationalReadinessAssessor::class )
			)
		);

		$this->container->singleton(
			SiteWideDefaultSummary::class,
			static fn ( ServiceContainer $container ): SiteWideDefaultSummary => new SiteWideDefaultSummary(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( DeliveryOfferRepositoryInterface::class ),
				$container->get( RateCardRepositoryInterface::class ),
				$container->get( EntityLabelResolver::class )
			)
		);

		$this->container->singleton(
			OperationalStateService::class,
			static fn ( ServiceContainer $container ): OperationalStateService => new OperationalStateService(
				$container->get( FeatureFlags::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( SetupWizardProgress::class ),
				$container->get( ClassicCheckoutRuntimeActivation::class ),
				$container->get( SiteWideDefaultSummary::class )
			)
		);

		$this->container->singleton(
			SiteWideDefaultsService::class,
			static fn ( ServiceContainer $container ): SiteWideDefaultsService => new SiteWideDefaultsService(
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( SiteWideDefaultsSettings::class ),
				$container->get( CatalogInheritanceClassifier::class ),
				$container->get( EffectiveConfigurationResolver::class ),
				$container->get( CatalogIndexInterface::class )
			)
		);

		$this->container->singleton(
			EcrToRuntimeConfigurationAdapter::class,
			static fn (): EcrToRuntimeConfigurationAdapter => new EcrToRuntimeConfigurationAdapter()
		);

		$this->container->singleton(
			LegacyCategoryRuntimeCompatibilityGuardInterface::class,
			static fn ( ServiceContainer $container ): LegacyCategoryRuntimeCompatibilityGuardInterface => new LegacyCategoryRuntimeCompatibilityGuard(
				$container->get( ProductDeliveryRuleResolver::class )
			)
		);

		$this->container->singleton(
			ProductTypeInspectorInterface::class,
			static fn (): ProductTypeInspectorInterface => new WooCommerceProductTypeInspector()
		);

		$this->container->singleton(
			VariationRelationshipInspectorInterface::class,
			static fn (): VariationRelationshipInspectorInterface => new WooCommerceVariationRelationshipInspector()
		);

		$this->container->singleton(
			ProductDeliveryConfigurationSourceInterface::class,
			static fn ( ServiceContainer $container ): ProductDeliveryConfigurationSourceInterface => new ProductDeliveryRuntimeConfigurationRouter(
				$container->get( FeatureFlags::class ),
				new LegacyProductDeliveryConfigurationSource(
					$container->get( ProductDeliveryRuleResolver::class ),
					RuntimeConfigurationSource::LEGACY
				),
				new EcrProductDeliveryConfigurationSource(
					$container->get( EffectiveConfigurationResolver::class ),
					$container->get( EcrToRuntimeConfigurationAdapter::class ),
					$container->get( VariationRelationshipInspectorInterface::class )
				),
				$container->get( LegacyCategoryRuntimeCompatibilityGuardInterface::class ),
				$container->get( ProductTypeInspectorInterface::class ),
				new LegacyProductDeliveryConfigurationSource(
					$container->get( ProductDeliveryRuleResolver::class ),
					RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY
				),
				$container->get( VariationRelationshipInspectorInterface::class )
			)
		);

		$this->container->singleton(
			LegacyProductRuleMigrationMapper::class,
			static fn (): LegacyProductRuleMigrationMapper => new LegacyProductRuleMigrationMapper()
		);

		$this->container->singleton(
			LegacyConfigurationMigrator::class,
			static fn ( ServiceContainer $container ): LegacyConfigurationMigrator => new LegacyConfigurationMigrator(
				$container->get( ProductDeliveryRuleRepositoryInterface::class ),
				$container->get( ScopedConfigurationRepositoryInterface::class ),
				$container->get( LegacyProductRuleMigrationMapper::class ),
				$container->get( Logger::class )
			)
		);
	}

	private function maybe_show_activation_notice(): void {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! get_transient( 'cetech_de_activation_notice' ) ) {
			return;
		}

		delete_transient( 'cetech_de_activation_notice' );

		$this->container->get( AdminNoticeManager::class )->register(
			new AdminNotice(
				'success',
				static fn (): string => __(
					'CETECH WooCommerce Delivery Engine core foundation is active. Delivery features are not enabled yet.',
					'cetech-woocommerce-delivery-engine'
				),
				'cetech-de-activated',
				true
			)
		);
	}
}
