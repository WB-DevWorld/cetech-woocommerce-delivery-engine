<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Runtime;

use CetechDeliveryEngine\Application\ProductRule\ProductRuleResolutionResult;
use CetechDeliveryEngine\Application\Runtime\LegacyCategoryRuntimeCompatibilityGuardInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryConfigurationSourceInterface;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeConfigurationRouter;
use CetechDeliveryEngine\Application\Runtime\ProductDeliveryRuntimeResolution;
use CetechDeliveryEngine\Application\Runtime\RuntimeConfigurationSource;
use CetechDeliveryEngine\Application\Runtime\VariationRelationshipInspectorInterface;
use CetechDeliveryEngine\Application\Translation\StorefrontLanguage;
use CetechDeliveryEngine\Bootstrap\FeatureFlags;
use CetechDeliveryEngine\Domain\Enum\ProductTargetType;
use PHPUnit\Framework\TestCase;

final class ProductDeliveryRuntimeConfigurationRouterTest extends TestCase {

	private FeatureFlags $flags;
	private RecordingSource $legacy;
	private RecordingSource $ecr;
	private RecordingSource $legacy_category;
	private FixedCategoryGuard $category_guard;
	private FixedProductTypeInspector $types;

	protected function setUp(): void {
		$GLOBALS['cetech_de_test_options'] = [];
		$this->flags                       = new FeatureFlags();
		$this->legacy                      = new RecordingSource( RuntimeConfigurationSource::LEGACY );
		$this->ecr                         = new RecordingSource( RuntimeConfigurationSource::ECR );
		$this->legacy_category             = new RecordingSource( RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY );
		$this->category_guard              = new FixedCategoryGuard();
		$this->types                       = new FixedProductTypeInspector( [ 101 => 'simple', 202 => 'variable', 303 => 'variation' ] );
	}

	public function test_flag_off_always_uses_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, false );
		$this->category_guard->dependent = true;

		$router     = $this->router();
		$resolution = $router->resolve( ProductTargetType::Product->value, 101 );

		self::assertSame( RuntimeConfigurationSource::LEGACY, $resolution->source );
		self::assertSame( 1, $this->legacy->calls );
		self::assertSame( 0, $this->ecr->calls );
	}

	public function test_flag_on_simple_product_without_category_uses_ecr(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->category_guard->dependent = false;

		$router = $this->router();
		self::assertSame( RuntimeConfigurationSource::ECR, $router->decide( ProductTargetType::Product->value, 101 ) );

		$resolution = $router->resolve( ProductTargetType::Product->value, 101 );
		self::assertSame( RuntimeConfigurationSource::ECR, $resolution->source );
		self::assertSame( 1, $this->ecr->calls );
		self::assertSame( 0, $this->legacy->calls );
	}

	public function test_flag_on_category_dependent_uses_legacy_compatibility(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->category_guard->dependent = true;

		$router = $this->router();
		self::assertSame(
			RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY,
			$router->decide( ProductTargetType::Product->value, 101 )
		);

		$resolution = $router->resolve( ProductTargetType::Product->value, 101 );
		self::assertSame( RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY, $resolution->source );
		self::assertSame( 1, $this->legacy_category->calls );
		self::assertSame( 0, $this->ecr->calls );
	}

	public function test_flag_on_variable_product_stays_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->category_guard->dependent = false;

		$router = $this->router();
		self::assertSame( RuntimeConfigurationSource::LEGACY, $router->decide( ProductTargetType::Product->value, 202 ) );
	}

	public function test_flag_on_variation_target_stays_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		// VARIABLE_CUTOVER_FLAG not set → defaults false.

		$router = $this->router();
		self::assertSame( RuntimeConfigurationSource::LEGACY, $router->decide( ProductTargetType::Variation->value, 303 ) );
	}

	public function test_a_translated_product_uses_the_settings_of_its_original(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$GLOBALS['cetech_de_test_filters'][ StorefrontLanguage::SETTINGS_ID_FILTER ] = [ static fn ( int $id ): int => 901 === $id ? 101 : $id ];
		try {
			$translated = $this->router()->resolve( ProductTargetType::Product->value, 901 );
			self::assertSame( 101, $this->ecr->last_id );
			self::assertSame( RuntimeConfigurationSource::ECR, $translated->source );
			self::assertSame( 901, $translated->result->input_target_id );
			$original = $this->router()->resolve( ProductTargetType::Product->value, 101 );
			self::assertEquals( [ 'input_target_id' => 901 ] + $original->result->toArray(), $translated->result->toArray() );
		} finally {
			unset( $GLOBALS['cetech_de_test_filters'][ StorefrontLanguage::SETTINGS_ID_FILTER ] );
		}
	}

	public function test_ecr_errors_do_not_silently_fall_back_to_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->category_guard->dependent = false;
		$this->ecr->force_failure        = true;

		$resolution = $this->router()->resolve( ProductTargetType::Product->value, 101 );

		self::assertSame( RuntimeConfigurationSource::ECR, $resolution->source );
		self::assertFalse( $resolution->result->success );
		self::assertSame( 0, $this->legacy->calls );
		self::assertSame( 0, $this->legacy_category->calls );
	}

	public function test_cutover_flag_defaults_off(): void {
		self::assertFalse( $this->flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG ) );
		self::assertArrayHasKey(
			ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG,
			$this->flags->defaults()
		);
		self::assertFalse( $this->flags->defaults()[ ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG ] );
	}

	// --- Stage 6A: variable ECR flag tests ---

	public function test_main_ecr_flag_off_variable_product_uses_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, false );
		// Even with variable flag ON, main flag OFF → LEGACY.
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, true );

		$router = $this->router();
		self::assertSame( RuntimeConfigurationSource::LEGACY, $router->decide( ProductTargetType::Product->value, 202 ) );
	}

	public function test_main_on_variable_flag_off_variation_uses_legacy(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, false );

		$inspector = new FixedVariationRelationshipInspector( [ 303 => 202 ] );
		$router    = $this->router( $inspector );

		self::assertSame( RuntimeConfigurationSource::LEGACY, $router->decide( ProductTargetType::Variation->value, 303 ) );
		self::assertSame( 0, $this->ecr->calls );
	}

	public function test_both_flags_on_valid_variation_uses_ecr(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, true );
		$this->category_guard->variation_dependent = false;

		$inspector = new FixedVariationRelationshipInspector( [ 303 => 202 ] );
		$router    = $this->router( $inspector );

		self::assertSame( RuntimeConfigurationSource::ECR, $router->decide( ProductTargetType::Variation->value, 303 ) );

		$resolution = $router->resolve( ProductTargetType::Variation->value, 303 );
		self::assertSame( RuntimeConfigurationSource::ECR, $resolution->source );
		self::assertSame( 1, $this->ecr->calls );
		self::assertSame( 0, $this->legacy->calls );
	}

	public function test_both_flags_on_invalid_variation_uses_ecr_fail_closed(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, true );

		// Inspector does NOT know about variation 999 → inspect() returns ok=false.
		$inspector = new FixedVariationRelationshipInspector( [] );
		$router    = $this->router( $inspector );

		// Fail-closed: routes to ECR so ECR can fail, not silently to legacy.
		self::assertSame( RuntimeConfigurationSource::ECR, $router->decide( ProductTargetType::Variation->value, 999 ) );
		self::assertSame( 0, $this->legacy->calls );
	}

	public function test_both_flags_on_category_winning_variation_uses_legacy_category_compat(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, true );
		$this->category_guard->variation_dependent = true;

		$inspector = new FixedVariationRelationshipInspector( [ 303 => 202 ] );
		$router    = $this->router( $inspector );

		self::assertSame(
			RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY,
			$router->decide( ProductTargetType::Variation->value, 303 )
		);

		$resolution = $router->resolve( ProductTargetType::Variation->value, 303 );
		self::assertSame( RuntimeConfigurationSource::LEGACY_CATEGORY_COMPATIBILITY, $resolution->source );
		self::assertSame( 1, $this->legacy_category->calls );
		self::assertSame( 0, $this->ecr->calls );
	}

	public function test_simple_product_routing_unchanged_when_variable_flag_on(): void {
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::CUTOVER_FLAG, true );
		$this->flags->set( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG, true );
		$this->category_guard->dependent = false;

		$router = $this->router();
		// Simple product (id=101) still routes to ECR regardless of variable flag.
		self::assertSame( RuntimeConfigurationSource::ECR, $router->decide( ProductTargetType::Product->value, 101 ) );
	}

	public function test_variable_cutover_flag_defaults_off(): void {
		self::assertFalse( $this->flags->is_enabled( ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG ) );
		self::assertArrayHasKey(
			ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG,
			$this->flags->defaults()
		);
		self::assertFalse( $this->flags->defaults()[ ProductDeliveryRuntimeConfigurationRouter::VARIABLE_CUTOVER_FLAG ] );
	}

	private function router( ?VariationRelationshipInspectorInterface $variation_inspector = null ): ProductDeliveryRuntimeConfigurationRouter {
		return new ProductDeliveryRuntimeConfigurationRouter(
			$this->flags,
			$this->legacy,
			$this->ecr,
			$this->category_guard,
			$this->types,
			$this->legacy_category,
			$variation_inspector
		);
	}
}

final class RecordingSource implements ProductDeliveryConfigurationSourceInterface {

	public int $calls = 0;

	public int $last_id = 0;

	public bool $force_failure = false;

	public function __construct( private string $source ) {
	}

	public function resolve( string $target_type, int $target_id ): ProductDeliveryRuntimeResolution {
		++$this->calls;
		$this->last_id = $target_id;

		$result = $this->force_failure
			? ProductRuleResolutionResult::failure( $target_type, $target_id, 'ecr_forced_failure' )
			: new ProductRuleResolutionResult(
				true,
				null,
				$target_type,
				$target_id,
				null,
				[],
				'',
				[],
				[],
				[],
				[],
				[],
				null
			);

		return new ProductDeliveryRuntimeResolution( $result, $this->source );
	}
}

final class FixedCategoryGuard implements LegacyCategoryRuntimeCompatibilityGuardInterface {

	public bool $dependent = false;

	public bool $variation_dependent = false;

	public function depends_on_legacy_category_rule( int $product_id ): bool {
		return $this->dependent;
	}

	public function depends_on_legacy_category_rule_for_target( string $target_type, int $target_id ): bool {
		return $this->variation_dependent;
	}
}
