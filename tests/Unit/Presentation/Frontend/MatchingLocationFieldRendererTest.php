<?php

declare(strict_types=1);

namespace CetechDeliveryEngine\Tests\Unit\Presentation\Frontend;

use CetechDeliveryEngine\Application\Destination\KnownTowns;
use CetechDeliveryEngine\Domain\CustomerContext\MatchingLocation;
use CetechDeliveryEngine\Presentation\Frontend\MatchingLocationFieldRenderer;
use PHPUnit\Framework\TestCase;

final class MatchingLocationFieldRendererTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['cetech_de_test_wc'] );
		MatchingLocationFieldRenderer::leave_out_regions( static fn (): array => [] );
	}

	public function test_a_region_that_no_longer_exists_is_offered_only_where_it_was_chosen(): void {
		$this->stub_store_country( 'GH' );
		$in = static fn ( string $state ): string => MatchingLocationFieldRenderer::render( MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => $state ] ), 'cetech-de-matching', false );

		self::assertStringContainsString( '<option value="BA"', $in( 'AA' ), 'Without a town list nothing is left out.' );
		MatchingLocationFieldRenderer::leave_out_regions( KnownTowns::former_regions( ... ) );
		self::assertStringNotContainsString( '<option value="BA"', $in( 'AA' ) );
		self::assertStringContainsString( '<option value="AA"', $in( 'AA' ) );
		self::assertMatchesRegularExpression( '/<option value="BA"[^>]*selected/', $in( 'BA' ) );
	}

	public function test_pdp_without_saved_location_does_not_select_store_base_country(): void {
		$this->stub_store_country( 'GH' );

		$html = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false, false, false );

		self::assertStringContainsString( 'Select…', $html );
		self::assertDoesNotMatchRegularExpression( '/<option value="GH"[^>]*selected/', $html );
		self::assertStringNotContainsString( 'value="GH" selected', $html );
	}

	public function test_cart_default_still_uses_store_base_country_when_empty(): void {
		$this->stub_store_country( 'GH' );

		$html = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false );

		self::assertMatchesRegularExpression( '/<option value="GH"[^>]*selected="selected"/', $html );
	}

	public function test_the_only_offered_country_is_text_with_its_value(): void {
		$this->stub_store_country( 'GH' );

		$html = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false, true, false, offered_countries: [ 'GH' ], default_country: 'GH' );

		self::assertStringNotContainsString( '<option value="GH"', $html );
		self::assertMatchesRegularExpression( '/<input type="hidden"[^>]*name="cetech_de_matching_country"[^>]*value="GH"/', $html );
		self::assertStringContainsString( 'data-cetech-de-default-place="1"', $html );
	}

	public function test_a_country_the_shopper_chose_is_not_a_default(): void {
		$this->stub_store_country( 'GH' );
		$chosen = MatchingLocation::fromInput( [ 'country' => 'GH', 'state' => 'AA' ] );

		$html = MatchingLocationFieldRenderer::render( $chosen, 'cetech-de-matching', false, true, false, offered_countries: [ 'GH' ], default_country: 'GH' );

		self::assertStringNotContainsString( 'data-cetech-de-default-place', $html );
	}

	public function test_optional_form_owner_is_applied_only_when_supplied(): void {
		$owned = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false, false, false, false, 'cetech-de-delivery-abc123-form' );
		$pdp   = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false, false, false );

		self::assertStringContainsString( 'form="cetech-de-delivery-abc123-form"', $owned );
		self::assertStringContainsString( 'data-cetech-de-destination-control="country"', $owned );
		self::assertStringNotContainsString( ' form="', $pdp );
	}

	public function test_saved_browsing_location_is_prepopulated_without_base_country_fallback(): void {
		$this->stub_store_country( 'NG' );
		$location = MatchingLocation::fromInput(
			[
				'country'  => 'GH',
				'state'    => 'AA',
				'city'     => 'Accra',
				'postcode' => '00233',
			]
		);

		$html = MatchingLocationFieldRenderer::render( $location, 'cetech-de-matching', false, false, false );

		self::assertMatchesRegularExpression( '/<option value="GH"[^>]*selected="selected"/', $html );
		self::assertStringContainsString( 'value="Accra"', $html );
		self::assertStringContainsString( 'value="00233"', $html );
		self::assertDoesNotMatchRegularExpression( '/<option value="NG"[^>]*selected/', $html );
	}

	public function test_progressive_reveal_hides_region_and_locality_until_country(): void {
		$html = MatchingLocationFieldRenderer::render( null, 'cetech-de-matching', false, true, false );

		self::assertStringContainsString( '<fieldset', $html );
		self::assertStringContainsString( 'City / Town', $html );
		self::assertStringContainsString( 'data-cetech-de-reveal="region"', $html );
		self::assertStringContainsString( 'data-cetech-de-location-key', $html );
		self::assertMatchesRegularExpression( '/data-cetech-de-reveal="region"[^>]*hidden/', $html );
		self::assertMatchesRegularExpression( '/data-cetech-de-reveal="locality"[^>]*hidden/', $html );
	}

	public function test_explicit_country_only_location_is_selected(): void {
		$this->stub_store_country( 'NG' );
		$location = MatchingLocation::fromInput( [ 'country' => 'GH' ] );

		self::assertTrue( $location->isPresent() );

		$html = MatchingLocationFieldRenderer::render( $location, 'cetech-de-matching', false, false, false );

		self::assertMatchesRegularExpression( '/<option value="GH"[^>]*selected="selected"/', $html );
	}

	private function stub_store_country( string $code ): void {
		$countries = new class( $code ) {
			public function __construct( private string $base ) {
			}

			public function get_base_country(): string {
				return $this->base;
			}

			/**
			 * @return array<string, string>
			 */
			public function get_countries(): array {
				return [
					'GH' => 'Ghana',
					'NG' => 'Nigeria',
				];
			}

			/**
			 * @return array<string, string>
			 */
			public function get_states( string $country ): array {
				return 'GH' === $country ? [ 'AA' => 'Greater Accra', 'BA' => 'Brong-Ahafo' ] : [];
			}
		};

		$GLOBALS['cetech_de_test_wc'] = (object) [ 'countries' => $countries ];
	}
}
